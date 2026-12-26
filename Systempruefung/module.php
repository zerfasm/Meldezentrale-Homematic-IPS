<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Structure.php';
require_once __DIR__ . '/../libs/SymconUpdates.php';
require_once __DIR__ . '/../libs/HookSecurity.php';

/**
 * Systempruefung IP-Symcon
 *
 * Sucht zyklisch defekte Objekte: Instanzen im Fehlerzustand oder ohne Modul, fehlerhafte Skripte,
 * Ereignisse/Links mit geloeschtem Ziel, Variablen mit fehlendem Profil oder Aktionsskript, Medien ohne Datei.
 * Ausgabe als HTML-Variable "Systempruefung" im Ordner "Servicemeldungen".
 */
class Systempruefung extends IPSModule
{
    use MeldezentraleHookSecurity;

    use SymconUpdates;

    private const WEBHOOK = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';
    private const SYMCON_LOG = '{2981929E-BBF8-489C-B1CC-B9063CF10CF4}';

    // Art => [Beschriftung, Schweregrad]
    private const KINDS = [
        'INSTANCE' => ['Instanzen', 'Instanz', 'ERROR'],
        'SCRIPT'   => ['Skripte', 'Skript', 'ERROR'],
        'EVENT'    => ['Ereignisse', 'Ereignis', 'WARNING'],
        'LINK'     => ['Links', 'Link', 'WARNING'],
        'VARIABLE' => ['Variablen', 'Variable', 'NOTIFY'],
        'MEDIA'    => ['Medien', 'Medium', 'NOTIFY']
    ];
    private const SEV = [
        'ERROR'   => ['Fehler', '#e53935', 0],
        'WARNING' => ['Warnung', '#f2b705', 1],
        'NOTIFY'  => ['Hinweis', '#f08c2b', 2]
    ];
    private const CSS_TD = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,.25);vertical-align:middle';
    private const CSS_BTN = 'display:inline-block;padding:2px 8px;border-radius:6px;border:1px solid rgba(128,128,128,.5);color:inherit;text-decoration:none;font-size:.9em;white-space:nowrap';
    private const CSS_TAG = 'font-size:.8em;padding:0 6px;border-radius:8px;border:1px solid rgba(128,128,128,.6);opacity:.85';

    /** Funde der letzten Pruefung (fuer Statustexte, damit fremde Formulare nur einmal abgefragt werden) */
    private $previous = [];

    public function Create()
    {
        parent::Create();
        $this->RegisterHookToken();

        $this->RegisterPropertyInteger('Interval', 5);
        foreach (array_keys(self::KINDS) as $k) {
            $this->RegisterPropertyBoolean('Check_' . $k, true);
        }
        $this->RegisterPropertyBoolean('ReportInactive', false);
        $this->RegisterPropertyBoolean('ShowListSummary', true);
        $this->RegisterPropertyBoolean('ForwardToLog', false);
        $this->RegisterPropertyBoolean('UseServiceCategory', true);
        $this->RegisterPropertyInteger('ServiceCategoryID', 0);

        // gefundene Probleme: key => [kind, id, text, sev, since]
        $this->RegisterAttributeString('Findings', '{}');
        // ignorierte Objekt-IDs: id => Zeitpunkt
        $this->RegisterAttributeString('Ignored', '{}');
        $this->RegisterAttributeInteger('LastCheck', 0);
        $this->RegisterAttributeInteger('ListVariableID', 0);

        $this->RegisterTimer('Check', 0, 'MZY_Check($_IPS[\'TARGET\']);');
        $this->RegisterUpdateProperties();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterVariableInteger('CountTotal', 'Defekte Objekte', '', 10);
        $this->RegisterVariableInteger('CountError', 'Davon Fehler', '', 11);

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->Start();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELMESSAGE && $Data[0] == KR_READY) {
            $this->Start();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident == 'WriteState') {
            $this->WriteState();
            return;
        }
        throw new Exception('Unbekannte Aktion: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        $ignored = json_decode($this->ReadAttributeString('Ignored'), true) ?: [];
        $opt = [];
        foreach (array_keys($ignored) as $id) {
            $opt[] = ['caption' => $id . ' · ' . (IPS_ObjectExists((int) $id) ? IPS_GetName((int) $id) : 'gelöscht'), 'value' => (int) $id];
        }
        $checks = [];
        $labels = [
            'INSTANCE' => 'Instanzen: Fehlerzustand, Modul nicht installiert',
            'SCRIPT'   => 'Skripte: fehlerhaft (Syntaxfehler), Datei fehlt',
            'EVENT'    => 'Ereignisse: Auslöser, Ziel oder Bedingung gelöscht',
            'LINK'     => 'Links: Ziel gelöscht',
            'VARIABLE' => 'Variablen: Profil fehlt, Aktionsskript gelöscht',
            'MEDIA'    => 'Medien: Datei fehlt'
        ];
        foreach ($labels as $k => $l) {
            $checks[] = ['type' => 'CheckBox', 'name' => 'Check_' . $k, 'caption' => $l];
        }
        return json_encode([
            'elements' => [
                ['type' => 'NumberSpinner', 'name' => 'Interval', 'caption' => 'Prüfen alle', 'suffix' => 'Minuten', 'minimum' => 1],
                ['type' => 'ExpansionPanel', 'caption' => 'Was geprüft wird', 'items' => array_merge($checks, [
                    ['type' => 'CheckBox', 'name' => 'ReportInactive', 'caption' => 'Auch deaktivierte Instanzen melden (als Hinweis)']
                ])],
                ['type' => 'CheckBox', 'name' => 'ShowListSummary', 'caption' => 'Übersicht je Art über der Liste anzeigen'],
                ['type' => 'CheckBox', 'name' => 'ForwardToLog', 'caption' => 'Neue Funde zusätzlich ins Meldeprotokoll IP-Symcon schreiben (Thema System)'],
                $this->UpdateFormPanel(),
                [
                    'type'    => 'ExpansionPanel',
                    'caption' => 'Ignorierte Objekte (' . count($opt) . ')',
                    'items'   => [
                        ['type' => 'Select', 'name' => 'SelIgnored', 'caption' => 'Objekt', 'options' => array_merge([['caption' => '– wählen –', 'value' => 0]], $opt)],
                        ['type' => 'Button', 'caption' => 'Wieder prüfen', 'onClick' => 'if ($SelIgnored > 0) { MZY_Unignore($id, $SelIgnored); echo "Wird wieder geprüft. Formular neu öffnen."; }'],
                        ['type' => 'Button', 'caption' => 'Alle wieder prüfen', 'onClick' => 'MZY_UnignoreAll($id); echo "Alle werden wieder geprüft.";']
                    ]
                ],
                [
                    'type'    => 'ExpansionPanel',
                    'caption' => 'Ablage im Objektbaum',
                    'items'   => [
                        ['type' => 'CheckBox', 'name' => 'UseServiceCategory', 'caption' => 'In den Ordner "Servicemeldungen" legen, Liste als eigene Variable dort'],
                        ['type' => 'SelectCategory', 'name' => 'ServiceCategoryID', 'caption' => 'Ordner (leer = "Servicemeldungen")']
                    ]
                ]
            ],
            'actions' => [
                ['type' => 'Button', 'caption' => 'Jetzt prüfen', 'onClick' => 'MZY_Check($id);'],
                ['type' => 'Button', 'caption' => 'Updates jetzt prüfen', 'onClick' => 'MZY_CheckUpdates($id);']
            ],
            'status' => []
        ]);
    }

    // ---------------------------------------------------------------------
    // Oeffentliche Funktionen (MZY_*)
    // ---------------------------------------------------------------------

    /** Alle Objekte pruefen und die Liste aktualisieren */
    public function Check()
    {
        $old = json_decode($this->ReadAttributeString('Findings'), true) ?: [];
        $this->previous = $old;
        $found = $this->Scan();
        $now = time();
        $new = [];
        foreach ($found as $key => $f) {
            $f['since'] = $old[$key]['since'] ?? $now;
            $new[$key] = $f;
            if (!isset($old[$key])) {
                $this->Forward($f);
            }
        }
        $this->WriteAttributeString('Findings', json_encode($new));
        $this->WriteAttributeInteger('LastCheck', $now);
        $this->Render();
    }

    /** Gefundene Probleme als JSON (ohne ignorierte) */
    public function GetFindings()
    {
        return json_encode(array_values($this->Visible()));
    }

    public function Ignore(int $ObjectID)
    {
        $ignored = json_decode($this->ReadAttributeString('Ignored'), true) ?: [];
        $ignored[(string) $ObjectID] = time();
        $this->WriteAttributeString('Ignored', json_encode($ignored));
        $this->Render();
    }

    public function Unignore(int $ObjectID)
    {
        $ignored = json_decode($this->ReadAttributeString('Ignored'), true) ?: [];
        unset($ignored[(string) $ObjectID]);
        $this->WriteAttributeString('Ignored', json_encode($ignored));
        $this->Render();
    }

    public function UnignoreAll()
    {
        $this->WriteAttributeString('Ignored', '{}');
        $this->Render();
    }

    // ---------------------------------------------------------------------
    // Pruefungen
    // ---------------------------------------------------------------------

    private function Start(): void
    {
        $this->SetupStructure();
        $this->RegisterWebHook();
        $this->SetTimerInterval('Check', max(1, $this->ReadPropertyInteger('Interval')) * 60 * 1000);
        $this->Check();
        $this->StartUpdates();
        $this->SetStatus(102);
    }

    private function Scan(): array
    {
        $out = [];
        $add = function (string $kind, int $id, string $code, string $text, ?string $sev = null) use (&$out) {
            $out[$kind . ':' . $id . ':' . $code] = ['kind' => $kind, 'id' => $id, 'text' => $text, 'sev' => $sev ?? self::KINDS[$kind][2]];
        };
        $gone = function ($id): bool {
            return (int) $id > 0 && !IPS_ObjectExists((int) $id);
        };

        if ($this->ReadPropertyBoolean('Check_INSTANCE')) {
            foreach (IPS_GetInstanceList() as $id) {
                if ($id == $this->InstanceID) {
                    continue;
                }
                $i = @IPS_GetInstance($id);
                if (!$i) {
                    continue;
                }
                $status = (int) $i['InstanceStatus'];
                $mid = $i['ModuleInfo']['ModuleID'] ?? '';
                if ($status == 105 || ($mid != '' && !IPS_ModuleExists($mid))) {
                    $add('INSTANCE', $id, 'MODULE', 'Modul nicht mehr installiert' . (($i['ModuleInfo']['ModuleName'] ?? '') != '' ? ' (' . $i['ModuleInfo']['ModuleName'] . ')' : ''));
                } elseif ($status >= 200) {
                    $key = 'INSTANCE:' . $id . ':STATUS';
                    $text = $this->previous[$key]['text'] ?? '';
                    if (strpos($text, '(Status ' . $status . ')') === false) {
                        $text = 'Instanz im Fehlerzustand: ' . $this->StatusText($id, $status) . ' (Status ' . $status . ')';
                    }
                    $add('INSTANCE', $id, 'STATUS', $text);
                } elseif ($status == 104 && $this->ReadPropertyBoolean('ReportInactive')) {
                    $add('INSTANCE', $id, 'INACTIVE', 'Instanz ist deaktiviert', 'NOTIFY');
                }
            }
        }

        if ($this->ReadPropertyBoolean('Check_SCRIPT')) {
            $dir = rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR;
            foreach (IPS_GetScriptList() as $id) {
                $s = @IPS_GetScript($id);
                if (!$s) {
                    continue;
                }
                $file = (string) ($s['ScriptFile'] ?? '');
                if (($s['ScriptType'] ?? 0) == 0 && $file != '' && !file_exists($dir . $file)) {
                    $add('SCRIPT', $id, 'FILE', 'Skriptdatei fehlt: ' . $file);
                } elseif (!empty($s['ScriptIsBroken'])) {
                    $add('SCRIPT', $id, 'BROKEN', 'Skript fehlerhaft (Syntaxfehler, bitte im Skript-Editor prüfen)');
                }
            }
        }

        if ($this->ReadPropertyBoolean('Check_EVENT')) {
            foreach (IPS_GetEventList() as $id) {
                $e = @IPS_GetEvent($id);
                if (!$e) {
                    continue;
                }
                if (($e['EventType'] ?? -1) == 0 && $gone($e['TriggerVariableID'] ?? 0)) {
                    $add('EVENT', $id, 'TRIGGER', 'Auslöser-Variable ' . $e['TriggerVariableID'] . ' existiert nicht mehr');
                }
                $target = (int) ($e['EventActionParameters']['TARGET'] ?? 0);
                if ($gone($target)) {
                    $add('EVENT', $id, 'TARGET', 'Ziel der Aktion (Objekt ' . $target . ') existiert nicht mehr');
                }
                $missing = [];
                foreach ($e['EventConditions'] ?? [] as $c) {
                    foreach ($c['VariableRules'] ?? [] as $r) {
                        if ($gone($r['VariableID'] ?? 0)) {
                            $missing[] = (int) $r['VariableID'];
                        }
                    }
                }
                if ($missing) {
                    $add('EVENT', $id, 'CONDITION', 'Bedingung nutzt gelöschte Variable ' . implode(', ', array_unique($missing)));
                }
            }
        }

        if ($this->ReadPropertyBoolean('Check_LINK')) {
            foreach (IPS_GetLinkList() as $id) {
                $l = @IPS_GetLink($id);
                if ($l && ((int) $l['TargetID'] == 0 || $gone($l['TargetID']))) {
                    $add('LINK', $id, 'TARGET', (int) $l['TargetID'] == 0 ? 'Link hat kein Ziel' : 'Ziel ' . $l['TargetID'] . ' existiert nicht mehr');
                }
            }
        }

        if ($this->ReadPropertyBoolean('Check_VARIABLE')) {
            foreach (IPS_GetVariableList() as $id) {
                $v = @IPS_GetVariable($id);
                if (!$v) {
                    continue;
                }
                $p = (string) ($v['VariableCustomProfile'] ?? '');
                if ($p != '' && !IPS_VariableProfileExists($p)) {
                    $add('VARIABLE', $id, 'PROFILE', 'Profil „' . $p . '“ existiert nicht');
                }
                $a = (int) ($v['VariableCustomAction'] ?? 0);
                if ($a > 1 && $gone($a)) {
                    $add('VARIABLE', $id, 'ACTION', 'Aktionsskript ' . $a . ' existiert nicht mehr');
                }
            }
        }

        if ($this->ReadPropertyBoolean('Check_MEDIA')) {
            foreach (IPS_GetMediaList() as $id) {
                $m = @IPS_GetMedia($id);
                // Streams haben keine Datei
                if ($m && ($m['MediaType'] ?? 0) != 3 && empty($m['MediaIsAvailable'])) {
                    $add('MEDIA', $id, 'FILE', 'Mediendatei fehlt' . (($m['MediaFile'] ?? '') != '' ? ': ' . $m['MediaFile'] : ''));
                }
            }
        }
        return $out;
    }

    /** Statustext aus dem Konfigurationsformular der Instanz, falls vorhanden */
    private function StatusText(int $id, int $status): string
    {
        $form = json_decode((string) @IPS_GetConfigurationForm($id), true);
        foreach ($form['status'] ?? [] as $s) {
            if ((int) ($s['code'] ?? 0) == $status && ($s['caption'] ?? '') != '') {
                return $s['caption'];
            }
        }
        return $status == 200 ? 'allgemeiner Fehler' : 'Fehler';
    }

    private function Forward(array $f): void
    {
        if (!$this->ReadPropertyBoolean('ForwardToLog') || !function_exists('MZS_AddMessage')) {
            return;
        }
        $ignored = json_decode($this->ReadAttributeString('Ignored'), true) ?: [];
        if (isset($ignored[(string) $f['id']])) {
            return;
        }
        foreach (IPS_GetInstanceListByModuleID(self::SYMCON_LOG) as $log) {
            @MZS_AddMessage($log, $f['sev'], 'SYSTEM', 'Systemprüfung', self::KINDS[$f['kind']][1] . ' ' . $f['id'] . ' (' . $this->Name($f['id']) . '): ' . $f['text']);
        }
    }

    // ---------------------------------------------------------------------
    // Ausgabe
    // ---------------------------------------------------------------------

    private function Visible(): array
    {
        $all = json_decode($this->ReadAttributeString('Findings'), true) ?: [];
        $ignored = json_decode($this->ReadAttributeString('Ignored'), true) ?: [];
        return array_filter($all, function ($f) use ($ignored) {
            return !isset($ignored[(string) $f['id']]);
        });
    }

    private function Name(int $id): string
    {
        return IPS_ObjectExists($id) ? IPS_GetName($id) : '?';
    }

    private function Place(int $id): string
    {
        if (!IPS_ObjectExists($id)) {
            return '';
        }
        $parts = [];
        $p = IPS_GetParent($id);
        while ($p > 0 && count($parts) < 6) {
            array_unshift($parts, IPS_GetName($p));
            $p = IPS_GetParent($p);
        }
        return implode(' › ', $parts);
    }

    /** Stand fuer den Tagesbericht neu ablegen, ohne neue Pruefung */
    public function WriteState()
    {
        $this->Render();
        $this->WriteUpdatesState();
    }

    private function Render(): void
    {
        $list = $this->Visible();
        uasort($list, function ($a, $b) {
            return [$b['since'], self::SEV[$a['sev']][2], $a['id']] <=> [$a['since'], self::SEV[$b['sev']][2], $b['id']];
        });
        $err = 0;
        $count = array_fill_keys(array_keys(self::KINDS), 0);
        $seen = [];
        foreach ($list as $f) {
            // je Objekt einmal zaehlen, auch wenn es mehrere Probleme hat
            if (!isset($seen[$f['id']])) {
                $seen[$f['id']] = true;
                $count[$f['kind']]++;
            }
            if ($f['sev'] == 'ERROR') {
                $err++;
            }
        }
        // gezaehlt werden Objekte (ein Objekt kann mehrere Probleme haben), wie in der Uebersicht der Liste
        $errObj = [];
        foreach ($list as $f) {
            if ($f['sev'] == 'ERROR') {
                $errObj[$f['id']] = true;
            }
        }
        $this->SetValue('CountTotal', count($seen));
        $this->SetValue('CountError', count($errObj));
        Meldezentrale_WriteSummary($this->InstanceID, 'system', ['rows' => array_values(array_map(function ($f) {
            return $f + ['name' => $this->Name($f['id']), 'kindText' => self::KINDS[$f['kind']][1]];
        }, $list)), 'counts' => ['objects' => count($seen), 'errors' => count($errObj), 'problems' => count($list)]]);
        $this->WriteList($this->HtmlList($list, $count));
    }

    private function HtmlList(array $list, array $count): string
    {
        $hook = $this->HookBase();
        $td = '<td style="' . self::CSS_TD . '">';
        $out = '<div style="font-weight:bold;margin-bottom:6px">Systemprüfung IP-Symcon <span style="opacity:.6;font-weight:normal;font-size:.85em">· zuletzt geprüft '
            . ($this->ReadAttributeInteger('LastCheck') ? date('d.m.Y H:i:s', $this->ReadAttributeInteger('LastCheck')) : '–') . '</span></div>';
        if ($this->ReadPropertyBoolean('ShowListSummary')) {
            $out .= '<div style="display:flex;gap:8px;margin-bottom:8px">';
            foreach (self::KINDS as $k => $d) {
                $c = $count[$k] > 0 ? self::SEV[$d[2]][1] : '#34a853';
                $out .= '<div style="flex:1;padding:6px;border-radius:8px;text-align:center;background:' . $c . '22"><b style="display:block;font-size:1.4em;color:' . $c . '">' . $count[$k] . '</b>' . $d[0] . '</div>';
            }
            $out .= '</div>';
        }
        $nIgn = count(json_decode($this->ReadAttributeString('Ignored'), true) ?: []);
        $out .= '<div style="margin-bottom:6px"><a href="' . $hook . 'a=check" onclick="return mzy(this)" style="' . self::CSS_BTN . '">Jetzt prüfen</a>';
        if ($nIgn > 0) {
            $out .= ' <span style="opacity:.7;margin-left:8px">' . $nIgn . ' ignorierte' . ($nIgn > 1 ? ' Objekte' : 's Objekt') . '</span> '
                . '<a href="' . $hook . 'a=unignoreall" onclick="return mzy(this)" style="' . self::CSS_BTN . '">Ignorierte wieder prüfen</a>';
        }
        $out .= '</div>';
        $rows = '';
        foreach ($list as $f) {
            [$sevText, $c, $rank] = self::SEV[$f['sev']];
            $rows .= '<tr style="border-left:4px solid ' . $c . '">'
                . '<td style="' . self::CSS_TD . ';white-space:nowrap" data-s="' . $f['since'] . '">' . date('d.m.Y H:i:s', $f['since']) . '</td>'
                . '<td style="' . self::CSS_TD . ';color:' . $c . ';font-weight:bold" data-s="' . $rank . '">' . $sevText . '</td>'
                . $td . '<span style="' . self::CSS_TAG . '">' . self::KINDS[$f['kind']][1] . '</span></td>'
                . $td . $f['id'] . '</td>'
                . $td . htmlspecialchars($this->Name($f['id'])) . '</td>'
                . $td . '<span style="opacity:.7">' . htmlspecialchars($this->Place($f['id'])) . '</span></td>'
                . $td . htmlspecialchars($f['text']) . '</td>'
                . $td . '<a href="' . $hook . 'a=ignore&id=' . $f['id'] . '" onclick="return mzy(this,1)" style="' . self::CSS_BTN . '" title="Objekt nicht mehr prüfen">Ignorieren</a></td>'
                . '</tr>';
        }
        if ($rows == '') {
            $rows = '<tr><td colspan="8" style="' . self::CSS_TD . ';opacity:.6">Keine defekten Objekte gefunden ✓</td></tr>';
        }
        $script = '<script>function mzy(a,c){if(c&&!a.dataset.s){var l=a.textContent;a.dataset.s=1;a.textContent="Sicher?";a.style.background="#e53935";a.style.color="#fff";'
            . 'setTimeout(function(){delete a.dataset.s;a.textContent=l;a.style.background="";a.style.color="";},3000);return false;}'
            . 'var i=new Image();i.src=a.href+"&t="+Date.now();a.style.background="";a.style.color="";var r=a.closest("tr");if(r&&c){r.style.opacity=.4;}a.textContent="✓ erledigt";return false;}</script>';
        $th = '<tr style="text-align:left;opacity:.7"><th>Seit</th><th>Schweregrad</th><th>Art</th><th>ID</th><th>Objekt</th><th>Ort</th><th>Problem</th><th></th></tr>';
        return $script . $out . '<table class="mzsort" data-key="sys' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $rows . '</table>'
            . Meldezentrale_SortScript();
    }

    private function WriteList(string $html): void
    {
        $html = Meldezentrale_Font($html);
        $vid = $this->ReadAttributeInteger('ListVariableID');
        if ($this->ReadPropertyBoolean('UseServiceCategory') && !($vid > 0 && IPS_VariableExists($vid)) && IPS_GetKernelRunlevel() == KR_READY) {
            // Liste (oder Ordner) wurde im Objektbaum geloescht: neu anlegen
            $this->SetupStructure();
            $vid = $this->ReadAttributeInteger('ListVariableID');
        }
        if ($vid > 0 && IPS_VariableExists($vid)) {
            if (GetValue($vid) !== $html) {
                SetValueString($vid, $html);
            }
        } else {
            $this->SetValue('SystemList', $html);
        }
    }

    private function SetupStructure(): void
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            $this->RegisterVariableString('SystemList', 'Systemprüfung', '~HTMLBox', 30);
            $this->WriteAttributeInteger('ListVariableID', 0);
            return;
        }
        $cat = Meldezentrale_FindServiceCategory($this->ReadPropertyInteger('ServiceCategoryID'));
        if (IPS_GetParent($this->InstanceID) != $cat) {
            IPS_SetParent($this->InstanceID, $cat);
        }
        $ident = 'Systempruefung' . $this->InstanceID;
        $vid = @IPS_GetObjectIDByIdent($ident, $cat);
        if (!$vid) {
            $vid = IPS_CreateVariable(3);
            IPS_SetParent($vid, $cat);
            IPS_SetIdent($vid, $ident);
            IPS_SetName($vid, 'Systemprüfung');
            IPS_SetVariableCustomProfile($vid, '~HTMLBox');
            IPS_SetPosition($vid, 120);
        }
        $this->WriteAttributeInteger('ListVariableID', $vid);
        $this->RegisterReference($vid);
        $this->UnregisterVariable('SystemList');
    }

    private function HookPath(): string
    {
        return '/hook/systempruefung' . $this->InstanceID;
    }

    private function RegisterWebHook(): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK);
        if (count($ids) == 0) {
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true) ?: [];
        foreach ($hooks as $h) {
            if ($h['Hook'] == $this->HookPath() && $h['TargetID'] == $this->InstanceID) {
                return;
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
        $action = $this->HookCheck(['check', 'ignore', 'updcheck', 'unignoreall']);
        if ($action === null) {
            return;
        }
        try {
            switch ($action) {
                case 'check':
                    if ($this->HookCooldown('check', 10)) {
                        $this->Check();
                    }
                    break;
                case 'ignore':
                    $id = $this->HookInt('id');
                    if ($id == 0) {
                        http_response_code(400);
                        echo 'ungültige ID';
                        return;
                    }
                    $this->Ignore($id);
                    break;
                case 'updcheck':
                    if ($this->HookCooldown('updcheck', 60)) {
                        $this->CheckUpdates();
                    }
                    break;
                case 'unignoreall':
                    $this->UnignoreAll();
                    break;
            }
            echo 'OK';
        } catch (Throwable $e) {
            $this->LogMessage('WebHook: ' . $e->getMessage(), KL_ERROR);
            http_response_code(500);
            echo 'Fehler';
        }
    }
}
