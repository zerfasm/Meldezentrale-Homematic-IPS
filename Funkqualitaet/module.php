<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Structure.php';
require_once __DIR__ . '/../libs/Airtime.php';
require_once __DIR__ . '/../libs/HookSecurity.php';
require_once __DIR__ . '/../libs/SiteCompare.php';

/**
 * Funkqualitaet Homematic
 *
 *  - Empfangsstaerke je Geraet (RSSI_DEVICE = Geraet hoert CCU, RSSI_PEER = CCU hoert Geraet)
 *    BidCos: live per XML-RPC rssiInfo (wie die Geraeteliste der CCU). Der BidCos-Dienst der CCU (rfd) meldet
 *    geaenderte RSSI-Werte nicht weiter, die Datenpunkte in ReGa und die Symcon-Variablen veralten daher.
 *    HmIP und Fallback: Datenpunkte ueber ReGa (Port 8181), sonst Symcon-Variablen der Homematic-Instanzen
 *  - Funkzugang der BidCos-Geraete (Standard = Funkmodul der CCU, oder LAN-Gateway): INTERFACE/ROAMING aus listDevices
 *  - Duty Cycle der CCU (BidCos per XML-RPC listBidcosInterfaces, HmIP per DUTY_CYCLE_LEVEL)
 *  - Standortvergleich A/B mit CSV-Export (libs/SiteCompare.php)
 *  - Liste "Funkqualität Homematic" im Ordner Servicemeldungen
 */
class Funkqualitaet extends IPSModule
{
    use MeldezentraleAirtime;
    use MeldezentraleHookSecurity;
    use MeldezentraleSiteCompare;

    private const HM_SOCKET = '{A151ECE9-D733-4FB9-AA15-7F7DD10C58AF}';
    private const HM_DEVICE = '{EE4A81C6-5C90-4DB7-AD2F-F6BBD521412E}';
    private const CCU_LOG = '{820A68C6-07FF-4671-9421-2FD3B8B427F0}';
    private const BATTERY_MONITOR = '{275B0407-7363-43DE-81D0-46F7DB84F3DC}';
    private const WEBHOOK = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';
    private const QUALITY = [
        'bad'     => ['schlecht', '#e53935', 0],
        'medium'  => ['mäßig', '#f2b705', 1],
        'good'    => ['gut', '#34a853', 2],
        'unknown' => ['kein Wert', '#9e9e9e', 3]
    ];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyInteger('Interval', 15);
        $this->RegisterPropertyInteger('LimitMedium', -80);
        // bis 1.25 "LimitBad" mit -90; neuer Name, damit der neue Standard auch in bestehenden Instanzen gilt
        $this->RegisterPropertyInteger('LimitPoor', -100);
        $this->RegisterPropertyBoolean('ShowUnknown', false);
        $this->RegisterPropertyBoolean('ShowNoObject', false);
        $this->RegisterPropertyBoolean('ForwardToLog', true);
        $this->RegisterPropertyInteger('ForwardAfter', 3);
        $this->RegisterPropertyBoolean('UseServiceCategory', true);
        $this->RegisterPropertyInteger('ServiceCategoryID', 0);
        $this->RegisterAttributeString('Data', '{}');
        $this->RegisterAttributeInteger('ListVariableID', 0);
        $this->RegisterTimer('Update', 0, 'MZR_Update($_IPS[\'TARGET\']);');
        $this->AirtimeCreate();
        $this->CompareCreate();
        $this->RegisterHookToken();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->RegisterVariableInteger('CountBad', 'Empfang schlecht', '', 10);
        $this->RegisterVariableInteger('CountMedium', 'Empfang mäßig', '', 11);
        $this->RegisterVariableInteger('DutyCycleMax', 'Duty Cycle (höchster Wert)', '~Intensity.100', 12);
        // Schalter fuer die Visu, gleichbedeutend mit den Eigenschaften im Konfigurationsformular
        $this->RegisterVariableBoolean('ShowUnknown', 'Anzeige: Geräte ohne Empfangswert', '~Switch', 20);
        $this->RegisterVariableBoolean('ShowNoObject', 'Anzeige: Geräte ohne Symcon-Objekt (ohne ID)', '~Switch', 21);
        foreach (['ShowUnknown', 'ShowNoObject'] as $ident) {
            $this->EnableAction($ident);
            if ($this->GetValue($ident) !== $this->ReadPropertyBoolean($ident)) {
                $this->SetValue($ident, $this->ReadPropertyBoolean($ident));
            }
        }
        $this->RegisterVariableBoolean('MeasureAirtime', 'Sendezeit messen', '~Switch', 22);
        $this->EnableAction('MeasureAirtime');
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
        if ($Ident == 'MeasureAirtime') {
            $Value ? $this->AirtimeStart() : $this->AirtimePoll(true);
            return;
        }
        if ($Ident == 'ShowUnknown' || $Ident == 'ShowNoObject') {
            $this->SetValue($Ident, (bool) $Value);
            IPS_SetProperty($this->InstanceID, $Ident, (bool) $Value);
            IPS_ApplyChanges($this->InstanceID);
            return;
        }
        throw new Exception('Unbekannte Aktion: ' . $Ident);
    }

    public function GetConfigurationForm()
    {
        return json_encode([
            'elements' => [
                ['type' => 'NumberSpinner', 'name' => 'Interval', 'caption' => 'Aktualisieren alle', 'suffix' => 'Minuten', 'minimum' => 5],
                ['type' => 'NumberSpinner', 'name' => 'LimitMedium', 'caption' => 'Mäßig ab (schlechter als)', 'suffix' => 'dBm'],
                ['type' => 'NumberSpinner', 'name' => 'LimitPoor', 'caption' => 'Schlecht ab (schlechter als)', 'suffix' => 'dBm'],
                ['type' => 'CheckBox', 'name' => 'ShowUnknown', 'caption' => 'Geräte ohne Empfangswert („kein Wert“) in der Liste zeigen'],
                ['type' => 'CheckBox', 'name' => 'ShowNoObject', 'caption' => 'Geräte ohne Symcon-Objekt (ohne ID, z. B. virtuelle Kanäle INT…, HMIP-RCV-50) zeigen'],
                ['type' => 'CheckBox', 'name' => 'ForwardToLog', 'caption' => 'Dauerhaft schlechten Empfang als Hinweis ins Meldeprotokoll CCU schreiben'],
                ['type' => 'NumberSpinner', 'name' => 'ForwardAfter', 'caption' => '… wenn so oft hintereinander schlecht', 'suffix' => 'Prüfungen', 'minimum' => 1],
                ['type' => 'NumberSpinner', 'name' => 'AirtimeHours', 'caption' => 'Sendezeit messen: Dauer', 'suffix' => 'Stunden', 'minimum' => 1, 'maximum' => 24],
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
                ['type' => 'Button', 'caption' => 'Jetzt aktualisieren', 'onClick' => 'MZR_Update($id);'],
                ['type' => 'Button', 'caption' => 'Sendezeit messen: Start', 'onClick' => 'echo MZR_StartAirtime($id);'],
                ['type' => 'Button', 'caption' => 'Sendezeit messen: Stopp', 'onClick' => 'MZR_StopAirtime($id);'],
                ['type' => 'Button', 'caption' => 'Standort A speichern', 'onClick' => 'echo MZR_SaveSite($id, "A");'],
                ['type' => 'Button', 'caption' => 'Standort B speichern', 'onClick' => 'echo MZR_SaveSite($id, "B");'],
                ['type' => 'Button', 'caption' => 'Standortvergleich als CSV-Datei auf dem Symcon-Server speichern', 'onClick' => 'echo MZR_ExportCompare($id);']
            ],
            'status'  => []
        ]);
    }

    private function Start(): void
    {
        $this->SetupStructure();
        $this->SetTimerInterval('Update', max(5, $this->ReadPropertyInteger('Interval')) * 60 * 1000);
        $this->Update();
        $this->AirtimeResume();
        $this->RegisterWebHook();
        $this->RenderCompare();
        $this->SetStatus(102);
    }

    /** Messung der Sendezeit je Geraet starten, Rueckgabe: Text fuer den Benutzer */
    public function StartAirtime()
    {
        return $this->AirtimeStart();
    }

    /** Messung vorzeitig beenden, die CCU protokolliert danach wieder wie vorher */
    public function StopAirtime()
    {
        $this->AirtimePoll(true);
    }

    /** Zwischenstand lesen (Timer) */
    public function PollAirtime()
    {
        $this->AirtimePoll(false);
    }

    /** Standortvergleich: aktuelle Empfangswerte als Standort "A" oder "B" speichern, Rueckgabe: Text fuer den Benutzer */
    public function SaveSite(string $Site)
    {
        $site = strtoupper(trim($Site));
        return $site == 'A' || $site == 'B' ? $this->CompareSave($site) : 'Unbekannter Standort, möglich sind A und B.';
    }

    /** Standortvergleich als CSV auf dem Symcon-Server ablegen, Rueckgabe: Text mit dem Pfad */
    public function ExportCompare()
    {
        $s = $this->CompareState();
        if (!isset($s['A']) && !isset($s['B'])) {
            return 'Noch kein Standort gespeichert.';
        }
        $dir = IPS_GetKernelDir() . 'Meldezentrale';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir . DIRECTORY_SEPARATOR . 'Standortvergleich_' . date('Y-m-d_H-i') . '.csv';
        return @file_put_contents($path, $this->CompareCsv()) === false ? 'Datei konnte nicht geschrieben werden: ' . $path : 'Gespeichert: ' . $path;
    }

    /** Empfang und Duty Cycle neu einlesen */
    public function Update()
    {
        $old = json_decode($this->ReadAttributeString('Data'), true) ?: [];
        $devices = $this->ReadRega();
        if ($devices === null) {
            $devices = $this->ReadSymconVariables();
        }
        $interfaces = $this->ReadInterfaces();
        $devices = $this->ApplyAccess($devices, $interfaces);
        $devices = $this->ApplyLiveRssi($devices);
        $devices = $this->KeepLast($devices, $old['devices'] ?? []);
        $duty = $this->ReadDutyCycle($devices, $interfaces);
        foreach ($devices as $sn => &$d) {
            $d['quality'] = $this->Quality($d['dev'], $d['peer']);
            $d['badCount'] = $d['quality'] == 'bad' ? (($old['devices'][$sn]['badCount'] ?? 0) + 1) : 0;
            if ($d['badCount'] == max(1, $this->ReadPropertyInteger('ForwardAfter'))) {
                $this->Forward($sn, $d);
            }
        }
        unset($d);
        $data = ['checked' => time(), 'devices' => $devices, 'duty' => $duty];
        $this->WriteAttributeString('Data', json_encode($data));
        $max = 0;
        foreach ($duty as $x) {
            $max = max($max, (int) $x['value']);
        }
        $this->SetValue('DutyCycleMax', $max);
        $this->WriteSummary($data);
        $this->Render($data);
        // Batterieliste zeigt dieselben Empfangswerte: bei Aenderung gleich neu zeichnen
        if ($this->RssiValues($old['devices'] ?? []) != $this->RssiValues($devices)
            || $this->LastValues($old['devices'] ?? []) != $this->LastValues($devices)
            || $this->AccessNames($old['devices'] ?? []) != $this->AccessNames($devices)) {
            foreach (IPS_GetInstanceListByModuleID(self::BATTERY_MONITOR) as $id) {
                @IPS_RequestAction($id, 'WriteState', 0);
            }
        }
    }

    /** Seriennummer => [Geraet hoert CCU, CCU hoert Geraet], nur Geraete mit mindestens einem Wert */
    private function RssiValues(array $devices): array
    {
        $out = [];
        foreach ($devices as $sn => $d) {
            if ($d['dev'] !== null || $d['peer'] !== null) {
                $out[$sn] = [$d['dev'], $d['peer']];
            }
        }
        return $out;
    }

    /**
     * Die CCU haelt die Werte aus rssiInfo nur im Arbeitsspeicher. Nach einem Neustart fehlen sie, bis sich das Geraet
     * passend meldet ("Empfang Geraet" steckt nur in Statusmeldungen). Dann gilt der letzte bekannte Wert, mit Datum
     * und nur zur Ansicht: Einstufung, Zaehler und Hinweise richten sich weiter nach aktuellen Werten.
     */
    private function KeepLast(array $devices, array $old): array
    {
        foreach ($devices as $sn => &$d) {
            foreach (['dev', 'peer'] as $k) {
                if (!empty($d['live']) && $d[$k] !== null) {
                    $d['last'][$k] = [$d[$k], time()];
                } elseif (($old[$sn]['last'][$k][1] ?? 0) > ($d['last'][$k][1] ?? 0)) {
                    $d['last'][$k] = $old[$sn]['last'][$k];
                }
            }
        }
        unset($d);
        return $devices;
    }

    /** Seriennummer => [Geraet, CCU], je letzter bekannter Wert [dBm, Zeitpunkt], wo der aktuelle fehlt */
    private function LastValues(array $devices): array
    {
        $out = [];
        foreach ($devices as $sn => $d) {
            $x = [$d['dev'] === null ? ($d['last']['dev'] ?? null) : null, $d['peer'] === null ? ($d['last']['peer'] ?? null) : null];
            if ($x != [null, null]) {
                $out[$sn] = $x;
            }
        }
        return $out;
    }

    /** Seriennummer => Funkzugang als Text, nur BidCos-Geraete mit bekannter Zuordnung */
    private function AccessNames(array $devices): array
    {
        $out = [];
        foreach ($devices as $sn => $d) {
            if (isset($d['access'])) {
                $out[$sn] = $d['access']['name'];
            }
        }
        return $out;
    }

    /** Stand fuer den Tagesbericht neu ablegen, ohne neue Abfrage */
    public function WriteState()
    {
        $this->WriteSummary(json_decode($this->ReadAttributeString('Data'), true) ?: []);
        $this->RenderCompare();
    }

    private function WriteSummary(array $data): void
    {
        // Zaehler, Liste und Tagesbericht zaehlen dieselben (sichtbaren) Geraete
        $devices = $this->Visible($data['devices'] ?? []);
        $duty = $data['duty'] ?? [];
        $bad = [];
        foreach ($devices as $sn => $d) {
            if ($d['quality'] == 'bad') {
                $bad[] = $d + ['sn' => $sn, 'label' => $this->Label($sn)];
            }
        }
        $dutyHigh = array_values(array_filter($duty, function ($x) {
            return $x['value'] >= 80;
        }));
        $cnt = array_fill_keys(array_keys(self::QUALITY), 0);
        foreach ($devices as $d) {
            $cnt[$d['quality']]++;
        }
        $this->SetValue('CountBad', $cnt['bad']);
        $this->SetValue('CountMedium', $cnt['medium']);
        Meldezentrale_WriteSummary($this->InstanceID, 'radio', ['bad' => $bad, 'duty' => $duty, 'dutyHigh' => $dutyHigh, 'counts' => $cnt,
            'rssi' => $this->RssiValues($data['devices'] ?? []), 'rssiLast' => $this->LastValues($data['devices'] ?? []),
            'access' => $this->AccessNames($data['devices'] ?? []), 'limits' => [$this->ReadPropertyInteger('LimitMedium'), $this->ReadPropertyInteger('LimitPoor')]]);
    }

    /** Geraete, die laut den Schaltern in Liste und Zaehlern erscheinen */
    private function Visible(array $devices): array
    {
        $showUnknown = $this->ReadPropertyBoolean('ShowUnknown');
        $showNoObject = $this->ReadPropertyBoolean('ShowNoObject');
        $map = $this->DeviceMap();
        return array_filter($devices, function ($d, $sn) use ($showUnknown, $showNoObject, $map) {
            if (!$showUnknown && ($d['quality'] ?? 'unknown') == 'unknown') {
                return false;
            }
            if (!$showNoObject && !isset($map[$sn])) {
                return false;
            }
            return true;
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** Funkqualitaet als JSON (fuer Skripte und den Tagesbericht) */
    public function GetQuality()
    {
        return $this->ReadAttributeString('Data');
    }

    // ---------------------------------------------------------------------

    private function Hosts(): array
    {
        $hosts = [];
        foreach (IPS_GetInstanceListByModuleID(self::HM_SOCKET) as $sid) {
            $h = (string) @IPS_GetProperty($sid, 'Host');
            if ($h != '') {
                $hosts[$h] = $sid;
            }
        }
        return $hosts;
    }

    /** RSSI aller Geraete per ReGa-Skript; null = ReGa nicht erreichbar */
    private function ReadRega(): ?array
    {
        $script = 'string id; foreach(id, dom.GetObject(ID_DEVICES).EnumUsedIDs()) { var d = dom.GetObject(id); var i = dom.GetObject(d.Interface()); if (i) {'
            . ' string p = i.Name() # "." # d.Address() # ":0."; string a = ""; string b = ""; string c = ""; string t = "0"; string u = "0";'
            . ' var x = dom.GetObject(p # "RSSI_DEVICE"); if (x) { a = x.Value(); t = x.Timestamp().ToInteger(); }'
            . ' var y = dom.GetObject(p # "RSSI_PEER"); if (y) { b = y.Value(); u = y.Timestamp().ToInteger(); }'
            . ' var z = dom.GetObject(p # "DUTY_CYCLE_LEVEL"); if (z) { c = z.Value(); }'
            . ' WriteLine(d.Address() # "\t" # d.HssType() # "\t" # i.Name() # "\t" # a # "\t" # b # "\t" # c # "\t" # t # "\t" # d.Name() # "\t" # u); } }';
        $out = null;
        foreach (array_keys($this->Hosts()) as $host) {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: text/plain', 'content' => $script, 'timeout' => 15]]);
            $res = @file_get_contents('http://' . $host . ':8181/tclrega.exe', false, $ctx);
            if ($res === false) {
                $this->SendDebug('ReGa', $host . ':8181 nicht erreichbar, nutze Symcon-Variablen', 0);
                continue;
            }
            $out = $out ?? [];
            $res = $this->Utf8(substr($res, 0, (int) strpos($res . '<xml>', '<xml>')));
            foreach (preg_split('/\r?\n/', $res) as $line) {
                $p = explode("\t", rtrim($line, "\r"));
                if (count($p) < 7 || $p[0] == '' || strpos($p[0], 'BidCoS') === 0) {
                    continue;
                }
                $out[$p[0]] = [
                    'type'  => $p[1],
                    'proto' => stripos($p[2], 'HmIP') !== false ? 'HmIP' : (stripos($p[2], 'Wired') !== false ? 'Wired' : 'BidCos'),
                    'dev'   => $this->Rssi($p[3]),
                    'peer'  => $this->Rssi($p[4]),
                    'dutyLevel' => $p[5] !== '' ? (float) $p[5] : null,
                    'ts'    => max((int) $p[6], (int) ($p[8] ?? 0)),
                    'name'  => $p[7] ?? ''
                ];
                foreach (['dev' => 6, 'peer' => 8] as $k => $n) {
                    if ($out[$p[0]][$k] !== null && (int) ($p[$n] ?? 0) > 0) {
                        $out[$p[0]]['last'][$k] = [$out[$p[0]][$k], (int) $p[$n]];
                    }
                }
            }
        }
        return $out;
    }

    /** Die CCU liefert Texte je nach Version in ISO-8859-1 */
    private function Utf8(string $s): string
    {
        return preg_match('//u', $s) || !function_exists('mb_convert_encoding') ? $s : mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    }

    /** Einfache Strukturen einer XML-RPC-Antwort als Liste von Feld => Text */
    private function RpcStructs(string $res): array
    {
        $out = [];
        preg_match_all('#<struct>(.*?)</struct>#s', $res, $structs);
        foreach ($structs[1] as $st) {
            $f = [];
            preg_match_all('#<member>\s*<name>([^<]+)</name>\s*<value>\s*(?:<(?:string|i4|int|boolean)>)?([^<]*)#', $st, $m, PREG_SET_ORDER);
            foreach ($m as $mm) {
                $f[trim($mm[1])] = $this->Utf8(html_entity_decode(trim($mm[2]), ENT_QUOTES));
            }
            $out[] = $f;
        }
        return $out;
    }

    /** Funkmodul und LAN-Gateways je CCU: Host => Seriennummer => [ccu, default, name, connected, duty] */
    private function ReadInterfaces(): array
    {
        $out = [];
        foreach ($this->Hosts() as $host => $sid) {
            $res = $this->RpcBidcos((string) $host, $sid, 'listBidcosInterfaces');
            if ($res === null) {
                continue;
            }
            $names = null;
            foreach ($this->RpcStructs($res) as $f) {
                $default = !empty($f['DEFAULT']);
                $ccu = ($f['TYPE'] ?? '') != '' ? $f['TYPE'] == 'CCU2' : $default;
                $name = $f['DESCRIPTION'] ?? '';
                if (!$ccu && $name == '') {
                    $names = $names ?? $this->GatewayNames((string) $host);
                    $name = $names[$f['ADDRESS'] ?? ''] ?? '';
                }
                $out[$host][$f['ADDRESS'] ?? ''] = [
                    'ccu'       => $ccu,
                    'default'   => $default,
                    'name'      => $name,
                    'connected' => ($f['CONNECTED'] ?? '1') !== '0',
                    'duty'      => isset($f['DUTY_CYCLE']) ? (int) $f['DUTY_CYCLE'] : null
                ];
            }
        }
        return $out;
    }

    /**
     * In der CCU vergebene Namen der LAN-Gateways. Nur in der Konfigurationsdatei des BidCos-Dienstes vorhanden;
     * gelesen werden nur Name und Seriennummer, nicht der Sicherheitsschluessel.
     */
    private function GatewayNames(string $host): array
    {
        $script = 'string stdout; string stderr; system.Exec("grep -e ^Type -e ^Name -e ^Serial /etc/config/rfd.conf", &stdout, &stderr); WriteLine(stdout);';
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: text/plain', 'content' => $script, 'timeout' => 10]]);
        $res = @file_get_contents('http://' . $host . ':8181/tclrega.exe', false, $ctx);
        $out = [];
        $name = '';
        $res = $this->Utf8(substr((string) $res, 0, (int) strpos($res . '<xml>', '<xml>')));
        foreach (preg_split('/\r?\n/', $res) as $line) {
            $p = array_map('trim', explode('=', $line, 2));
            if ($p[0] == 'Type') {
                $name = '';
            } elseif ($p[0] == 'Name') {
                $name = $p[1] ?? '';
            } elseif ($p[0] == 'Serial Number') {
                if ($name != '') {
                    $out[$p[1] ?? ''] = $name;
                }
                $name = '';
            }
        }
        return $out;
    }

    /**
     * Funkzugang der BidCos-Geraete. INTERFACE ist die in der CCU eingestellte Zuordnung (Seriennummer des Funkmoduls
     * oder Gateways). Bei ROAMING wechselt das Geraet selbst zum besten Zugang, den momentanen meldet die CCU nicht.
     * Gibt es das zugeordnete Gateway nicht mehr, benutzt die CCU ihren Standard-Zugang.
     */
    private function ApplyAccess(array $devices, array $interfaces): array
    {
        foreach ($this->Hosts() as $host => $sid) {
            if (empty($interfaces[$host])) {
                continue;
            }
            $res = $this->RpcBidcos((string) $host, $sid, 'listDevices');
            if ($res === null) {
                continue;
            }
            $default = '';
            foreach ($interfaces[$host] as $address => $i) {
                $default = $i['default'] ? (string) $address : $default;
            }
            foreach ($this->RpcStructs($res) as $f) {
                $sn = $f['ADDRESS'] ?? '';
                if (($f['PARENT'] ?? '') != '' || !isset($f['INTERFACE'], $devices[$sn]) || $devices[$sn]['proto'] != 'BidCos') {
                    continue;
                }
                $address = $f['INTERFACE'];
                $missing = '';
                if (!isset($interfaces[$host][$address])) {
                    $missing = $address;
                    $address = $default;
                }
                $i = $interfaces[$host][$address] ?? null;
                if ($i === null) {
                    continue;
                }
                $devices[$sn]['access'] = [
                    'address'   => (string) $address,
                    'ccu'       => $i['ccu'],
                    'name'      => $this->AccessName((string) $address, $i),
                    'connected' => $i['connected'],
                    'roaming'   => !empty($f['ROAMING']),
                    'missing'   => $missing
                ];
            }
        }
        return $devices;
    }

    private function AccessName(string $address, array $i): string
    {
        return $i['ccu'] ? 'Standard (CCU)' : 'LAN-Gateway ' . ($i['name'] != '' ? trim(preg_replace('/^LAN[- ]?Gateway\b/i', '', $i['name'])) ?: $address : $address);
    }

    /** XML-RPC-Aufruf ohne oder mit einem Zahlen-Parameter am BidCos-Dienst der CCU (Port 2001); null = nicht lesbar */
    private function RpcBidcos(string $host, int $sid, string $method, ?int $param = null): ?string
    {
        $header = 'Content-Type: text/xml';
        $user = (string) @IPS_GetProperty($sid, 'Username');
        if ($user != '') {
            $header .= "\r\nAuthorization: Basic " . base64_encode($user . ':' . (string) @IPS_GetProperty($sid, 'Password'));
        }
        $body = '<?xml version="1.0"?><methodCall><methodName>' . $method . '</methodName><params>' . ($param !== null ? '<param><value><i4>' . $param . '</i4></value></param>' : '') . '</params></methodCall>';
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => $header, 'content' => $body, 'timeout' => 10]]);
        $res = @file_get_contents('http://' . $host . ':2001/', false, $ctx);
        if ($res === false || strpos($res, 'faultCode') !== false) {
            $this->SendDebug('XML-RPC', $method . ' auf ' . $host . ':2001 nicht lesbar', 0);
            return null;
        }
        return $res;
    }

    /**
     * BidCos-Geraete: aktuelle Werte aus rssiInfo uebernehmen, dieselbe Quelle wie die Geraeteliste der CCU.
     * Aufbau: Geraet => Partner => [Geraet hoert Partner, Partner hoert Geraet], 65536 = unbekannt.
     * Partner koennen auch direkt verknuepfte Geraete sein, es zaehlen nur Funkmodul und Gateways.
     * Bei mehreren zaehlt der Zugang, dem das Geraet zugeordnet ist, sonst der mit dem besten Empfang.
     */
    private function ApplyLiveRssi(array $devices): array
    {
        foreach ($this->Hosts() as $host => $sid) {
            $res = $this->RpcBidcos((string) $host, $sid, 'rssiInfo');
            $xml = $res !== null && function_exists('simplexml_load_string') ? @simplexml_load_string($res) : false;
            if ($xml === false) {
                continue;
            }
            $info = [];
            foreach ($xml->xpath('/methodResponse/params/param/value/struct/member') ?: [] as $m) {
                foreach ($m->xpath('value/struct/member') ?: [] as $p) {
                    $v = $p->xpath('value/array/data/value') ?: [];
                    if (count($v) >= 2) {
                        $info[trim((string) $m->name)][trim((string) $p->name)] = [$this->RpcInt($v[0]), $this->RpcInt($v[1])];
                    }
                }
            }
            foreach ($devices as $sn => &$d) {
                $best = null;
                $other = true;
                $own = ($d['access']['roaming'] ?? true) ? '' : $d['access']['address'];
                foreach ($info[$sn] ?? [] as $partner => [$dev, $peer]) {
                    if (isset($devices[$partner]) && !$this->IsGateway($devices[$partner]['type'])) {
                        continue;
                    }
                    $x = [$this->Rssi($dev), $this->Rssi($peer)];
                    if ($x != [null, null] && (string) $partner === $own) {
                        $best = $x;
                        $other = false;
                        break;
                    }
                    if ($x != [null, null] && ($best === null || max($x[0] ?? -999, $x[1] ?? -999) > max($best[0] ?? -999, $best[1] ?? -999))) {
                        $best = $x;
                    }
                }
                if ($best !== null) {
                    [$d['dev'], $d['peer']] = $best;
                    $d['live'] = true;
                    $d['other'] = $other && $own !== '';
                }
            }
            unset($d);
        }
        return $devices;
    }

    private function RpcInt(SimpleXMLElement $v): string
    {
        return trim(count($v->children()) > 0 ? (string) $v->children()[0] : (string) $v);
    }

    private function IsGateway(string $type): bool
    {
        return (bool) preg_match('/^(HM-LGW|HM-CFG|HM-MOD-RPI|HMLGW|CCU|RPI-RF)/i', $type);
    }

    /** Fallback: RSSI-Variablen der Homematic-Instanzen in Symcon */
    private function ReadSymconVariables(): array
    {
        $out = [];
        foreach (IPS_GetInstanceListByModuleID(self::HM_DEVICE) as $iid) {
            $address = (string) @IPS_GetProperty($iid, 'Address');
            $sn = explode(':', $address)[0];
            if ($sn == '') {
                continue;
            }
            $out[$sn] = $out[$sn] ?? ['type' => '', 'proto' => ((int) @IPS_GetProperty($iid, 'Protocol')) == 2 ? 'HmIP' : 'BidCos', 'dev' => null, 'peer' => null, 'dutyLevel' => null, 'ts' => 0, 'name' => ''];
            foreach (['RSSI_DEVICE' => 'dev', 'RSSI_PEER' => 'peer', 'DUTY_CYCLE_LEVEL' => 'dutyLevel'] as $ident => $k) {
                $vid = @IPS_GetObjectIDByIdent($ident, $iid);
                if ($vid) {
                    $out[$sn][$k] = $k == 'dutyLevel' ? (float) GetValue($vid) : $this->Rssi((string) GetValue($vid));
                    $out[$sn]['ts'] = max($out[$sn]['ts'], (int) (IPS_GetVariable($vid)['VariableUpdated'] ?? 0));
                }
            }
        }
        return $out;
    }

    /** Duty Cycle: BidCos-Funkmodule und Gateways per XML-RPC, HmIP per DUTY_CYCLE_LEVEL */
    private function ReadDutyCycle(array $devices, array $interfaces): array
    {
        $out = [];
        foreach ($interfaces as $list) {
            foreach ($list as $address => $i) {
                if ($i['duty'] !== null) {
                    $out[] = ['name' => $i['ccu'] ? 'CCU (BidCos)' : $this->AccessName((string) $address, $i), 'value' => $i['duty'], 'connected' => $i['connected']];
                }
            }
        }
        foreach ($devices as $sn => $d) {
            if ($d['dutyLevel'] !== null) {
                $out[] = ['name' => ($d['name'] ?: $this->Label($sn)) . ' (HmIP)', 'value' => (int) round($d['dutyLevel']), 'connected' => true];
            }
        }
        return $out;
    }

    /** RSSI-Rohwert -> dBm oder null (0, 1, 65536 und Werte ausserhalb -127..-1 bedeuten "unbekannt") */
    private function Rssi(string $v): ?int
    {
        if ($v === '' || !is_numeric($v)) {
            return null;
        }
        $n = (int) round((float) $v);
        return ($n <= -1 && $n >= -127) ? $n : null;
    }

    private function Quality(?int $dev, ?int $peer): string
    {
        $vals = array_filter([$dev, $peer], function ($x) {
            return $x !== null;
        });
        if (!$vals) {
            return 'unknown';
        }
        $worst = min($vals);
        if ($worst < $this->ReadPropertyInteger('LimitPoor')) {
            return 'bad';
        }
        return $worst < $this->ReadPropertyInteger('LimitMedium') ? 'medium' : 'good';
    }

    private function Forward(string $sn, array $d): void
    {
        if (!$this->ReadPropertyBoolean('ForwardToLog') || !function_exists('MZC_AddMessage')) {
            return;
        }
        $vals = [];
        if ($d['dev'] !== null) {
            $vals[] = 'Gerät ' . $d['dev'] . ' dBm';
        }
        if ($d['peer'] !== null) {
            $vals[] = 'CCU ' . $d['peer'] . ' dBm';
        }
        foreach (IPS_GetInstanceListByModuleID(self::CCU_LOG) as $log) {
            @MZC_AddMessage($log, 'NOTIFY', 'REACH', $this->Label($sn), 'Schlechter Funkempfang (' . implode(', ', $vals) . ') · ' . $sn);
        }
    }

    /** Seriennummer -> [Name (Raum), Instanz-ID] aus den Homematic-Instanzen */
    private function DeviceMap(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (IPS_GetInstanceListByModuleID(self::HM_DEVICE) as $iid) {
                $address = (string) @IPS_GetProperty($iid, 'Address');
                $sn = explode(':', $address)[0];
                $ch = (int) (explode(':', $address)[1] ?? 0);
                if ($sn != '' && (!isset($map[$sn]) || $map[$sn]['ch'] == 0 || ($ch != 0 && $ch < $map[$sn]['ch']))) {
                    $p = IPS_GetParent($iid);
                    $map[$sn] = ['ch' => $ch, 'id' => $iid, 'label' => IPS_GetName($iid) . ($p > 0 ? ' (' . IPS_GetName($p) . ')' : '')];
                }
            }
        }
        return $map;
    }

    private function Label(string $sn): string
    {
        return $this->DeviceMap()[$sn]['label'] ?? $sn;
    }

    // ---------------------------------------------------------------------

    private function Render(array $data): void
    {
        $vid = $this->ListVariable();
        $html = Meldezentrale_Font($this->Html($data));
        if ($vid > 0 && GetValue($vid) !== $html) {
            SetValueString($vid, $html);
        }
    }

    private function Html(array $data): string
    {
        $css = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,.25);vertical-align:middle';
        $tag = 'font-size:.8em;padding:0 6px;border-radius:8px;border:1px solid rgba(128,128,128,.6);margin-left:4px;opacity:.85';
        $td = '<td style="' . $css . '">';
        $bar = function (?int $v, string $arrow, ?array $last) {
            if ($v === null && $last !== null) {
                return '<span style="opacity:.55;white-space:nowrap" title="Letzter bekannter Wert, die CCU hat gerade keinen aktuellen">' . $last[0] . ' dBm ' . $arrow . ' <span style="font-size:.85em">vom ' . date('d.m. H:i', $last[1]) . '</span></span>';
            }
            if ($v === null) {
                return '<span style="opacity:.55">– ' . $arrow . '</span>';
            }
            $c = Meldezentrale_RssiColor($v, $this->ReadPropertyInteger('LimitMedium'), $this->ReadPropertyInteger('LimitPoor'));
            $pct = max(5, min(100, (int) round(($v + 100) * 2)));
            return '<span style="white-space:nowrap">' . $v . ' dBm ' . $arrow . ' <span style="display:inline-block;width:50px;height:7px;border-radius:4px;background:rgba(128,128,128,.25);margin-left:4px;vertical-align:middle;overflow:hidden"><i style="display:block;height:100%;width:' . $pct . '%;background:' . $c . '"></i></span></span>';
        };
        $all = $data['devices'] ?? [];
        $data['devices'] = $this->Visible($all);
        $count = array_fill_keys(array_keys(self::QUALITY), 0);
        foreach ($data['devices'] as $d) {
            $count[$d['quality']]++;
        }
        $out = '<div style="font-weight:bold;margin-bottom:6px">Funkqualität Homematic <span style="opacity:.6;font-weight:normal;font-size:.85em">· aktualisiert ' . date('d.m.Y H:i', $data['checked']) . '</span></div>'
            . '<div style="display:flex;gap:8px;margin-bottom:8px;flex-wrap:wrap">';
        $duty = '';
        foreach ($data['duty'] as $x) {
            $c = $x['value'] >= 80 ? '#e53935' : ($x['value'] >= 50 ? '#f2b705' : '#34a853');
            $duty .= '<div style="margin-top:4px">' . htmlspecialchars($x['name']) . ' <span style="display:inline-block;width:120px;height:8px;border-radius:4px;background:rgba(128,128,128,.25);vertical-align:middle;margin:0 6px;overflow:hidden"><i style="display:block;height:100%;width:' . max(2, min(100, $x['value'])) . '%;background:' . $c . '"></i></span>' . $x['value'] . ' %'
                . (!$x['connected'] ? ' <b style="color:#e53935">getrennt</b>' : '') . '</div>';
        }
        $out .= '<div style="flex:1.4;min-width:260px;padding:8px;border-radius:8px;background:rgba(128,128,128,.08)"><b>Duty Cycle</b>' . ($duty ?: '<div style="opacity:.6;margin-top:4px">nicht abfragbar</div>') . '</div>';
        foreach (['bad', 'medium', 'good'] as $q) {
            [$l, $c] = self::QUALITY[$q];
            $out .= '<div style="flex:1;padding:6px;border-radius:8px;text-align:center;background:' . $c . '22"><b style="display:block;font-size:1.4em;color:' . $c . '">' . $count[$q] . '</b>' . $l . '</div>';
        }
        $out .= '</div>';
        $hidden = count($all) - count($data['devices']);
        if ($hidden > 0) {
            $out .= '<div style="opacity:.6;font-size:.85em;margin-bottom:4px">' . $hidden . ' Gerät' . ($hidden > 1 ? 'e' : '') . ' ohne Empfangswert oder ohne Symcon-Objekt ausgeblendet (Schalter „Anzeige: …“)</div>';
        }
        $live = array_filter($data['devices'], function ($d) {
            return !empty($d['live']);
        });
        $noDev = count(array_filter($live, function ($d) {
            return $d['dev'] === null;
        }));
        if ($noDev > 0 && $noDev * 2 >= count($live)) {
            $out .= '<div style="font-size:.85em;margin-bottom:4px;opacity:.8">Für ' . $noDev . ' von ' . count($live) . ' BidCos-Geräten hat die CCU gerade keinen Wert „Empfang Gerät ↓“. Das ist nach einem Neustart der CCU normal, die Werte kommen mit der nächsten Statusmeldung des Geräts zurück.</div>';
        }
        $map = $this->DeviceMap();
        $rows = '';
        $devs = $data['devices'];
        uksort($devs, function ($a, $b) use ($devs) {
            $wa = min(array_filter([$devs[$a]['dev'], $devs[$a]['peer'], 0], 'is_int'));
            $wb = min(array_filter([$devs[$b]['dev'], $devs[$b]['peer'], 0], 'is_int'));
            return [self::QUALITY[$devs[$a]['quality']][2], $wa] <=> [self::QUALITY[$devs[$b]['quality']][2], $wb];
        });
        foreach ($devs as $sn => $d) {
            [$l, $c, $rank] = self::QUALITY[$d['quality']];
            $worst = min(array_filter([$d['dev'], $d['peer'], 0], function ($x) {
                return $x !== null;
            }));
            $rows .= '<tr>'
                . '<td style="' . $css . '" data-s="' . ($rank * 1000 + 200 + $worst) . '"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;background:' . $c . '"></span>' . $l . '</td>'
                . $td . htmlspecialchars($map[$sn]['label'] ?? ($d['name'] ?: $sn)) . '</td>'
                . $td . ($map[$sn]['id'] ?? '') . '</td>'
                . '<td style="' . $css . ';font-family:monospace">' . htmlspecialchars($sn) . '</td>'
                . $td . htmlspecialchars($d['type'] ?: '?') . '<span style="' . $tag . '">' . $d['proto'] . '</span></td>'
                . $this->AccessCell($d, $css)
                . '<td style="' . $css . '" data-s="' . ($d['dev'] ?? $d['last']['dev'][0] ?? '') . '">' . $bar($d['dev'], '↓', $d['last']['dev'] ?? null) . '</td>'
                . '<td style="' . $css . '" data-s="' . ($d['peer'] ?? $d['last']['peer'][0] ?? '') . '">' . $bar($d['peer'], '↑', $d['last']['peer'] ?? null) . '</td>'
                . (!empty($d['live'])
                    ? '<td style="' . $css . '" data-s="' . (int) $data['checked'] . '" title="Direkt von der CCU gelesen, wie in der Geräteliste der CCU">' . date('d.m.Y H:i', $data['checked']) . '</td>'
                    : '<td style="' . $css . ($d['ts'] < $data['checked'] - 86400 ? ';opacity:.55' : '') . '" data-s="' . (int) $d['ts'] . '" title="Gespeicherter Wert der CCU, Zeitpunkt der letzten Übertragung">' . ($d['ts'] > 0 ? date('d.m.Y H:i', $d['ts']) : '') . '</td>')
                . '</tr>';
        }
        if ($rows == '') {
            $rows = '<tr><td colspan="9" style="' . $css . ';opacity:.6">Keine Geräte ' . (count($all) > 0 ? 'zum Anzeigen (' . count($all) . ' ausgeblendet über „Anzeige: …“)' : 'mit Empfangswerten gefunden (ReGa Port 8181 erreichbar?)') . '</td></tr>';
        }
        $th = '<tr style="text-align:left;opacity:.7"><th>Qualität</th><th>Gerät</th><th>ID</th><th>Seriennr.</th><th>Typ</th><th>Funkzugang</th><th title="So gut hört das Gerät die CCU">Empfang Gerät ↓</th><th title="So gut hört die CCU das Gerät">Empfang CCU ↑</th><th>Wert vom</th></tr>';
        return $out . '<table class="mzsort" data-key="rssi' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $rows . '</table>' . Meldezentrale_SortScript();
    }

    private function AccessCell(array $d, string $css): string
    {
        $a = $d['access'] ?? null;
        if ($a === null) {
            $title = $d['proto'] == 'HmIP' ? 'Standard oder LAN-Gateway gibt es nur bei BidCos-Geräten' : 'Zuordnung nicht lesbar';
            return '<td style="' . $css . '" data-s="" title="' . $title . '"><span style="opacity:.55">–</span></td>';
        }
        $small = '<div style="font-size:.85em;';
        $out = ($a['ccu'] ? '' : '<b style="font-weight:600">') . htmlspecialchars($a['name']) . ($a['ccu'] ? '' : '</b>');
        if (!$a['connected']) {
            $out .= $small . 'color:#e53935">getrennt</div>';
        }
        if ($a['missing'] != '') {
            $out .= $small . 'opacity:.7">zugeordnetes Gateway ' . htmlspecialchars($a['missing']) . ' fehlt</div>';
        }
        if (!empty($d['other'])) {
            $out .= $small . 'opacity:.7" title="Für den zugeordneten Zugang hat die CCU keinen Empfangswert">Empfang von anderem Zugang</div>';
        }
        if ($a['roaming']) {
            $out .= $small . 'opacity:.7" title="Das Gerät darf den Zugang wechseln. Welchen es gerade nutzt, meldet die CCU nicht.">wechselt automatisch</div>';
        }
        return '<td style="' . $css . '" data-s="' . htmlspecialchars($a['name']) . '" title="Seriennummer des Funkzugangs: ' . htmlspecialchars($a['address']) . '">' . $out . '</td>';
    }

    private function ListVariable(): int
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            $this->RegisterVariableString('RadioList', 'Funkqualität Homematic', '~HTMLBox', 30);
            return $this->GetIDForIdent('RadioList');
        }
        $vid = $this->ReadAttributeInteger('ListVariableID');
        if ($vid > 0 && IPS_VariableExists($vid)) {
            return $vid;
        }
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return 0;
        }
        $this->SetupStructure();
        return $this->ReadAttributeInteger('ListVariableID');
    }

    private function SetupStructure(): void
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            $this->RegisterVariableString('AirtimeList', 'Sendezeit je Gerät', '~HTMLBox', 31);
            $this->RegisterVariableString('CompareList', 'Standortvergleich Empfang', '~HTMLBox', 32);
            return;
        }
        $cat = Meldezentrale_FindServiceCategory($this->ReadPropertyInteger('ServiceCategoryID'));
        if (IPS_GetParent($this->InstanceID) != $cat) {
            IPS_SetParent($this->InstanceID, $cat);
        }
        $vid = Meldezentrale_ListVariable($cat, 'Funk' . $this->InstanceID, 'Funkqualität Homematic', 108);
        $this->WriteAttributeInteger('ListVariableID', $vid);
        $this->RegisterReference($vid);
        $this->UnregisterVariable('RadioList');
        $vid = Meldezentrale_ListVariable($cat, 'Sendezeit' . $this->InstanceID, 'Sendezeit je Gerät (Duty Cycle)', 109);
        $this->WriteAttributeInteger('AirtimeVariableID', $vid);
        $this->RegisterReference($vid);
        $this->UnregisterVariable('AirtimeList');
        $vid = Meldezentrale_ListVariable($cat, 'Standort' . $this->InstanceID, 'Standortvergleich Empfang', 110);
        $this->WriteAttributeInteger('CompareVariableID', $vid);
        $this->RegisterReference($vid);
        $this->UnregisterVariable('CompareList');
    }

    private function HookPath(): string
    {
        return '/hook/funkqualitaet' . $this->InstanceID;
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
        $action = $this->HookCheck(['savea', 'saveb', 'csv']);
        if ($action === null) {
            return;
        }
        try {
            if ($action == 'csv') {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="Standortvergleich_' . date('Y-m-d_H-i') . '.csv"');
                header('Cache-Control: no-store');
                echo $this->CompareCsv();
                return;
            }
            // Doppelklicks abfangen, jeder Aufruf fragt die CCU ab
            if ($this->HookCooldown($action, 5)) {
                $this->CompareSave($action == 'savea' ? 'A' : 'B');
            }
            echo 'OK';
        } catch (Throwable $e) {
            $this->LogMessage('WebHook: ' . $e->getMessage(), KL_ERROR);
            http_response_code(500);
            echo 'Fehler';
        }
    }
}
