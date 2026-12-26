<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Structure.php';

/**
 * Tagesbericht der Meldezentrale
 *
 * Einmal taeglich zur eingestellten Uhrzeit: Push-Nachricht mit den Zahlen, optional E-Mail mit Details.
 * Sammelt aus allen Instanzen der Meldezentrale: aktive Stoerungen, Batterien, Firmware- und Symcon-Updates,
 * Funde der Systempruefung und Geraete mit schlechtem Funk. Der letzte Bericht steht als Variable im Ordner Servicemeldungen.
 */
class Tagesbericht extends IPSModule
{
    private const MOD = [
        'MZS' => '{2981929E-BBF8-489C-B1CC-B9063CF10CF4}',
        'MZC' => '{820A68C6-07FF-4671-9421-2FD3B8B427F0}',
        'MZB' => '{275B0407-7363-43DE-81D0-46F7DB84F3DC}',
        'MZY' => '{60FF735D-B67E-462C-B24B-EB0A517FFB52}',
        'MZR' => '{5CC69B86-3A85-4102-A1AF-07A9CEFA4C4D}'
    ];
    private const SMTP = '{375EAF21-35EF-4BC4-83B3-C780FD8BD88A}';
    private const SEV = ['ERROR' => ['Fehler', '#e53935'], 'WARNING' => ['Warnung', '#f2b705'], 'NOTIFY' => ['Hinweis', '#f08c2b'], 'SUCCESS' => ['Behoben', '#34a853'], 'CUSTOM' => ['Eigene', '#00a896']];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyInteger('Hour', 8);
        $this->RegisterPropertyInteger('Minute', 0);
        $this->RegisterPropertyBoolean('OnlyIfAny', false);
        foreach (['Faults', 'Batteries', 'Updates', 'System', 'Radio'] as $s) {
            $this->RegisterPropertyBoolean('Sec_' . $s, true);
        }
        $this->RegisterPropertyBoolean('PushEnabled', true);
        $this->RegisterPropertyInteger('PushVisuID', 0);
        $this->RegisterPropertyInteger('PushTargetID', 0);
        $this->RegisterPropertyInteger('MailID', 0);
        $this->RegisterPropertyString('MailTo', '');
        $this->RegisterPropertyBoolean('UseServiceCategory', true);
        $this->RegisterPropertyInteger('ServiceCategoryID', 0);
        $this->RegisterAttributeInteger('ListVariableID', 0);
        $this->RegisterAttributeInteger('LastSent', 0);
        $this->RegisterTimer('Report', 0, 'MZT_Run($_IPS[\'TARGET\']);');
        // Variable Tagesbericht laufend aktuell halten (erster Lauf kurz nach dem Start, wenn alle Instanzen ihren Stand haben)
        $this->RegisterTimer('Preview', 0, 'MZT_Preview($_IPS[\'TARGET\']);');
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
        }
    }

    public function GetConfigurationForm()
    {
        return json_encode([
            'elements' => [
                ['type' => 'RowLayout', 'items' => [
                    ['type' => 'NumberSpinner', 'name' => 'Hour', 'caption' => 'Uhrzeit Stunde', 'minimum' => 0, 'maximum' => 23],
                    ['type' => 'NumberSpinner', 'name' => 'Minute', 'caption' => 'Minute', 'minimum' => 0, 'maximum' => 59]
                ]],
                ['type' => 'CheckBox', 'name' => 'OnlyIfAny', 'caption' => 'Nur senden, wenn es etwas gibt'],
                ['type' => 'ExpansionPanel', 'caption' => 'Inhalt', 'items' => [
                    ['type' => 'CheckBox', 'name' => 'Sec_Faults', 'caption' => 'Aktive Störungen (Meldeprotokolle CCU und IP-Symcon)'],
                    ['type' => 'CheckBox', 'name' => 'Sec_Batteries', 'caption' => 'Batterien schwach / beobachten'],
                    ['type' => 'CheckBox', 'name' => 'Sec_Updates', 'caption' => 'Firmware-Updates und IP-Symcon-Update'],
                    ['type' => 'CheckBox', 'name' => 'Sec_System', 'caption' => 'Funde der Systemprüfung'],
                    ['type' => 'CheckBox', 'name' => 'Sec_Radio', 'caption' => 'Geräte mit schlechtem Funkempfang']
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'Push', 'items' => [
                    ['type' => 'CheckBox', 'name' => 'PushEnabled', 'caption' => 'Tagesbericht per Push senden (aus = nur E-Mail und Variable)'],
                    ['type' => 'SelectInstance', 'name' => 'PushVisuID', 'caption' => 'Visualisierung (Kachel-Visu oder WebFront, leer = kein Push)'],
                    ['type' => 'SelectObject', 'name' => 'PushTargetID', 'caption' => 'Ziel beim Antippen (optional, z. B. die Variable Tagesbericht)']
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'E-Mail (optional)', 'items' => [
                    ['type' => 'SelectModule', 'name' => 'MailID', 'caption' => 'SMTP-Instanz (leer = keine E-Mail)', 'moduleID' => self::SMTP],
                    ['type' => 'ValidationTextBox', 'name' => 'MailTo', 'caption' => 'Empfänger (leer = wie in der SMTP-Instanz)']
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'Ablage im Objektbaum', 'items' => [
                    ['type' => 'CheckBox', 'name' => 'UseServiceCategory', 'caption' => 'In den Ordner "Servicemeldungen" legen, Bericht als eigene Variable dort'],
                    ['type' => 'SelectCategory', 'name' => 'ServiceCategoryID', 'caption' => 'Ordner (leer = "Servicemeldungen")']
                ]]
            ],
            'actions' => [
                ['type' => 'Button', 'caption' => 'Jetzt senden', 'onClick' => 'MZT_Send($id); echo "Gesendet.";'],
                ['type' => 'Button', 'caption' => 'Nur Vorschau erzeugen (ohne Senden)', 'onClick' => 'MZT_Preview($id); echo "Variable Tagesbericht aktualisiert.";']
            ],
            'status' => []
        ]);
    }

    private function Start(): void
    {
        $this->SetupStructure();
        $this->Schedule();
        $this->SetTimerInterval('Preview', 60 * 1000);
        $this->SetStatus(102);
    }

    /** Timer auf die naechste eingestellte Uhrzeit setzen */
    private function Schedule(): void
    {
        $now = time();
        $next = mktime($this->ReadPropertyInteger('Hour'), $this->ReadPropertyInteger('Minute'), 0);
        if ($next <= $now + 5) {
            $next = strtotime('+1 day', $next);
        }
        $this->SetTimerInterval('Report', ($next - $now) * 1000);
    }

    /** Vom Timer: senden und neu planen */
    public function Run()
    {
        $this->Schedule();
        $r = $this->Collect();
        if ($this->ReadPropertyBoolean('OnlyIfAny') && $r['total'] == 0) {
            $this->WriteHtml($r);
            return;
        }
        $this->Deliver($r);
    }

    /** Bericht sofort senden (unabhaengig von "Nur senden, wenn es etwas gibt") */
    public function Send()
    {
        $this->Deliver($this->Collect());
    }

    /** Nur die Variable Tagesbericht aktualisieren */
    public function Preview()
    {
        $this->SetTimerInterval('Preview', 15 * 60 * 1000);
        $this->WriteHtml($this->Collect());
    }

    /** Bericht als Text */
    public function GetReport()
    {
        return $this->Text($this->Collect());
    }

    // ---------------------------------------------------------------------
    // Daten sammeln
    // ---------------------------------------------------------------------

    /**
     * Daten sammeln. Quelle ist immer der Stand, den die jeweilige Liste gerade anzeigt
     * (von den Instanzen beim Zeichnen gespeichert). So stimmen Bericht, Zaehler und Listen ueberein.
     */
    /** Stand einer Kennzahl aus allen Instanzen lesen; Instanzen ohne Stand werden vermerkt */
    private function Read(string $key, string $part, array &$r): array
    {
        $out = Meldezentrale_ReadSummaries(self::MOD[$key], $part);
        $ask = false;
        foreach (IPS_GetInstanceListByModuleID(self::MOD[$key]) as $id) {
            if (!isset($out[$id])) {
                // Stand fehlt (z. B. direkt nach dem Update): Instanz ihren Stand selbst schreiben lassen
                try {
                    @IPS_RequestAction($id, 'WriteState', 0);
                } catch (Throwable $e) {
                    $this->SendDebug('WriteState', $id . ': ' . $e->getMessage(), 0);
                }
                $ask = true;
            }
        }
        if ($ask) {
            $out = Meldezentrale_ReadSummaries(self::MOD[$key], $part);
            foreach (IPS_GetInstanceListByModuleID(self::MOD[$key]) as $id) {
                if (!isset($out[$id])) {
                    $r['missing'][$id] = IPS_GetName($id);
                }
            }
        }
        return $out;
    }

    private function Collect(): array
    {
        $r = ['faults' => [], 'dismissed' => [], 'batteries' => [], 'firmware' => [], 'ccu' => null, 'kernel' => null, 'system' => [], 'radio' => [], 'duty' => [], 'sources' => [], 'missing' => []];
        $c = ['faults' => 0, 'errors' => 0, 'batteries' => 0, 'watch' => 0, 'updates' => 0, 'firmware' => 0, 'system' => 0, 'radio' => 0];
        if ($this->ReadPropertyBoolean('Sec_Faults')) {
            foreach (['MZC', 'MZS'] as $p) {
                foreach ($this->Read($p, 'faults', $r) as $sum) {
                    $r['sources'][] = $sum['title'];
                    foreach ($sum['active'] as $a) {
                        $a['log'] = $sum['title'];
                        $r['faults'][] = $a;
                    }
                    foreach ($sum['dismissed'] as $a) {
                        $a['log'] = $sum['title'];
                        $r['dismissed'][] = $a;
                    }
                    $c['faults'] += $sum['counts']['total'];
                    $c['errors'] += $sum['counts']['error'];
                }
            }
            $order = ['ERROR' => 0, 'WARNING' => 1, 'NOTIFY' => 2, 'CUSTOM' => 3, 'SUCCESS' => 4];
            $sort = function ($a, $b) use ($order) {
                return [$order[$a['sev']] ?? 9, $a['ts']] <=> [$order[$b['sev']] ?? 9, $b['ts']];
            };
            usort($r['faults'], $sort);
            usort($r['dismissed'], $sort);
        }
        if ($this->ReadPropertyBoolean('Sec_Batteries')) {
            foreach ($this->Read('MZB', 'batteries', $r) as $sum) {
                foreach ($sum['rows'] as $b) {
                    if (in_array($b['state'], ['low', 'watch'])) {
                        $r['batteries'][] = $b;
                    }
                }
                $c['batteries'] += $sum['counts']['low'];
                $c['watch'] += $sum['counts']['watch'];
            }
            usort($r['batteries'], function ($a, $b) {
                return [$a['state'] == 'low' ? 0 : 1, $a['pct'] ?? 0] <=> [$b['state'] == 'low' ? 0 : 1, $b['pct'] ?? 0];
            });
        }
        if ($this->ReadPropertyBoolean('Sec_Updates')) {
            foreach ($this->Read('MZC', 'firmware', $r) as $sum) {
                foreach ($sum['rows'] as $d) {
                    $r['firmware'][] = $d;
                }
                $c['firmware'] += $sum['counts']['update'] + $sum['counts']['loading'];
                if (!empty($sum['ccu'])) {
                    $r['ccu'] = $sum['ccu'];
                }
            }
            foreach ($this->Read('MZY', 'symcon', $r) as $sum) {
                if (!empty($sum['update'])) {
                    $r['kernel'] = $sum;
                }
            }
            $c['updates'] = $c['firmware'] + ($r['ccu'] ? 1 : 0) + ($r['kernel'] ? 1 : 0);
        }
        if ($this->ReadPropertyBoolean('Sec_System')) {
            foreach ($this->Read('MZY', 'system', $r) as $sum) {
                foreach ($sum['rows'] as $f) {
                    $r['system'][] = $f;
                }
                $c['system'] += $sum['counts']['objects'];
            }
        }
        if ($this->ReadPropertyBoolean('Sec_Radio')) {
            foreach ($this->Read('MZR', 'radio', $r) as $sum) {
                foreach ($sum['bad'] as $d) {
                    $r['radio'][] = $d;
                }
                foreach ($sum['dutyHigh'] as $x) {
                    $r['duty'][] = $x;
                }
                $c['radio'] += $sum['counts']['bad'];
            }
        }
        $r['counts'] = $c;
        $r['total'] = $c['faults'] + $c['batteries'] + $c['watch'] + $c['updates'] + $c['system'] + $c['radio'] + count($r['duty']);
        $r['ts'] = time();
        return $r;
    }

    // ---------------------------------------------------------------------
    // Ausgabe
    // ---------------------------------------------------------------------

    private function Summary(array $r): string
    {
        $c = $r['counts'];
        if ($r['total'] == 0) {
            return 'Alles in Ordnung ✓';
        }
        $p = [];
        if ($c['faults']) {
            $p[] = $c['faults'] . ' Störung' . ($c['faults'] > 1 ? 'en' : '') . ($c['errors'] ? ' (' . $c['errors'] . ' Fehler)' : '');
        }
        if ($c['batteries']) {
            $p[] = $c['batteries'] . ' Batterie' . ($c['batteries'] > 1 ? 'n' : '') . ' schwach';
        }
        if ($c['watch']) {
            $p[] = $c['watch'] . ' beobachten';
        }
        if ($c['updates']) {
            $p[] = $c['updates'] . ' Update' . ($c['updates'] > 1 ? 's' : '');
        }
        if ($c['system']) {
            $p[] = $c['system'] . ' defekte Objekt' . ($c['system'] > 1 ? 'e' : '');
        }
        if ($c['radio']) {
            $p[] = $c['radio'] . '× Funk schlecht';
        }
        if ($r['duty']) {
            $p[] = 'Duty Cycle hoch';
        }
        return implode(' · ', $p);
    }

    /** Abschnitte als [Titel, [Zeilen]] (Zeilen als reiner Text) */
    private function Sections(array $r): array
    {
        $s = [];
        if ($this->ReadPropertyBoolean('Sec_Faults')) {
            $l = [];
            foreach ($r['faults'] as $a) {
                $l[] = [self::SEV[$a['sev']][0] ?? $a['sev'], $a['source'] . (!empty($a['oid']) ? ' (' . $a['oid'] . ')' : '') . ' · ' . $a['text'] . ' · seit ' . date('d.m. H:i', (int) $a['ts']) . ' · ' . $a['log'], self::SEV[$a['sev']][1] ?? '#888'];
            }
            $s[] = ['Aktive Störungen', $l];
            if ($r['dismissed']) {
                $l = [];
                foreach ($r['dismissed'] as $a) {
                    $l[] = [self::SEV[$a['sev']][0] ?? $a['sev'], $a['source'] . (!empty($a['oid']) ? ' (' . $a['oid'] . ')' : '') . ' · ' . $a['text'] . ' · ' . $a['log'], self::SEV[$a['sev']][1] ?? '#888'];
                }
                $s[] = ['Ebenfalls aktiv, aber in der Liste gelöscht', $l];
            }
        }
        if ($this->ReadPropertyBoolean('Sec_Batteries')) {
            $l = [];
            foreach ($r['batteries'] as $b) {
                $l[] = [$b['state'] == 'low' ? 'schwach' : 'beobachten', $b['label'] . ($b['battery'] != '' ? ' · ' . $b['battery'] : '') . ' · ' . ($b['voltage'] !== null ? number_format((float) $b['voltage'], 2, ',', '') . ' V' : 'LOWBAT') . ($b['forecast'] ?? '' ? ' · ' . ($b['state'] == 'low' ? $b['forecast'] : 'Rest ' . $b['forecast']) : ''), $b['state'] == 'low' ? '#e53935' : '#f2b705'];
            }
            $s[] = ['Batterien', $l];
        }
        if ($this->ReadPropertyBoolean('Sec_Updates')) {
            $l = [];
            if ($r['kernel']) {
                $l[] = ['IP-Symcon', $r['kernel']['update']['label'] . ' im Kanal ' . ucfirst((string) $r['kernel']['channel']) . ' (installiert ' . $r['kernel']['version'] . ')', '#f08c2b'];
            }
            if (!empty($r['ccu'])) {
                $l[] = ['OpenCCU', $r['ccu']['installed'] . ' → ' . $r['ccu']['latest'], '#f08c2b'];
            }
            foreach ($r['firmware'] as $d) {
                $l[] = [$d['statusText'] ?? 'Firmware', ($d['label'] ?? $d['addr']) . ' (' . ($d['type'] ?: '?') . ') ' . ($d['fw'] ?: '?') . ' → ' . ($d['avail'] ?: '?'), '#f08c2b'];
            }
            $s[] = ['Updates', $l];
        }
        if ($this->ReadPropertyBoolean('Sec_System')) {
            $l = [];
            foreach ($r['system'] as $f) {
                $l[] = [self::SEV[$f['sev']][0] ?? '', ($f['kindText'] ?? '') . ' ' . $f['id'] . ' ' . ($f['name'] ?? '') . ' · ' . $f['text'], self::SEV[$f['sev']][1] ?? '#888'];
            }
            $s[] = ['Systemprüfung', $l];
        }
        if ($this->ReadPropertyBoolean('Sec_Radio')) {
            $l = [];
            foreach ($r['radio'] as $d) {
                $v = [];
                if ($d['dev'] !== null) {
                    $v[] = 'Gerät ' . $d['dev'] . ' dBm';
                }
                if ($d['peer'] !== null) {
                    $v[] = 'CCU ' . $d['peer'] . ' dBm';
                }
                $l[] = ['schlecht', ($d['label'] ?? ($d['name'] ?: $d['sn'])) . ' · ' . implode(', ', $v), '#e53935'];
            }
            foreach ($r['duty'] ?? [] as $x) {
                $l[] = ['Duty Cycle', $x['name'] . ' ' . $x['value'] . ' %', '#e53935'];
            }
            $s[] = ['Funk', $l];
        }
        if ($r['missing']) {
            $l = [];
            foreach ($r['missing'] as $id => $name) {
                $l[] = ['kein Stand', $name . ' (' . $id . ') hat keine Werte geliefert (Instanz aktiv? Meldungen im Symcon-Log prüfen).', '#888'];
            }
            $s[] = ['Hinweis', $l];
        }
        return $s;
    }

    private function Text(array $r): string
    {
        $t = 'Tagesbericht ' . date('d.m.Y, H:i', $r['ts']) . "\n" . $this->Summary($r) . "\n";
        foreach ($this->Sections($r) as [$title, $lines]) {
            $t .= "\n" . $title . "\n";
            if (!$lines) {
                $t .= "  – nichts –\n";
            }
            foreach ($lines as $l) {
                $t .= '  • ' . $l[0] . ': ' . $l[1] . "\n";
            }
        }
        return $t;
    }

    private function Html(array $r): string
    {
        $c = $r['counts'];
        $out = '<div style="font-weight:bold;margin-bottom:6px">Tagesbericht ' . date('d.m.Y, H:i', $r['ts']) . '</div><div style="display:flex;gap:8px;margin-bottom:10px;flex-wrap:wrap">';
        foreach ([[$c['faults'], 'aktive Störungen', '#e53935'], [$c['batteries'], 'Batterie schwach', '#e53935'], [$c['watch'], 'Batterie beobachten', '#f2b705'], [$c['updates'], 'Updates', '#f08c2b'], [$c['system'], 'defekte Objekte', '#e53935'], [$c['radio'], 'Funk schlecht', '#e53935']] as [$n, $l, $col]) {
            $col = $n > 0 ? $col : '#34a853';
            $out .= '<div style="flex:1;min-width:110px;padding:6px;border-radius:8px;text-align:center;background:' . $col . '22"><b style="display:block;font-size:1.3em;color:' . $col . '">' . $n . '</b>' . $l . '</div>';
        }
        $out .= '</div>';
        foreach ($this->Sections($r) as [$title, $lines]) {
            $out .= '<b>' . $title . '</b><ul style="margin:4px 0 10px">';
            if (!$lines) {
                $out .= '<li style="opacity:.6">nichts</li>';
            }
            foreach ($lines as $l) {
                $out .= '<li><span style="color:' . $l[2] . '">' . htmlspecialchars($l[0]) . '</span> · ' . htmlspecialchars($l[1]) . '</li>';
            }
            $out .= '</ul>';
        }
        $sent = $this->ReadAttributeInteger('LastSent');
        return $out . '<div style="opacity:.6;font-size:.85em">Zuletzt gesendet: ' . ($sent ? date('d.m.Y H:i', $sent) : '–') . '</div>';
    }

    private function WriteHtml(array $r): void
    {
        $vid = $this->ListVariable();
        $html = Meldezentrale_Font($this->Html($r));
        if ($vid > 0 && GetValue($vid) !== $html) {
            SetValueString($vid, $html);
        }
    }

    private function Deliver(array $r): void
    {
        $this->WriteAttributeInteger('LastSent', time());
        $this->WriteHtml($r);
        $title = 'Tagesbericht ' . date('d.m.Y', $r['ts']);
        $body = $this->Summary($r);
        $visu = $this->ReadPropertyInteger('PushVisuID');
        if ($this->ReadPropertyBoolean('PushEnabled') && $visu > 0 && IPS_InstanceExists($visu)) {
            $target = $this->ReadPropertyInteger('PushTargetID');
            if (function_exists('VISU_PostNotification')) {
                @VISU_PostNotification($visu, $title, $body, $r['counts']['errors'] ? 'Warning' : 'Info', $target > 0 ? $target : ($this->ListVariable() ?: $this->InstanceID));
            } elseif (function_exists('WFC_PushNotification')) {
                @WFC_PushNotification($visu, $title, mb_substr($body, 0, 256), '', $target);
            }
        }
        $mail = $this->ReadPropertyInteger('MailID');
        if ($mail > 0 && IPS_InstanceExists($mail)) {
            $subject = 'Meldezentrale – Tagesbericht ' . date('d.m.Y', $r['ts']) . ($r['total'] ? ' (' . $this->Summary($r) . ')' : '');
            $to = trim($this->ReadPropertyString('MailTo'));
            $text = $this->Text($r);
            if ($to != '' && function_exists('SMTP_SendMailEx')) {
                @SMTP_SendMailEx($mail, $to, $subject, $text);
            } elseif (function_exists('SMTP_SendMail')) {
                @SMTP_SendMail($mail, $subject, $text);
            }
        }
    }

    private function ListVariable(): int
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            $this->RegisterVariableString('Report', 'Tagesbericht', '~HTMLBox', 10);
            return $this->GetIDForIdent('Report');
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
            return;
        }
        $cat = Meldezentrale_FindServiceCategory($this->ReadPropertyInteger('ServiceCategoryID'));
        if (IPS_GetParent($this->InstanceID) != $cat) {
            IPS_SetParent($this->InstanceID, $cat);
        }
        $vid = Meldezentrale_ListVariable($cat, 'Tagesbericht' . $this->InstanceID, 'Tagesbericht', 90);
        $this->WriteAttributeInteger('ListVariableID', $vid);
        $this->RegisterReference($vid);
        $this->UnregisterVariable('Report');
    }
}
