<?php

declare(strict_types=1);

/**
 * Sendezeit je BidCos-Geraet (Duty Cycle) fuer die Instanz Funkqualitaet
 *
 * Die CCU liefert den Duty Cycle nur je Funkmodul/Gateway, nicht je Geraet. Ihr BidCos-Dienst (rfd) schreibt aber auf
 * der Protokollstufe DEBUG jedes Telegramm mit ("TX: ..." und "RX for ..."). Fuer die Dauer einer Messung wird diese
 * Stufe per XML-RPC logLevel gesetzt, danach wieder die vorherige. Gelesen wird /var/log/messages per ReGa.
 *
 * Die Sendezeit ist geschaetzt (BidCos sendet mit 10 kbit/s):
 *  - Befehl rund 20 ms, mit Weckruf (Burst) zusaetzlich 360 ms
 *  - Befehl ohne Antwort zaehlt dreifach (das Funkmodul wiederholt selbst, das steht nicht im Protokoll)
 *  - Quittung des Funkmoduls auf ein Telegramm des Geraets rund 17 ms, mit AES-Signatur 37 ms
 */
trait MeldezentraleAirtime
{
    private function AirtimeCreate(): void
    {
        $this->RegisterPropertyInteger('AirtimeHours', 1);
        $this->RegisterAttributeString('Airtime', '{}');
        $this->RegisterAttributeInteger('AirtimeVariableID', 0);
        $this->RegisterTimer('AirtimePoll', 0, 'MZR_PollAirtime($_IPS[\'TARGET\']);');
    }

    private function AirtimeState(): array
    {
        return json_decode($this->ReadAttributeString('Airtime'), true) ?: [];
    }

    private function SaveAirtime(array $s): void
    {
        $this->WriteAttributeString('Airtime', json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE));
        $this->RenderAirtime($s);
    }

    /** Nach Neustart von Symcon: laufende Messung fortsetzen, sonst wuerde die CCU dauerhaft ausfuehrlich protokollieren */
    private function AirtimeResume(): void
    {
        $s = $this->AirtimeState();
        $this->SetTimerInterval('AirtimePoll', !empty($s['running']) ? 60000 : 0);
        $this->SetValue('MeasureAirtime', !empty($s['running']));
        $this->RenderAirtime($s);
    }

    private function AirtimeStart(): string
    {
        $old = $this->AirtimeState();
        if (!empty($old['running'])) {
            return 'Die Messung läuft schon, bis ' . date('d.m. H:i', $old['end']) . '.';
        }
        $s = ['running' => true, 'start' => time(), 'end' => time() + max(1, min(24, $this->ReadPropertyInteger('AirtimeHours'))) * 3600, 'hosts' => [], 'error' => ''];
        foreach ($this->Hosts() as $host => $sid) {
            $host = (string) $host;
            $level = $this->RfdLogLevel($host, $sid);
            $lines = $level === null ? null : $this->ReadRfdLog($host);
            $res = $lines === null ? null : $this->RpcBidcos($host, $sid, 'listDevices');
            if ($res === null) {
                continue;
            }
            $map = [];
            foreach ($this->RpcStructs($res) as $f) {
                if (($f['PARENT'] ?? '') == '' && isset($f['ADDRESS'], $f['RF_ADDRESS'])) {
                    $map[sprintf('%06X', (int) $f['RF_ADDRESS'])] = $f['ADDRESS'];
                }
            }
            // erst sichern, dann umstellen: so ist der alte Wert auch nach einem Absturz bekannt
            $s['hosts'][$host] = ['level' => $level, 'map' => $map, 'seen' => array_keys($lines), 'dev' => [], 'duty' => [], 'lines' => 0, 'gaps' => 0];
            $this->SaveAirtime($s);
            if ($this->RfdLogLevel($host, $sid, 1) !== 1) {
                unset($s['hosts'][$host]);
            }
        }
        if (!$s['hosts']) {
            $old['running'] = false;
            $old['error'] = 'Messung nicht möglich: BidCos-Dienst (Port 2001) oder Protokoll der CCU (ReGa, Port 8181) nicht lesbar.';
            $this->SaveAirtime($old);
            $this->SetValue('MeasureAirtime', false);
            return $old['error'];
        }
        $this->AirtimeDuty($s);
        $this->SaveAirtime($s);
        $this->SetValue('MeasureAirtime', true);
        $this->SetTimerInterval('AirtimePoll', 60000);
        return 'Messung gestartet, Ergebnis um ' . date('H:i', $s['end']) . ' Uhr. Zwischenstände stehen in der Liste.';
    }

    private function AirtimePoll(bool $stop): void
    {
        $s = $this->AirtimeState();
        if (empty($s['running'])) {
            $this->SetTimerInterval('AirtimePoll', 0);
            $this->SetValue('MeasureAirtime', false);
            return;
        }
        $stop = $stop || time() >= $s['end'];
        $sockets = $this->Hosts();
        if (empty($s['stop'])) {
            foreach ($s['hosts'] as $host => &$h) {
                $lines = $this->ReadRfdLog((string) $host);
                if ($lines !== null) {
                    $this->CountLines($h, $lines);
                }
                // nach einem Neustart der CCU ist wieder die normale Stufe aktiv
                if (!$stop && isset($sockets[$host]) && $this->RfdLogLevel((string) $host, $sockets[$host]) > 1) {
                    $this->RfdLogLevel((string) $host, $sockets[$host], 1);
                    $h['gaps']++;
                }
            }
            unset($h);
            $this->AirtimeDuty($s);
        }
        if ($stop) {
            $s['stop'] = $s['stop'] ?? time();
            $open = false;
            foreach ($s['hosts'] as $host => &$h) {
                if (empty($h['restored']) && isset($sockets[$host])) {
                    $h['restored'] = $this->RfdLogLevel((string) $host, $sockets[$host], $h['level']) === $h['level'];
                    $open = $open || !$h['restored'];
                }
                $h['seen'] = [];
            }
            unset($h);
            // CCU gerade nicht erreichbar: jede Minute erneut versuchen, die alte Stufe zu setzen
            $s['running'] = $open;
            $s['error'] = $open ? 'Die Protokollstufe der CCU konnte noch nicht zurückgestellt werden, nächster Versuch in einer Minute.' : '';
            if (!$open) {
                $this->SetTimerInterval('AirtimePoll', 0);
                $this->SetValue('MeasureAirtime', false);
            }
        }
        $this->SaveAirtime($s);
    }

    /** Protokollstufe des BidCos-Dienstes lesen bzw. setzen (1 = DEBUG, 5 = ERROR); null = nicht lesbar */
    private function RfdLogLevel(string $host, int $sid, ?int $set = null): ?int
    {
        $res = $this->RpcBidcos($host, $sid, 'logLevel', $set);
        return $res !== null && preg_match('#<(?:i4|int)>\s*(\d+)#', $res, $m) ? (int) $m[1] : null;
    }

    /** Telegramme am Ende des CCU-Protokolls: Schluessel => [Art, Funkadresse/Seriennummer, Zugang, Burst, Bidi, AES] */
    private function ReadRfdLog(string $host): ?array
    {
        $script = 'string stdout; string stderr; system.Exec("tail -c 600000 /var/log/messages | grep -e \'TX: \' -e \'RX for \' -e \'SendFrame failed\' | cut -c1-300", &stdout, &stderr); WriteLine("LOG"); WriteLine(stdout);';
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: text/plain', 'content' => $script, 'timeout' => 15]]);
        $res = @file_get_contents('http://' . $host . ':8181/tclrega.exe', false, $ctx);
        if ($res === false || strpos($res, 'LOG') !== 0) {
            $this->SendDebug('Sendezeit', 'CCU-Protokoll auf ' . $host . ' nicht lesbar', 0);
            return null;
        }
        $out = [];
        foreach (preg_split('/\r?\n/', substr($res, 0, (int) strpos($res . '<xml>', '<xml>'))) as $line) {
            if (!preg_match('/(TX: |RX for ([^:]+):|SendFrame failed \d+ times: )\s*@(\d+)(.*?) 0x([0-9A-F]{6}) -> 0x([0-9A-F]{6}) .*?\[([^\]]*)\]:(.*)/', $line, $m)) {
                continue;
            }
            $kind = $m[1][0];
            if ($kind == 'R' && strpos($m[1], 'RX for Team ') === 0) {
                continue;
            }
            $out[$kind . $m[3] . ($kind == 'R' ? $m[5] : $m[6])] = [
                $kind, $kind == 'R' ? $m[2] : $m[6], $m[7],
                strpos($m[8], 'BURST=1') !== false, strpos($m[8], 'BIDI=1') !== false, strpos($m[4], 'AES(') !== false
            ];
        }
        return $out;
    }

    private function CountLines(array &$h, array $lines): void
    {
        $seen = array_flip($h['seen']);
        $new = array_diff_key($lines, $seen);
        if ($h['lines'] > 0 && $seen && count($new) > 0 && count($new) == count($lines)) {
            $h['gaps']++;
        }
        foreach ($new as [$kind, $id, $iface, $burst, $bidi, $aes]) {
            $sn = $kind == 'R' ? $id : ($id == '000000' ? '*' : ($h['map'][$id] ?? '0x' . $id));
            // Zaehler: Befehle, davon Weckruf, ohne Antwort, Quittungen, Sendezeit in ms
            $c = $h['dev'][$iface][$sn] ?? [0, 0, 0, 0, 0];
            $ms = 20 + ($burst ? 360 : 0);
            if ($kind == 'T') {
                $c[0]++;
                $c[1] += $burst ? 1 : 0;
                $c[4] += $ms;
            } elseif ($kind == 'S') {
                $c[2]++;
                $c[4] += 2 * $ms;
            } elseif ($bidi) {
                $c[3]++;
                $c[4] += $aes ? 37 : 17;
            } else {
                continue;
            }
            $h['dev'][$iface][$sn] = $c;
        }
        $h['lines'] += count($new);
        if ($lines) {
            $h['seen'] = array_keys($lines);
        }
    }

    /** Echten Duty Cycle der Zugaenge mitschreiben: [Name, Beginn, zuletzt, Hoechstwert] */
    private function AirtimeDuty(array &$s): void
    {
        foreach ($this->ReadInterfaces() as $host => $list) {
            foreach ($list as $address => $i) {
                if ($i['duty'] !== null && isset($s['hosts'][$host])) {
                    $d = $s['hosts'][$host]['duty'][$address] ?? ['', $i['duty'], 0, 0];
                    $s['hosts'][$host]['duty'][$address] = [$this->AccessName((string) $address, $i), $d[1], $i['duty'], max($d[3], $i['duty'])];
                }
            }
        }
    }

    // ---------------------------------------------------------------------

    private function RenderAirtime(array $s): void
    {
        $vid = $this->ReadPropertyBoolean('UseServiceCategory') ? $this->ReadAttributeInteger('AirtimeVariableID') : (int) @$this->GetIDForIdent('AirtimeList');
        if ($vid > 0 && IPS_VariableExists($vid)) {
            $html = Meldezentrale_Font($this->AirtimeHtml($s));
            if (GetValue($vid) !== $html) {
                SetValueString($vid, $html);
            }
        }
    }

    private function AirtimeHtml(array $s): string
    {
        $css = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,.25);vertical-align:middle';
        $running = !empty($s['running']);
        $out = '<div style="font-weight:bold;margin-bottom:6px">Sendezeit je Gerät (Duty Cycle)';
        if (!empty($s['start'])) {
            $end = $s['stop'] ?? time();
            $out .= ' <span style="opacity:.6;font-weight:normal;font-size:.85em">· ' . date('d.m.Y H:i', $s['start']) . ' bis ' . date('H:i', $end)
                . ($running && empty($s['stop']) ? ' · Messung läuft bis ' . date('d.m. H:i', $s['end']) : '') . '</span>';
        }
        $out .= '</div>';
        if (($s['error'] ?? '') != '') {
            $out .= '<div style="color:#e53935;margin-bottom:6px">' . htmlspecialchars($s['error']) . '</div>';
        }
        if (empty($s['start'])) {
            return $out . '<div style="opacity:.7">Noch keine Messung. Mit dem Schalter „Sendezeit messen“ starten.</div>';
        }
        $minutes = max(1, ($end - $s['start']) / 60);
        // mindestens 10 Minuten, sonst sind Hochrechnungen auf eine Stunde wertlos
        $hours = max(10, $minutes) / 60;
        $rows = [];
        $boxes = '';
        $lines = 0;
        $gaps = 0;
        foreach ($s['hosts'] as $h) {
            $lines += $h['lines'];
            $gaps += $h['gaps'];
            foreach ($h['duty'] as $address => $d) {
                $sum = 0;
                foreach ($h['dev'][$address] ?? [] as $c) {
                    $sum += $c[4];
                }
                $boxes .= '<div style="flex:1;min-width:220px;padding:8px;border-radius:8px;background:rgba(128,128,128,.08)"><b>' . htmlspecialchars($d[0]) . '</b><div style="margin-top:4px">Duty Cycle laut CCU: ' . $d[2] . ' % <span style="opacity:.6">(höchstens ' . $d[3] . ' %)</span></div>'
                    . '<div>Aus Telegrammen geschätzt: ' . $this->AirtimePct($sum, $hours) . '</div></div>';
            }
            foreach ($h['dev'] as $address => $list) {
                $sum = max(1, array_sum(array_column($list, 4)));
                foreach ($list as $sn => $c) {
                    $rows[] = [(string) $sn, $h['duty'][$address][0] ?? $address, $c, $c[4] / $sum];
                }
            }
        }
        $out .= '<div style="display:flex;gap:8px;margin-bottom:8px;flex-wrap:wrap">' . $boxes . '</div>';
        if ($lines == 0 && $minutes > 10) {
            $out .= '<div style="margin-bottom:6px">Bisher steht kein Telegramm im Protokoll der CCU. Vermutlich protokolliert diese CCU-Version anders, dann ist keine Auswertung je Gerät möglich.</div>';
        }
        $note = 'Sendezeit geschätzt aus der Zahl der Telegramme. Ein Weckruf (Burst, zum Beispiel für Heizungsthermostate) braucht rund 19-mal so viel Sendezeit wie ein normaler Befehl.';
        if ($gaps > 0) {
            $note .= ' Das Protokoll der CCU hatte ' . $gaps . ($gaps == 1 ? ' Lücke' : ' Lücken') . ', einzelne Telegramme können fehlen.';
        }
        $out .= '<div style="opacity:.7;font-size:.85em;margin-bottom:4px">' . $note . '</div>';
        usort($rows, function ($a, $b) {
            return $b[2][4] <=> $a[2][4];
        });
        $map = $this->DeviceMap();
        $devices = (json_decode($this->ReadAttributeString('Data'), true) ?: [])['devices'] ?? [];
        $body = '';
        $num = function (int $v, bool $warn = false) use ($css) {
            return '<td style="' . $css . ($warn && $v > 0 ? ';color:#e53935;font-weight:600' : '') . '" data-s="' . $v . '">' . ($v ?: '<span style="opacity:.4">0</span>') . '</td>';
        };
        foreach ($rows as [$sn, $access, $c, $share]) {
            $name = $sn == '*' ? 'Rundruf an alle Geräte' : ($map[$sn]['label'] ?? (($devices[$sn]['name'] ?? '') ?: $sn));
            $pct = (int) round($share * 100);
            $body .= '<tr><td style="' . $css . '">' . htmlspecialchars($name) . '</td>'
                . '<td style="' . $css . ';font-family:monospace">' . ($sn == '*' ? '' : htmlspecialchars($sn)) . '</td>'
                . '<td style="' . $css . '">' . htmlspecialchars($devices[$sn]['type'] ?? '') . '</td>'
                . '<td style="' . $css . '">' . htmlspecialchars((string) $access) . '</td>'
                . '<td style="' . $css . ';white-space:nowrap" data-s="' . $c[4] . '"><span style="display:inline-block;width:80px;height:8px;border-radius:4px;background:rgba(128,128,128,.25);vertical-align:middle;margin-right:6px;overflow:hidden"><i style="display:block;height:100%;width:' . max(2, $pct) . '%;background:#4a90d9"></i></span>' . $pct . ' %</td>'
                . '<td style="' . $css . '" data-s="' . $c[4] . '">' . $this->AirtimePct($c[4], $hours) . '</td>'
                . $num($c[0]) . $num($c[1]) . $num($c[2], true) . $num($c[3]) . '</tr>';
        }
        if ($body == '') {
            $body = '<tr><td colspan="10" style="' . $css . ';opacity:.6">Noch keine Telegramme erfasst</td></tr>';
        }
        $th = '<tr style="text-align:left;opacity:.7"><th>Gerät</th><th>Seriennr.</th><th>Typ</th><th>Funkzugang</th><th>Anteil am Zugang</th><th>Duty Cycle ca.</th><th>Befehle</th><th>davon Weckruf</th><th>ohne Antwort</th><th>Quittungen</th></tr>';
        return $out . '<table class="mzsort" data-key="air' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $body . '</table>' . Meldezentrale_SortScript();
    }

    /** Sendezeit in ms -> Prozent des Stundenlimits (1 % von 3600 s = 36 s) */
    private function AirtimePct(int $ms, float $hours): string
    {
        return number_format($ms / $hours / 360, 1, ',', '') . ' %';
    }
}
