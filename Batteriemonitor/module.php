<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Structure.php';
require_once __DIR__ . '/../libs/HookSecurity.php';

/**
 * Batteriemonitor fuer Homematic (BidCos und HmIP)
 *
 *  - Batterieliste: Zustand, Spannung, Trend, letzter Wechsel, geschaetzte Restlaufzeit
 *  - Wechsel-Historie pro Geraet (Spannungssprung, LOWBAT dauerhaft behoben oder Button)
 *  - Ausgabe als HTML-Variablen im Ordner "Servicemeldungen"
 */
class Batteriemonitor extends IPSModule
{
    use MeldezentraleHookSecurity;

    private const HM_SOCKET = '{A151ECE9-D733-4FB9-AA15-7F7DD10C58AF}';
    private const HM_DEVICE = '{EE4A81C6-5C90-4DB7-AD2F-F6BBD521412E}';
    private const ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const WEBHOOK = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';

    // Spannung je Zelle (Alkaline): voll / leer
    private const CELL_FULL = 1.50;
    private const CELL_EMPTY = 1.10;

    // Bekannte Geraetetypen -> Batterie. Unbekannte Typen ueber "Batterie je Geraet" in der Konfiguration ergaenzen.
    private const BATTERY_TABLE = [
        'HM-CC-RT-DN'       => '2× AA',
        'HM-TC-IT-WM-W-EU'  => '2× AAA',
        'HM-Sec-SCo'        => '1× AAA',
        'HM-PB-2-WM55'      => '2× AAA',
        'HM-PB-2-WM55-2'    => '2× AAA',
        'HM-Sec-SD-2'       => 'fest verbaut',
        'HmIP-eTRV'         => '2× AA',
        'HmIP-eTRV-2'       => '2× AA',
        'HmIP-eTRV-B'       => '2× AA',
        'HmIP-eTRV-C'       => '2× AA',
        'HmIP-eTRV-E'       => '2× AA',
        'HmIP-WTH-2'        => '2× AAA',
        'HmIP-STHD'         => '2× AAA',
        'HmIP-STH'          => '2× AAA',
        'HmIP-SWDO-I'       => '2× AAA',
        'HmIP-SMI'          => '2× AA',
        'HmIP-SWSD'         => 'fest verbaut'
    ];

    // So schnell wird keine frische Batterie leer: Kommt LOWBAT in dieser Zeit zurueck, war es kein Wechsel
    private const MIN_LIFE_DAYS = 30;
    // Button: je Geraet hoechstens ein Eintrag in dieser Zeit (Sekunden)
    private const BUTTON_LOCK = 86400;
    private const SRC_LOWBAT = 'LOWBAT behoben';

    public function Create()
    {
        parent::Create();
        $this->RegisterHookToken();

        $this->RegisterPropertyFloat('JumpThreshold', 0.3);
        $this->RegisterPropertyInteger('LowbatStableDays', 7);
        // Wechsel nur ueber den Button "Gewechselt", keine automatische Erkennung
        $this->RegisterPropertyBoolean('ManualOnly', true);
        $this->RegisterPropertyBoolean('EnableArchive', true);
        $this->RegisterPropertyBoolean('ShowListSummary', true);
        // "schwach" nur, wenn die CCU eine LOWBAT-Servicemeldung fuehrt (wie im CCU-Protokoll)
        $this->RegisterPropertyBoolean('LowbatFromCCU', true);
        $this->RegisterPropertyInteger('TrendDays', 30);
        $this->RegisterPropertyString('BatteryOverrides', '[]');
        // LOWBAT-Schwelle von Hand, fuer Geraete ohne LOW_BAT_LIMIT
        $this->RegisterPropertyString('ManualLimits', '[]');
        // "beobachten" ab so viel Volt ueber der LOWBAT-Schwelle
        $this->RegisterPropertyFloat('WatchMargin', 0.2);
        $this->RegisterPropertyBoolean('UseServiceCategory', true);
        $this->RegisterPropertyInteger('ServiceCategoryID', 0);

        $this->RegisterAttributeString('Watched', '[]');
        $this->RegisterAttributeString('DeviceTypes', '{}');
        $this->RegisterAttributeString('Prefilled', '[]');
        $this->RegisterAttributeString('LowbatLimits', '{}');
        $this->RegisterAttributeInteger('ListVariableID', 0);
        $this->RegisterAttributeInteger('HistoryVariableID', 0);
        $this->RegisterAttributeInteger('StatsVariableID', 0);

        $this->RegisterTimer('Refresh', 0, 'MZB_Refresh($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Limits', 0, 'MZB_UpdateLowbatLimits($_IPS[\'TARGET\']);');
        $this->RegisterTimer('CcuCheck', 0, 'MZB_CheckServiceMessages($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterVariableInteger('CountLow', 'Batterie schwach', '', 10);
        $this->RegisterVariableInteger('CountWatch', 'Batterie beobachten', '', 11);
        $this->RegisterVariableInteger('CountOK', 'Batterie OK', '', 12);
        if (!IPS_VariableProfileExists('Meldezentrale.Zeitraum')) {
            IPS_CreateVariableProfile('Meldezentrale.Zeitraum', 1);
            IPS_SetVariableProfileAssociation('Meldezentrale.Zeitraum', 0, 'Alle', '', -1);
            IPS_SetVariableProfileAssociation('Meldezentrale.Zeitraum', 6, '6 Monate', '', -1);
            IPS_SetVariableProfileAssociation('Meldezentrale.Zeitraum', 12, '12 Monate', '', -1);
            IPS_SetVariableProfileAssociation('Meldezentrale.Zeitraum', 24, '24 Monate', '', -1);
        }
        $this->RegisterVariableInteger('HistoryDevice', 'Historie: Gerät', '', 20);
        $this->EnableAction('HistoryDevice');
        $this->RegisterVariableInteger('HistoryMonths', 'Historie: Zeitraum', 'Meldezentrale.Zeitraum', 21);
        $this->EnableAction('HistoryMonths');

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->Start();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELMESSAGE && $Data[0] == KR_READY) {
            $this->Start();
            return;
        }
        if ($Message == VM_UPDATE && !empty($Data[1])) {
            $this->OnVariableChanged($SenderID, $Data[0], $Data[2] ?? null);
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'WriteState':
                $this->WriteState();
                break;
            case 'HistoryDevice':
            case 'HistoryMonths':
                $this->SetValue($Ident, (int) $Value);
                $this->Render();
                break;
            default:
                throw new Exception('Unbekannte Aktion: ' . $Ident);
        }
    }

    public function GetConfigurationForm()
    {
        // automatisch erkannte Geraete zur Kontrolle anzeigen
        $values = [];
        $missing = 0;
        $excluded = $this->LoadStore()['excluded'];
        $optActive = [];
        $optExcluded = [];
        foreach ($this->Devices() as $serial => $d) {
            $text = $d['label'] . ' · ' . $serial;
            if (isset($excluded[$serial])) {
                $optExcluded[] = ['caption' => $text, 'value' => $serial];
                $values[] = ['Serial' => $serial, 'Device' => $d['label'], 'Type' => $d['type'] ?: '?', 'Battery' => 'ausgeblendet', 'Voltage' => '', 'rowColor' => '#E0E0E0'];
                continue;
            }
            $optActive[] = ['caption' => $text, 'value' => $serial];
            $bat = $this->BatteryFor($serial, $d['type']);
            if ($bat == '') {
                $missing++;
            }
            $values[] = [
                'Serial'  => $serial,
                'Device'  => $d['label'],
                'Type'    => $d['type'] != '' ? $d['type'] : '? (nicht erkannt)',
                'Battery' => $bat != '' ? $bat : '– unten oder in der Visu wählen',
                'Voltage' => $d['voltageVar'] > 0 ? 'ja' : 'nur LOWBAT',
                'rowColor'=> $bat == '' ? '#FFF3C4' : ''
            ];
        }
        $detected = [
            'type'    => 'ExpansionPanel',
            'caption' => 'Automatisch erkannte Batteriegeräte: ' . count($values) . ($missing > 0 ? ', davon ' . $missing . ' ohne Batterietyp' : ''),
            'items'   => [[
                'type'     => 'List',
                'rowCount' => 12,
                'columns'  => [
                    ['caption' => 'Seriennr.', 'name' => 'Serial', 'width' => '170px'],
                    ['caption' => 'Gerät', 'name' => 'Device', 'width' => 'auto'],
                    ['caption' => 'Typ', 'name' => 'Type', 'width' => '180px'],
                    ['caption' => 'Batterie', 'name' => 'Battery', 'width' => '200px'],
                    ['caption' => 'Spannung', 'name' => 'Voltage', 'width' => '110px']
                ],
                'values'   => $values
            ]]
        ];
        // auch Seriennummern anbieten, die es nicht mehr gibt, sonst ist die gespeicherte Auswahl ungueltig
        $optLimit = array_merge([['caption' => '– wählen –', 'value' => '']], $optActive);
        $known = array_column($optLimit, 'value');
        foreach (json_decode($this->ReadPropertyString('ManualLimits'), true) ?: [] as $m) {
            if (!in_array((string) $m['Key'], $known)) {
                $known[] = (string) $m['Key'];
                $optLimit[] = ['caption' => (string) $m['Key'], 'value' => (string) $m['Key']];
            }
        }
        return json_encode([
            'elements' => [
                ['type' => 'Label', 'caption' => 'Überwacht die Batterien aller Homematic-Geräte (BidCos und HmIP).'],
                ['type' => 'CheckBox', 'name' => 'ManualOnly', 'caption' => 'Batteriewechsel nur per Button „Gewechselt“ eintragen (keine automatische Erkennung)'],
                ['type' => 'NumberSpinner', 'name' => 'JumpThreshold', 'caption' => 'Automatik: Wechsel erkennen bei Spannungsanstieg ab', 'suffix' => 'V', 'digits' => 2],
                ['type' => 'NumberSpinner', 'name' => 'LowbatStableDays', 'caption' => 'Automatik, Geräte ohne Spannungswert: Wechsel erst zählen, wenn LOWBAT so lange weg ist', 'suffix' => 'Tage', 'minimum' => 1, 'maximum' => 30],
                ['type' => 'NumberSpinner', 'name' => 'TrendDays', 'caption' => 'Zeitraum für den Spannungstrend', 'suffix' => 'Tage', 'minimum' => 7],
                ['type' => 'NumberSpinner', 'name' => 'WatchMargin', 'caption' => '"Beobachten" ab so viel Volt über der LOWBAT-Schwelle des Geräts', 'suffix' => 'V', 'digits' => 2, 'minimum' => 0, 'maximum' => 2],
                ['type' => 'CheckBox', 'name' => 'LowbatFromCCU', 'caption' => '"Batterie schwach" nur bei LOWBAT-Servicemeldung der CCU (empfohlen, gleich wie CCU und CCU-Protokoll). Niedrige Spannung allein = "beobachten".'],
                ['type' => 'CheckBox', 'name' => 'ShowListSummary', 'caption' => 'Übersicht (schwach / beobachten / OK / Geräte gesamt) über der Batterieliste anzeigen'],
                ['type' => 'CheckBox', 'name' => 'EnableArchive', 'caption' => 'Archivierung der Spannungs-Variablen automatisch einschalten (nötig für Trend und Prognose)'],
                $detected,
                [
                    'type'    => 'ExpansionPanel',
                    'caption' => 'Geräte ausblenden / wieder einblenden',
                    'items'   => [
                        ['type' => 'Label', 'caption' => 'Ausgeblendete Geräte erscheinen nicht mehr in der Batterieliste, auch nicht nach erneutem Einlesen.'],
                        ['type' => 'RowLayout', 'items' => [
                            ['type' => 'Select', 'name' => 'SelExclude', 'caption' => 'Gerät', 'options' => array_merge([['caption' => '– wählen –', 'value' => '']], $optActive)],
                            ['type' => 'Button', 'caption' => 'Ausblenden', 'onClick' => 'if ($SelExclude != "") { MZB_ExcludeDevice($id, $SelExclude); echo "Ausgeblendet. Formular neu öffnen."; }']
                        ]],
                        ['type' => 'RowLayout', 'items' => [
                            ['type' => 'Select', 'name' => 'SelInclude', 'caption' => 'Ausgeblendet', 'options' => array_merge([['caption' => '– wählen –', 'value' => '']], $optExcluded)],
                            ['type' => 'Button', 'caption' => 'Wieder einblenden', 'onClick' => 'if ($SelInclude != "") { MZB_IncludeDevice($id, $SelInclude); echo "Wieder eingeblendet. Formular neu öffnen."; }']
                        ]]
                    ]
                ],
                [
                    'type'    => 'ExpansionPanel',
                    'caption' => 'Fehlende Batterietypen nachtragen (nur nötig, wenn oben etwas fehlt)',
                    'items'   => [[
                        'type'     => 'List',
                        'name'     => 'BatteryOverrides',
                        'rowCount' => 8,
                        'add'      => true,
                        'delete'   => true,
                        'columns'  => [
                            ['caption' => 'Seriennummer oder Gerätetyp', 'name' => 'Key', 'width' => '220px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                            ['caption' => 'Bezeichnung (leer = automatisch)', 'name' => 'Device', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                            ['caption' => 'Batterie (Doppelklick zum Auswählen)', 'name' => 'Battery', 'width' => '260px', 'add' => '', 'edit' => ['type' => 'Select', 'options' => $this->BatteryOptions(true)]]
                        ]
                    ]]
                ],
                [
                    'type'    => 'ExpansionPanel',
                    'caption' => 'LOWBAT-Schwelle von Hand eintragen',
                    'items'   => [
                        ['type' => 'Label', 'caption' => 'Nur für Geräte, bei denen in der Batterieliste unter "LOWBAT ab" ein Strich steht. Der Wert gilt für die Anzeige, die Stufe "beobachten" und die Restlaufzeit, am Gerät ändert er nichts. Ein Eintrag hier hat Vorrang vor dem Wert der CCU.'],
                        [
                            'type'     => 'List',
                            'name'     => 'ManualLimits',
                            'rowCount' => 6,
                            'add'      => true,
                            'delete'   => true,
                            'columns'  => [
                                ['caption' => 'Gerät', 'name' => 'Key', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'Select', 'options' => $optLimit]],
                                ['caption' => 'LOWBAT ab', 'name' => 'Limit', 'width' => '140px', 'add' => 0, 'edit' => ['type' => 'NumberSpinner', 'digits' => 2, 'suffix' => ' V', 'minimum' => 0, 'maximum' => 15]]
                            ]
                        ]
                    ]
                ],
                [
                    'type'    => 'ExpansionPanel',
                    'caption' => 'Ablage im Objektbaum',
                    'items'   => [
                        ['type' => 'CheckBox', 'name' => 'UseServiceCategory', 'caption' => 'In den Ordner "Servicemeldungen" legen, Listen als eigene Variablen dort'],
                        ['type' => 'SelectCategory', 'name' => 'ServiceCategoryID', 'caption' => 'Ordner (leer = "Servicemeldungen")']
                    ]
                ]
            ],
            'actions' => [
                ['type' => 'Button', 'caption' => 'Geräte neu einlesen', 'onClick' => 'MZB_Rescan($id);'],
                ['type' => 'Button', 'caption' => 'Liste aktualisieren', 'onClick' => 'MZB_Refresh($id);'],
                ['type' => 'Button', 'caption' => 'LOWBAT-Schwellen von der CCU lesen', 'onClick' => 'echo MZB_UpdateLowbatLimits($id) . " Schwellen gelesen";']
            ],
            'status' => []
        ]);
    }

    // ---------------------------------------------------------------------
    // Oeffentliche Funktionen
    // ---------------------------------------------------------------------

    /** Geraete und Variablen neu einlesen */
    public function Rescan()
    {
        $old = json_decode($this->ReadAttributeString('Watched'), true) ?: [];
        foreach ($old as $vid) {
            $this->UnregisterMessage((int) $vid, VM_UPDATE);
        }
        $this->LoadDeviceTypes();
        $devices = $this->DiscoverDevices();
        $watched = [];
        $archive = $this->ArchiveID();
        $changedArchive = false;
        foreach ($devices as $serial => $d) {
            foreach (['voltageVar', 'lowbatVar'] as $k) {
                if ($d[$k] > 0) {
                    $this->RegisterMessage($d[$k], VM_UPDATE);
                    $watched[] = $d[$k];
                }
            }
            if ($archive > 0 && $d['voltageVar'] > 0 && $this->ReadPropertyBoolean('EnableArchive') && !AC_GetLoggingStatus($archive, $d['voltageVar'])) {
                AC_SetLoggingStatus($archive, $d['voltageVar'], true);
                $changedArchive = true;
            }
        }
        if ($changedArchive) {
            IPS_ApplyChanges($archive);
        }
        $this->WriteAttributeString('Watched', json_encode($watched));
        // aktuelle Spannungen merken (fuer "vorher" bei LOWBAT-Wechseln)
        $this->WithStore(function (array &$store) use ($devices) {
            foreach ($devices as $serial => $d) {
                if ($d['voltageVar'] > 0 && !isset($store['voltage'][$serial])) {
                    $store['voltage'][$serial] = (float) GetValue($d['voltageVar']);
                }
            }
            return true;
        });
        $this->SetBuffer('Devices', json_encode($devices));
        $this->UpdateDeviceProfile($devices);
        // Schwellen gleich danach im Hintergrund lesen (ein Aufruf je Geraet), dann 1x taeglich
        $this->SetTimerInterval('Limits', 5 * 1000);
        $this->PrefillMissing($devices);
        $this->Render();
    }

    /** Liste neu berechnen (Timer) */
    public function Refresh()
    {
        $this->SetBuffer('Trend', '');
        $this->CheckPending();
        $this->Render();
    }

    /** LOWBAT-Servicemeldungen der CCU abfragen (Timer, 1x pro Minute); bei Aenderung Liste neu berechnen */
    public function CheckServiceMessages()
    {
        $before = $this->GetBuffer('CcuLowbat');
        $this->CcuLowbat(true);
        $after = $this->GetBuffer('CcuLowbat');
        $old = json_decode($before, true) ?: [];
        $new = json_decode($after, true) ?: [];
        if (!array_key_exists('set', $old) || ($old['set'] ?? null) !== ($new['set'] ?? null)) {
            $this->Render();
        }
    }

    /**
     * Schwelle "Batterie leer" (LOW_BAT_LIMIT) aller Geraete von der CCU lesen, per XML-RPC getParamset (MASTER).
     * Nicht jedes Geraet hat den Parameter. Liefert die Anzahl der bekannten Schwellen.
     */
    public function UpdateLowbatLimits(): int
    {
        $this->SetTimerInterval('Limits', 86400 * 1000);
        $limits = json_decode($this->ReadAttributeString('LowbatLimits'), true) ?: [];
        $dead = []; // nicht erreichbare Schnittstellen nur einmal versuchen
        foreach ($this->Devices() as $serial => $d) {
            $serial = (string) $serial;
            $port = $d['protocol'] == 'HmIP' ? 2010 : 2001;
            $answered = false;
            foreach (IPS_GetInstanceListByModuleID(self::HM_SOCKET) as $sid) {
                $host = (string) @IPS_GetProperty($sid, 'Host');
                if ($host == '') {
                    continue;
                }
                // BidCos: Parameter am Geraet, HmIP: am Kanal 0
                foreach ($port == 2010 ? [$serial . ':0', $serial] : [$serial] as $address) {
                    if (isset($dead[$host . $port])) {
                        break;
                    }
                    $res = $this->RpcMaster($host, $port, $address);
                    if ($res === null) {
                        $dead[$host . $port] = true;
                        $this->SendDebug('LOWBAT-Schwelle', $host . ':' . $port . ' nicht erreichbar', 0);
                        break;
                    }
                    if (strpos($res, '<fault>') !== false) {
                        continue; // Geraet oder Kanal hier unbekannt
                    }
                    $answered = true;
                    if (preg_match('#<name>LOW_BAT_LIMIT</name>\s*<value>\s*(?:<\w+>)?\s*([0-9.]+)#', $res, $m) && (float) $m[1] > 0) {
                        $limits[$serial] = round((float) $m[1], 2);
                        continue 3;
                    }
                }
            }
            if ($answered) {
                unset($limits[$serial]); // Geraet hat keine (oder keine eingestellte) Schwelle
            }
        }
        $this->WriteAttributeString('LowbatLimits', json_encode((object) $limits));
        $this->Render();
        return count($limits);
    }

    private function RpcMaster(string $host, int $port, string $address): ?string
    {
        $body = '<?xml version="1.0"?><methodCall><methodName>getParamset</methodName><params><param><value><string>' . htmlspecialchars($address)
            . '</string></value></param><param><value><string>MASTER</string></value></param></params></methodCall>';
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: text/xml', 'content' => $body, 'timeout' => 5]]);
        $res = @file_get_contents('http://' . $host . ':' . $port . '/', false, $ctx);
        return $res === false ? null : $res;
    }

    /** Schwelle eines Geraets: [Volt, von Hand eingetragen] oder null */
    private function LowbatLimit(string $serial, array $auto, array $manual): ?array
    {
        foreach ($manual as $m) {
            if ((string) $m['Key'] === $serial && (float) $m['Limit'] > 0) {
                return [(float) $m['Limit'], true];
            }
        }
        return isset($auto[$serial]) ? [(float) $auto[$serial], false] : null;
    }

    /** Batteriewechsel von Hand eintragen (Seriennummer) */
    public function BatteryChanged(string $Serial)
    {
        $devices = $this->Devices();
        if (!isset($devices[$Serial])) {
            throw new Exception('Unbekannte Seriennummer: ' . $Serial);
        }
        // Hat das Geraet die neue Spannung vor dem Klick schon gemeldet, stehen vorher und nachher fest
        $jump = $this->LoadStore()['jump'][$Serial] ?? null;
        if ($jump !== null && time() - $jump['ts'] < 7 * 86400) {
            $this->AddChange($Serial, 'Button', (float) $jump['before'], (float) $jump['after']);
            return;
        }
        // Spannung "nachher" wird mit dem naechsten Messwert des Geraets nachgetragen
        $v = $devices[$Serial]['voltageVar'] > 0 ? (float) GetValue($devices[$Serial]['voltageVar']) : null;
        $this->AddChange($Serial, 'Button', $v, null);
    }

    /** Historie als JSON */
    public function GetHistory(string $Serial)
    {
        $store = $this->LoadStore();
        $out = array_values(array_filter($store['history'], function ($h) use ($Serial) {
            return $Serial == '' || $h['serial'] == $Serial;
        }));
        return json_encode($out);
    }

    /** Batterieliste als JSON */
    public function GetBatteries()
    {
        return json_encode($this->BuildRows());
    }

    public function DeleteHistoryEntry(int $EntryID)
    {
        $this->WithStore(function (array &$store) use ($EntryID) {
            $serial = null;
            foreach ($store['history'] as $h) {
                if ($h['id'] == $EntryID) {
                    $serial = $h['serial'];
                }
            }
            if ($serial === null) {
                return false;
            }
            $store['history'] = array_values(array_filter($store['history'], function ($h) use ($EntryID) {
                return $h['id'] != $EntryID;
            }));
            $this->RecalcDays($store, $serial);
            return true;
        });
        $this->Render();
    }

    // ---------------------------------------------------------------------
    // Ablauf
    // ---------------------------------------------------------------------

    private function Start(): void
    {
        $this->SetupStructure();
        $this->RegisterWebHook();
        $this->CleanFalseChanges();
        $this->Rescan();
        $this->CheckPending();
        $this->Render();
        $this->SetTimerInterval('Refresh', 15 * 60 * 1000);
        $this->SetTimerInterval('CcuCheck', $this->ReadPropertyBoolean('LowbatFromCCU') ? 60 * 1000 : 0);
        $this->SetStatus(102);
    }

    private function OnVariableChanged(int $vid, $new, $old): void
    {
        $devices = $this->Devices();
        foreach ($devices as $serial => $d) {
            if ($vid == $d['voltageVar']) {
                $new = (float) $new;
                if ($new <= 0) {
                    break; // kein gueltiger Messwert (z. B. nach Neustart der CCU)
                }
                // Vergleich mit dem Hoechstwert der letzten 24 h: Erholt sich die Spannung nach einem
                // kurzen Einbruch (Funk, Motor, Kaelte), ist das kein Wechsel.
                $ref = $this->ReferenceVoltage($serial) ?? ($old !== null && (float) $old > 0 ? (float) $old : null);
                $pending = $this->LoadStore()['pending'][$serial] ?? null;
                $this->RememberVoltage($serial, $new);
                // Messwert gehoert zu einem schon erfassten Wechsel (Button): nicht noch einmal zaehlen
                $filled = $this->FillAfterVoltage($serial, $new);
                $jump = $this->ReadPropertyFloat('JumpThreshold') - 0.0001;
                if (!$filled && !$this->RecentChange($serial, 3600)) {
                    if ($this->ReadPropertyBoolean('ManualOnly')) {
                        if ($ref !== null && $new - $ref >= $jump) {
                            // nur merken, eingetragen wird erst mit dem Button
                            $this->WithStore(function (array &$store) use ($serial, $ref, $new) {
                                $store['jump'][$serial] = ['ts' => time(), 'before' => $ref, 'after' => $new];
                                return true;
                            });
                        }
                        break;
                    }
                    if ($ref !== null && $new - $ref >= $jump) {
                        $this->AddChange($serial, 'Spannungssprung', $ref, $new);
                        return;
                    }
                    // Anstieg in mehreren Schritten, nachdem LOWBAT verschwunden ist
                    if ($pending !== null && $pending['before'] !== null && $new - $pending['before'] >= $jump && !$this->RecentChange($serial, self::MIN_LIFE_DAYS * 86400)) {
                        $this->AddChange($serial, 'Spannungssprung', (float) $pending['before'], $new);
                        return;
                    }
                }
                break;
            }
            if ($vid == $d['lowbatVar']) {
                if ($new) {
                    $this->LowbatReturned($serial);
                } elseif ($old && !$this->ReadPropertyBoolean('ManualOnly')) {
                    // Nur vormerken: Eine schwache Batterie erholt sich oft kurz und meldet "OK"
                    $this->SetPending($serial, $d['voltageVar'] > 0 ? $this->ReferenceVoltage($serial) : null);
                }
                break;
            }
        }
        $this->Render();
    }

    private function AddChange(string $serial, string $source, ?float $before, ?float $after, ?int $ts = null): void
    {
        $devices = $this->Devices();
        $d = $devices[$serial];
        $ts = $ts ?? time();
        $this->WithStore(function (array &$store) use ($serial, $source, $before, $after, $d, $ts) {
            if ($source == 'Button') {
                // erneuter Klick: nicht doppelt eintragen (Pruefung innerhalb der Sperre, auch bei gleichzeitigen Anfragen)
                foreach ($store['history'] as $h) {
                    if ($h['serial'] == $serial && $ts - $h['ts'] < self::BUTTON_LOCK) {
                        $this->SendDebug('Wechsel', $serial . ': schon eingetragen am ' . date('d.m.Y H:i', $h['ts']) . ', Klick ignoriert', 0);
                        return false;
                    }
                }
            }
            unset($store['pending'][$serial], $store['jump'][$serial]);
            // neue Batterie: Vergleichswerte der alten verwerfen
            $store['peaks'][$serial] = $after !== null ? [intdiv(time(), 3600) => $after] : [];
            $store['seq'] = ($store['seq'] ?? 0) + 1;
            $store['history'][] = [
                'id'      => $store['seq'],
                'ts'      => $ts,
                'serial'  => $serial,
                'oid'     => $d['instance'],
                'label'   => $d['label'],
                'battery' => $this->BatteryFor($serial, $d['type']),
                'before'  => $before,
                'after'   => $after,
                'days'    => null,
                'source'  => $source
            ];
            $this->RecalcDays($store, $serial);
            return true;
        });
        $this->SendDebug('Wechsel', $serial . ' (' . $source . ')', 0);
        $this->Render();
    }

    /** "Gehalten" aller Wechsel eines Geraets neu berechnen */
    private function RecalcDays(array &$store, string $serial): void
    {
        $idx = [];
        foreach ($store['history'] as $k => $h) {
            if ($h['serial'] == $serial) {
                $idx[] = $k;
            }
        }
        usort($idx, function ($a, $b) use ($store) {
            return [$store['history'][$a]['ts'], $store['history'][$a]['id']] <=> [$store['history'][$b]['ts'], $store['history'][$b]['id']];
        });
        $prev = null;
        foreach ($idx as $k) {
            $ts = $store['history'][$k]['ts'];
            $store['history'][$k]['days'] = $prev === null ? null : (int) round(($ts - $prev) / 86400);
            $prev = $ts;
        }
    }

    /** LOWBAT ist verschwunden: moeglichen Wechsel vormerken */
    private function SetPending(string $serial, ?float $before): void
    {
        if ($this->RecentChange($serial, self::MIN_LIFE_DAYS * 86400)) {
            return; // Wechsel ist schon erfasst (Button oder Spannungssprung)
        }
        $this->WithStore(function (array &$store) use ($serial, $before) {
            $store['pending'][$serial] = ['ts' => time(), 'before' => $before];
            return true;
        });
    }

    /** LOWBAT ist (wieder) da: Vormerkung und einen darauf beruhenden Wechsel zuruecknehmen */
    private function LowbatReturned(string $serial): void
    {
        $this->WithStore(function (array &$store) use ($serial) {
            $changed = isset($store['pending'][$serial]);
            unset($store['pending'][$serial]);
            $n = count($store['history']);
            $store['history'] = array_values(array_filter($store['history'], function ($h) use ($serial) {
                return !($h['serial'] == $serial && $this->IsUnproven($h) && time() - $h['ts'] < self::MIN_LIFE_DAYS * 86400);
            }));
            if (count($store['history']) != $n) {
                $this->RecalcDays($store, $serial);
                $changed = true;
            }
            return $changed;
        });
    }

    /** Eintrag beruht nur auf LOWBAT, ohne passenden Spannungsanstieg */
    private function IsUnproven(array $h): bool
    {
        return $h['source'] == self::SRC_LOWBAT
            && ($h['before'] === null || $h['after'] === null || $h['after'] - $h['before'] < $this->ReadPropertyFloat('JumpThreshold') - 0.0001);
    }

    /** Vorgemerkte Wechsel pruefen: bleibt LOWBAT lange genug weg, wird der Wechsel eingetragen (Timer) */
    private function CheckPending(): void
    {
        $devices = $this->Devices();
        foreach ($devices as $serial => $d) {
            if (IPS_VariableExists($d['lowbatVar']) && GetValue($d['lowbatVar'])) {
                $this->LowbatReturned((string) $serial);
            }
        }
        if ($this->ReadPropertyBoolean('ManualOnly')) {
            if (count($this->LoadStore()['pending']) > 0) {
                $this->WithStore(function (array &$store) {
                    $store['pending'] = [];
                    return true;
                });
            }
            return;
        }
        $wait = max(1, $this->ReadPropertyInteger('LowbatStableDays')) * 86400;
        $ccu = $this->ReadPropertyBoolean('LowbatFromCCU') ? $this->CcuLowbat() : null;
        foreach ($this->LoadStore()['pending'] as $serial => $p) {
            $serial = (string) $serial;
            if (time() - $p['ts'] < $wait) {
                continue;
            }
            if (isset($ccu[$serial])) {
                // CCU fuehrt die Servicemeldung noch: Wartezeit beginnt neu
                $this->SetPending($serial, $p['before']);
            } elseif (isset($devices[$serial]) && $devices[$serial]['voltageVar'] == 0) {
                $this->AddChange($serial, self::SRC_LOWBAT, null, null, (int) $p['ts']);
            } else {
                // Geraet mit Spannungswert, aber kein Anstieg: kein Wechsel
                $this->WithStore(function (array &$store) use ($serial) {
                    unset($store['pending'][$serial]);
                    return true;
                });
            }
        }
    }

    /** Einmalig nach dem Update: Fehlerkennungen frueherer Versionen aus der Historie entfernen */
    private function CleanFalseChanges(): void
    {
        $removed = 0;
        $this->WithStore(function (array &$store) use (&$removed) {
            if (!empty($store['cleaned119'])) {
                return false;
            }
            $store['cleaned119'] = true;
            $hist = $store['history'];
            $keep = array_values(array_filter($hist, function ($h) use ($hist) {
                if (!$this->IsUnproven($h)) {
                    return true;
                }
                if ($h['before'] !== null && $h['after'] !== null) {
                    return false; // Spannung ist nicht gestiegen
                }
                foreach ($hist as $o) {
                    if ($o['id'] != $h['id'] && $o['serial'] == $h['serial'] && abs($o['ts'] - $h['ts']) < self::MIN_LIFE_DAYS * 86400) {
                        return false; // mehrere "Wechsel" in kurzer Zeit: LOWBAT-Flattern
                    }
                }
                return true;
            }));
            $removed = count($hist) - count($keep);
            if ($removed > 0) {
                @copy($this->StorePath(), $this->StorePath() . '.vor-1.19.bak');
                $store['history'] = $keep;
                foreach (array_unique(array_column($hist, 'serial')) as $serial) {
                    $this->RecalcDays($store, (string) $serial);
                }
            }
            return true;
        });
        if ($removed > 0) {
            $this->LogMessage('Batteriewechsel-Historie bereinigt: ' . $removed . ' falsch erkannte Wechsel entfernt', KL_NOTIFY);
        }
    }

    /** Hoechste Spannung der letzten 24 Stunden, sonst der letzte bekannte Wert */
    private function ReferenceVoltage(string $serial): ?float
    {
        $peaks = array_filter($this->LoadStore()['peaks'][$serial] ?? [], function ($hour) {
            return $hour > intdiv(time(), 3600) - 24;
        }, ARRAY_FILTER_USE_KEY);
        $last = $this->LastVoltage($serial);
        if ($last !== null) {
            $peaks[] = $last;
        }
        return count($peaks) > 0 ? (float) max($peaks) : null;
    }

    private function RecentChange(string $serial, int $seconds): bool
    {
        foreach ($this->LoadStore()['history'] as $h) {
            if ($h['serial'] == $serial && time() - $h['ts'] < $seconds) {
                return true;
            }
        }
        return false;
    }

    private function RememberVoltage(string $serial, float $v): void
    {
        $this->WithStore(function (array &$store) use ($serial, $v) {
            // der bisherige Wert galt bis jetzt und zaehlt deshalb zum Hoechstwert dazu
            $prev = (float) ($store['voltage'][$serial] ?? 0);
            $store['voltage'][$serial] = $v;
            // Hoechstwert je Stunde, 24 Stunden
            $hour = intdiv(time(), 3600);
            $peaks = array_filter($store['peaks'][$serial] ?? [], function ($h) use ($hour) {
                return $h > $hour - 24;
            }, ARRAY_FILTER_USE_KEY);
            $peaks[$hour] = max($peaks[$hour] ?? 0, $prev, $v);
            $store['peaks'][$serial] = $peaks;
            return true;
        });
    }

    /** Nach Button/LOWBAT: erste neue Spannung innerhalb von 2 Tagen als "nachher" eintragen */
    private function FillAfterVoltage(string $serial, float $v): bool
    {
        $changed = false;
        $this->WithStore(function (array &$store) use ($serial, $v, &$changed) {
            foreach ($store['history'] as &$h) {
                if ($h['serial'] == $serial && $h['after'] === null && time() - $h['ts'] < 2 * 86400) {
                    $h['after'] = $v;
                    $changed = true;
                }
            }
            return $changed;
        });
        return $changed;
    }

    private function LastVoltage(string $serial): ?float
    {
        $store = $this->LoadStore();
        $v = (float) ($store['voltage'][$serial] ?? 0);
        return $v > 0 ? $v : null;
    }

    // ---------------------------------------------------------------------
    // Geraeteerkennung
    // ---------------------------------------------------------------------

    private function Devices(): array
    {
        $d = json_decode($this->GetBuffer('Devices'), true);
        if (!is_array($d)) {
            $d = $this->DiscoverDevices();
            $this->SetBuffer('Devices', json_encode($d));
        }
        return $d;
    }

    /** Seriennummer -> Instanz, Name, Variablen fuer Spannung und LOWBAT */
    private function DiscoverDevices(): array
    {
        $types = json_decode($this->ReadAttributeString('DeviceTypes'), true) ?: [];
        $devices = [];
        foreach (IPS_GetInstanceListByModuleID(self::HM_DEVICE) as $iid) {
            $address = (string) @IPS_GetProperty($iid, 'Address');
            if ($address == '') {
                continue;
            }
            $p = strpos($address, ':');
            $serial = $p === false ? $address : substr($address, 0, $p);
            $channel = $p === false ? 0 : (int) substr($address, $p + 1);
            if (!isset($devices[$serial])) {
                $devices[$serial] = [
                    'serial' => $serial, 'instance' => $iid, 'ch' => $channel, 'label' => $this->ObjectLabel($iid),
                    'protocol' => ((int) @IPS_GetProperty($iid, 'Protocol')) == 2 ? 'HmIP' : 'BidCos',
                    'type' => $types[$serial] ?? '', 'voltageVar' => 0, 'lowbatVar' => 0
                ];
            }
            // Hauptkanal (1) bzw. niedrigster Kanal > 0 als Name
            if ($devices[$serial]['ch'] == 0 || ($channel != 0 && $channel < $devices[$serial]['ch'])) {
                $devices[$serial]['instance'] = $iid;
                $devices[$serial]['ch'] = $channel;
                $devices[$serial]['label'] = $this->ObjectLabel($iid);
            }
            foreach (IPS_GetChildrenIDs($iid) as $vid) {
                if (!IPS_VariableExists($vid)) {
                    continue;
                }
                $ident = strtoupper(IPS_GetObject($vid)['ObjectIdent']);
                if ($ident == 'OPERATING_VOLTAGE' || $ident == 'BATTERY_STATE') {
                    $devices[$serial]['voltageVar'] = $vid;
                } elseif ($ident == 'LOWBAT' || $ident == 'LOW_BAT') {
                    $devices[$serial]['lowbatVar'] = $vid;
                }
            }
        }
        // Nur Geraete mit Batterie: LOWBAT vorhanden und kein bekanntes Netzgeraet
        // (manche BidCos-Aktoren wie HM-LC-Sw haben LOWBAT im Wartungskanal, obwohl sie keine Batterie haben)
        $devices = array_filter($devices, function ($d) {
            return $d['lowbatVar'] > 0 && !$this->IsMainsType($d['type'], $d['label']);
        });
        ksort($devices);
        return $devices;
    }

    // Netzbetriebene Geraete (Praefixe der Geraetetypen)
    private const MAINS_PREFIXES = [
        'HM-LC-', 'HM-ES-', 'HM-MOD-', 'HM-RCV-', 'HM-CFG-', 'HM-Sys-', 'HM-LGW', 'HM-OU-', 'HM-Dis-EP', 'HM-Sen-LI-O', 'HM-WDS100',
        'HMW-', 'HmIPW-', 'HmIP-BSM', 'HmIP-BSL', 'HmIP-FSM', 'HmIP-FSI', 'HmIP-PS', 'HmIP-BROLL', 'HmIP-FROLL', 'HmIP-BBL', 'HmIP-FBL',
        'HmIP-BDT', 'HmIP-PDT', 'HmIP-FDT', 'HmIP-DRSI', 'HmIP-DRDI', 'HmIP-DRBLI', 'HmIP-DRS', 'HmIP-HAP', 'HmIP-MIO16', 'HmIP-WHS2',
        'HmIP-MOD-OC8', 'HmIP-MP3P', 'HmIP-BWTH', 'HmIP-WGC', 'HmIP-USBSM', 'HmIP-FAL', 'HmIP-WUA', 'HmIP-DLD', 'HmIP-CCU', 'HmIP-RCV', 'RPI-RF-MOD', 'CCU'
    ];

    private function IsMainsType(string $type, string $label): bool
    {
        $candidates = [$type];
        if (preg_match('/\b(HM[\w-]+|HmIP[\w-]+)/i', $label, $m)) {
            $candidates[] = $m[1];
        }
        foreach ($candidates as $c) {
            if ($c == '') {
                continue;
            }
            foreach (self::MAINS_PREFIXES as $p) {
                if (stripos($c, $p) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Geraet dauerhaft ausblenden (Seriennummer) */
    public function ExcludeDevice(string $Serial)
    {
        $this->WithStore(function (array &$store) use ($Serial) {
            $store['excluded'][$Serial] = true;
            return true;
        });
        $this->Render();
    }

    /** Ausgeblendetes Geraet wieder anzeigen */
    public function IncludeDevice(string $Serial)
    {
        $this->WithStore(function (array &$store) use ($Serial) {
            unset($store['excluded'][$Serial]);
            return true;
        });
        $this->Render();
    }

    /** Geraetetypen per ReGa-Skript von der CCU lesen (HssType) */
    private function LoadDeviceTypes(): void
    {
        $types = json_decode($this->ReadAttributeString('DeviceTypes'), true) ?: [];
        foreach (IPS_GetInstanceListByModuleID(self::HM_SOCKET) as $sid) {
            $host = (string) @IPS_GetProperty($sid, 'Host');
            if ($host == '') {
                continue;
            }
            $script = 'string id; foreach(id, dom.GetObject(ID_DEVICES).EnumUsedIDs()) { var d = dom.GetObject(id); WriteLine(d.Address() # "\t" # d.HssType()); }';
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: text/plain', 'content' => $script, 'timeout' => 10]]);
            $res = @file_get_contents('http://' . $host . ':8181/tclrega.exe', false, $ctx);
            if ($res === false) {
                $this->SendDebug('Gerätetypen', 'ReGa auf ' . $host . ':8181 nicht erreichbar, versuche XML-RPC', 0);
                $this->LoadTypesXmlRpc($host, $types);
                continue;
            }
            $res = substr($res, 0, (int) strpos($res . '<xml>', '<xml>'));
            foreach (preg_split('/\r?\n/', $res) as $line) {
                $parts = explode("\t", trim($line));
                if (count($parts) == 2 && $parts[0] != '') {
                    $types[$parts[0]] = $parts[1];
                }
            }
        }
        $this->WriteAttributeString('DeviceTypes', json_encode($types));
    }

    /** Fallback: listDevices per XML-RPC (BidCos-RF 2001, HmIP 2010, BidCos-Wired 2000) */
    private function LoadTypesXmlRpc(string $host, array &$types): void
    {
        $body = '<?xml version="1.0"?><methodCall><methodName>listDevices</methodName><params></params></methodCall>';
        foreach ([2001, 2010, 2000] as $port) {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: text/xml', 'content' => $body, 'timeout' => 10]]);
            $res = @file_get_contents('http://' . $host . ':' . $port . '/', false, $ctx);
            if ($res === false) {
                continue;
            }
            preg_match_all('#<struct>(.*?)</struct>#s', $res, $structs);
            foreach ($structs[1] as $st) {
                if (preg_match('#<name>ADDRESS</name>\s*<value>(?:<string>)?([^<]+)#', $st, $a) && preg_match('#<name>TYPE</name>\s*<value>(?:<string>)?([^<]+)#', $st, $t)) {
                    if (strpos($a[1], ':') === false) {
                        $types[trim($a[1])] = trim($t[1]);
                    }
                }
            }
        }
    }

    /** Eingebaute Batterietabelle (libs/batteries.json, ergaenzt durch BATTERY_TABLE) */
    private function BatteryTable(): array
    {
        static $table = null;
        if ($table === null) {
            $table = json_decode((string) @file_get_contents(__DIR__ . '/../libs/batteries.json'), true) ?: [];
            $table = array_change_key_case(self::BATTERY_TABLE + $table, CASE_UPPER);
        }
        return $table;
    }

    /** Batterie automatisch: Tabelle nach Geraetetyp, sonst Typ im Instanznamen suchen */
    private function AutoBattery(string $type, string $label): string
    {
        $table = $this->BatteryTable();
        if ($type != '' && isset($table[strtoupper($type)])) {
            return $table[strtoupper($type)];
        }
        if (preg_match('/\b(HM[\w-]+|HmIP[\w-]+|ELV-SH[\w-]+)/i', $label, $m) && isset($table[strtoupper($m[1])])) {
            return $table[strtoupper($m[1])];
        }
        return '';
    }

    private const BATTERY_OPTIONS = ['1× AA', '2× AA', '3× AA', '4× AA', '1× AAA', '2× AAA', '3× AAA', '1× CR2032', '2× CR2032', '1× CR2016', '2× CR2016', '1× CR2450', '1× CR123A', '2× LR44', '1× 9V', 'fest verbaut'];

    private function BatteryOptions(bool $withEmpty): array
    {
        $o = $withEmpty ? [['caption' => '– bitte wählen –', 'value' => '']] : [];
        foreach (self::BATTERY_OPTIONS as $b) {
            $o[] = ['caption' => $b, 'value' => $b];
        }
        return $o;
    }

    /** Fehlende Geraete als leere Zeilen in "Fehlende Batterietypen nachtragen" eintragen */
    private function PrefillMissing(array $devices): void
    {
        $over = json_decode($this->ReadPropertyString('BatteryOverrides'), true) ?: [];
        $keys = array_map(function ($o) {
            return strtoupper(trim((string) $o['Key']));
        }, $over);
        // jedes Geraet nur einmal vorschlagen: was du geloescht hast, kommt nicht wieder
        // leere Vorschlags-Zeilen von Geraeten entfernen, die keine Batteriegeraete (mehr) sind, z. B. HM-LC-Sw1-FM
        $before = count($over);
        $over = array_values(array_filter($over, function ($o) use ($devices) {
            $key = trim((string) $o['Key']);
            return trim((string) $o['Battery']) != '' || isset($devices[$key]) || !preg_match('/^[A-Za-z0-9]{8,}$/', $key);
        }));
        // fehlende Bezeichnung automatisch aus der Homematic-Instanz fuellen
        foreach ($over as &$o) {
            $key = trim((string) $o['Key']);
            if (trim((string) ($o['Device'] ?? '')) == '' && isset($devices[$key])) {
                $o['Device'] = $devices[$key]['label'] . ($devices[$key]['type'] != '' ? ' · ' . $devices[$key]['type'] : '');
                $before = -1;
            }
        }
        unset($o);
        if (count($over) != $before) {
            IPS_RunScriptText('IPS_SetProperty(' . $this->InstanceID . ', "BatteryOverrides", ' . var_export(json_encode($over), true) . '); IPS_ApplyChanges(' . $this->InstanceID . ');');
            return;
        }
        $done = json_decode($this->ReadAttributeString('Prefilled'), true) ?: [];
        if (count($done) == 0 && count($over) > 0) {
            // Update von 1.7.3: nichts erneut vorschlagen, was schon einmal vorgeschlagen wurde
            $this->WriteAttributeString('Prefilled', json_encode(array_keys($devices)));
            return;
        }
        $excluded = $this->LoadStore()['excluded'];
        $added = false;
        foreach ($devices as $serial => $d) {
            if (in_array($serial, $done) || isset($excluded[$serial])) {
                continue;
            }
            $done[] = $serial;
            if ($this->BatteryFor($serial, $d['type']) == '' && !in_array(strtoupper($serial), $keys)) {
                $over[] = ['Key' => $serial, 'Device' => $d['label'] . ($d['type'] != '' ? ' · ' . $d['type'] : ''), 'Battery' => ''];
                $added = true;
            }
        }
        $this->WriteAttributeString('Prefilled', json_encode($done));
        if ($added) {
            // asynchron, damit ApplyChanges nicht verschachtelt aufgerufen wird
            IPS_RunScriptText('IPS_SetProperty(' . $this->InstanceID . ', "BatteryOverrides", ' . var_export(json_encode($over), true) . '); IPS_ApplyChanges(' . $this->InstanceID . ');');
        }
    }

    private function BatteryFor(string $serial, string $type): string
    {
        $over = json_decode($this->ReadPropertyString('BatteryOverrides'), true) ?: [];
        foreach ($over as $o) {
            if (trim((string) $o['Battery']) == '') {
                continue;
            }
            if (strcasecmp(trim((string) $o['Key']), $serial) == 0) {
                return (string) $o['Battery'];
            }
        }
        foreach ($over as $o) {
            if (trim((string) $o['Battery']) != '' && $type != '' && strcasecmp(trim((string) $o['Key']), $type) == 0) {
                return (string) $o['Battery'];
            }
        }
        $devices = json_decode($this->GetBuffer('Devices'), true) ?: [];
        return $this->AutoBattery($type, (string) ($devices[$serial]['label'] ?? ''));
    }

    // ---------------------------------------------------------------------
    // Zustand, Trend, Prognose
    // ---------------------------------------------------------------------

    private function BuildRows(): array
    {
        $store = $this->LoadStore();
        $rows = [];
        $autoLimits = json_decode($this->ReadAttributeString('LowbatLimits'), true) ?: [];
        $manualLimits = json_decode($this->ReadPropertyString('ManualLimits'), true) ?: [];
        $ccu = $this->ReadPropertyBoolean('LowbatFromCCU') ? $this->CcuLowbat() : null;
        foreach ($this->Devices() as $serial => $d) {
            $limit = $this->LowbatLimit((string) $serial, $autoLimits, $manualLimits);
            if (isset($store['excluded'][$serial])) {
                continue;
            }
            $varLow = $d['lowbatVar'] > 0 && IPS_VariableExists($d['lowbatVar']) && (bool) GetValue($d['lowbatVar']);
            // Massgeblich ist die Servicemeldung der CCU; die Symcon-Variable kann veraltet sein
            // oder nur kurz auf "schwach" stehen. Ist die CCU nicht lesbar, gilt die Variable.
            $low = $ccu !== null ? isset($ccu[$serial]) : $varLow;
            if ($varLow != $low) {
                $this->SendDebug('LOWBAT', $serial . ' ' . $d['label'] . ': Symcon-Variable ' . ($varLow ? 'schwach' : 'OK') . ', CCU ' . ($low ? 'schwach' : 'keine Servicemeldung'), 0);
            }
            $v = ($d['voltageVar'] > 0 && IPS_VariableExists($d['voltageVar'])) ? (float) GetValue($d['voltageVar']) : null;
            if ($v !== null && $v <= 0) {
                $v = null;
            }
            $battery = $this->BatteryFor($serial, $d['type']);
            $cells = $this->Cells($battery, $v, $store['voltage'][$serial] ?? null);
            // leer = LOWBAT-Schwelle des Geraets, ohne Schwelle 1,1 V je Zelle
            $empty = $limit[0] ?? $cells * self::CELL_EMPTY;
            $full = max($cells * self::CELL_FULL, $empty + 0.1);
            $pct = $v !== null ? max(0, min(1, ($v - $empty) / ($full - $empty))) : null;

            $state = 'ok';
            if ($low || ($ccu === null && $v !== null && $v <= $empty + 0.0001)) {
                $state = 'low';
            } elseif ($v !== null && $v <= $empty + $this->ReadPropertyFloat('WatchMargin') + 0.0001) {
                $state = 'watch';
            }

            // Historie dieses Geraets
            $changes = array_values(array_filter($store['history'], function ($h) use ($serial) {
                return $h['serial'] == $serial;
            }));
            usort($changes, function ($a, $b) {
                return $a['ts'] <=> $b['ts'];
            });
            $last = end($changes) ?: null;
            $lives = array_values(array_filter(array_map(function ($h) {
                return $h['days'];
            }, $changes), function ($x) {
                return $x !== null && $x > 7;
            }));

            $trend = $d['voltageVar'] > 0 ? $this->Trend($d['voltageVar'], $last ? (int) $last['ts'] : 0) : null;
            $rows[] = [
                'serial'   => $serial,
                'oid'      => $d['instance'],
                'label'    => $d['label'],
                'type'     => $d['type'],
                'protocol' => $d['protocol'],
                'battery'  => $battery,
                'voltage'  => $v,
                'limit'    => $limit[0] ?? null,
                'limitManual' => $limit[1] ?? false,
                'pct'      => $pct,
                'state'    => $state,
                'lowbat'   => $low,
                'trend'    => $trend['delta'] ?? null,
                'last'     => $last ? $last['ts'] : null,
                'lastLife' => $last && $last['days'] !== null ? (int) $last['days'] : null,
                'avgLife'  => count($lives) > 0 ? (int) round(array_sum($lives) / count($lives)) : null,
                'nLives'   => count($lives),
                'forecast' => $this->Forecast($low, $v, $empty, $trend, $last, $lives, $fcDays),
                'fcDays'   => $fcDays,
                'avgDays'  => count($lives) > 0 ? array_sum($lives) / count($lives) : null
            ];
        }
        $order = ['low' => 0, 'watch' => 1, 'ok' => 2];
        usort($rows, function ($a, $b) use ($order) {
            return [$order[$a['state']], $a['pct'] ?? 1] <=> [$order[$b['state']], $b['pct'] ?? 1];
        });
        return $rows;
    }

    /**
     * Seriennummern mit LOWBAT-Servicemeldung der CCU (Schluessel = Seriennummer).
     * null = CCU nicht lesbar (kein Socket oder Abfrage fehlgeschlagen). Zwischengespeichert fuer 50 s.
     */
    private function CcuLowbat(bool $fresh = false): ?array
    {
        $cache = json_decode($this->GetBuffer('CcuLowbat'), true);
        if (!$fresh && is_array($cache) && array_key_exists('set', $cache) && time() - (int) ($cache['ts'] ?? 0) < 50) {
            return $cache['set'];
        }
        $set = [];
        $sockets = array_values(array_filter(IPS_GetInstanceListByModuleID(self::HM_SOCKET), function ($sid) {
            return IPS_GetInstance($sid)['InstanceStatus'] == 102;
        }));
        if (count($sockets) == 0) {
            $set = null;
        }
        foreach ($sockets as $sid) {
            $msgs = @HM_ReadServiceMessages($sid);
            if (!is_array($msgs)) {
                $this->SendDebug('LOWBAT', 'Servicemeldungen von Socket ' . $sid . ' nicht lesbar, LOWBAT-Variablen werden verwendet', 0);
                $set = null;
                break;
            }
            foreach ($msgs as $m) {
                $code = strtoupper(trim((string) ($m['Message'] ?? '')));
                $val = $m['Value'] ?? true;
                $active = is_bool($val) ? $val : (is_numeric($val) ? (float) $val != 0 : ($val !== '' && $val !== null && strtolower((string) $val) !== 'false'));
                if (($code == 'LOWBAT' || $code == 'LOW_BAT') && $active) {
                    $address = (string) ($m['Address'] ?? '');
                    $p = strpos($address, ':');
                    $set[$p === false ? $address : substr($address, 0, $p)] = true;
                }
            }
        }
        if (is_array($set)) {
            ksort($set);
        }
        $this->SetBuffer('CcuLowbat', json_encode(['ts' => time(), 'set' => $set]));
        return $set;
    }

    /** Anzahl Zellen: aus "2× AA", sonst aus der hoechsten bekannten Spannung geschaetzt */
    private function Cells(string $battery, ?float $v, $lastV): int
    {
        if (preg_match('/(\d+)\s*×/u', $battery, $m)) {
            return max(1, (int) $m[1]);
        }
        $max = max((float) $v, (float) $lastV);
        return $max > 0 ? max(1, (int) round($max / 1.45)) : 2;
    }

    /** Spannungstrend aus dem Archiv: Aenderung im Zeitraum und Steigung pro Tag */
    private function Trend(int $vid, int $since): ?array
    {
        $cache = json_decode($this->GetBuffer('Trend'), true) ?: [];
        $key = $vid . '_' . $since;
        if (isset($cache[$key])) {
            return $cache[$key] ?: null;
        }
        $result = null;
        $archive = $this->ArchiveID();
        if ($archive > 0 && @AC_GetLoggingStatus($archive, $vid)) {
            $days = max(7, $this->ReadPropertyInteger('TrendDays'));
            // nur Werte seit dem letzten Wechsel (alte Batterie nicht mitrechnen)
            $values = @AC_GetLoggedValues($archive, $vid, max(time() - $days * 86400, $since + 3600), time(), 0);
            if (is_array($values) && count($values) >= 3) {
                // lineare Regression V(t)
                $n = count($values);
                $sx = $sy = $sxx = $sxy = 0.0;
                foreach ($values as $p) {
                    $x = ($p['TimeStamp'] - time()) / 86400;
                    $y = (float) $p['Value'];
                    $sx += $x;
                    $sy += $y;
                    $sxx += $x * $x;
                    $sxy += $x * $y;
                }
                $den = $n * $sxx - $sx * $sx;
                $slope = $den != 0 ? ($n * $sxy - $sx * $sy) / $den : 0.0;
                $first = end($values);
                $lastV = reset($values);
                $result = ['delta' => round((float) $lastV['Value'] - (float) $first['Value'], 2), 'slope' => $slope];
            }
        }
        $cache[$key] = $result ?: false;
        $this->SetBuffer('Trend', json_encode($cache));
        return $result;
    }

    /** Grobe Restlaufzeit als Text */
    private function Forecast(bool $low, ?float $v, float $empty, ?array $trend, ?array $last, array $lives, ?float &$days = null): string
    {
        $days = null;
        if ($low) {
            $days = 0;
            return 'jetzt wechseln';
        }
        $estimates = [];
        // a) Spannungstrend
        if ($v !== null && $trend !== null && $trend['slope'] < -0.0005) {
            $estimates[] = max(0, ($v - $empty) / -$trend['slope']);
        }
        // b) bisherige Laufzeiten dieses Geraets
        if ($last !== null && count($lives) > 0) {
            $avg = array_sum($lives) / count($lives);
            $estimates[] = max(0, $avg - (time() - $last['ts']) / 86400);
        }
        if (count($estimates) == 0) {
            if ($v !== null && $trend !== null) {
                return 'über 12 Monate';
            }
            return 'noch keine Daten';
        }
        $lo = min($estimates);
        $hi = max($estimates);
        $days = ($lo + $hi) / 2;
        if (count($estimates) == 1) {
            $lo *= 0.75;
            $hi *= 1.25;
        }
        if ($hi < 14) {
            return '< 2 Wochen';
        }
        if ($hi < 60) {
            return 'ca. ' . max(1, (int) round($lo / 7)) . '–' . max(2, (int) round($hi / 7)) . ' Wochen';
        }
        $a = max(1, (int) round($lo / 30));
        $b = max($a + 1, (int) round($hi / 30));
        return 'ca. ' . $a . '–' . $b . ' Monate';
    }

    // ---------------------------------------------------------------------
    // Ausgabe
    // ---------------------------------------------------------------------

    /** Stand fuer den Tagesbericht neu ablegen (auch per IPS_RequestAction($id, 'WriteState', 0)) */
    public function WriteState()
    {
        $this->Render();
    }

    private function Render(): void
    {
        $rows = $this->BuildRows();
        $count = ['low' => 0, 'watch' => 0, 'ok' => 0];
        foreach ($rows as $r) {
            $count[$r['state']]++;
        }
        $this->SetValue('CountLow', $count['low']);
        $this->SetValue('CountWatch', $count['watch']);
        $this->SetValue('CountOK', $count['ok']);
        Meldezentrale_WriteSummary($this->InstanceID, 'batteries', ['rows' => $rows, 'counts' => $count]);
        $this->WriteList('ListVariableID', 'BatteryList', $this->HtmlBatteryList($rows, $count));
        $this->WriteList('HistoryVariableID', 'BatteryHistory', $this->HtmlHistory());
        $this->WriteList('StatsVariableID', 'BatteryStats', $this->HtmlStatistics($rows, $count));
    }

    private function WriteList(string $attr, string $ident, string $html): void
    {
        $vid = $this->ReadAttributeInteger($attr);
        if ($this->ReadPropertyBoolean('UseServiceCategory') && !($vid > 0 && IPS_VariableExists($vid)) && IPS_GetKernelRunlevel() == KR_READY) {
            // Liste (oder Ordner) wurde im Objektbaum geloescht: neu anlegen
            $this->SetupStructure();
            $vid = $this->ReadAttributeInteger($attr);
        }
        if ($vid > 0 && IPS_VariableExists($vid)) {
            if (GetValue($vid) !== $html) {
                SetValueString($vid, $html);
            }
        } else {
            $this->SetValue($ident, $html);
        }
    }

    private const CSS_TD = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,.25);vertical-align:middle';
    private const CSS_BTN = 'display:inline-block;padding:2px 8px;border-radius:6px;border:1px solid rgba(128,128,128,.5);color:inherit;text-decoration:none;font-size:.9em;white-space:nowrap';
    private const CSS_TAG = 'font-size:.8em;padding:0 6px;border-radius:8px;border:1px solid rgba(128,128,128,.6);opacity:.85';

    private function HtmlBatteryList(array $rows, array $count): string
    {
        $colors = ['low' => '#e53935', 'watch' => '#f2b705', 'ok' => '#34a853'];
        $labels = ['low' => 'schwach', 'watch' => 'beobachten', 'ok' => 'OK'];
        $hook = $this->HookBase();
        $td = '<td style="' . self::CSS_TD . '">';
        $muted = '<span style="opacity:.55">';

        $sum = '<div style="display:flex;gap:8px;margin-bottom:8px">';
        foreach ([['low', 'schwach'], ['watch', 'beobachten'], ['ok', 'OK']] as [$k, $l]) {
            $sum .= '<div style="flex:1;padding:6px;border-radius:8px;text-align:center;background:' . $colors[$k] . '22"><b style="display:block;font-size:1.4em;color:' . $colors[$k] . '">' . $count[$k] . '</b>' . $l . '</div>';
        }
        $sum .= '<div style="flex:1;padding:6px;border-radius:8px;text-align:center;background:#00a89622"><b style="display:block;font-size:1.4em;color:#00a896">' . count($rows) . '</b>Geräte gesamt</div></div>';
        if (!$this->ReadPropertyBoolean('ShowListSummary')) {
            $sum = '';
        }

        // Wechsel je Geraet fuer das Popup
        $byDevice = [];
        $histCount = [];
        $hist = $this->LoadStore()['history'];
        usort($hist, function ($a, $b) {
            return $b['ts'] <=> $a['ts'];
        });
        foreach ($hist as $h) {
            $histCount[$h['serial']] = ($histCount[$h['serial']] ?? 0) + 1;
            $byDevice[$h['serial']][] = [
                'id' => $h['id'],
                't' => $h['ts'],
                'g' => $h['days'] === null ? -1 : (int) $h['days'],
                'd' => date('d.m.Y H:i', $h['ts']),
                'v' => ($h['before'] === null && $h['after'] === null) ? '– (nur LOWBAT)' : $this->FmtV($h['before']) . ' → ' . $this->FmtV($h['after']),
                'l' => $h['days'] === null ? 'erster erfasster Wechsel' : $this->Duration((int) $h['days']) . ' (' . date('d.m.Y', $h['ts'] - $h['days'] * 86400) . ' – ' . date('d.m.Y', $h['ts']) . ')',
                's' => $h['source']
            ];
        }
        $names = [];
        foreach ($rows as $r) {
            $names[$r['serial']] = $r['label'] . ' · ' . $r['serial'];
        }
        $html = '';
        foreach ($rows as $r) {
            $c = $colors[$r['state']];
            if ($r['voltage'] !== null) {
                $volt = number_format($r['voltage'], 2, ',', '') . ' V'
                    . '<span style="display:inline-block;width:56px;height:7px;border-radius:4px;background:rgba(128,128,128,.25);margin-left:6px;vertical-align:middle;overflow:hidden">'
                    . '<i style="display:block;height:100%;width:' . (int) round(($r['pct'] ?? 0) * 100) . '%;background:' . $c . '"></i></span>';
            } else {
                $volt = $muted . '– (nur LOWBAT)</span>';
            }
            $trend = $r['trend'] !== null ? ($r['trend'] > 0 ? '+' : '') . number_format($r['trend'], 2, ',', '') . ' V' : $muted . '–</span>';
            $last = $r['last'] ? date('d.m.Y', $r['last']) : $muted . 'unbekannt</span>';
            if ($r['lastLife'] !== null) {
                $life = 'zuletzt ' . $this->Duration($r['lastLife']);
                if ($r['nLives'] > 1) {
                    $life .= '<br>' . $muted . 'Ø ' . $this->Duration($r['avgLife']) . ' (' . $r['nLives'] . ' Wechsel)</span>';
                }
            } else {
                $life = $muted . 'noch kein Wert</span>';
            }
            $fc = $r['forecast'];
            if ($r['state'] == 'low' || $fc == '< 2 Wochen') {
                $fc = '<b style="color:#e53935">' . $fc . '</b>';
            } elseif ($fc == 'noch keine Daten') {
                $fc = $muted . $fc . '</span>';
            }
            $type = htmlspecialchars($r['type'] ?: '?') . ' <span style="' . self::CSS_TAG . '">' . $r['protocol'] . '</span>';
            $tdS = function ($v) {
                return '<td style="' . self::CSS_TD . '" data-s="' . htmlspecialchars((string) $v) . '">';
            };
            $html .= '<tr>'
                . $tdS(['low' => 0, 'watch' => 1, 'ok' => 2][$r['state']]) . '<span style="display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;background:' . $c . '"></span>' . $labels[$r['state']] . '</td>'
                . $td . htmlspecialchars($r['label']) . '</td>'
                . $td . $r['oid'] . '</td>'
                . '<td style="' . self::CSS_TD . ';font-family:monospace">' . htmlspecialchars($r['serial']) . '</td>'
                . $td . $type . '</td>'
                . $td . ($r['battery'] != '' ? htmlspecialchars($r['battery']) : $this->BatterySelect($r['serial'])) . '</td>'
                . '<td style="' . self::CSS_TD . ';white-space:nowrap" data-s="' . ($r['voltage'] ?? '') . '">' . $volt . '</td>'
                . $tdS($r['limit'] ?? '') . ($r['limit'] !== null
                    ? '<span style="white-space:nowrap" title="' . ($r['limitManual'] ? 'von Hand eingetragen' : 'Einstellung des Geräts, von der CCU gelesen') . '">' . $this->FmtV($r['limit']) . '</span>'
                    : $muted . '–</span>') . '</td>'
                . $tdS($r['trend'] ?? '') . $trend . '</td>'
                . $tdS($r['last'] ?: '') . $last . '</td>'
                . $tdS($r['lastLife'] ?? '') . $life . '</td>'
                . $tdS($r['state'] == 'low' ? 0 : ($r['fcDays'] ?? '')) . $fc . '</td>'
                . $td . ($r['last'] !== null && time() - $r['last'] < self::BUTTON_LOCK
                    ? '<span style="opacity:.6;font-size:.9em;white-space:nowrap" title="Rückgängig: in der Historie löschen">✓ ' . date('d.m. H:i', $r['last']) . ' eingetragen</span> '
                    : '<a href="' . $hook . 'a=changed&serial=' . urlencode($r['serial']) . '" onclick="return mzb(this,\'Gewechselt\')" style="' . self::CSS_BTN . '">Gewechselt</a> ')
                . '<a href="#" onclick="return mzbHist' . $this->InstanceID . '(\'' . htmlspecialchars($r['serial'], ENT_QUOTES) . '\')" style="' . self::CSS_BTN . '">Historie (' . ($histCount[$r['serial']] ?? 0) . ')</a> '
                . '<a href="' . $hook . 'a=exclude&serial=' . urlencode($r['serial']) . '" onclick="return mzb(this,\'Ausblenden\')" style="' . self::CSS_BTN . '" title="Gerät aus der Batterieliste entfernen">Ausblenden</a></td>'
                . '</tr>';
        }
        if ($html == '') {
            $html = '<tr><td colspan="13" style="' . self::CSS_TD . ';opacity:.6">Keine batteriebetriebenen Homematic-Geräte gefunden</td></tr>';
        }
        $th = '<tr style="text-align:left;opacity:.7"><th>Zustand</th><th>Gerät</th><th>ID</th><th>Seriennr.</th><th>Typ</th><th>Batterie</th><th>Spannung</th><th>LOWBAT ab</th><th>Trend</th><th>Letzter Wechsel</th><th>Gehalten</th><th>Restlaufzeit</th><th></th></tr>';
        return $this->Script() . $this->PopupScript($byDevice, $names)
            . '<div id="mzbListView' . $this->InstanceID . '">' . $sum . '<table class="mzsort" data-key="bat' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $html . '</table></div>'
            . Meldezentrale_SortScript();
    }

    /** "2× AA" -> [2, 'AA'], sonst null (fest verbaut, unbekannt) */
    private function ParseBattery(string $b): ?array
    {
        if (preg_match('/^(\d+)\s*×\s*(.+)$/u', trim($b), $m)) {
            return [(int) $m[1], trim($m[2])];
        }
        return null;
    }

    /** Batteriestatistik: Einkaufsliste, Bestand, Wechsel, Haltedauer, Zustand */
    private function HtmlStatistics(array $rows, array $count): string
    {
        $card = 'margin-bottom:14px;padding:10px 12px;border-radius:10px;background:rgba(128,128,128,.08)';
        $h = 'font-weight:600;margin-bottom:6px';
        $td = '<td style="' . self::CSS_TD . '">';
        $muted = '<span style="opacity:.55">';
        $out = '';

        // 5) Zustand jetzt
        $out .= '<div style="display:flex;gap:8px;margin-bottom:14px">';
        foreach ([['#e53935', $count['low'], 'schwach'], ['#f2b705', $count['watch'], 'beobachten'], ['#34a853', $count['ok'], 'OK'], ['#00a896', count($rows), 'Geräte gesamt']] as [$c, $n, $l]) {
            $out .= '<div style="flex:1;padding:6px;border-radius:8px;text-align:center;background:' . $c . '22"><b style="display:block;font-size:1.4em;color:' . $c . '">' . $n . '</b>' . $l . '</div>';
        }
        $out .= '</div>';

        // 1) Einkaufsliste naechste 3 Monate
        $shop = [];
        $shopDevices = [];
        $unknown = 0;
        foreach ($rows as $r) {
            $due = $r['state'] == 'low' || ($r['fcDays'] !== null && $r['fcDays'] <= 90);
            if (!$due) {
                continue;
            }
            $pb = $this->ParseBattery($r['battery']);
            if ($pb === null) {
                if ($r['battery'] != 'fest verbaut') {
                    $unknown++;
                }
                continue;
            }
            $shop[$pb[1]] = ($shop[$pb[1]] ?? 0) + $pb[0];
            $shopDevices[] = htmlspecialchars($r['label']) . ' (' . htmlspecialchars($r['battery']) . ', ' . htmlspecialchars($r['forecast']) . ')';
        }
        arsort($shop);
        $out .= '<div style="' . $card . '"><div style="' . $h . '">🛒 Einkaufsliste für die nächsten 3 Monate</div>';
        if (count($shop) == 0) {
            $out .= $muted . 'Nichts fällig.</span>';
        } else {
            $parts = [];
            foreach ($shop as $t => $n) {
                $parts[] = '<b style="font-size:1.15em">' . $n . '× ' . htmlspecialchars($t) . '</b>';
            }
            $out .= implode(' &nbsp;·&nbsp; ', $parts) . '<div style="margin-top:6px;font-size:.85em;opacity:.75">Für: ' . implode(', ', $shopDevices) . '</div>';
        }
        if ($unknown > 0) {
            $out .= '<div style="font-size:.85em;opacity:.75;margin-top:4px">' . $unknown . ' fällige(s) Gerät(e) ohne Batterietyp nicht mitgezählt.</div>';
        }
        $out .= '</div>';

        // 2) Bestand
        $stock = [];
        foreach ($rows as $r) {
            $pb = $this->ParseBattery($r['battery']);
            $key = $pb ? $pb[1] : ($r['battery'] != '' ? $r['battery'] : 'unbekannt');
            $stock[$key]['dev'] = ($stock[$key]['dev'] ?? 0) + 1;
            $stock[$key]['bat'] = ($stock[$key]['bat'] ?? 0) + ($pb ? $pb[0] : 0);
        }
        uasort($stock, function ($a, $b) {
            return $b['bat'] <=> $a['bat'];
        });

        // 3) Wechsel und Verbrauch
        $hist = $this->LoadStore()['history'];
        $devices = $this->Devices();
        $perMonth = [];
        $perYear = [];
        $use12 = [];
        foreach ($hist as &$hh) {
            // fehlenden Batterietyp im Eintrag mit dem heutigen Typ des Geraets ergaenzen
            if (($hh['battery'] ?? '') == '' && isset($devices[$hh['serial']])) {
                $hh['battery'] = $this->BatteryFor($hh['serial'], $devices[$hh['serial']]['type']);
            }
        }
        unset($hh);
        foreach ($hist as $hh) {
            $perMonth[date('Y-m', $hh['ts'])] = ($perMonth[date('Y-m', $hh['ts'])] ?? 0) + 1;
            $perYear[date('Y', $hh['ts'])] = ($perYear[date('Y', $hh['ts'])] ?? 0) + 1;
            if ($hh['ts'] >= strtotime('-12 months')) {
                $pb = $this->ParseBattery((string) $hh['battery']);
                if ($pb) {
                    $use12[$pb[1]] = ($use12[$pb[1]] ?? 0) + $pb[0];
                }
            }
        }
        $out .= '<div style="display:flex;gap:14px;flex-wrap:wrap">';
        $out .= '<div style="flex:1;min-width:260px;' . $card . '"><div style="' . $h . '">🔋 Bestand</div><table style="width:100%;border-collapse:collapse;font-size:.9em"><tr style="text-align:left;opacity:.7"><th>Typ</th><th>Geräte</th><th>Batterien</th><th>Verbrauch 12 Mon.</th></tr>';
        foreach ($stock as $t => $x) {
            $out .= '<tr>' . $td . htmlspecialchars($t) . '</td>' . $td . $x['dev'] . '</td>' . $td . ($x['bat'] ?: '–') . '</td>' . $td . ($use12[$t] ?? 0) . '</td></tr>';
        }
        $out .= '</table></div>';

        // Wechsel pro Monat (letzte 12) als Balken
        $max = max(1, max(array_values($perMonth) ?: [0]));
        $bars = '';
        for ($i = 11; $i >= 0; $i--) {
            $k = date('Y-m', strtotime('first day of -' . $i . ' months'));
            $n = $perMonth[$k] ?? 0;
            $bars .= '<div style="flex:1;text-align:center;font-size:.75em"><div style="height:60px;display:flex;align-items:flex-end;justify-content:center">'
                . '<div style="width:70%;height:' . max(2, (int) round($n / $max * 60)) . 'px;background:' . ($n ? '#00a896' : 'rgba(128,128,128,.3)') . ';border-radius:3px 3px 0 0" title="' . $n . '"></div></div>'
                . ($n ? '<b>' . $n . '</b>' : '&nbsp;') . '<br>' . date('m/y', strtotime($k . '-01')) . '</div>';
        }
        krsort($perYear);
        $years = [];
        foreach ($perYear as $y => $n) {
            $years[] = $y . ': <b>' . $n . '</b>';
        }
        $out .= '<div style="flex:1;min-width:320px;' . $card . '"><div style="' . $h . '">🔄 Wechsel pro Monat (letzte 12 Monate)</div><div style="display:flex;gap:2px">' . $bars . '</div>'
            . '<div style="margin-top:6px;font-size:.9em">Pro Jahr: ' . (count($years) ? implode(' &nbsp;·&nbsp; ', $years) : $muted . 'noch keine Wechsel</span>') . '</div></div>';
        $out .= '</div>';

        // 4) Haltedauer je Geraetetyp und kuerzeste Laufzeiten
        $byType = [];
        $perDevice = [];
        foreach ($hist as $hh) {
            if ($hh['days'] === null || $hh['days'] <= 7) {
                continue;
            }
            $type = $devices[$hh['serial']]['type'] ?? '';
            $type = $type != '' ? $type : ('(' . ($hh['battery'] ?: 'unbekannt') . ')');
            $byType[$type][] = $hh['days'];
            $perDevice[$hh['serial']]['days'][] = $hh['days'];
            $perDevice[$hh['serial']]['label'] = $hh['label'];
        }
        $out .= '<div style="display:flex;gap:14px;flex-wrap:wrap">';
        $out .= '<div style="flex:1;min-width:260px;' . $card . '"><div style="' . $h . '">⏱ Ø Haltedauer je Gerätetyp</div>';
        if (count($byType) == 0) {
            $out .= $muted . 'Noch keine Daten. Kommt ab dem zweiten erfassten Wechsel eines Geräts.</span>';
        } else {
            $avgs = [];
            foreach ($byType as $t => $l) {
                $avgs[$t] = [array_sum($l) / count($l), count($l)];
            }
            uasort($avgs, function ($a, $b) {
                return $a[0] <=> $b[0];
            });
            $out .= '<table style="width:100%;border-collapse:collapse;font-size:.9em"><tr style="text-align:left;opacity:.7"><th>Gerätetyp</th><th>Ø gehalten</th><th>Werte</th></tr>';
            foreach ($avgs as $t => [$a, $n]) {
                $out .= '<tr>' . $td . htmlspecialchars($t) . '</td>' . $td . $this->Duration((int) round($a)) . '</td>' . $td . $n . '</td></tr>';
            }
            $out .= '</table>';
        }
        $out .= '</div>';
        $out .= '<div style="flex:1;min-width:260px;' . $card . '"><div style="' . $h . '">⚠ Kürzeste Laufzeiten (Top 3)</div>';
        if (count($perDevice) == 0) {
            $out .= $muted . 'Noch keine Daten.</span>';
        } else {
            uasort($perDevice, function ($a, $b) {
                return array_sum($a['days']) / count($a['days']) <=> array_sum($b['days']) / count($b['days']);
            });
            $out .= '<table style="width:100%;border-collapse:collapse;font-size:.9em"><tr style="text-align:left;opacity:.7"><th>Gerät</th><th>Seriennr.</th><th>Ø gehalten</th></tr>';
            foreach (array_slice($perDevice, 0, 3, true) as $sn => $x) {
                $out .= '<tr>' . $td . htmlspecialchars($x['label']) . '</td><td style="' . self::CSS_TD . ';font-family:monospace">' . htmlspecialchars((string) $sn) . '</td>' . $td . $this->Duration((int) round(array_sum($x['days']) / count($x['days']))) . '</td></tr>';
            }
            $out .= '</table>';
        }
        $out .= '</div></div>';
        $out .= '<div style="font-size:.8em;opacity:.6">Stand: ' . date('d.m.Y H:i') . ' · Prognosen sind grobe Schätzungen.</div>';
        return $out;
    }

    private function FmtV($v): string
    {
        return $v === null ? '?' : number_format((float) $v, 2, ',', '') . ' V';
    }

    /** Historie eines Geraets: ersetzt die Liste an Ort und Stelle (kein Overlay, robust in jeder Visu) */
    private function PopupScript(array $byDevice, array $names): string
    {
        $i = $this->InstanceID;
        $data = json_encode(['h' => $byDevice, 'n' => $names], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<div id="mzbHistView' . $i . '" style="display:none">'
            . '<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">'
            . '<a href="#" onclick="return mzbBack' . $i . '()" style="' . self::CSS_BTN . '">← Zurück zur Batterieliste</a>'
            . '<b id="mzbHistT' . $i . '"></b></div>'
            . '<div id="mzbHistB' . $i . '"></div></div>'
            . '<script>var MZB' . $i . '=' . $data . ';'
            . 'function mzbE(s){var d=document.createElement("div");d.textContent=s;return d.innerHTML;}'
            . 'function mzbBack' . $i . '(){document.getElementById("mzbHistView' . $i . '").style.display="none";document.getElementById("mzbListView' . $i . '").style.display="block";return false;}'
            . 'function mzbHist' . $i . '(sn){var l=MZB' . $i . '.h[sn]||[];var td=\'<td style="' . self::CSS_TD . '">\';'
            . 'var tds=function(v){return \'<td style="' . self::CSS_TD . '" data-s="\'+v+\'">\';};'
            . 'var h=\'<table class="mzsort" data-key="dev' . $i . '" style="width:100%;border-collapse:collapse;font-size:.9em"><tr style="text-align:left;opacity:.7"><th>Datum</th><th>Spannung vorher → nachher</th><th>Gehalten</th><th>Erkannt durch</th><th></th></tr>\';'
            . 'for(var k=0;k<l.length;k++){h+="<tr>"+tds(l[k].t)+mzbE(l[k].d)+"</td>"+td+mzbE(l[k].v)+"</td>"+tds(l[k].g)+mzbE(l[k].l)+"</td>"+td+mzbE(l[k].s)+"</td>"'
            . '+td+\'<a href="' . $this->HookBase() . 'a=del&id=\'+l[k].id+\'" onclick="return mzb(this,\\\'Löschen\\\')" style="' . self::CSS_BTN . '">Löschen</a></td></tr>\';}'
            . 'if(!l.length){h+="<tr>"+td+"Noch keine Batteriewechsel erfasst</td></tr>";}'
            . 'document.getElementById("mzbHistT' . $i . '").textContent="Wechsel-Historie: "+(MZB' . $i . '.n[sn]||sn);'
            . 'document.getElementById("mzbHistB' . $i . '").innerHTML=h+"</table>";if(window.mzSortInit)mzSortInit();'
            . 'document.getElementById("mzbListView' . $i . '").style.display="none";'
            . 'document.getElementById("mzbHistView' . $i . '").style.display="block";return false;}</script>';
    }

    private function HtmlHistory(): string
    {
        $store = $this->LoadStore();
        $hist = $store['history'];
        $serialFilter = '';
        $devIdx = (int) @$this->GetValue('HistoryDevice');
        if ($devIdx > 0) {
            $keys = array_keys($this->Devices());
            $serialFilter = $keys[$devIdx - 1] ?? '';
        }
        $months = (int) @$this->GetValue('HistoryMonths');
        $hist = array_filter($hist, function ($h) use ($serialFilter, $months) {
            return ($serialFilter == '' || $h['serial'] == $serialFilter) && ($months == 0 || $h['ts'] >= strtotime('-' . $months . ' months'));
        });
        usort($hist, function ($a, $b) {
            return $b['ts'] <=> $a['ts'];
        });
        $td = '<td style="' . self::CSS_TD . '">';
        $muted = '<span style="opacity:.55">';
        $hook = $this->HookBase();
        $fmt = function ($v) {
            return $v === null ? '?' : number_format((float) $v, 2, ',', '') . ' V';
        };
        $html = '';
        foreach ($hist as $h) {
            $volt = ($h['before'] === null && $h['after'] === null) ? $muted . '– (nur LOWBAT)</span>' : $fmt($h['before']) . ' → ' . $fmt($h['after']);
            $days = $h['days'] === null
                ? $muted . 'erster erfasster Wechsel</span>'
                : '<b>' . $this->Duration((int) $h['days']) . '</b><br>' . $muted . date('d.m.Y', $h['ts'] - $h['days'] * 86400) . ' – ' . date('d.m.Y', $h['ts']) . '</span>';
            $html .= '<tr>'
                . '<td style="' . self::CSS_TD . ';white-space:nowrap" data-s="' . $h['ts'] . '">' . date('d.m.Y H:i', $h['ts']) . '</td>'
                . $td . htmlspecialchars($h['label']) . '</td>'
                . $td . $h['oid'] . '</td>'
                . '<td style="' . self::CSS_TD . ';font-family:monospace">' . htmlspecialchars($h['serial']) . '</td>'
                . $td . htmlspecialchars($h['battery'] ?: '?') . '</td>'
                . $td . $volt . '</td>'
                . '<td style="' . self::CSS_TD . '" data-s="' . ($h['days'] === null ? -1 : (int) $h['days']) . '">' . $days . '</td>'
                . $td . '<span style="' . self::CSS_TAG . '">' . htmlspecialchars($h['source']) . '</span></td>'
                . $td . '<a href="' . $hook . 'a=del&id=' . $h['id'] . '" onclick="return mzb(this,\'Löschen\')" style="' . self::CSS_BTN . '">Löschen</a></td>'
                . '</tr>';
        }
        if ($html == '') {
            $html = '<tr><td colspan="9" style="' . self::CSS_TD . ';opacity:.6">Noch keine Batteriewechsel erfasst</td></tr>';
        }
        $th = '<tr style="text-align:left;opacity:.7"><th>Datum</th><th>Gerät</th><th>ID</th><th>Seriennr.</th><th>Batterie</th><th>Spannung vorher → nachher</th><th>Gehalten</th><th>Erkannt durch</th><th></th></tr>';
        // vorgemerkte Wechsel nennen, damit ein echter Wechsel nicht vermisst wird
        $wait = '';
        $devices = $this->Devices();
        foreach ($store['pending'] as $serial => $p) {
            if (isset($devices[$serial]) && ($serialFilter == '' || $serialFilter == $serial)) {
                $wait .= ($wait == '' ? '' : ', ') . htmlspecialchars($devices[$serial]['label']) . ' (seit ' . date('d.m.Y H:i', $p['ts']) . ')';
            }
        }
        if ($wait != '') {
            $wait = '<div style="margin-bottom:8px;font-size:.85em;opacity:.75">LOWBAT verschwunden, Wechsel noch nicht bestätigt: ' . $wait . '. Wirklich gewechselt? Dann in der Batterieliste auf „Gewechselt“ klicken.</div>';
        }
        return $this->Script() . $wait . '<table class="mzsort" data-key="hist' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $html . '</table>' . Meldezentrale_SortScript();
    }

    /** Auswahlfeld fuer fehlenden Batterietyp direkt in der Liste */
    private function BatterySelect(string $serial): string
    {
        $h = '<select onchange="if(this.value){var i=new Image();i.src=\'' . $this->HookBase() . 'a=setbat&serial=' . urlencode($serial) . '&bat=\'+encodeURIComponent(this.value)+\'&t=\'+Date.now();this.disabled=true;}" '
            . 'style="font:inherit;padding:1px 4px;border-radius:6px;border:1px solid #f2b705"><option value="">? wählen</option>';
        foreach (self::BATTERY_OPTIONS as $b) {
            $h .= '<option>' . htmlspecialchars($b) . '</option>';
        }
        return $h . '</select>';
    }

    /** Batterietyp setzen (Visu oder Skript) */
    public function SetBattery(string $Serial, string $Battery)
    {
        // landet in "Fehlende Batterietypen nachtragen": dort kann man es auch wieder loeschen
        $over = json_decode($this->ReadPropertyString('BatteryOverrides'), true) ?: [];
        $found = false;
        foreach ($over as &$o) {
            if (strcasecmp(trim((string) $o['Key']), $Serial) == 0) {
                $o['Battery'] = $Battery;
                $found = true;
            }
        }
        unset($o);
        if (!$found) {
            $d = $this->Devices()[$Serial] ?? null;
            $over[] = ['Key' => $Serial, 'Device' => $d ? $d['label'] : '', 'Battery' => $Battery];
        }
        IPS_RunScriptText('IPS_SetProperty(' . $this->InstanceID . ', "BatteryOverrides", ' . var_export(json_encode($over), true) . '); IPS_ApplyChanges(' . $this->InstanceID . ');');
    }

    /** Tage als lesbare Dauer */
    private function Duration(int $days): string
    {
        if ($days < 60) {
            return $days . ' Tage';
        }
        $m = (int) round($days / 30.4);
        return $m >= 24 && $m % 12 == 0 ? ($m / 12) . ' Jahre' : $m . ' Monate';
    }

    /** Buttons: erster Tap fragt nach, zweiter fuehrt per WebHook aus */
    private function Script(): string
    {
        return '<script>function mzb(a,l){if(!a.dataset.s){a.dataset.s=1;a.textContent="Sicher?";a.style.background="#e53935";a.style.color="#fff";'
            . 'setTimeout(function(){delete a.dataset.s;a.textContent=l;a.style.background="";a.style.color="";},3000);return false;}'
            . 'var i=new Image();i.src=a.href+"&t="+Date.now();a.textContent="✓ erledigt";a.style.background="";a.style.color="";var r=a.closest("tr");if(r){r.style.opacity=.4;}setTimeout(function(){delete a.dataset.s;a.textContent=l;},2500);return false;}</script>';
    }

    private function UpdateDeviceProfile(array $devices): void
    {
        $profile = 'Meldezentrale.BatGeraet' . $this->InstanceID;
        if (IPS_VariableProfileExists($profile)) {
            IPS_DeleteVariableProfile($profile);
        }
        IPS_CreateVariableProfile($profile, 1);
        IPS_SetVariableProfileAssociation($profile, 0, 'Alle Geräte', '', -1);
        $i = 1;
        foreach ($devices as $d) {
            IPS_SetVariableProfileAssociation($profile, $i++, $d['label'], '', -1);
        }
        IPS_SetVariableCustomProfile($this->GetIDForIdent('HistoryDevice'), $profile);
    }

    // ---------------------------------------------------------------------
    // Objektbaum, WebHook, Speicher
    // ---------------------------------------------------------------------

    private function SetupStructure(): void
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            $this->RegisterVariableString('BatteryList', 'Batterieliste', '~HTMLBox', 30);
            $this->RegisterVariableString('BatteryHistory', 'Batteriewechsel-Historie', '~HTMLBox', 31);
            $this->RegisterVariableString('BatteryStats', 'Batteriestatistik', '~HTMLBox', 32);
            $this->WriteAttributeInteger('StatsVariableID', 0);
            $this->WriteAttributeInteger('ListVariableID', 0);
            $this->WriteAttributeInteger('HistoryVariableID', 0);
            return;
        }
        $cat = Meldezentrale_FindServiceCategory($this->ReadPropertyInteger('ServiceCategoryID'));
        if (IPS_GetParent($this->InstanceID) != $cat) {
            IPS_SetParent($this->InstanceID, $cat);
        }
        foreach ([['ListVariableID', 'Batterieliste', 110], ['HistoryVariableID', 'Batteriewechsel-Historie', 111], ['StatsVariableID', 'Batteriestatistik', 112]] as [$attr, $name, $pos]) {
            $ident = $attr . $this->InstanceID;
            $vid = @IPS_GetObjectIDByIdent($ident, $cat);
            if (!$vid) {
                $vid = IPS_CreateVariable(3);
                IPS_SetParent($vid, $cat);
                IPS_SetIdent($vid, $ident);
                IPS_SetName($vid, $name);
                IPS_SetVariableCustomProfile($vid, '~HTMLBox');
                IPS_SetPosition($vid, $pos);
            }
            $this->WriteAttributeInteger($attr, $vid);
            $this->RegisterReference($vid);
        }
        $this->UnregisterVariable('BatteryList');
        $this->UnregisterVariable('BatteryHistory');
        $this->UnregisterVariable('BatteryStats');
    }

    private function HookPath(): string
    {
        return '/hook/batteriemonitor' . $this->InstanceID;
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
        $action = $this->HookCheck(['changed', 'del', 'exclude', 'setbat']);
        if ($action === null) {
            return;
        }
        $serial = $this->HookSerial('serial');
        $id = $this->HookInt('id');
        $bat = $_GET['bat'] ?? '';
        $ok = ($action == 'del') ? $id > 0 : ($serial != '' && isset($this->Devices()[$serial]));
        if ($action == 'setbat' && !(is_string($bat) && in_array($bat, self::BATTERY_OPTIONS, true))) {
            $ok = false;
        }
        if (!$ok) {
            http_response_code(400);
            echo 'ungültige Angaben';
            return;
        }
        try {
            switch ($action) {
                case 'changed':
                    $this->BatteryChanged($serial);
                    break;
                case 'del':
                    $this->DeleteHistoryEntry($id);
                    break;
                case 'exclude':
                    $this->ExcludeDevice($serial);
                    break;
                case 'setbat':
                    $this->SetBattery($serial, $bat);
                    break;
            }
            echo 'OK';
        } catch (Throwable $e) {
            $this->LogMessage('Batteriemonitor: ' . $e->getMessage(), KL_ERROR);
            http_response_code(500);
            echo 'Fehler';
        }
    }

    private function ArchiveID(): int
    {
        $ids = IPS_GetInstanceListByModuleID(self::ARCHIVE);
        return count($ids) > 0 ? $ids[0] : 0;
    }

    private function ObjectLabel(int $id): string
    {
        $name = IPS_GetName($id);
        $parent = IPS_GetParent($id);
        return $parent > 0 ? $name . ' (' . IPS_GetName($parent) . ')' : $name;
    }

    private function StorePath(): string
    {
        $dir = IPS_GetKernelDir() . 'Meldezentrale';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . DIRECTORY_SEPARATOR . $this->InstanceID . '.json';
    }

    private function LoadStore(): array
    {
        $store = null;
        if (file_exists($this->StorePath())) {
            $store = json_decode((string) file_get_contents($this->StorePath()), true);
        }
        if (!is_array($store)) {
            $store = [];
        }
        return $store + ['seq' => 0, 'history' => [], 'voltage' => [], 'battery' => [], 'excluded' => [], 'pending' => [], 'peaks' => [], 'jump' => []];
    }

    private function WithStore(callable $fn): void
    {
        $sem = 'Batteriemonitor_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 5000)) {
            return;
        }
        try {
            $store = $this->LoadStore();
            if ($fn($store)) {
                $path = $this->StorePath();
                file_put_contents($path . '.tmp', json_encode($store, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                rename($path . '.tmp', $path);
            }
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }
}
