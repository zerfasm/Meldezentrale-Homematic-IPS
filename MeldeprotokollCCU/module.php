<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/MeldeBase.php';

/**
 * Meldeprotokoll CCU / RaspberryMatic
 *
 * Quellen:
 *  - Servicemeldungen der CCU (HM_ReadServiceMessages, zyklisch)
 *  - Wartungskanal 0 aller Homematic-Geraete in Symcon (sofort bei Aenderung)
 *  - optional: Systemprotokoll (Syslog) der CCU ueber einen UDP-Socket als uebergeordnete Instanz
 */
class MeldeprotokollCCU extends MeldezentraleBase
{
    private const HM_SOCKET = '{A151ECE9-D733-4FB9-AA15-7F7DD10C58AF}';
    private const HM_DEVICE = '{EE4A81C6-5C90-4DB7-AD2F-F6BBD521412E}';

    // Code => [Schweregrad, Thema, Text aktiv, Text behoben ('' = still)]
    private const CODES = [
        'LOWBAT'               => ['WARNING', 'BATTERY', 'Batterie schwach', 'Batterie wieder in Ordnung'],
        'UNREACH'              => ['ERROR', 'REACH', 'Gerät nicht erreichbar (Kommunikationsstörung)', 'Gerät wieder erreichbar'],
        'STICKY_UNREACH'       => ['WARNING', 'REACH', 'War zwischenzeitlich nicht erreichbar', ''],
        'SABOTAGE'             => ['ERROR', 'SECURITY', 'Sabotage erkannt', 'Sabotage aufgehoben'],
        'STICKY_SABOTAGE'      => ['WARNING', 'SECURITY', 'Sabotage wurde erkannt (gespeichert)', ''],
        'CONFIG_PENDING'       => ['WARNING', 'MAINTENANCE', 'Konfigurationsdaten stehen zur Übertragung an', 'Konfiguration übertragen'],
        'UPDATE_PENDING'       => ['NOTIFY', 'MAINTENANCE', 'Firmware-Update steht an', 'Firmware-Update abgeschlossen'],
        'DEVICE_IN_BOOTLOADER' => ['WARNING', 'MAINTENANCE', 'Gerät befindet sich im Bootloader', 'Gerät hat den Bootloader verlassen'],
        'DUTY_CYCLE'           => ['WARNING', 'MAINTENANCE', 'Duty-Cycle-Grenze erreicht', 'Duty Cycle wieder im Normalbereich'],
        'U_SOURCE_FAIL'        => ['ERROR', 'MAINTENANCE', 'Spannungsversorgung ausgefallen', 'Spannungsversorgung wieder in Ordnung'],
        'USBH_POWERFAIL'       => ['ERROR', 'MAINTENANCE', 'USB-Versorgung ausgefallen', 'USB-Versorgung wieder in Ordnung'],
        'ERROR_OVERHEAT'       => ['ERROR', 'MAINTENANCE', 'Übertemperatur', 'Temperatur wieder normal'],
        'ERROR_OVERLOAD'       => ['ERROR', 'MAINTENANCE', 'Überlast', 'Überlast behoben'],
        'ERROR_REDUCED'        => ['WARNING', 'MAINTENANCE', 'Leistung reduziert', 'Leistung wieder normal'],
        'ERROR_COMMUNICATION_SENSOR' => ['ERROR', 'MAINTENANCE', 'Kommunikationsfehler Sensor', 'Sensor-Kommunikation wieder in Ordnung'],
        'ERROR_JAMMED'         => ['ERROR', 'MAINTENANCE', 'Mechanik blockiert', 'Blockade behoben']
    ];

    // Datenpunkte des Wartungskanals, die nicht gemeldet werden
    private const IGNORED_IDENTS = ['OPERATING_VOLTAGE', 'OPERATING_VOLTAGE_STATUS', 'RSSI_DEVICE', 'RSSI_PEER', 'AES_KEY', 'INSTALL_TEST', 'ERROR_CODE_TEXT'];

    protected function ListTitle(): string
    {
        return 'CCU / RaspberryMatic';
    }

    protected function ObjectIDForSerial(string $serial): int
    {
        return $this->DeviceInstanceID($serial);
    }

    /** Zusaetzlich: Seriennummer am Textende (" · 000A1B2C3") -> Homematic-Instanz */
    protected function GuessObjectID(string $source, string $text): int
    {
        if (preg_match('/^([A-Za-z0-9]{8,})$/', $source, $m) || preg_match('/ · ([A-Za-z0-9]{8,})$/', $text, $m)) {
            $id = $this->DeviceInstanceID($m[1]);
            if ($id > 0) {
                return $id;
            }
        }
        return parent::GuessObjectID($source, $text);
    }

    protected function TileTitle(): string
    {
        return 'Meldungen CCU';
    }

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('SocketID', 0);
        $this->RegisterPropertyBoolean('UseServiceMessages', true);
        $this->RegisterPropertyInteger('PollInterval', 60);
        $this->RegisterPropertyBoolean('UseMaintenanceVariables', true);
        $this->RegisterPropertyInteger('SyslogMinSeverity', 4);
        $this->RegisterPropertyString('SyslogAllowedIP', '');

        $this->RegisterAttributeString('WatchedVariables', '[]');
        $this->RegisterAttributeBoolean('StrictCleanup', false);
        $this->RegisterTimer('Poll', 0, 'MZC_UpdateServiceMessages($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Verify', 0, 'MZC_VerifyServiceMessages($_IPS[\'TARGET\']);');

        // Firmware-Updates
        $this->RegisterPropertyBoolean('FirmwareCheck', true);
        $this->RegisterPropertyInteger('FirmwareInterval', 6);
        $this->RegisterPropertyBoolean('FirmwareCCU', true);
        $this->RegisterAttributeString('Firmware', '{"devices":{},"ccu":{}}');
        $this->RegisterAttributeInteger('FirmwareVariableID', 0);
        $this->RegisterTimer('Firmware', 0, 'MZC_CheckFirmware($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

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
            $this->HandleMaintenanceVariable($SenderID, $Data[0]);
        }
    }

    public function GetConfigurationForm()
    {
        $elements = [
            ['type' => 'Label', 'caption' => 'Sammelt Servicemeldungen der Homematic CCU / RaspberryMatic und optional deren Systemprotokoll.'],
            ['type' => 'SelectModule', 'name' => 'SocketID', 'caption' => 'Homematic Socket (leer = alle)', 'moduleID' => self::HM_SOCKET],
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Servicemeldungen',
                'items'   => [
                    ['type' => 'CheckBox', 'name' => 'UseServiceMessages', 'caption' => 'Servicemeldungen der CCU zyklisch abfragen'],
                    ['type' => 'NumberSpinner', 'name' => 'PollInterval', 'caption' => 'Abfrageintervall', 'suffix' => 'Sekunden', 'minimum' => 10],
                    ['type' => 'CheckBox', 'name' => 'UseMaintenanceVariables', 'caption' => 'Wartungskanal (LOWBAT, UNREACH, ...) der Homematic-Geräte in Symcon sofort auswerten']
                ]
            ],
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Firmware-Updates',
                'items'   => [
                    ['type' => 'CheckBox', 'name' => 'FirmwareCheck', 'caption' => 'Firmware der Geräte prüfen (Liste "Firmware-Updates" im Ordner Servicemeldungen)'],
                    ['type' => 'NumberSpinner', 'name' => 'FirmwareInterval', 'caption' => 'Prüfen alle', 'suffix' => 'Stunden', 'minimum' => 1],
                    ['type' => 'CheckBox', 'name' => 'FirmwareCCU', 'caption' => 'Auch OpenCCU / RaspberryMatic auf neue Version prüfen (einmal täglich, braucht Internet)']
                ]
            ],
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Systemprotokoll (Syslog) der CCU',
                'items'   => [
                    ['type' => 'Label', 'caption' => 'Optional: Als übergeordnete Instanz einen UDP-Socket anlegen (Bind-Port z. B. 1514). In der CCU die Weiterleitung des Systemprotokolls an die Symcon-IP und diesen Port einschalten.'],
                    [
                        'type'    => 'Select', 'name' => 'SyslogMinSeverity', 'caption' => 'Ab Schweregrad übernehmen',
                        'options' => [
                            ['caption' => 'Fatal', 'value' => 2],
                            ['caption' => 'Error', 'value' => 3],
                            ['caption' => 'Warning', 'value' => 4],
                            ['caption' => 'Notification', 'value' => 5],
                            ['caption' => 'Info', 'value' => 6],
                            ['caption' => 'Debug / Trace / All', 'value' => 7]
                        ]
                    ],
                    ['type' => 'ValidationTextBox', 'name' => 'SyslogAllowedIP', 'caption' => 'Nur von dieser IP annehmen (leer = alle)']
                ]
            ]
        ];
        $actions = array_merge([
            ['type' => 'Button', 'caption' => 'Servicemeldungen jetzt abfragen', 'onClick' => 'MZC_UpdateServiceMessages($id);'],
            ['type' => 'Button', 'caption' => 'Geräte neu einlesen', 'onClick' => 'MZC_Rescan($id);'],
            ['type' => 'Button', 'caption' => 'Firmware jetzt prüfen', 'onClick' => 'MZC_CheckFirmware($id);']
        ], $this->CommonFormActions());

        return json_encode([
            'elements' => array_merge($elements, $this->CommonFormElements()),
            'actions'  => $actions,
            'status'   => [
                ['code' => 201, 'icon' => 'error', 'caption' => 'Kein Homematic Socket gefunden']
            ]
        ]);
    }

    // ---------------------------------------------------------------------

    private function Start(): void
    {
        $this->Rescan();
        $interval = $this->ReadPropertyBoolean('UseServiceMessages') ? max(10, $this->ReadPropertyInteger('PollInterval')) * 1000 : 0;
        $this->SetTimerInterval('Poll', $interval);
        if ($interval > 0) {
            $this->UpdateServiceMessages();
        }
        $fw = $this->ReadPropertyBoolean('FirmwareCheck');
        $this->SetTimerInterval('Firmware', $fw ? max(1, $this->ReadPropertyInteger('FirmwareInterval')) * 3600 * 1000 : 0);
        if ($fw) {
            $this->CheckFirmware();
        } else {
            $this->RemoveFirmwareVariable();
            Meldezentrale_WriteSummary($this->InstanceID, 'firmware', ['rows' => [], 'counts' => ['update' => 0, 'loading' => 0, 'current' => 0], 'ccu' => null, 'disabled' => true]);
        }
        $this->SetStatus(102);
    }

    /** Homematic-Geraete neu einlesen und Wartungsvariablen registrieren */
    public function Rescan()
    {
        $this->SetBuffer('Devices', '');
        $old = json_decode($this->ReadAttributeString('WatchedVariables'), true) ?: [];
        foreach ($old as $vid) {
            $this->UnregisterMessage((int) $vid, VM_UPDATE);
        }
        $watched = [];
        if ($this->ReadPropertyBoolean('UseMaintenanceVariables')) {
            foreach ($this->DeviceInstances() as $iid) {
                foreach (IPS_GetChildrenIDs($iid) as $vid) {
                    if (!IPS_VariableExists($vid)) {
                        continue;
                    }
                    $code = $this->CodeForIdent(IPS_GetObject($vid)['ObjectIdent']);
                    if ($code === null) {
                        continue;
                    }
                    $this->RegisterMessage($vid, VM_UPDATE);
                    $watched[] = $vid;
                    // aktueller Wert wird NICHT als Stoerung uebernommen: Variablen koennen veraltet sein.
                    // Massgeblich sind die Servicemeldungen der CCU; Variablen melden nur Aenderungen sofort.
                    if (!$this->ReadPropertyBoolean('UseServiceMessages')) {
                        $this->HandleMaintenanceVariable($vid, GetValue($vid));
                    }
                }
            }
        }
        $this->WriteAttributeString('WatchedVariables', json_encode($watched));
        $this->SendDebug('Rescan', count($watched) . ' Wartungsvariablen überwacht', 0);
    }

    protected function AfterRestoreDismissed(): void
    {
        $this->UpdateServiceMessages();
    }

    /** Servicemeldungen von der CCU lesen und mit aktiven Zustaenden abgleichen */
    public function UpdateServiceMessages()
    {
        $sockets = $this->Sockets();
        if (count($sockets) == 0) {
            $this->SetStatus(201);
            return;
        }
        $current = [];
        $failed = false;
        foreach ($sockets as $sid) {
            $msgs = @HM_ReadServiceMessages($sid);
            if (!is_array($msgs)) {
                $failed = true;
                $this->SetActive('CCU:CONN:' . $sid, 'ERROR', 'REACH', $this->ObjectLabel($sid), 'CCU nicht erreichbar, Servicemeldungen konnten nicht gelesen werden', null, $sid);
                continue;
            }
            $this->ClearActive('CCU:CONN:' . $sid, 'CCU wieder erreichbar');
            foreach ($msgs as $m) {
                $code = $this->NormalizeCode((string) $m['Message']);
                if (!$this->IsActiveValue($code, $m['Value'])) {
                    continue;
                }
                $serial = $this->Serial((string) $m['Address']);
                $key = 'HM:' . $serial . ':' . $code;
                $current[$key] = true;
                $this->RaiseCode($serial, (string) $m['Address'], $code, $m['Value']);
            }
        }
        // Aktiv ist genau das, was die CCU als Servicemeldung fuehrt: alles andere beenden
        // (nur wenn alle Sockets gelesen werden konnten)
        if (!$failed) {
            // einmalige Bereinigung nach dem Update auf 1.13.1: alte Altlasten still entfernen
            $silent = !$this->ReadAttributeBoolean('StrictCleanup');
            foreach ($this->ActiveKeys('HM:') as $key) {
                if (isset($current[$key])) {
                    continue;
                }
                $code = substr($key, strrpos($key, ':') + 1);
                $this->ClearActive($key, $silent ? '' : (self::CODES[$code][3] ?? 'Servicemeldung behoben'));
            }
            if ($silent) {
                $this->WriteAttributeBoolean('StrictCleanup', true);
            }
            if ($this->GetStatus() != 102) {
                $this->SetStatus(102);
            }
        }
        $this->RefreshFirmwareList();
    }

    /** Einmalige Nachpruefung bei der CCU (nach LOWBAT aus dem Wartungskanal) */
    public function VerifyServiceMessages()
    {
        $this->SetTimerInterval('Verify', 0);
        $this->UpdateServiceMessages();
    }

    /** Stand fuer den Tagesbericht neu ablegen: Meldungen und Firmware-Liste, ohne neue Abfrage */
    public function WriteState()
    {
        parent::WriteState();
        if ($this->ReadPropertyBoolean('FirmwareCheck')) {
            $this->RenderFirmware(json_decode($this->ReadAttributeString('Firmware'), true) ?: []);
        } else {
            Meldezentrale_WriteSummary($this->InstanceID, 'firmware', ['rows' => [], 'counts' => ['update' => 0, 'loading' => 0, 'current' => 0], 'ccu' => null, 'disabled' => true]);
        }
    }

    /** Firmware-Liste mit dem aktuellen Stand der Meldungen neu zeichnen (ohne neue Abfrage) */
    private function RefreshFirmwareList(): void
    {
        if ($this->ReadPropertyBoolean('FirmwareCheck') && IPS_GetKernelRunlevel() == KR_READY) {
            $this->RenderFirmware(json_decode($this->ReadAttributeString('Firmware'), true) ?: []);
        }
    }

    /** Syslog-Pakete vom UDP-Socket */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $allowed = trim($this->ReadPropertyString('SyslogAllowedIP'));
        if ($allowed != '' && ($data['ClientIP'] ?? '') != $allowed) {
            return '';
        }
        $buffer = mb_convert_encoding((string) $data['Buffer'], 'ISO-8859-1', 'UTF-8');
        foreach (preg_split('/\r?\n/', $buffer) as $line) {
            if (trim($line) != '') {
                $this->HandleSyslogLine(mb_convert_encoding($line, 'UTF-8', 'UTF-8'));
            }
        }
        return '';
    }

    // ---------------------------------------------------------------------

    private function HandleSyslogLine(string $line): void
    {
        $severity = 6;
        $prog = 'CCU';
        $text = $line;
        if (preg_match('/^<(\d{1,3})>(.*)$/s', $line, $m)) {
            $severity = ((int) $m[1]) & 7;
            $rest = $m[2];
            // RFC3164: "Mmm dd hh:mm:ss host prog[pid]: text"
            if (preg_match('/^(?:[A-Z][a-z]{2}\s+\d{1,2}\s\d\d:\d\d:\d\d|\d\s\S+)\s+\S+\s+([^:\[\s]+)(?:\[\d+\])?:\s?(.*)$/s', $rest, $p)) {
                $prog = $p[1];
                $text = $p[2];
            } else {
                $text = $rest;
            }
        }
        if ($severity > $this->ReadPropertyInteger('SyslogMinSeverity')) {
            return;
        }
        // Fatal/Error -> Fehler, Warning -> Warnung, Notification/Info/Debug/Trace -> Hinweis
        $sev = $severity <= 3 ? 'ERROR' : ($severity == 4 ? 'WARNING' : 'NOTIFY');
        $level = ['Fatal', 'Fatal', 'Fatal', 'Error', 'Warning', 'Notification', 'Info', 'Debug'][$severity];
        $this->AddEntry($sev, 'SYSTEM', 'CCU · ' . $prog, '[' . $level . '] ' . trim($text));
    }

    private function HandleMaintenanceVariable(int $vid, $value): void
    {
        if (!IPS_VariableExists($vid)) {
            return;
        }
        $code = $this->CodeForIdent(IPS_GetObject($vid)['ObjectIdent']);
        if ($code === null) {
            return;
        }
        $iid = IPS_GetParent($vid);
        $address = (string) @IPS_GetProperty($iid, 'Address');
        $serial = $this->Serial($address);
        $key = 'HM:' . $serial . ':' . $code;
        if ($this->IsActiveValue($code, $value)) {
            // LOWBAT nicht allein auf die Variable hin melden: manche Geraete melden "schwach" nur kurz
            // (z. B. Stellantrieb bei Kaelte). Gemeldet wird erst, wenn die CCU die Servicemeldung fuehrt.
            if ($code == 'LOWBAT' && $this->ReadPropertyBoolean('UseServiceMessages')) {
                $this->SendDebug('LOWBAT', $serial . ': Variable schwach, Prüfung bei der CCU in 30 s', 0);
                $this->SetTimerInterval('Verify', 30 * 1000);
                return;
            }
            $this->RaiseCode($serial, $address, $code, $value, $vid);
        } else {
            $this->ClearActive($key, self::CODES[$code][3] ?? 'Störung behoben');
        }
        if ($code == 'UPDATE_PENDING') {
            $this->RefreshFirmwareList();
        }
    }

    private function RaiseCode(string $serial, string $address, string $code, $value, int $vid = 0): void
    {
        // STICKY_UNREACH/STICKY_SABOTAGE nicht doppelt melden, solange die eigentliche Stoerung aktiv ist
        if (strpos($code, 'STICKY_') === 0 && in_array('HM:' . $serial . ':' . substr($code, 7), $this->ActiveKeys('HM:' . $serial . ':'))) {
            return;
        }
        if (in_array('STICKY_' . $code, array_keys(self::CODES))) {
            $this->ClearActive('HM:' . $serial . ':STICKY_' . $code);
        }
        $def = self::CODES[$code] ?? null;
        if ($def === null) {
            $def = strpos($code, 'ERROR') === 0
                ? ['ERROR', 'MAINTENANCE', 'Gerätefehler ' . $code, 'Gerätefehler behoben']
                : ['WARNING', 'MAINTENANCE', 'Servicemeldung ' . $code, 'Servicemeldung behoben'];
        }
        $text = $def[2];
        if (!is_bool($value) && !in_array($code, ['DUTY_CYCLE']) && !is_null($value) && (string) $value !== '1') {
            $text .= ' (Wert ' . ($vid > 0 ? GetValueFormatted($vid) : (string) $value) . ')';
        }
        $this->SetActive('HM:' . $serial . ':' . $code, $def[0], $def[1], $this->DeviceLabel($serial), $text, null, $this->DeviceInstanceID($serial), $serial);
    }

    private function HeldByVariable(string $key): bool
    {
        $watched = json_decode($this->ReadAttributeString('WatchedVariables'), true) ?: [];
        foreach ($watched as $vid) {
            if (!IPS_VariableExists($vid)) {
                continue;
            }
            $code = $this->CodeForIdent(IPS_GetObject($vid)['ObjectIdent']);
            $serial = $this->Serial((string) @IPS_GetProperty(IPS_GetParent($vid), 'Address'));
            if ('HM:' . $serial . ':' . $code == $key && $this->IsActiveValue((string) $code, GetValue($vid))) {
                return true;
            }
        }
        return false;
    }

    private function CodeForIdent(string $ident): ?string
    {
        $code = $this->NormalizeCode($ident);
        if (in_array($code, self::IGNORED_IDENTS)) {
            return null;
        }
        if (isset(self::CODES[$code]) || strpos($code, 'ERROR') === 0) {
            return $code;
        }
        return null;
    }

    private function NormalizeCode(string $code): string
    {
        $code = strtoupper(trim($code));
        if ($code == 'LOW_BAT') {
            return 'LOWBAT';
        }
        return $code;
    }

    private function IsActiveValue(string $code, $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (float) $value != 0;
        }
        return $value !== '' && $value !== null && strtolower((string) $value) !== 'false';
    }

    private function Serial(string $address): string
    {
        $p = strpos($address, ':');
        return $p === false ? $address : substr($address, 0, $p);
    }

    private function Sockets(): array
    {
        $sid = $this->ReadPropertyInteger('SocketID');
        if ($sid > 0) {
            return IPS_InstanceExists($sid) ? [$sid] : [];
        }
        return IPS_GetInstanceListByModuleID(self::HM_SOCKET);
    }

    private function DeviceInstances(): array
    {
        $ids = IPS_GetInstanceListByModuleID(self::HM_DEVICE);
        $sockets = $this->Sockets();
        if ($this->ReadPropertyInteger('SocketID') == 0) {
            return $ids;
        }
        return array_values(array_filter($ids, function ($id) use ($sockets) {
            return in_array(IPS_GetInstance($id)['ConnectionID'], $sockets);
        }));
    }

    /** Seriennummer -> "Geraetename (Raum)" */
    private function DeviceLabel(string $serial): string
    {
        $map = json_decode($this->GetBuffer('Devices'), true);
        if (!is_array($map)) {
            $map = [];
            foreach (IPS_GetInstanceListByModuleID(self::HM_DEVICE) as $iid) {
                $address = (string) @IPS_GetProperty($iid, 'Address');
                $s = $this->Serial($address);
                $channel = (int) substr($address, strlen($s) + 1);
                // bevorzugt Kanal 1 (Hauptfunktion), sonst den niedrigsten Kanal
                if (!isset($map[$s]) || $map[$s]['ch'] == 0 || ($channel != 0 && $channel < $map[$s]['ch'])) {
                    $map[$s] = ['ch' => $channel, 'label' => $this->ObjectLabel($iid), 'id' => $iid];
                }
            }
            $this->SetBuffer('Devices', json_encode($map));
        }
        return $map[$serial]['label'] ?? $serial;
    }

    /** Seriennummer -> Instanz-ID in Symcon (0 = unbekannt) */
    private function DeviceInstanceID(string $serial): int
    {
        $this->DeviceLabel($serial);
        $map = json_decode($this->GetBuffer('Devices'), true);
        return (int) ($map[$serial]['id'] ?? 0);
    }

    // ---------------------------------------------------------------------
    // Firmware-Updates
    // ---------------------------------------------------------------------

    private const FW_STATES = [
        'download' => ['Update verfügbar – auf CCU herunterladen', '#e53935', 0],
        'update'  => ['Update verfügbar – liegt auf der CCU', '#f08c2b', 1],
        'ready'   => ['bereit zur Installation', '#f08c2b', 1],
        'pending' => ['Update steht an (Meldung vom Gerät)', '#f08c2b', 1],
        'loading' => ['wird übertragen', '#00a896', 2],
        'current' => ['aktuell', '#34a853', 3]
    ];

    /** Firmware aller Geraete und (optional) die OpenCCU-Version pruefen */
    public function CheckFirmware()
    {
        if (!$this->ReadPropertyBoolean('FirmwareCheck')) {
            return;
        }
        $data = json_decode($this->ReadAttributeString('Firmware'), true) ?: [];
        $data += ['devices' => [], 'ccu' => []];
        $now = time();
        $read = false;
        $devices = [];
        // Liste der aktuellen Geraete-Firmware von eQ-3 (wie die WebUI der CCU), einmal taeglich
        if (($data['eq3Checked'] ?? 0) < $now - 86400 + 600) {
            $list = $this->FetchEq3FirmwareList((string) ($data['ccu']['installed'] ?? ''));
            if ($list !== null) {
                $data['eq3'] = $list;
                $data['eq3Checked'] = $now;
            }
        }
        $eq3 = $data['eq3'] ?? [];
        foreach ($this->Sockets() as $sid) {
            $host = (string) @IPS_GetProperty($sid, 'Host');
            if ($host == '') {
                continue;
            }
            foreach ([2010 => 'HmIP', 2001 => 'BidCos', 2000 => 'Wired'] as $port => $proto) {
                $list = $this->RpcListDevices($host, $port, $sid);
                if ($list === null) {
                    continue;
                }
                $read = true;
                foreach ($list as $d) {
                    $addr = (string) ($d['ADDRESS'] ?? '');
                    if ($addr == '' || strpos($addr, ':') !== false || ($d['TYPE'] ?? '') == '' || strpos($addr, 'BidCoS') === 0 || strpos($addr, 'HmIP-RCV') === 0) {
                        continue;
                    }
                    $fw = (string) ($d['FIRMWARE'] ?? '');
                    $avail = (string) ($d['AVAILABLE_FIRMWARE'] ?? '');
                    if ($avail == '0.0.0' || $avail == '0.0') {
                        $avail = '';
                    }
                    $us = (string) ($d['FIRMWARE_UPDATE_STATE'] ?? '');
                    $updatable = !isset($d['UPDATABLE']) || $d['UPDATABLE'] === '1' || strtolower($d['UPDATABLE']) === 'true';
                    // neueste Version laut eQ-3 (BidCos-Firmware hat nur Major.Minor)
                    $latest = $updatable ? $this->Eq3Version($eq3, (string) $d['TYPE'], $fw) : '';
                    $state = 'current';
                    if (preg_match('/DELIVER_FIRMWARE_IMAGE|PERFORMING_UPDATE/', $us)) {
                        $state = 'loading';
                    } elseif (preg_match('/READY_FOR_UPDATE|DO_UPDATE_PENDING/', $us)) {
                        $state = 'ready';
                    } elseif ($latest != '' && $fw != '' && version_compare($latest, $fw, '>') && ($avail == '' || version_compare($latest, $avail, '>'))) {
                        // neuere Firmware bei eQ-3, auf der CCU noch nicht vorhanden
                        $state = 'download';
                        $avail = $latest;
                    } elseif ($avail != '' && $fw != '' && version_compare($avail, $fw, '>')) {
                        $state = 'update';
                    } elseif (strpos($us, 'NEW_FIRMWARE_AVAILABLE') !== false) {
                        $state = 'update';
                    }
                    $old = $data['devices'][$addr] ?? null;
                    $since = ($old && $old['state'] != 'current' && ($old['avail'] ?? '') == $avail) ? ($old['since'] ?? $now) : $now;
                    $devices[$addr] = ['label' => $this->DeviceLabel($addr), 'type' => (string) $d['TYPE'], 'proto' => $proto, 'fw' => $fw, 'avail' => $avail, 'state' => $state, 'since' => $state == 'current' ? 0 : $since];
                    // neues Update einmal ins Protokoll
                    if ($state != 'current' && (!$old || $old['state'] == 'current' || ($old['avail'] ?? '') != $avail)) {
                        $this->AddEntry('NOTIFY', 'MAINTENANCE', $this->DeviceLabel($addr), 'Firmware-Update verfügbar: ' . $fw . ' → ' . ($avail ?: 'neu'), 'FW:' . $addr . ':' . $avail, 'event', null, $this->DeviceInstanceID($addr), $addr);
                    }
                }
            }
        }
        if ($read) {
            $data['devices'] = $devices;
        }
        if ($this->ReadPropertyBoolean('FirmwareCCU')) {
            $data['ccu'] = $this->CheckCcuVersion($data['ccu']);
        } else {
            $data['ccu'] = [];
        }
        $data['checked'] = $now;
        $this->WriteAttributeString('Firmware', json_encode($data));
        $this->RenderFirmware($data);
    }

    /** Firmware-Stand als JSON */
    public function GetFirmware()
    {
        return $this->ReadAttributeString('Firmware');
    }

    protected function ExtraHookActions(): array
    {
        return ['fwcheck'];
    }

    protected function ExtraHookAction(string $action): bool
    {
        if ($action == 'fwcheck') {
            // fragt eQ-3 und GitHub ab: hoechstens einmal pro Minute
            if ($this->HookCooldown('fwcheck', 60)) {
                $this->CheckFirmware();
            }
            return true;
        }
        return false;
    }

    /** Aktuelle Geraete-Firmware laut eQ-3-Updateserver (gleiche Abfrage wie die WebUI der CCU): Typ (klein) => Version */
    private function FetchEq3FirmwareList(string $ccuVersion): ?array
    {
        $url = '/firmware/api/firmware/search/DEVICE?product=HM-CCU3&version=' . urlencode($ccuVersion != '' ? $ccuVersion : '3.79.6');
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => 'User-Agent: Meldezentrale-IPSymcon', 'timeout' => 20]]);
        foreach (['https://update.homematic.com:8443', 'http://update.homematic.com'] as $server) {
            $res = @file_get_contents($server . $url, false, $ctx);
            // Antwort: homematic.com.setDeviceFirmwareVersions([{"type":"HM-CC-RT-DN","version":"1.5.0"}, ...])
            if ($res !== false && preg_match('/\((\[.*\])\)/s', $res, $m)) {
                $j = json_decode($m[1], true);
                if (is_array($j)) {
                    $list = [];
                    foreach ($j as $e) {
                        if (!empty($e['type']) && !empty($e['version'])) {
                            $list[strtolower((string) $e['type'])] = (string) $e['version'];
                        }
                    }
                    $this->SendDebug('Firmware', 'eQ-3-Liste: ' . count($list) . ' Gerätetypen', 0);
                    return $list;
                }
            }
        }
        $this->SendDebug('Firmware', 'eQ-3-Updateserver nicht erreichbar', 0);
        return null;
    }

    private function Eq3Version(array $eq3, string $type, string $fw): string
    {
        $t = strtolower($type);
        // eQ-3 schreibt das letzte Leerzeichen im Typ als Unterstrich
        $v = $eq3[$t] ?? $eq3[preg_replace('/ (?!.* )/', '_', $t)] ?? ($t == 'hmip-hap-b1' ? ($eq3['hmip-hap'] ?? '') : '');
        if ($v != '' && count(explode('.', $fw)) == 2) {
            $p = explode('.', $v);
            $v = $p[0] . '.' . ($p[1] ?? '0');
        }
        return $v;
    }

    /** listDevices per XML-RPC; null = Schnittstelle nicht erreichbar */
    private function RpcListDevices(string $host, int $port, int $sid = 0): ?array
    {
        $body = '<?xml version="1.0"?><methodCall><methodName>listDevices</methodName><params></params></methodCall>';
        $header = 'Content-Type: text/xml';
        // Authentifizierung der CCU-Schnittstellen: Zugangsdaten aus dem Homematic Socket uebernehmen
        $user = $sid > 0 ? (string) @IPS_GetProperty($sid, 'Username') : '';
        if ($user != '') {
            $header .= "\r\nAuthorization: Basic " . base64_encode($user . ':' . (string) @IPS_GetProperty($sid, 'Password'));
        }
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => $header, 'content' => $body, 'timeout' => 15]]);
        $res = @file_get_contents('http://' . $host . ':' . $port . '/', false, $ctx);
        if ($res === false || strpos($res, 'faultCode') !== false) {
            $this->SendDebug('Firmware', 'listDevices auf ' . $host . ':' . $port . ' nicht lesbar', 0);
            return null;
        }
        $out = [];
        preg_match_all('#<struct>(.*?)</struct>#s', $res, $structs);
        foreach ($structs[1] as $st) {
            $d = [];
            preg_match_all('#<member>\s*<name>([^<]+)</name>\s*<value>\s*(?:<(?:string|i4|int|boolean)>)?([^<]*)#', $st, $m, PREG_SET_ORDER);
            foreach ($m as $mm) {
                $d[trim($mm[1])] = html_entity_decode(trim($mm[2]));
            }
            $out[] = $d;
        }
        return $out;
    }

    /** OpenCCU / RaspberryMatic: installierte Version (ReGa) und neueste Version (GitHub, einmal taeglich) */
    private function CheckCcuVersion(array $ccu): array
    {
        $sockets = $this->Sockets();
        $host = count($sockets) ? (string) @IPS_GetProperty($sockets[0], 'Host') : '';
        if ($host != '') {
            $script = 'string stdout; string stderr; system.Exec("cat /VERSION", &stdout, &stderr); WriteLine(stdout);';
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: text/plain', 'content' => $script, 'timeout' => 10]]);
            $res = @file_get_contents('http://' . $host . ':8181/tclrega.exe', false, $ctx);
            if ($res !== false && preg_match('/VERSION=([0-9][0-9.]+)/', $res, $m)) {
                $ccu['installed'] = $m[1];
                if (preg_match('/PRODUCT=(\S+)/', $res, $p)) {
                    $ccu['product'] = $p[1];
                }
            }
        }
        if (($ccu['latestChecked'] ?? 0) < time() - 86400 + 600) {
            $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => "User-Agent: Meldezentrale-IPSymcon\r\nAccept: application/vnd.github+json", 'timeout' => 15]]);
            $res = @file_get_contents('https://api.github.com/repos/OpenCCU/OpenCCU/releases/latest', false, $ctx);
            $j = $res !== false ? json_decode($res, true) : null;
            if (is_array($j) && !empty($j['tag_name'])) {
                $ccu['latest'] = ltrim((string) $j['tag_name'], 'v');
                $ccu['published'] = strtotime((string) ($j['published_at'] ?? '')) ?: 0;
                $ccu['url'] = (string) ($j['html_url'] ?? 'https://github.com/OpenCCU/OpenCCU/releases');
                $ccu['latestChecked'] = time();
            }
        }
        $isNew = !empty($ccu['installed']) && !empty($ccu['latest']) && version_compare($ccu['latest'], $ccu['installed'], '>');
        if ($isNew && ($ccu['notified'] ?? '') != $ccu['latest']) {
            $this->AddEntry('NOTIFY', 'MAINTENANCE', 'OpenCCU', 'Neue OpenCCU-Version verfügbar: ' . $ccu['installed'] . ' → ' . $ccu['latest'], 'FW:CCU:' . $ccu['latest']);
            $ccu['notified'] = $ccu['latest'];
        }
        return $ccu;
    }

    private function RenderFirmware(array $data): void
    {
        $vid = $this->FirmwareVariable();
        $html = Meldezentrale_Font($this->FirmwareHtml($data));
        if ($vid > 0 && GetValue($vid) !== $html) {
            SetValueString($vid, $html);
        }
    }

    private function FirmwareHtml(array $data): string
    {
        $css = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,.25);vertical-align:middle';
        $btn = 'display:inline-block;padding:2px 8px;border-radius:6px;border:1px solid rgba(128,128,128,.5);color:inherit;text-decoration:none;font-size:.9em;white-space:nowrap';
        $tag = 'font-size:.8em;padding:0 6px;border-radius:8px;border:1px solid rgba(128,128,128,.6);margin-left:4px;opacity:.85';
        $td = '<td style="' . $css . '">';
        $hook = $this->HookBase();
        $out = '<script>function mzf(a){var i=new Image();i.src=a.href+"&t="+Date.now();a.textContent="✓ wird geprüft";return false;}</script>'
            . '<div style="font-weight:bold;margin-bottom:6px">Firmware-Updates <span style="opacity:.6;font-weight:normal;font-size:.85em">· zuletzt geprüft '
            . (!empty($data['checked']) ? date('d.m.Y H:i', $data['checked']) : '–') . '</span> '
            . '<a href="' . $hook . 'a=fwcheck" onclick="return mzf(this)" style="' . $btn . ';font-weight:normal;margin-left:6px">Jetzt prüfen</a></div>';

        $ccu = $data['ccu'] ?? [];
        if ($this->ReadPropertyBoolean('FirmwareCCU')) {
            $name = 'OpenCCU';
            if (empty($ccu['installed'])) {
                $out .= '<div style="padding:8px 10px;border-radius:8px;background:rgba(128,128,128,.12);margin-bottom:8px"><b>' . $name . '</b> installierte Version nicht lesbar (nur OpenCCU / RaspberryMatic, ReGa-Port 8181)'
                    . (!empty($ccu['latest']) ? ' · neueste Version ' . htmlspecialchars($ccu['latest']) : '') . '</div>';
            } elseif (!empty($ccu['latest']) && version_compare($ccu['latest'], $ccu['installed'], '>')) {
                $out .= '<div style="padding:8px 10px;border-radius:8px;background:#f08c2b22;margin-bottom:8px;display:flex;align-items:center;gap:10px;flex-wrap:wrap"><b style="color:#f08c2b">' . $name . '</b> installiert '
                    . htmlspecialchars($ccu['installed']) . ' → verfügbar <b>' . htmlspecialchars($ccu['latest']) . '</b>'
                    . (!empty($ccu['published']) ? ' <span style="opacity:.7">(veröffentlicht ' . date('d.m.Y', $ccu['published']) . ')</span>' : '')
                    . ' <a href="' . htmlspecialchars($ccu['url'] ?? 'https://github.com/OpenCCU/OpenCCU/releases') . '" target="_blank" style="' . $btn . ';margin-left:auto">Versionshinweise</a></div>';
            } elseif (empty($ccu['latest'])) {
                $out .= '<div style="padding:8px 10px;border-radius:8px;background:rgba(128,128,128,.12);margin-bottom:8px"><b>' . $name . '</b> installiert ' . htmlspecialchars($ccu['installed'])
                    . ' <span style="opacity:.7">(neueste Version konnte nicht abgefragt werden, Internet?)</span></div>';
            } else {
                $out .= '<div style="padding:8px 10px;border-radius:8px;background:#34a85322;margin-bottom:8px"><b style="color:#34a853">' . $name . '</b> ' . htmlspecialchars($ccu['installed']) . ' ist aktuell</div>';
            }
        }
        if (empty($data['eq3'])) {
            $out .= '<div style="opacity:.7;margin-bottom:6px">Hinweis: eQ-3-Updateserver nicht erreichbar. Angezeigt werden nur Updates, die schon auf der CCU liegen.</div>';
        }

        // Geraete, die selbst UPDATE_PENDING melden, gehoeren immer in die Liste (wie in der Meldungsliste)
        $devs = $data['devices'] ?? [];
        $store = $this->LoadStore();
        foreach ($store['active'] as $key => $a) {
            if (!preg_match('/^HM:(.+):UPDATE_PENDING$/', (string) $key, $m)) {
                continue;
            }
            $addr = $m[1];
            if (!isset($devs[$addr])) {
                $devs[$addr] = ['type' => '', 'proto' => '', 'fw' => '', 'avail' => '', 'state' => 'pending', 'since' => (int) $a['ts']];
            } elseif ($devs[$addr]['state'] == 'current') {
                $devs[$addr]['state'] = 'pending';
                if ($devs[$addr]['avail'] == $devs[$addr]['fw']) {
                    $devs[$addr]['avail'] = '';
                }
                $devs[$addr]['since'] = (int) $a['ts'];
            }
        }
        $count = ['update' => 0, 'loading' => 0, 'current' => 0];
        $rows = [];
        foreach ($devs as $addr => $d) {
            $count[in_array($d['state'], ['ready', 'download', 'pending']) ? 'update' : $d['state']]++;
            // wie in der CCU: nur Geraete mit verfuegbarem oder anstehendem Update
            if ($d['state'] == 'current') {
                continue;
            }
            $rows[] = ['addr' => $addr] + $d;
        }
        usort($rows, function ($a, $b) {
            return [self::FW_STATES[$a['state']][2], $a['addr']] <=> [self::FW_STATES[$b['state']][2], $b['addr']];
        });
        $sumRows = [];
        foreach ($rows as $r) {
            $sumRows[] = $r + ['label' => $this->DeviceLabel($r['addr']), 'statusText' => self::FW_STATES[$r['state']][0]];
        }
        $ccuNew = !empty($ccu['installed']) && !empty($ccu['latest']) && version_compare($ccu['latest'], $ccu['installed'], '>');
        Meldezentrale_WriteSummary($this->InstanceID, 'firmware', ['rows' => $sumRows, 'counts' => $count, 'ccu' => $ccuNew ? $ccu : null]);
        $out .= '<div style="display:flex;gap:8px;margin-bottom:8px">';
        foreach ([['update', 'Update verfügbar', '#f08c2b'], ['loading', 'wird übertragen', '#00a896']] as [$k, $l, $c]) {
            $out .= '<div style="flex:1;padding:6px;border-radius:8px;text-align:center;background:' . $c . '22"><b style="display:block;font-size:1.4em;color:' . $c . '">' . $count[$k] . '</b>' . $l . '</div>';
        }
        $out .= '</div>';
        $html = '';
        foreach ($rows as $r) {
            [$label, $c, $rank] = self::FW_STATES[$r['state']];
            $oid = $this->DeviceInstanceID($r['addr']);
            $html .= '<tr>'
                . '<td style="' . $css . '" data-s="' . $rank . '"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;background:' . $c . '"></span>' . $label . '</td>'
                . $td . htmlspecialchars($this->DeviceLabel($r['addr'])) . '</td>'
                . $td . ($oid ?: '') . '</td>'
                . '<td style="' . $css . ';font-family:monospace">' . htmlspecialchars($r['addr']) . '</td>'
                . $td . htmlspecialchars($r['type'] ?: '?') . ($r['proto'] != '' ? '<span style="' . $tag . '">' . $r['proto'] . '</span>' : '') . '</td>'
                . $td . htmlspecialchars($r['fw'] ?: '?') . '</td>'
                . $td . ($r['state'] == 'current' ? '–' : '<b>' . htmlspecialchars($r['avail'] ?: ($r['state'] == 'pending' ? '?' : 'neu')) . '</b>') . '</td>'
                . '<td style="' . $css . '" data-s="' . (int) $r['since'] . '">' . ($r['since'] ? date('d.m.Y', $r['since']) : '') . '</td>'
                . '</tr>';
        }
        if ($html == '') {
            $html = '<tr><td colspan="8" style="' . $css . ';opacity:.6">' . (count($data['devices'] ?? []) ? 'Keine Updates verfügbar ✓' : 'Keine Geräte gelesen (XML-RPC-Ports 2010/2001 der CCU erreichbar?)') . '</td></tr>';
        }
        $th = '<tr style="text-align:left;opacity:.7"><th>Status</th><th>Gerät</th><th>ID</th><th>Seriennr.</th><th>Typ</th><th>Installiert</th><th>Verfügbar</th><th>Seit</th></tr>';
        return $out . '<table class="mzsort" data-key="fw' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $html . '</table>' . Meldezentrale_SortScript();
    }

    /** Variable "Firmware-Updates" im Ordner Servicemeldungen (oder unter der Instanz) */
    private function FirmwareVariable(): int
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            $this->RegisterVariableString('FirmwareList', 'Firmware-Updates', '~HTMLBox', 21);
            return $this->GetIDForIdent('FirmwareList');
        }
        $vid = $this->ReadAttributeInteger('FirmwareVariableID');
        if ($vid > 0 && IPS_VariableExists($vid)) {
            return $vid;
        }
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return 0;
        }
        $cat = Meldezentrale_FindServiceCategory($this->ReadPropertyInteger('ServiceCategoryID'));
        $ident = 'Firmware' . $this->InstanceID;
        $vid = @IPS_GetObjectIDByIdent($ident, $cat);
        if (!$vid) {
            $vid = IPS_CreateVariable(3);
            IPS_SetParent($vid, $cat);
            IPS_SetIdent($vid, $ident);
            IPS_SetName($vid, 'Firmware-Updates');
            IPS_SetVariableCustomProfile($vid, '~HTMLBox');
            IPS_SetPosition($vid, 105);
        }
        $this->WriteAttributeInteger('FirmwareVariableID', $vid);
        $this->RegisterReference($vid);
        $this->UnregisterVariable('FirmwareList');
        return $vid;
    }

    private function RemoveFirmwareVariable(): void
    {
        $this->UnregisterVariable('FirmwareList');
    }
}
