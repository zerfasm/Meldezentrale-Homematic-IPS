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
        $this->RegisterTimer('Poll', 0, 'MZC_UpdateServiceMessages($_IPS[\'TARGET\']);');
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
            ['type' => 'Button', 'caption' => 'Geräte neu einlesen', 'onClick' => 'MZC_Rescan($id);']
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
                    $this->HandleMaintenanceVariable($vid, GetValue($vid));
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
        // Verschwundene Servicemeldungen beenden (nur wenn alle Sockets gelesen werden konnten)
        if (!$failed) {
            foreach ($this->ActiveKeys('HM:') as $key) {
                if (isset($current[$key])) {
                    continue;
                }
                // Wird die Meldung noch von einer Wartungsvariable gehalten? Dann nicht beenden.
                if ($this->HeldByVariable($key)) {
                    continue;
                }
                $code = substr($key, strrpos($key, ':') + 1);
                $this->ClearActive($key, self::CODES[$code][3] ?? 'Servicemeldung behoben');
            }
            if ($this->GetStatus() != 102) {
                $this->SetStatus(102);
            }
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
            $this->RaiseCode($serial, $address, $code, $value, $vid);
        } else {
            $this->ClearActive($key, self::CODES[$code][3] ?? 'Störung behoben');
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
}
