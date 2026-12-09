<?php

declare(strict_types=1);

/**
 * Gemeinsame Basis fuer beide Meldeprotokolle (IP-Symcon und CCU).
 *
 * Interne Codes sind englisch und stabil (fuer Skripte und Filter),
 * alle Texte in Oberflaeche und Kachel sind deutsch.
 */
abstract class MeldezentraleBase extends IPSModule
{
    // Schweregrade: Code => Bezeichnung
    public const SEVERITIES = [
        'ERROR'   => 'Fehler',
        'WARNING' => 'Warnung',
        'NOTIFY'  => 'Hinweis',
        'SUCCESS' => 'Behoben',
        'CUSTOM'  => 'Eigene'
    ];

    // Themen: Code => Bezeichnung
    public const TOPICS = [
        'BATTERY'     => 'Batterie',
        'REACH'       => 'Erreichbarkeit',
        'SECURITY'    => 'Sicherheit',
        'MAINTENANCE' => 'Wartung',
        'SYSTEM'      => 'System',
        'SCRIPT'      => 'Skript',
        'OTHER'       => 'Sonstiges'
    ];

    // Wie viele Eintraege an die Kachel geschickt werden
    private const VISU_MAX_ENTRIES = 300;

    // Modul-GUIDs dieser Bibliothek (Schutz vor Endlosschleifen)
    public const OWN_MODULE_IDS = [
        '{2981929E-BBF8-489C-B1CC-B9063CF10CF4}',
        '{820A68C6-07FF-4671-9421-2FD3B8B427F0}'
    ];

    /** Titel der Kachel */
    abstract protected function TileTitle(): string;

    /** Standard-Einstellung: welche Themen werden geloggt */
    protected function DefaultTopics(): array
    {
        return array_keys(self::TOPICS);
    }

    // ---------------------------------------------------------------------
    // Lebenszyklus
    // ---------------------------------------------------------------------

    public function Create()
    {
        parent::Create();

        // Speicherung
        $this->RegisterPropertyInteger('MaxEntries', 1000);
        $this->RegisterPropertyInteger('MaxAgeDays', 30);
        $this->RegisterPropertyInteger('DedupSeconds', 300);

        // Was wird geloggt
        foreach (array_keys(self::SEVERITIES) as $sev) {
            $this->RegisterPropertyBoolean('LogSev_' . $sev, true);
        }
        $defaultTopics = $this->DefaultTopics();
        foreach (array_keys(self::TOPICS) as $topic) {
            $this->RegisterPropertyBoolean('LogTopic_' . $topic, in_array($topic, $defaultTopics));
        }
        $this->RegisterPropertyString('Exclusions', '[]');

        // Push-Benachrichtigungen
        $this->RegisterPropertyInteger('PushVisuID', 0);
        $this->RegisterPropertyInteger('PushTargetID', 0);
        foreach (array_keys(self::SEVERITIES) as $sev) {
            $this->RegisterPropertyBoolean('PushSev_' . $sev, $sev == 'ERROR');
        }
        foreach (array_keys(self::TOPICS) as $topic) {
            $this->RegisterPropertyBoolean('PushTopic_' . $topic, $topic == 'BATTERY');
        }

        // Kachel
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterVariableInteger('ActiveTotal', 'Aktive Störungen', '', 10);
        $this->RegisterVariableInteger('ActiveError', 'Aktive Fehler', '', 11);
        $this->RegisterVariableInteger('ActiveBattery', 'Batterie schwach', '', 12);
        $this->RegisterVariableInteger('ActiveReach', 'Nicht erreichbar', '', 13);
        $this->RegisterVariableInteger('Unacked', 'Unquittierte Meldungen', '', 14);
        $this->RegisterVariableString('LastMessage', 'Letzte Meldung', '', 15);

        $this->WithStore(function (array &$store) {
            $this->Prune($store);
            return true;
        });
        $this->RefreshOutputs();
    }

    public function GetVisualizationTile()
    {
        $html = file_get_contents(__DIR__ . '/tile.html');
        return $html . '<script>handleMessage(' . json_encode($this->BuildVisuPayload()) . ');</script>';
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Ack':
                $this->Acknowledge((int) $Value);
                break;
            case 'AckAll':
                $this->AcknowledgeAll();
                break;
            case 'Clear':
                $this->ClearLog();
                break;
            case 'Refresh':
                $this->RefreshOutputs();
                break;
            default:
                $this->HandleAction((string) $Ident, $Value);
        }
    }

    /** Fuer modulspezifische Aktionen (Buttons im Formular) */
    protected function HandleAction(string $Ident, $Value): void
    {
        throw new Exception('Unbekannte Aktion: ' . $Ident);
    }

    // ---------------------------------------------------------------------
    // Oeffentliche Funktionen (in beiden Modulen mit eigenem Praefix)
    // ---------------------------------------------------------------------

    /**
     * Eigene Meldung eintragen, z. B. aus einem Ablaufplan oder Skript.
     * Severity: ERROR, WARNING, NOTIFY, SUCCESS, CUSTOM
     * Topic:    BATTERY, REACH, SECURITY, MAINTENANCE, SYSTEM, SCRIPT, OTHER
     */
    public function AddMessage(string $Severity, string $Topic, string $Source, string $Text)
    {
        $Severity = strtoupper(trim($Severity));
        $Topic = strtoupper(trim($Topic));
        if (!isset(self::SEVERITIES[$Severity])) {
            $Severity = 'CUSTOM';
        }
        if (!isset(self::TOPICS[$Topic])) {
            $Topic = 'OTHER';
        }
        return $this->AddEntry($Severity, $Topic, $Source, $Text);
    }

    /** Zustand setzen (bleibt aktiv bis ClearState). Key frei waehlbar. */
    public function SetState(string $Key, string $Severity, string $Topic, string $Source, string $Text)
    {
        $Severity = isset(self::SEVERITIES[strtoupper($Severity)]) ? strtoupper($Severity) : 'CUSTOM';
        $Topic = isset(self::TOPICS[strtoupper($Topic)]) ? strtoupper($Topic) : 'OTHER';
        return $this->SetActive('USER:' . $Key, $Severity, $Topic, $Source, $Text);
    }

    /** Zustand beenden. Mit Text wird eine Behoben-Meldung geloggt. */
    public function ClearState(string $Key, string $Text)
    {
        return $this->ClearActive('USER:' . $Key, $Text);
    }

    /** Meldungen als JSON (neueste zuerst). Leerer Filter = alle. */
    public function GetEntries(string $Severity, string $Topic, int $Limit)
    {
        $store = $this->LoadStore();
        $out = [];
        for ($i = count($store['entries']) - 1; $i >= 0; $i--) {
            $e = $store['entries'][$i];
            if ($Severity != '' && $e['sev'] != strtoupper($Severity)) {
                continue;
            }
            if ($Topic != '' && $e['topic'] != strtoupper($Topic)) {
                continue;
            }
            $out[] = $e;
            if ($Limit > 0 && count($out) >= $Limit) {
                break;
            }
        }
        return json_encode($out);
    }

    /** Aktive Zustaende als JSON */
    public function GetActive()
    {
        $store = $this->LoadStore();
        return json_encode(array_values($store['active']));
    }

    public function Acknowledge(int $EntryID)
    {
        $this->WithStore(function (array &$store) use ($EntryID) {
            foreach ($store['entries'] as &$e) {
                if ($e['id'] == $EntryID) {
                    $e['ack'] = true;
                    if (isset($store['active'][$e['key']]) && $store['active'][$e['key']]['id'] == $EntryID) {
                        $store['active'][$e['key']]['ack'] = true;
                    }
                }
            }
            foreach ($store['active'] as &$a) {
                if ($a['id'] == $EntryID) {
                    $a['ack'] = true;
                }
            }
            return true;
        });
        $this->RefreshOutputs();
    }

    public function AcknowledgeAll()
    {
        $this->WithStore(function (array &$store) {
            foreach ($store['entries'] as &$e) {
                $e['ack'] = true;
            }
            foreach ($store['active'] as &$a) {
                $a['ack'] = true;
            }
            return true;
        });
        $this->RefreshOutputs();
    }

    /** Protokoll leeren. Aktive Zustaende bleiben erhalten. */
    public function ClearLog()
    {
        $this->WithStore(function (array &$store) {
            $store['entries'] = [];
            return true;
        });
        $this->RefreshOutputs();
    }

    // ---------------------------------------------------------------------
    // Kern: Eintraege und Zustaende
    // ---------------------------------------------------------------------

    /** Prueft die Log-Einstellungen (Schweregrad, Thema, Ausnahmen) */
    protected function ShouldLog(string $sev, string $topic, string $source, string $text): bool
    {
        if (!@$this->ReadPropertyBoolean('LogSev_' . $sev)) {
            return false;
        }
        if (!@$this->ReadPropertyBoolean('LogTopic_' . $topic)) {
            return false;
        }
        $rules = json_decode($this->ReadPropertyString('Exclusions'), true);
        if (is_array($rules)) {
            foreach ($rules as $rule) {
                $pattern = trim((string) ($rule['Pattern'] ?? ''));
                if ($pattern == '') {
                    continue;
                }
                $field = $rule['Field'] ?? 'Any';
                $haystack = $field == 'Source' ? $source : ($field == 'Text' ? $text : $source . ' ' . $text);
                if ($this->MatchPattern($pattern, $haystack)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Muster: /regex/ oder einfacher Text (enthaelt, Gross/Klein egal, * als Platzhalter) */
    protected function MatchPattern(string $pattern, string $value): bool
    {
        if (strlen($pattern) > 2 && $pattern[0] == '/' && strrpos($pattern, '/') > 0) {
            $r = @preg_match($pattern, $value);
            return $r === 1;
        }
        $regex = '/' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '/iu';
        return preg_match($regex, $value) === 1;
    }

    /** Einfaches Ereignis protokollieren */
    protected function AddEntry(string $sev, string $topic, string $source, string $text, string $key = '', string $state = 'event', ?int $ts = null): bool
    {
        if (!$this->ShouldLog($sev, $topic, $source, $text)) {
            return false;
        }
        $ts = $ts ?: time();
        $dedup = $this->ReadPropertyInteger('DedupSeconds');
        $entry = null;
        $this->WithStore(function (array &$store) use ($sev, $topic, $source, $text, $key, $state, $ts, $dedup, &$entry) {
            // Gleiche Meldung kurz hintereinander zusammenfassen
            if ($dedup > 0 && $state == 'event') {
                for ($i = count($store['entries']) - 1; $i >= 0 && $i >= count($store['entries']) - 50; $i--) {
                    $e = &$store['entries'][$i];
                    if ($e['sev'] == $sev && $e['source'] == $source && $e['text'] == $text && ($ts - $e['ts']) <= $dedup) {
                        $e['count']++;
                        $e['ts'] = $ts;
                        $e['ack'] = false;
                        $entry = null;
                        return true;
                    }
                    unset($e);
                }
            }
            $entry = $this->MakeEntry($store, $sev, $topic, $source, $text, $key, $state, $ts);
            $store['entries'][] = $entry;
            $this->Prune($store);
            return true;
        });
        if ($entry !== null) {
            $this->AfterNewEntry($entry);
        }
        $this->RefreshOutputs();
        return true;
    }

    /** Zustand setzen. Gibt true zurueck, wenn er neu ist. */
    protected function SetActive(string $key, string $sev, string $topic, string $source, string $text, ?int $ts = null): bool
    {
        if (!$this->ShouldLog($sev, $topic, $source, $text)) {
            return false;
        }
        $ts = $ts ?: time();
        $entry = null;
        $this->WithStore(function (array &$store) use ($key, $sev, $topic, $source, $text, $ts, &$entry) {
            if (isset($store['active'][$key])) {
                // Schon aktiv: nur Text/Schweregrad aktualisieren
                $a = &$store['active'][$key];
                if ($a['text'] == $text && $a['sev'] == $sev) {
                    return false;
                }
                $a['text'] = $text;
                $a['sev'] = $sev;
                return true;
            }
            $entry = $this->MakeEntry($store, $sev, $topic, $source, $text, $key, 'active', $ts);
            $store['entries'][] = $entry;
            $store['active'][$key] = $entry;
            $this->Prune($store);
            return true;
        });
        if ($entry !== null) {
            $this->AfterNewEntry($entry);
            $this->RefreshOutputs();
            return true;
        }
        return false;
    }

    /** Zustand beenden. Mit $text != '' wird eine Behoben-Meldung geloggt. */
    protected function ClearActive(string $key, string $text = ''): bool
    {
        $old = null;
        $entry = null;
        $this->WithStore(function (array &$store) use ($key, $text, &$old, &$entry) {
            if (!isset($store['active'][$key])) {
                return false;
            }
            $old = $store['active'][$key];
            unset($store['active'][$key]);
            // Urspruengliche Meldung als beendet markieren
            foreach ($store['entries'] as &$e) {
                if ($e['id'] == $old['id']) {
                    $e['state'] = 'resolved';
                    $e['end'] = time();
                }
            }
            unset($e);
            if ($text != '' && $this->ShouldLog('SUCCESS', $old['topic'], $old['source'], $text)) {
                $entry = $this->MakeEntry($store, 'SUCCESS', $old['topic'], $old['source'], $text, $key, 'resolved', time());
                $entry['ack'] = true;
                $store['entries'][] = $entry;
                $this->Prune($store);
            }
            return true;
        });
        if ($old === null) {
            return false;
        }
        if ($entry !== null) {
            $this->AfterNewEntry($entry);
        }
        $this->RefreshOutputs();
        return true;
    }

    /** Alle aktiven Schluessel mit Praefix */
    protected function ActiveKeys(string $prefix = ''): array
    {
        $store = $this->LoadStore();
        $keys = [];
        foreach (array_keys($store['active']) as $k) {
            if ($prefix == '' || strpos((string) $k, $prefix) === 0) {
                $keys[] = (string) $k;
            }
        }
        return $keys;
    }

    private function MakeEntry(array &$store, string $sev, string $topic, string $source, string $text, string $key, string $state, int $ts): array
    {
        $store['seq'] = ($store['seq'] ?? 0) + 1;
        return [
            'id'     => $store['seq'],
            'ts'     => $ts,
            'sev'    => $sev,
            'topic'  => $topic,
            'source' => $source,
            'text'   => $text,
            'key'    => $key,
            'state'  => $state,
            'count'  => 1,
            'ack'    => in_array($sev, ['SUCCESS', 'NOTIFY'])
        ];
    }

    private function Prune(array &$store): void
    {
        $max = max(10, $this->ReadPropertyInteger('MaxEntries'));
        $days = $this->ReadPropertyInteger('MaxAgeDays');
        if ($days > 0) {
            $limit = time() - $days * 86400;
            $store['entries'] = array_values(array_filter($store['entries'], function ($e) use ($limit, $store) {
                // aktive Zustaende nie wegwerfen
                return $e['ts'] >= $limit || ($e['state'] == 'active' && isset($store['active'][$e['key']]));
            }));
        }
        if (count($store['entries']) > $max) {
            $store['entries'] = array_slice($store['entries'], -$max);
        }
    }

    // ---------------------------------------------------------------------
    // Speicherung (JSON-Datei pro Instanz)
    // ---------------------------------------------------------------------

    private function StorePath(): string
    {
        $dir = IPS_GetKernelDir() . 'Meldezentrale';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . DIRECTORY_SEPARATOR . $this->InstanceID . '.json';
    }

    protected function LoadStore(): array
    {
        $store = null;
        $path = $this->StorePath();
        if (file_exists($path)) {
            $store = json_decode((string) file_get_contents($path), true);
        }
        if (!is_array($store)) {
            $store = [];
        }
        $store += ['seq' => 0, 'entries' => [], 'active' => []];
        return $store;
    }

    /** Liest, aendert (Callback gibt true zurueck) und schreibt atomar */
    protected function WithStore(callable $fn): void
    {
        $sem = 'Meldezentrale_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 5000)) {
            $this->SendDebug('Store', 'Semaphore nicht erhalten', 0);
            return;
        }
        try {
            $store = $this->LoadStore();
            if ($fn($store)) {
                $path = $this->StorePath();
                file_put_contents($path . '.tmp', json_encode($store, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                rename($path . '.tmp', $path);
            }
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    // ---------------------------------------------------------------------
    // Ausgaben: Variablen, Kachel, Push
    // ---------------------------------------------------------------------

    protected function RefreshOutputs(): void
    {
        $store = $this->LoadStore();
        $total = count($store['active']);
        $err = 0;
        $bat = 0;
        $reach = 0;
        foreach ($store['active'] as $a) {
            if ($a['sev'] == 'ERROR') {
                $err++;
            }
            if ($a['topic'] == 'BATTERY') {
                $bat++;
            }
            if ($a['topic'] == 'REACH') {
                $reach++;
            }
        }
        $unacked = 0;
        foreach ($store['entries'] as $e) {
            if (!$e['ack']) {
                $unacked++;
            }
        }
        $this->SetIfChanged('ActiveTotal', $total);
        $this->SetIfChanged('ActiveError', $err);
        $this->SetIfChanged('ActiveBattery', $bat);
        $this->SetIfChanged('ActiveReach', $reach);
        $this->SetIfChanged('Unacked', $unacked);
        $last = end($store['entries']);
        if ($last) {
            $this->SetIfChanged('LastMessage', date('d.m.Y H:i', $last['ts']) . ' ' . self::SEVERITIES[$last['sev']] . ': ' . $last['source'] . ' – ' . $last['text']);
        }
        $this->UpdateVisualizationValue(json_encode($this->BuildVisuPayload($store)));
    }

    private function SetIfChanged(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id && GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    protected function BuildVisuPayload(?array $store = null): array
    {
        $store = $store ?? $this->LoadStore();
        $entries = array_reverse(array_slice($store['entries'], -self::VISU_MAX_ENTRIES));
        $active = array_values($store['active']);
        usort($active, function ($a, $b) {
            return $b['ts'] <=> $a['ts'];
        });
        return [
            'title'      => $this->TileTitle(),
            'severities' => self::SEVERITIES,
            'topics'     => self::TOPICS,
            'entries'    => $entries,
            'active'     => $active,
            'total'      => count($store['entries'])
        ];
    }

    private function AfterNewEntry(array $entry): void
    {
        $this->SendDebug('Meldung', $entry['sev'] . '/' . $entry['topic'] . ' ' . $entry['source'] . ': ' . $entry['text'], 0);
        if ($entry['sev'] == 'SUCCESS' && !@$this->ReadPropertyBoolean('PushSev_SUCCESS')) {
            return;
        }
        $visu = $this->ReadPropertyInteger('PushVisuID');
        if ($visu <= 0 || !IPS_InstanceExists($visu)) {
            return;
        }
        if (!@$this->ReadPropertyBoolean('PushSev_' . $entry['sev']) && !@$this->ReadPropertyBoolean('PushTopic_' . $entry['topic'])) {
            return;
        }
        $title = self::SEVERITIES[$entry['sev']] . ' · ' . self::TOPICS[$entry['topic']];
        $body = $entry['source'] . ': ' . $entry['text'];
        $target = $this->ReadPropertyInteger('PushTargetID');
        if (function_exists('VISU_PostNotification')) {
            @VISU_PostNotification($visu, $title, $body, $entry['sev'] == 'ERROR' ? 'Warning' : 'Info', $target > 0 ? $target : $this->InstanceID);
        } elseif (function_exists('WFC_PushNotification')) {
            @WFC_PushNotification($visu, $title, mb_substr($body, 0, 256), '', $target > 0 ? $target : 0);
        }
    }

    // ---------------------------------------------------------------------
    // Gemeinsamer Teil des Konfigurationsformulars
    // ---------------------------------------------------------------------

    protected function CommonFormElements(): array
    {
        $sevBoxes = [];
        foreach (self::SEVERITIES as $code => $label) {
            $sevBoxes[] = ['type' => 'CheckBox', 'name' => 'LogSev_' . $code, 'caption' => $label];
        }
        $topicBoxes = [];
        foreach (self::TOPICS as $code => $label) {
            $topicBoxes[] = ['type' => 'CheckBox', 'name' => 'LogTopic_' . $code, 'caption' => $label];
        }
        $pushSev = [];
        foreach (self::SEVERITIES as $code => $label) {
            $pushSev[] = ['type' => 'CheckBox', 'name' => 'PushSev_' . $code, 'caption' => $label];
        }
        $pushTopic = [];
        foreach (self::TOPICS as $code => $label) {
            $pushTopic[] = ['type' => 'CheckBox', 'name' => 'PushTopic_' . $code, 'caption' => $label];
        }

        return [
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Was wird geloggt?',
                'items'   => [
                    ['type' => 'Label', 'caption' => 'Schweregrade, die gespeichert werden:'],
                    ['type' => 'RowLayout', 'items' => $sevBoxes],
                    ['type' => 'Label', 'caption' => 'Themen, die gespeichert werden:'],
                    ['type' => 'RowLayout', 'items' => $topicBoxes],
                    ['type' => 'Label', 'caption' => 'Ausnahmen: Meldungen, deren Quelle oder Text passt, werden nicht gespeichert. Text mit * als Platzhalter oder /Regex/.'],
                    [
                        'type'     => 'List',
                        'name'     => 'Exclusions',
                        'caption'  => 'Ausnahmen',
                        'rowCount' => 5,
                        'add'      => true,
                        'delete'   => true,
                        'columns'  => [
                            [
                                'caption' => 'Feld', 'name' => 'Field', 'width' => '200px', 'add' => 'Source',
                                'edit'    => ['type' => 'Select', 'options' => [
                                    ['caption' => 'Quelle / Gerät', 'value' => 'Source'],
                                    ['caption' => 'Meldungstext', 'value' => 'Text'],
                                    ['caption' => 'Beides', 'value' => 'Any']
                                ]]
                            ],
                            ['caption' => 'Muster', 'name' => 'Pattern', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                            ['caption' => 'Notiz', 'name' => 'Note', 'width' => '250px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']]
                        ]
                    ]
                ]
            ],
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Speicherung',
                'items'   => [
                    ['type' => 'NumberSpinner', 'name' => 'MaxEntries', 'caption' => 'Maximale Anzahl Einträge', 'minimum' => 10],
                    ['type' => 'NumberSpinner', 'name' => 'MaxAgeDays', 'caption' => 'Einträge löschen nach', 'suffix' => 'Tagen (0 = nie)', 'minimum' => 0],
                    ['type' => 'NumberSpinner', 'name' => 'DedupSeconds', 'caption' => 'Gleiche Meldungen zusammenfassen innerhalb von', 'suffix' => 'Sekunden (0 = aus)', 'minimum' => 0]
                ]
            ],
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Push-Benachrichtigungen',
                'items'   => [
                    ['type' => 'SelectInstance', 'name' => 'PushVisuID', 'caption' => 'Visualisierung (Kachel-Visu oder WebFront)'],
                    ['type' => 'SelectObject', 'name' => 'PushTargetID', 'caption' => 'Ziel beim Antippen (optional)'],
                    ['type' => 'Label', 'caption' => 'Push senden bei diesen Schweregraden:'],
                    ['type' => 'RowLayout', 'items' => $pushSev],
                    ['type' => 'Label', 'caption' => '... oder bei diesen Themen:'],
                    ['type' => 'RowLayout', 'items' => $pushTopic]
                ]
            ]
        ];
    }

    protected function CommonFormActions(): array
    {
        return [
            ['type' => 'Button', 'caption' => 'Alle quittieren', 'onClick' => 'IPS_RequestAction($id, "AckAll", true);'],
            ['type' => 'Button', 'caption' => 'Protokoll leeren', 'confirm' => 'Wirklich alle Einträge löschen? Aktive Störungen bleiben erhalten.', 'onClick' => 'IPS_RequestAction($id, "Clear", true);']
        ];
    }

    /** Name eines Objekts mit uebergeordnetem Objekt (meist Raum) */
    protected function ObjectLabel(int $id): string
    {
        if ($id <= 0 || !IPS_ObjectExists($id)) {
            return '#' . $id;
        }
        $name = IPS_GetName($id);
        $parent = IPS_GetParent($id);
        if ($parent > 0) {
            return $name . ' (' . IPS_GetName($parent) . ')';
        }
        return $name;
    }

    protected function IsOwnInstance(int $id): bool
    {
        if ($id <= 0 || !IPS_InstanceExists($id)) {
            return false;
        }
        return in_array(IPS_GetInstance($id)['ModuleInfo']['ModuleID'], self::OWN_MODULE_IDS);
    }
}
