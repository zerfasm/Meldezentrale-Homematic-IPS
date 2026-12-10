<?php

declare(strict_types=1);

require_once __DIR__ . '/Structure.php';
require_once __DIR__ . '/HookSecurity.php';

/**
 * Gemeinsame Basis fuer beide Meldeprotokolle (IP-Symcon und CCU).
 *
 * Interne Codes sind englisch und stabil (fuer Skripte und Filter),
 * alle Texte in Oberflaeche und Kachel sind deutsch.
 */
abstract class MeldezentraleBase extends IPSModule
{
    use MeldezentraleHookSecurity;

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
        '{820A68C6-07FF-4671-9421-2FD3B8B427F0}',
        '{275B0407-7363-43DE-81D0-46F7DB84F3DC}'
    ];

    /** Titel der Kachel */
    abstract protected function TileTitle(): string;

    /** Kurzname fuer die Variable "Meldungsliste ..." im Ordner Servicemeldungen */
    abstract protected function ListTitle(): string;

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
        $this->RegisterHookToken();

        // Speicherung
        $this->RegisterPropertyInteger('MaxEntries', 1000);
        $this->RegisterPropertyInteger('MaxAgeDays', 30);
        $this->RegisterPropertyInteger('DedupSeconds', 300);
        $this->RegisterPropertyInteger('ListEntries', 100);

        // Ablage im Objektbaum
        $this->RegisterPropertyBoolean('UseServiceCategory', true);
        $this->RegisterPropertyInteger('ServiceCategoryID', 0);
        $this->RegisterAttributeInteger('ListVariableID', 0);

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

        // Eigenes Profil, damit die Zaehler in jeder Visualisierung eine Zahl zeigen
        if (!IPS_VariableProfileExists('Meldezentrale.Anzahl')) {
            IPS_CreateVariableProfile('Meldezentrale.Anzahl', 1);
            IPS_SetVariableProfileDigits('Meldezentrale.Anzahl', 0);
            IPS_SetVariableProfileText('Meldezentrale.Anzahl', '', '');
            IPS_SetVariableProfileIcon('Meldezentrale.Anzahl', 'Warning');
        }
        $this->RegisterVariableInteger('ActiveTotal', 'Aktive Störungen', 'Meldezentrale.Anzahl', 10);
        $this->RegisterVariableInteger('ActiveError', 'Aktive Fehler', 'Meldezentrale.Anzahl', 11);
        $this->RegisterVariableInteger('ActiveBattery', 'Batterie-Servicemeldungen (LOWBAT)', 'Meldezentrale.Anzahl', 12);
        // alter Name war missverstaendlich (der Batteriemonitor bewertet auch die Spannung)
        $bid = @$this->GetIDForIdent('ActiveBattery');
        if ($bid && IPS_GetName($bid) == 'Batterie schwach') {
            IPS_SetName($bid, 'Batterie-Servicemeldungen (LOWBAT)');
        }
        $this->RegisterVariableInteger('ActiveReach', 'Nicht erreichbar', 'Meldezentrale.Anzahl', 13);
        $this->RegisterVariableInteger('Unacked', 'Unquittierte Meldungen', 'Meldezentrale.Anzahl', 14);
        // "Letzte Meldung" gibt es nicht mehr, stattdessen die Meldungsliste ganz unten
        $this->UnregisterVariable('LastMessage');

        // Bedien-Buttons fuer die Variablenansicht
        if (!IPS_VariableProfileExists('Meldezentrale.Aktion')) {
            IPS_CreateVariableProfile('Meldezentrale.Aktion', 1);
            IPS_SetVariableProfileAssociation('Meldezentrale.Aktion', 1, 'Alle quittieren', 'Ok', 0x34A853);
            IPS_SetVariableProfileAssociation('Meldezentrale.Aktion', 2, 'Protokoll löschen', 'Cross', 0xE53935);
        }
        $this->RegisterVariableInteger('Action', 'Meldungen', 'Meldezentrale.Aktion', 19);
        $this->EnableAction('Action');
        $this->SetupVisuSettings();
        $this->SetupStructure();
        $this->RegisterWebHook();

        $this->WithStore(function (array &$store) {
            $this->Prune($store);
            // Objekt-ID fuer aeltere Eintraege nachtragen
            foreach ($store['entries'] as &$e) {
                if (empty($e['serial']) && preg_match('/^(.*) · ([A-Za-z0-9]{8,})$/s', (string) $e['text'], $sm)) {
                    $e['text'] = $sm[1];
                    $e['serial'] = $sm[2];
                }
                if (empty($e['oid']) && !empty($e['serial'])) {
                    $e['oid'] = $this->ObjectIDForSerial((string) $e['serial']);
                }
                if (empty($e['oid'])) {
                    $e['oid'] = $this->GuessObjectID((string) $e['source'], (string) $e['text']);
                }
                if (empty($e['serial']) && !empty($e['oid'])) {
                    $e['serial'] = $this->SerialForObject((int) $e['oid']);
                }
            }
            unset($e);
            foreach ($store['active'] as &$a) {
                if (empty($a['serial']) && preg_match('/^(.*) · ([A-Za-z0-9]{8,})$/s', (string) $a['text'], $sm)) {
                    $a['text'] = $sm[1];
                    $a['serial'] = $sm[2];
                }
                if (empty($a['oid']) && !empty($a['serial'])) {
                    $a['oid'] = $this->ObjectIDForSerial((string) $a['serial']);
                }
                if (empty($a['oid'])) {
                    $a['oid'] = $this->GuessObjectID((string) $a['source'], (string) $a['text']);
                }
                if (empty($a['serial']) && !empty($a['oid'])) {
                    $a['serial'] = $this->SerialForObject((int) $a['oid']);
                }
            }
            unset($a);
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
        $this->SendDebug('RequestAction', $Ident . ' = ' . json_encode($Value), 0);
        try {
            $this->DoAction((string) $Ident, $Value);
        } catch (Throwable $e) {
            // sichtbar im Meldungsfenster von Symcon
            $this->LogMessage('Aktion ' . $Ident . ' fehlgeschlagen: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', KL_ERROR);
            throw $e;
        }
    }

    private function DoAction(string $Ident, $Value): void
    {
        switch ($Ident) {
            case 'Ack':
                $this->Acknowledge((int) $Value);
                break;
            case 'Delete':
                $this->DeleteEntry((int) $Value);
                break;
            case 'AckAll':
                $this->AcknowledgeAll();
                break;
            case 'Clear':
                $this->ClearLog();
                break;
            case 'Action':
                $this->SetValue('Action', (int) $Value);
                if ((int) $Value == 1) {
                    $this->AcknowledgeAll();
                } elseif ((int) $Value == 2) {
                    $this->ClearLog();
                }
                break;
            case 'ShowSeverity':
            case 'ShowTopic':
                $this->SetValue($Ident, (int) $Value);
                $this->RefreshOutputs();
                break;
            case 'ShowActiveOnly':
                $this->SetValue($Ident, (bool) $Value);
                $this->RefreshOutputs();
                break;
            case 'Refresh':
                $this->RefreshOutputs();
                break;
            case 'WriteState':
                $this->WriteState();
                break;
            default:
                // Schalter "Loggen: ..." -> Eigenschaft der Instanz setzen (gleicher Wert wie im Konfigurationsformular)
                // Achtung: Pruefen, ob die Eigenschaft existiert, nicht ob ihr Wert true ist
                $config = json_decode(IPS_GetConfiguration($this->InstanceID), true);
                if (preg_match('/^(LogSev|LogTopic)_[A-Z]+$/', $Ident) && is_array($config) && array_key_exists($Ident, $config)) {
                    $this->SetValue($Ident, (bool) $Value);
                    IPS_SetProperty($this->InstanceID, $Ident, (bool) $Value);
                    IPS_ApplyChanges($this->InstanceID);
                    $this->RefreshOutputs();
                    break;
                }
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

    /** Geloeschte, aber weiter bestehende Stoerungen als JSON */
    public function GetDismissed()
    {
        $store = $this->LoadStore();
        return json_encode(array_values(array_filter($store['dismissed'], 'is_array')));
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

    /** Einzelne Meldung loeschen. Ist sie eine aktive Stoerung, wird diese ebenfalls entfernt
     *  (sie erscheint wieder, falls die Ursache weiter besteht). */
    public function DeleteEntry(int $EntryID)
    {
        $this->WithStore(function (array &$store) use ($EntryID) {
            $store['entries'] = array_values(array_filter($store['entries'], function ($e) use ($EntryID) {
                return $e['id'] != $EntryID;
            }));
            foreach ($store['active'] as $k => $a) {
                if ($a['id'] == $EntryID) {
                    unset($store['active'][$k]);
                    // Stoerung besteht noch: nicht sofort neu melden, erst wieder wenn sie behoben war und erneut auftritt
                    $store['dismissed'][$k] = $a;
                }
            }
            return true;
        });
        $this->RefreshOutputs();
    }

    /** Geloeschte, aber weiter bestehende Stoerungen wieder anzeigen */
    public function RestoreDismissed()
    {
        $this->WithStore(function (array &$store) {
            $store['dismissed'] = [];
            return true;
        });
        $this->RefreshOutputs();
        // sofort neu einlesen, damit weiter bestehende Stoerungen wieder erscheinen
        $this->AfterRestoreDismissed();
    }

    protected function AfterRestoreDismissed(): void
    {
    }

    /** Weitere WebHook-Aktionen der abgeleiteten Module. true = erledigt */
    /** Zusaetzliche erlaubte WebHook-Aktionen der Unterklasse */
    protected function ExtraHookActions(): array
    {
        return [];
    }

    protected function ExtraHookAction(string $action): bool
    {
        return false;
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
            // aktive Stoerungen ebenfalls entfernen; sie werden erst wieder gemeldet, wenn sie behoben waren und erneut auftreten
            foreach ($store['active'] as $k => $a) {
                $store['dismissed'][$k] = $a;
            }
            $store['active'] = [];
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
    protected function AddEntry(string $sev, string $topic, string $source, string $text, string $key = '', string $state = 'event', ?int $ts = null, int $oid = 0, string $serial = ''): bool
    {
        if (!$this->ShouldLog($sev, $topic, $source, $text)) {
            return false;
        }
        $ts = $ts ?: time();
        $dedup = $this->ReadPropertyInteger('DedupSeconds');
        $entry = null;
        $this->WithStore(function (array &$store) use ($sev, $topic, $source, $text, $key, $state, $ts, $dedup, $oid, $serial, &$entry) {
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
            $entry = $this->MakeEntry($store, $sev, $topic, $source, $text, $key, $state, $ts, $oid, $serial);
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
    protected function SetActive(string $key, string $sev, string $topic, string $source, string $text, ?int $ts = null, int $oid = 0, string $serial = ''): bool
    {
        // Ausschluesse (Muster) gelten ganz. Ist nur Schweregrad/Thema beim Loggen aus, wird der Zustand
        // trotzdem als aktiv gefuehrt (Zaehler, Tagesbericht), aber nicht ins Protokoll geschrieben.
        $log = $this->ShouldLog($sev, $topic, $source, $text);
        if (!$log && !$this->ShouldLogIgnoringFilters($source, $text)) {
            return false;
        }
        $ts = $ts ?: time();
        $entry = null;
        $this->WithStore(function (array &$store) use ($key, $sev, $topic, $source, $text, $ts, $oid, $serial, $log, &$entry) {
            if (isset($store['dismissed'][$key])) {
                // geloescht, besteht aber weiter: Angaben merken (fuer Tagesbericht und "Wieder anzeigen")
                $d = $store['dismissed'][$key];
                if (!is_array($d) || $d['text'] != $text || $d['sev'] != $sev) {
                    $store['dismissed'][$key] = ['id' => 0, 'ts' => is_array($d) ? $d['ts'] : $ts, 'sev' => $sev, 'topic' => $topic, 'source' => $source, 'text' => $text, 'key' => $key, 'state' => 'active', 'oid' => $oid, 'serial' => $serial, 'count' => 1, 'ack' => true];
                    return true;
                }
                return false;
            }
            if (isset($store['active'][$key])) {
                // Schon aktiv: nur Text/Schweregrad aktualisieren
                $a = &$store['active'][$key];
                $fill = false;
                if (empty($a['oid']) && $oid > 0) {
                    $a['oid'] = $oid;
                    $fill = true;
                }
                if (empty($a['serial']) && $serial != '') {
                    $a['serial'] = $serial;
                    $fill = true;
                }
                if ($fill) {
                    // auch den Protokolleintrag ergaenzen
                    foreach ($store['entries'] as &$pe) {
                        if ($pe['id'] == $a['id']) {
                            $pe['oid'] = $a['oid'];
                            $pe['serial'] = $a['serial'];
                        }
                    }
                    unset($pe);
                }
                if ($a['text'] == $text && $a['sev'] == $sev) {
                    return $fill;
                }
                $a['text'] = $text;
                $a['sev'] = $sev;
                return true;
            }
            $entry = $this->MakeEntry($store, $sev, $topic, $source, $text, $key, 'active', $ts, $oid, $serial);
            if (!$log) {
                $entry['hidden'] = true;
            } else {
                $store['entries'][] = $entry;
            }
            $store['active'][$key] = $entry;
            $this->Prune($store);
            return true;
        });
        if ($entry !== null) {
            if (empty($entry['hidden'])) {
                $this->AfterNewEntry($entry);
            }
            $this->RefreshOutputs();
            return true;
        }
        return false;
    }

    /** Nur die Ausschluss-Muster pruefen (ohne Schweregrad/Thema) */
    protected function ShouldLogIgnoringFilters(string $source, string $text): bool
    {
        $rules = json_decode($this->ReadPropertyString('Exclusions'), true);
        foreach (is_array($rules) ? $rules : [] as $rule) {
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
        return true;
    }

    /** Zustand beenden. Mit $text != '' wird eine Behoben-Meldung geloggt. */
    protected function ClearActive(string $key, string $text = ''): bool
    {
        $old = null;
        $entry = null;
        $this->WithStore(function (array &$store) use ($key, $text, &$old, &$entry) {
            if (isset($store['dismissed'][$key])) {
                // geloeschte Stoerung ist jetzt behoben: still freigeben, beim naechsten Auftreten wieder melden
                unset($store['dismissed'][$key]);
                return true;
            }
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
            if ($text != '' && empty($old['hidden']) && $this->ShouldLog('SUCCESS', $old['topic'], $old['source'], $text)) {
                $entry = $this->MakeEntry($store, 'SUCCESS', $old['topic'], $old['source'], $text, $key, 'resolved', time(), (int) ($old['oid'] ?? 0), (string) ($old['serial'] ?? ''));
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
        foreach (array_merge(array_keys($store['active']), array_keys($store['dismissed'])) as $k) {
            if ($prefix == '' || strpos((string) $k, $prefix) === 0) {
                $keys[] = (string) $k;
            }
        }
        return $keys;
    }

    private function MakeEntry(array &$store, string $sev, string $topic, string $source, string $text, string $key, string $state, int $ts, int $oid = 0, string $serial = ''): array
    {
        $store['seq'] = ($store['seq'] ?? 0) + 1;
        if ($serial == '' && $oid > 0) {
            $serial = $this->SerialForObject($oid);
        }
        return [
            'id'     => $store['seq'],
            'ts'     => $ts,
            'sev'    => $sev,
            'topic'  => $topic,
            'source' => $source,
            'text'   => $text,
            'key'    => $key,
            'state'  => $state,
            'oid'    => $oid,
            'serial' => $serial,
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
        $store += ['seq' => 0, 'entries' => [], 'active' => [], 'dismissed' => []];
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

    /** Stand fuer den Tagesbericht neu ablegen (auch per IPS_RequestAction($id, 'WriteState', 0)) */
    public function WriteState()
    {
        $this->RefreshOutputs();
    }

    protected function RefreshOutputs(): void
    {
        $store = $this->LoadStore();
        // Aktiv = alles, was gerade besteht, auch wenn die Zeile in der Liste geloescht wurde
        // (so zaehlt die CCU ihre Servicemeldungen, und so zaehlt auch der Tagesbericht)
        $total = count($store['active']) + count($store['dismissed']);
        $err = 0;
        $bat = 0;
        $reach = 0;
        foreach (array_merge(array_values($store['active']), array_values(array_filter($store['dismissed'], 'is_array'))) as $a) {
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
        Meldezentrale_WriteSummary($this->InstanceID, 'faults', [
            'title'     => $this->ListTitle(),
            'active'    => array_values($store['active']),
            'dismissed' => array_values(array_filter($store['dismissed'], 'is_array')),
            'counts'    => ['total' => $total, 'error' => $err, 'battery' => $bat, 'reach' => $reach, 'unacked' => $unacked, 'dismissed' => count($store['dismissed'])]
        ]);
        $html = $this->BuildHtmlList($store);
        $listID = $this->ReadAttributeInteger('ListVariableID');
        if ($this->ReadPropertyBoolean('UseServiceCategory') && !($listID > 0 && IPS_VariableExists($listID))) {
            // Liste (oder Ordner) wurde im Objektbaum geloescht: neu anlegen
            $this->SetupStructure();
            $listID = $this->ReadAttributeInteger('ListVariableID');
        }
        if ($listID > 0 && IPS_VariableExists($listID)) {
            if (GetValue($listID) !== $html) {
                SetValueString($listID, $html);
            }
        } else {
            $this->SetIfChanged('MessageList', $html);
        }
        try {
            $this->UpdateVisualizationValue(json_encode($this->BuildVisuPayload($store)));
        } catch (Throwable $e) {
            $this->SendDebug('Visu', $e->getMessage(), 0);
        }
    }

    // ---------------------------------------------------------------------
    // Schalter fuer WebFront / Visu: Anzeige-Filter und Log-Auswahl
    // ---------------------------------------------------------------------

    private function SetupVisuSettings(): void
    {
        if (!IPS_VariableProfileExists('Meldezentrale.Schweregrad')) {
            IPS_CreateVariableProfile('Meldezentrale.Schweregrad', 1);
            IPS_SetVariableProfileAssociation('Meldezentrale.Schweregrad', 0, 'Alle', '', -1);
            $i = 1;
            foreach (self::SEVERITIES as $label) {
                IPS_SetVariableProfileAssociation('Meldezentrale.Schweregrad', $i++, $label, '', -1);
            }
        }
        if (!IPS_VariableProfileExists('Meldezentrale.Thema')) {
            IPS_CreateVariableProfile('Meldezentrale.Thema', 1);
            IPS_SetVariableProfileAssociation('Meldezentrale.Thema', 0, 'Alle', '', -1);
            $i = 1;
            foreach (self::TOPICS as $label) {
                IPS_SetVariableProfileAssociation('Meldezentrale.Thema', $i++, $label, '', -1);
            }
        }
        // Anzeige
        $this->RegisterVariableInteger('ShowSeverity', 'Anzeige: Schweregrad', 'Meldezentrale.Schweregrad', 30);
        $this->EnableAction('ShowSeverity');
        $this->RegisterVariableInteger('ShowTopic', 'Anzeige: Thema', 'Meldezentrale.Thema', 31);
        $this->EnableAction('ShowTopic');
        $this->RegisterVariableBoolean('ShowActiveOnly', 'Anzeige: Nur aktive Störungen', '~Switch', 32);
        $this->EnableAction('ShowActiveOnly');
        // Loggen (gespiegelt aus der Instanz-Konfiguration)
        $pos = 40;
        foreach (self::SEVERITIES as $code => $label) {
            $this->RegisterVariableBoolean('LogSev_' . $code, 'Loggen: ' . $label, '~Switch', $pos++);
            $this->EnableAction('LogSev_' . $code);
            $this->SetValue('LogSev_' . $code, $this->ReadPropertyBoolean('LogSev_' . $code));
        }
        foreach (self::TOPICS as $code => $label) {
            $this->RegisterVariableBoolean('LogTopic_' . $code, 'Loggen: Thema ' . $label, '~Switch', $pos++);
            $this->EnableAction('LogTopic_' . $code);
            $this->SetValue('LogTopic_' . $code, $this->ReadPropertyBoolean('LogTopic_' . $code));
        }
    }

    /** Anzeige-Filter aus den Variablen (fuer die Meldungsliste) */
    private function ListFilter(): array
    {
        $sevIdx = (int) @$this->GetValue('ShowSeverity');
        $topicIdx = (int) @$this->GetValue('ShowTopic');
        $sevs = array_keys(self::SEVERITIES);
        $topics = array_keys(self::TOPICS);
        return [
            'sev'    => $sevIdx > 0 ? ($sevs[$sevIdx - 1] ?? '') : '',
            'topic'  => $topicIdx > 0 ? ($topics[$topicIdx - 1] ?? '') : '',
            'active' => (bool) @$this->GetValue('ShowActiveOnly')
        ];
    }

    // ---------------------------------------------------------------------
    // Ordner "Servicemeldungen": Instanz dort ablegen, Meldungsliste als eigene Variable daneben
    // ---------------------------------------------------------------------

    private function SetupStructure(): void
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            // klassisch: Meldungsliste als Variable der Instanz
            $this->RegisterVariableString('MessageList', 'Meldungsliste', '~HTMLBox', 20);
            $this->WriteAttributeInteger('ListVariableID', 0);
            return;
        }
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $cat = Meldezentrale_FindServiceCategory($this->ReadPropertyInteger('ServiceCategoryID'));
        // Instanz in den Ordner verschieben
        if (IPS_GetParent($this->InstanceID) != $cat) {
            IPS_SetParent($this->InstanceID, $cat);
        }
        // Meldungsliste als eigene Variable im Ordner
        $ident = 'Meldungsliste' . $this->InstanceID;
        $vid = @IPS_GetObjectIDByIdent($ident, $cat);
        if (!$vid) {
            $old = $this->ReadAttributeInteger('ListVariableID');
            if ($old > 0 && IPS_VariableExists($old)) {
                $vid = $old;
                IPS_SetParent($vid, $cat);
            } else {
                $vid = IPS_CreateVariable(3);
                IPS_SetParent($vid, $cat);
                IPS_SetIdent($vid, $ident);
                IPS_SetName($vid, 'Meldungsliste ' . $this->ListTitle());
                IPS_SetVariableCustomProfile($vid, '~HTMLBox');
                IPS_SetPosition($vid, 100);
            }
        }
        $this->WriteAttributeInteger('ListVariableID', $vid);
        $this->RegisterReference($vid);
        // alte Meldungsliste unter der Instanz entfernen
        $this->UnregisterVariable('MessageList');
    }

    // ---------------------------------------------------------------------
    // WebHook fuer die Buttons in der Meldungsliste
    // ---------------------------------------------------------------------

    protected function HookPath(): string
    {
        return '/hook/meldezentrale' . $this->InstanceID;
    }

    private function RegisterWebHook(): void
    {
        $ids = IPS_GetInstanceListByModuleID('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
        if (count($ids) == 0) {
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true) ?: [];
        foreach ($hooks as $h) {
            if ($h['Hook'] == $this->HookPath()) {
                if ($h['TargetID'] == $this->InstanceID) {
                    return;
                }
            }
        }
        $hooks = array_values(array_filter($hooks, function ($h) {
            return $h['Hook'] != $this->HookPath();
        }));
        $hooks[] = ['Hook' => $this->HookPath(), 'TargetID' => $this->InstanceID];
        IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
        IPS_ApplyChanges($ids[0]);
    }

    protected function ProcessHookData()
    {
        $action = $this->HookCheck(array_merge(['ack', 'del', 'ackall', 'restore'], $this->ExtraHookActions()));
        if ($action === null) {
            return;
        }
        $id = $this->HookInt('id');
        switch ($action) {
            case 'ack':
            case 'del':
                if ($id == 0) {
                    http_response_code(400);
                    echo 'ungültige ID';
                    return;
                }
                if ($action == 'ack') {
                    $this->Acknowledge($id);
                } else {
                    $this->DeleteEntry($id);
                }
                break;
            case 'ackall':
                $this->AcknowledgeAll();
                break;
            case 'restore':
                $this->RestoreDismissed();
                break;
            default:
                if ($this->ExtraHookAction($action)) {
                    break;
                }
                http_response_code(400);
                echo 'unbekannte Aktion';
                return;
        }
        echo 'OK';
    }

    /** Alle Meldungen als HTML-Tabelle, neueste zuerst (fuer Variable "Meldungsliste") */
    protected function BuildHtmlList(array $store): string
    {
        $colors = ['ERROR' => '#e53935', 'WARNING' => '#f2b705', 'NOTIFY' => '#f08c2b', 'SUCCESS' => '#34a853', 'CUSTOM' => '#00a896'];
        $limit = max(1, $this->ReadPropertyInteger('ListEntries'));
        $hook = $this->HookBase();
        $btn = 'display:inline-block;padding:2px 8px;border-radius:6px;border:1px solid rgba(128,128,128,.5);color:inherit;text-decoration:none;font-size:.9em';
        $rows = '';
        $f = $this->ListFilter();
        $source = $f['active'] ? array_values($store['active']) : $store['entries'];
        if (!$f['active']) {
            // aktive Stoerungen immer mit anzeigen, auch wenn das Protokoll geleert wurde
            $ids = array_column($source, 'id');
            foreach ($store['active'] as $a) {
                if (!in_array($a['id'], $ids)) {
                    $source[] = $a;
                }
            }
        }
        usort($source, function ($a, $b) {
            return [$a['ts'], $a['id']] <=> [$b['ts'], $b['id']];
        });
        $source = array_values(array_filter($source, function ($e) use ($f) {
            // was nicht mehr geloggt wird, wird auch nicht mehr angezeigt (auch aeltere Eintraege)
            if (!@$this->ReadPropertyBoolean('LogSev_' . $e['sev']) || !@$this->ReadPropertyBoolean('LogTopic_' . $e['topic'])) {
                return false;
            }
            return ($f['sev'] == '' || $e['sev'] == $f['sev']) && ($f['topic'] == '' || $e['topic'] == $f['topic']);
        }));
        // neueste zuerst
        foreach (array_reverse(array_slice($source, -$limit)) as $e) {
            $c = $colors[$e['sev']];
            $state = $e['state'] == 'active' ? ' <b>(aktiv)</b>' : '';
            $count = $e['count'] > 1 ? ' <b>' . $e['count'] . '×</b>' : '';
            $oid = !empty($e['oid']) ? $e['oid'] : '';
            $act = (!$e['ack'] ? '<a href="' . $hook . 'a=ack&id=' . $e['id'] . '" onclick="return mz(this)" style="' . $btn . '">OK</a> ' : '')
                . '<a href="' . $hook . 'a=del&id=' . $e['id'] . '" onclick="return mz(this,1)" style="' . $btn . '">Löschen</a>';
            $sevRank = array_search($e['sev'], ['ERROR', 'WARNING', 'NOTIFY', 'CUSTOM', 'SUCCESS']);
            $rows .= '<tr style="border-left:4px solid ' . $c . '">'
                . '<td style="white-space:nowrap" data-s="' . ($e['ts'] * 10000 + $e['id'] % 10000) . '">' . date('d.m.Y H:i:s', $e['ts']) . '</td>'
                . '<td style="color:' . $c . ';font-weight:bold" data-s="' . (int) $sevRank . '">' . self::SEVERITIES[$e['sev']] . '</td>'
                . '<td>' . self::TOPICS[$e['topic']] . '</td>'
                . '<td>' . $oid . '</td>'
                . '<td style="font-family:monospace">' . htmlspecialchars((string) ($e['serial'] ?? '')) . '</td>'
                . '<td>' . htmlspecialchars($e['source']) . '</td>'
                . '<td>' . htmlspecialchars($e['text']) . $count . $state . '</td>'
                . '<td style="white-space:nowrap">' . $act . '</td></tr>';
        }
        if ($rows == '') {
            $rows = '<tr><td colspan="8" style="opacity:.6">Keine Meldungen</td></tr>';
        }
        // Buttons: erster Tap beim Loeschen fragt nach, Aktion laeuft per WebHook im Hintergrund
        $script = '<script>function mz(a,c){if(c&&!a.dataset.s){a.dataset.s=1;a.textContent="Sicher?";a.style.background="#e53935";a.style.color="#fff";'
            . 'setTimeout(function(){delete a.dataset.s;a.textContent="Löschen";a.style.background="";a.style.color="";},3000);return false;}'
            . 'var i=new Image();i.src=a.href+"&t="+Date.now();var r=a.closest("tr");if(r){r.style.opacity=.4;}var t=a.textContent;a.textContent="✓ erledigt";setTimeout(function(){a.textContent=t;},2500);return false;}</script>';
        $all = '<div style="margin-bottom:6px"><a href="' . $hook . 'a=ackall" onclick="return mz(this)" style="' . $btn . '">Alle quittieren</a>';
        $nd = count($store['dismissed'] ?? []);
        if ($nd > 0) {
            $all .= ' <span style="opacity:.7;margin-left:8px">' . $nd . ' gelöschte Störung' . ($nd > 1 ? 'en' : '') . ' ausgeblendet (besteh' . ($nd > 1 ? 'en' : 't') . ' noch und zähl' . ($nd > 1 ? 'en' : 't') . ' bei „Aktive Störungen“ mit, bis behoben)</span> '
                . '<a href="' . $hook . 'a=restore" onclick="return mz(this)" style="' . $btn . '">Wieder anzeigen</a>';
        }
        $all .= '</div>';
        return $script . $all . '<table class="mzsort" data-key="list' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">'
            . '<tr style="text-align:left;opacity:.7"><th>Datum / Uhrzeit</th><th>Schweregrad</th><th>Thema</th><th>ID</th><th>Seriennr.</th><th>Quelle</th><th>Meldung</th><th></th></tr>'
            . str_replace('<td>', '<td style="padding:3px 6px;border-bottom:1px solid rgba(128,128,128,.25)">', str_replace('<td style="', '<td style="padding:3px 6px;border-bottom:1px solid rgba(128,128,128,.25);', $rows))
            . '</table>' . Meldezentrale_SortScript();
    }

    private function SetIfChanged(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id && (GetValue($id) !== $value || IPS_GetVariable($id)['VariableUpdated'] == 0)) {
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
                'caption' => 'Ablage im Objektbaum',
                'items'   => [
                    ['type' => 'CheckBox', 'name' => 'UseServiceCategory', 'caption' => 'Instanz in den Ordner "Servicemeldungen" legen und die Meldungsliste als eigene Variable dort ablegen'],
                    ['type' => 'SelectCategory', 'name' => 'ServiceCategoryID', 'caption' => 'Ordner (leer = "Servicemeldungen" automatisch anlegen)']
                ]
            ],
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Speicherung',
                'items'   => [
                    ['type' => 'NumberSpinner', 'name' => 'MaxEntries', 'caption' => 'Maximale Anzahl Einträge', 'minimum' => 10],
                    ['type' => 'NumberSpinner', 'name' => 'MaxAgeDays', 'caption' => 'Einträge löschen nach', 'suffix' => 'Tagen (0 = nie)', 'minimum' => 0],
                    ['type' => 'NumberSpinner', 'name' => 'ListEntries', 'caption' => 'Einträge in der Variable "Meldungsliste"', 'minimum' => 1],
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
            ['type' => 'Button', 'caption' => 'Protokoll leeren', 'confirm' => 'Wirklich alle Einträge und aktiven Störungen löschen? Störungen erscheinen erst wieder, wenn sie behoben waren und erneut auftreten.', 'onClick' => 'IPS_RequestAction($id, "Clear", true);']
        ];
    }

    /** Objekt-ID aus Quelle/Text ermitteln (z. B. "#12345", "ID 12345", Skriptpfad ".../12345.ips.php") */
    protected function GuessObjectID(string $source, string $text): int
    {
        if (preg_match_all('/(?:^|[\/\\#\s(]|ID\s?)([1-5]\d{4})(?:\.ips\.php|\b)/', $source . ' ' . $text, $m)) {
            foreach ($m[1] as $cand) {
                if (IPS_ObjectExists((int) $cand)) {
                    return (int) $cand;
                }
            }
        }
        // Objekt ueber den Namen finden ("Name (Raum)")
        if (preg_match('/^(.+?) \((.+)\)$/', $source, $n)) {
            $id = @IPS_GetObjectIDByName($n[1], (int) @IPS_GetObjectIDByName($n[2], 0));
            if ($id) {
                return (int) $id;
            }
        }
        return 0;
    }

    /** Seriennummer -> Objekt-ID (im CCU-Modul ueberschrieben) */
    protected function ObjectIDForSerial(string $serial): int
    {
        foreach (IPS_GetInstanceListByModuleID('{EE4A81C6-5C90-4DB7-AD2F-F6BBD521412E}') as $iid) {
            $address = (string) @IPS_GetProperty($iid, 'Address');
            if (stripos($address, $serial . ':') === 0 || strcasecmp($address, $serial) == 0) {
                return $iid;
            }
        }
        return 0;
    }

    /** Homematic-Seriennummer eines Objekts (Geraete-Instanz oder deren Variable), sonst '' */
    protected function SerialForObject(int $id): string
    {
        for ($i = 0; $i < 3 && $id > 0 && IPS_ObjectExists($id); $i++) {
            if (IPS_InstanceExists($id)) {
                if (IPS_GetInstance($id)['ModuleInfo']['ModuleID'] == '{EE4A81C6-5C90-4DB7-AD2F-F6BBD521412E}') {
                    $address = (string) @IPS_GetProperty($id, 'Address');
                    $p = strpos($address, ':');
                    return $p === false ? $address : substr($address, 0, $p);
                }
                return '';
            }
            $id = IPS_GetParent($id);
        }
        return '';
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
