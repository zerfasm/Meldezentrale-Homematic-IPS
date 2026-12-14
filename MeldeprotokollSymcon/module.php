<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/MeldeBase.php';

/**
 * Meldeprotokoll IP-Symcon
 *
 * Quellen:
 *  - Logmeldungen des Symcon-Kernels (KL_*), gelesen per IPS_GetSnapshotChanges
 *  - Instanzen im Fehlerzustand (Status >= 200)
 *  - optional: weitere Batterie-Variablen (z. B. Zigbee, Shelly)
 */
class MeldeprotokollSymcon extends MeldezentraleBase
{
    private const KL_MAP = [
        10205 => 'ERROR',   // KL_ERROR
        10204 => 'WARNING', // KL_WARNING
        10202 => 'SUCCESS', // KL_SUCCESS
        10203 => 'NOTIFY',  // KL_NOTIFY
        10207 => 'CUSTOM',  // KL_CUSTOM
        10201 => 'NOTIFY'   // KL_MESSAGE (nur wenn aktiviert)
    ];

    protected function ListTitle(): string
    {
        return 'IP-Symcon';
    }

    protected function TileTitle(): string
    {
        return 'Meldungen IP-Symcon';
    }

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('Interval', 5);
        $this->RegisterPropertyBoolean('IncludeMessage', false);
        $this->RegisterPropertyBoolean('WatchInstanceStatus', true);
        $this->RegisterPropertyString('BatteryVariables', '[]');

        $this->RegisterAttributeString('WatchedVariables', '[]');
        $this->RegisterTimer('Poll', 0, 'MZS_Poll($_IPS[\'TARGET\']);');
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
        if ($Message == VM_UPDATE) {
            $this->CheckBatteryVariable($SenderID, $Data[0]);
        }
    }

    public function GetConfigurationForm()
    {
        $elements = [
            ['type' => 'Label', 'caption' => 'Liest alle Meldungen aus dem IP-Symcon-Meldungsfenster bzw. Logfile und überwacht Instanzen im Fehlerzustand.'],
            ['type' => 'NumberSpinner', 'name' => 'Interval', 'caption' => 'Abfrageintervall', 'suffix' => 'Sekunden', 'minimum' => 1],
            ['type' => 'CheckBox', 'name' => 'IncludeMessage', 'caption' => 'Auch normale Meldungen (MESSAGE) als Hinweis übernehmen'],
            ['type' => 'CheckBox', 'name' => 'WatchInstanceStatus', 'caption' => 'Instanzen im Fehlerzustand als aktive Störung führen (z. B. Gateway getrennt)'],
            [
                'type'    => 'ExpansionPanel',
                'caption' => 'Weitere Batterie-Variablen (Nicht-Homematic-Geräte)',
                'items'   => [
                    ['type' => 'Label', 'caption' => 'Boolean: true = Batterie schwach. Zahl: unter der Schwelle (z. B. Prozent) = Batterie schwach.'],
                    [
                        'type'     => 'List',
                        'name'     => 'BatteryVariables',
                        'rowCount' => 6,
                        'add'      => true,
                        'delete'   => true,
                        'columns'  => [
                            ['caption' => 'Variable', 'name' => 'VariableID', 'width' => 'auto', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                            ['caption' => 'Schwelle', 'name' => 'Threshold', 'width' => '120px', 'add' => 20, 'edit' => ['type' => 'NumberSpinner']]
                        ]
                    ]
                ]
            ]
        ];
        return json_encode([
            'elements' => array_merge($elements, $this->CommonFormElements()),
            'actions'  => $this->CommonFormActions(),
            'status'   => []
        ]);
    }

    // ---------------------------------------------------------------------

    private function Start(): void
    {
        $this->InitialSnapshot();
        $this->SetTimerInterval('Poll', max(1, $this->ReadPropertyInteger('Interval')) * 1000);
        if ($this->ReadPropertyBoolean('WatchInstanceStatus')) {
            $this->ScanInstanceStatus();
        } else {
            foreach ($this->ActiveKeys('INST:') as $key) {
                $this->ClearActive($key);
            }
        }
        $this->RegisterBatteryVariables();
        $this->SetStatus(102);
    }

    /** Groesse, ab der ein Rueckstand nicht mehr einzeln verarbeitet, sondern uebersprungen wird */
    private const MAX_BACKLOG = 4 * 1024 * 1024;

    /**
     * Auf den neuesten Stand setzen, ohne den ganzen Nachrichtenpuffer zu verarbeiten.
     * Bevorzugt IPS_GetSnapshot() (liefert den aktuellen Zeitstempel wie fuer das WebFront),
     * sonst den hoechsten Zeitstempel aus IPS_GetSnapshotChanges(0).
     */
    private function InitialSnapshot(): void
    {
        $this->RaiseMemoryLimit();
        $ts = 0;
        if (function_exists('IPS_GetSnapshot')) {
            $snap = @IPS_GetSnapshot();
            if (is_string($snap) && preg_match('/^\s*\{\s*"timestamp"\s*:\s*(\d+)/i', $snap, $m)) {
                $ts = (int) $m[1];
            } elseif (is_string($snap) && preg_match('/"timestamp"\s*:\s*(\d+)/i', substr($snap, 0, 4096), $m)) {
                $ts = (int) $m[1];
            }
            unset($snap);
        }
        if ($ts == 0) {
            $raw = @IPS_GetSnapshotChanges(0);
            $ts = is_string($raw) ? $this->NewestTimeStamp($raw) : 0;
            unset($raw);
        }
        if ($ts > 0) {
            $this->SetBuffer('TimeStamp', (string) $ts);
        }
        $this->SetBuffer('PollRunning', '');
    }

    /** Hoechster Zeitstempel in einer Antwort von IPS_GetSnapshotChanges, ohne sie komplett zu dekodieren */
    private function NewestTimeStamp(string $raw): int
    {
        $max = 0;
        $len = strlen($raw);
        // Anfang und Ende reichen (Liste ist nach Zeitstempel sortiert), bei kleinen Antworten alles
        $parts = $len <= 262144 ? [$raw] : [substr($raw, 0, 131072), substr($raw, -131072)];
        foreach ($parts as $part) {
            if (preg_match_all('/"TimeStamp"\s*:\s*(\d+)/', $part, $m)) {
                $max = max($max, (int) max($m[1]));
            }
        }
        return $max;
    }

    /** Puffer fuer den Abruf; das Standardlimit von Symcon (32 MB) reicht bei Rueckstand nicht */
    private function RaiseMemoryLimit(): void
    {
        $cur = (string) ini_get('memory_limit');
        if ($cur !== '-1' && $this->Bytes($cur) < 256 * 1024 * 1024) {
            @ini_set('memory_limit', '256M');
        }
    }

    private function Bytes(string $v): int
    {
        $n = (int) $v;
        switch (strtoupper(substr(trim($v), -1))) {
            case 'G':
                return $n * 1073741824;
            case 'M':
                return $n * 1048576;
            case 'K':
                return $n * 1024;
        }
        return $n;
    }

    /** Vom Timer aufgerufen */
    public function Poll()
    {
        $ts = (int) $this->GetBuffer('TimeStamp');
        // Ist der letzte Lauf abgebrochen (z. B. Speicher), nicht erneut denselben Rueckstand holen, sondern neu aufsetzen
        if ($ts == 0 || $this->GetBuffer('PollRunning') != '') {
            if ($ts > 0) {
                $this->Skipped('Der letzte Abruf ist abgebrochen');
            }
            $this->InitialSnapshot();
            return;
        }
        $this->SetBuffer('PollRunning', (string) time());
        $this->RaiseMemoryLimit();
        $raw = @IPS_GetSnapshotChanges($ts);
        if ($raw === false || $raw == '') {
            // Puffer uebergelaufen (zu lange nicht abgefragt) -> neu aufsetzen
            $this->SendDebug('Poll', 'Snapshot nicht verfügbar, setze neu auf', 0);
            $this->InitialSnapshot();
            return;
        }
        if (strlen($raw) > self::MAX_BACKLOG) {
            // Rueckstand zu gross: nicht dekodieren (wuerde ein Vielfaches an Speicher brauchen), auf neuesten Stand springen
            $newest = $this->NewestTimeStamp($raw);
            $mb = round(strlen($raw) / 1048576, 1);
            unset($raw);
            if ($newest > $ts) {
                $this->SetBuffer('TimeStamp', (string) $newest);
                $this->SetBuffer('PollRunning', '');
            } else {
                $this->InitialSnapshot();
            }
            $this->Skipped('Rückstand von ' . str_replace('.', ',', (string) $mb) . ' MB');
            return;
        }
        $changes = json_decode($raw, true);
        unset($raw);
        if (!is_array($changes)) {
            $this->InitialSnapshot();
            return;
        }
        // Zeitstempel sofort weitersetzen, damit ein Fehler bei der Auswertung nicht zum Dauer-Rueckstand fuehrt
        $last = $ts;
        foreach ($changes as $c) {
            $last = max($last, (int) ($c['TimeStamp'] ?? 0));
        }
        $this->SetBuffer('TimeStamp', (string) $last);
        $this->SetBuffer('PollRunning', '');

        $includeMessage = $this->ReadPropertyBoolean('IncludeMessage');
        $watchStatus = $this->ReadPropertyBoolean('WatchInstanceStatus');
        foreach ($changes as $c) {
            if ((int) ($c['TimeStamp'] ?? 0) <= $ts) {
                continue;
            }
            $sender = (int) $c['SenderID'];
            $msg = (int) $c['Message'];
            if ($sender == $this->InstanceID || $this->IsOwnInstance($sender)) {
                continue;
            }

            if (isset(self::KL_MAP[$msg])) {
                if ($msg == 10201 && !$includeMessage) {
                    continue;
                }
                $this->HandleLogMessage($sender, self::KL_MAP[$msg], $c['Data']);
            } elseif ($watchStatus && $msg == IM_CHANGESTATUS) {
                $this->HandleInstanceStatus($sender, (int) $c['Data'][0]);
            }
        }
        $this->SetBuffer('PollRunning', '');
    }

    /** Uebersprungene Logmeldungen einmal (hoechstens stuendlich) im Protokoll vermerken */
    private function Skipped(string $why): void
    {
        $this->SendDebug('Poll', $why . ' – übersprungen', 0);
        if (time() - (int) $this->GetBuffer('SkippedLogged') < 3600) {
            return;
        }
        $this->SetBuffer('SkippedLogged', (string) time());
        $this->AddEntry('WARNING', 'SYSTEM', 'Meldeprotokoll IP-Symcon', $why . ': Logmeldungen aus diesem Zeitraum wurden übersprungen, die Abfrage läuft ab jetzt normal weiter.', 'MZS:SKIPPED:' . time());
    }

    private function HandleLogMessage(int $senderID, string $sev, array $data): void
    {
        $senderText = trim((string) ($data[0] ?? ''));
        $text = trim((string) ($data[1] ?? ''));
        $ts = isset($data[2]) ? (int) $data[2] : time();
        if ($text == '') {
            return;
        }

        $topic = 'SYSTEM';
        $source = $senderText;
        $oid = 0;
        if ($senderID > 0 && IPS_ObjectExists($senderID)) {
            $oid = $senderID;
            $source = $this->ObjectLabel($senderID);
            if (IPS_ScriptExists($senderID)) {
                $topic = 'SCRIPT';
            }
        }
        if (preg_match('/script|php|ablaufplan|flow/i', $senderText)) {
            $topic = 'SCRIPT';
        }
        // Objekt-ID aus dem Text holen, z. B. Skriptpfad ".../12345.ips.php" oder "#12345"
        if ($oid == 0 && ($guess = $this->GuessObjectID($senderText, $text)) > 0) {
            $oid = $guess;
            if (IPS_ScriptExists($oid)) {
                $topic = 'SCRIPT';
            }
            if ($source == '' || preg_match('/^(php|scriptengine)$/i', $source)) {
                $source = $this->ObjectLabel($oid);
            }
        }
        if ($source == '') {
            $source = 'IP-Symcon';
        }
        $this->AddEntry($sev, $topic, $source, $text, '', 'event', $ts, $oid);
    }

    private function HandleInstanceStatus(int $id, int $status): void
    {
        if (!IPS_InstanceExists($id)) {
            return;
        }
        $key = 'INST:' . $id;
        if ($status >= 200) {
            $this->SetActive($key, 'ERROR', 'REACH', $this->ObjectLabel($id), 'Instanz im Fehlerzustand (Status ' . $status . ')', null, $id);
        } else {
            $this->ClearActive($key, $status == 102 ? 'Instanz wieder aktiv' : '');
        }
    }

    private function ScanInstanceStatus(): void
    {
        $bad = [];
        foreach (IPS_GetInstanceList() as $id) {
            if ($this->IsOwnInstance($id)) {
                continue;
            }
            $status = IPS_GetInstance($id)['InstanceStatus'];
            if ($status >= 200) {
                $bad['INST:' . $id] = true;
                $this->HandleInstanceStatus($id, $status);
            }
        }
        // Zustaende von geloeschten oder reparierten Instanzen aufraeumen
        foreach ($this->ActiveKeys('INST:') as $key) {
            if (!isset($bad[$key])) {
                $id = (int) substr($key, 5);
                $this->ClearActive($key, IPS_InstanceExists($id) ? 'Instanz wieder aktiv' : '');
            }
        }
    }

    // ---------------------------------------------------------------------
    // Batterie-Variablen
    // ---------------------------------------------------------------------

    private function BatteryConfig(): array
    {
        $cfg = [];
        $list = json_decode($this->ReadPropertyString('BatteryVariables'), true);
        foreach (is_array($list) ? $list : [] as $row) {
            $vid = (int) ($row['VariableID'] ?? 0);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $cfg[$vid] = (float) ($row['Threshold'] ?? 20);
            }
        }
        return $cfg;
    }

    private function RegisterBatteryVariables(): void
    {
        $old = json_decode($this->ReadAttributeString('WatchedVariables'), true) ?: [];
        foreach ($old as $vid) {
            $this->UnregisterMessage((int) $vid, VM_UPDATE);
        }
        $cfg = $this->BatteryConfig();
        foreach ($cfg as $vid => $th) {
            $this->RegisterMessage($vid, VM_UPDATE);
            $this->CheckBatteryVariable($vid, GetValue($vid));
        }
        $this->WriteAttributeString('WatchedVariables', json_encode(array_keys($cfg)));
        foreach ($this->ActiveKeys('BAT:') as $key) {
            if (!isset($cfg[(int) substr($key, 4)])) {
                $this->ClearActive($key);
            }
        }
    }

    private function CheckBatteryVariable(int $vid, $value): void
    {
        $cfg = $this->BatteryConfig();
        if (!isset($cfg[$vid])) {
            return;
        }
        $low = is_bool($value) ? $value : ((float) $value < $cfg[$vid]);
        // Geraet = Instanz ueber der Variable, sonst die Variable selbst
        $parent = IPS_GetParent($vid);
        $source = ($parent > 0 && IPS_InstanceExists($parent)) ? $this->ObjectLabel($parent) : $this->ObjectLabel($vid);
        $key = 'BAT:' . $vid;
        if ($low) {
            $text = is_bool($value) ? 'Batterie schwach' : 'Batterie schwach (' . GetValueFormatted($vid) . ')';
            $this->SetActive($key, 'WARNING', 'BATTERY', $source, $text, null, ($parent > 0 && IPS_InstanceExists($parent)) ? $parent : $vid);
        } else {
            $this->ClearActive($key, 'Batterie wieder in Ordnung');
        }
    }
}
