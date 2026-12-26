<?php

declare(strict_types=1);

/**
 * Standortvergleich fuer die Instanz Funkqualitaet
 *
 * Zwei Momentaufnahmen der Empfangswerte aller Geraete (Standort A und B), zum Beispiel vor und nach dem Umstellen
 * eines LAN-Gateways, mit Auswertung in einer eigenen Liste und als CSV-Datei fuer Excel.
 *
 *  - Gespeichert werden nur aktuelle Werte, keine "letzten bekannten".
 *  - Je Geraet zaehlt die schwaechere Richtung, wie bei der Einstufung gut/maessig/schlecht. Verglichen werden nur
 *    Richtungen, fuer die es an beiden Standorten einen Wert gibt.
 *  - Unterschiede unter 3 dB gelten als gleich, so stark schwankt der Empfang auch ohne Umstellen.
 *  - Nach dem Umstellen liefert die CCU den alten Wert, bis das Geraet wieder sendet. Bei HmIP verraet das der
 *    Zeitstempel (dann kein Vergleich), bei BidCos gibt es keinen: dort nur ein Hinweis, wenn alle Werte gleich sind.
 */
trait MeldezentraleSiteCompare
{
    private function CompareCreate(): void
    {
        $this->RegisterAttributeString('Compare', '{}');
        $this->RegisterAttributeInteger('CompareVariableID', 0);
    }

    private function CompareState(): array
    {
        return json_decode($this->ReadAttributeString('Compare'), true) ?: [];
    }

    /** Empfang neu einlesen und als Standort A oder B speichern, Rueckgabe: Text fuer den Benutzer */
    private function CompareSave(string $site): string
    {
        $this->Update();
        $data = json_decode($this->ReadAttributeString('Data'), true) ?: [];
        $list = [];
        $bidcos = 0;
        $live = 0;
        $values = 0;
        foreach ($data['devices'] ?? [] as $sn => $d) {
            $isLive = !empty($d['live']);
            $x = ['name' => $d['name'], 'type' => $d['type'], 'proto' => $d['proto'], 'access' => $d['access']['name'] ?? '', 'dev' => null, 'peer' => null];
            if ($d['proto'] == 'BidCos') {
                $bidcos++;
                $live += $isLive ? 1 : 0;
            }
            // gespeicherte BidCos-Werte der CCU sind veraltet, nur rssiInfo zaehlt
            if ($d['proto'] != 'BidCos' || $isLive) {
                foreach (['dev', 'peer'] as $k) {
                    $x[$k] = $d[$k];
                    if ($d[$k] !== null && !$isLive) {
                        $x['ts'][$k] = (int) ($d['last'][$k][1] ?? $d['ts']);
                    }
                }
            }
            $values += $x['dev'] !== null || $x['peer'] !== null ? 1 : 0;
            $list[$sn] = $x;
        }
        $s = $this->CompareState();
        if ($values == 0 || ($bidcos > 0 && $live == 0)) {
            $s['error'] = 'Standort ' . $site . ' wurde am ' . date('d.m.Y H:i') . ' nicht gespeichert: Die CCU liefert gerade keine aktuellen Empfangswerte' . ($bidcos > 0 ? ' der BidCos-Geräte (Port 2001)' : '')
                . '. Nach einem Neustart der CCU dauert es etwas, bis sich die Geräte melden.' . (isset($s[$site]) ? ' Der frühere Stand bleibt erhalten.' : '');
            $text = $s['error'];
        } else {
            $s[$site] = ['time' => time(), 'devices' => $list];
            $s['error'] = '';
            $text = 'Standort ' . $site . ' gespeichert: ' . $values . ' Geräte mit Empfangswert.';
        }
        $this->WriteAttributeString('Compare', json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE));
        $this->RenderCompare();
        return $text;
    }

    /**
     * Auswertung, gemeinsame Grundlage fuer Liste und CSV. Je Geraet:
     * a, b = schwaecherer Wert je Standort, diff = b - a (positiv = B besser), better = A | B | = | '' (kein Vergleich)
     */
    private function CompareRows(array $s): array
    {
        $map = $this->DeviceMap();
        $showNoObject = $this->ReadPropertyBoolean('ShowNoObject');
        $devA = $s['A']['devices'] ?? [];
        $devB = $s['B']['devices'] ?? [];
        // der spaeter gespeicherte Standort kann noch Werte vom frueheren enthalten
        $aFirst = ($s['A']['time'] ?? 0) <= ($s['B']['time'] ?? 0);
        $firstTime = $aFirst ? ($s['A']['time'] ?? 0) : ($s['B']['time'] ?? 0);
        $rows = [];
        foreach (array_keys($devA + $devB) as $sn) {
            $sn = (string) $sn;
            $a = $devA[$sn] ?? null;
            $b = $devB[$sn] ?? null;
            $va = [$a['dev'] ?? null, $a['peer'] ?? null];
            $vb = [$b['dev'] ?? null, $b['peer'] ?? null];
            if (($va == [null, null] && $vb == [null, null]) || (!$showNoObject && !isset($map[$sn]))) {
                continue;
            }
            $info = $b ?? $a;
            $r = ['sn' => $sn, 'id' => $map[$sn]['id'] ?? 0, 'name' => $map[$sn]['label'] ?? ($info['name'] ?: $sn), 'type' => $info['type'], 'proto' => $info['proto'],
                'access' => $info['access'], 'accessA' => $a['access'] ?? '', 'va' => $va, 'vb' => $vb, 'd' => [null, null], 'a' => null, 'b' => null, 'diff' => null, 'better' => '', 'note' => ''];
            $later = $aFirst ? $b : $a;
            $old = [];
            foreach (['dev', 'peer'] as $i => $k) {
                $old[$i] = $a !== null && $b !== null && isset($later['ts'][$k]) && $later['ts'][$k] <= $firstTime;
                if ($va[$i] !== null && $vb[$i] !== null && !$old[$i]) {
                    $r['d'][$i] = $vb[$i] - $va[$i];
                }
            }
            $common = array_keys(array_filter($r['d'], 'is_int'));
            $worst = function (array $v) use ($common) {
                $v = array_filter($common ? array_intersect_key($v, array_flip($common)) : $v, 'is_int');
                return $v ? min($v) : null;
            };
            $r['a'] = $worst($va);
            $r['b'] = $worst($vb);
            if ($common) {
                $r['diff'] = $r['b'] - $r['a'];
                $r['better'] = abs($r['diff']) < 3 ? '=' : ($r['diff'] > 0 ? 'B' : 'A');
                if ($va == $vb && $info['proto'] == 'BidCos') {
                    $r['note'] = 'Werte exakt gleich, evtl. seit dem Umstellen nicht gesendet';
                }
            } elseif (in_array(true, $old, true)) {
                $r['note'] = 'seit dem Speichern von Standort ' . ($aFirst ? 'A' : 'B') . ' kein neuer Wert';
            } elseif (isset($s['A'], $s['B'])) {
                $r['note'] = $r['a'] === null || $r['b'] === null ? 'nur an Standort ' . ($r['a'] === null ? 'B' : 'A') . ' ein Wert' : 'an jedem Standort nur eine andere Richtung';
            }
            if ($a !== null && $b !== null && $a['access'] != $b['access'] && $a['access'] != '' && $b['access'] != '') {
                $r['note'] .= ($r['note'] != '' ? '; ' : '') . 'Funkzugang bei A: ' . $a['access'];
            }
            $rows[] = $r;
        }
        usort($rows, function ($x, $y) {
            return [$x['diff'] === null, -abs($x['diff'] ?? 0), $x['name']] <=> [$y['diff'] === null, -abs($y['diff'] ?? 0), $y['name']];
        });
        return $rows;
    }

    /** Zusammenfassung ueber die vergleichbaren Geraete */
    private function CompareSummary(array $rows): array
    {
        $rows = array_filter($rows, function ($r) {
            return $r['better'] != '';
        });
        $n = count($rows);
        $out = ['n' => $n, 'A' => 0, 'B' => 0, '=' => 0, 'badA' => 0, 'badB' => 0, 'mediumA' => 0, 'mediumB' => 0, 'avgA' => 0.0, 'avgB' => 0.0, 'diff' => 0.0, 'winner' => ''];
        if ($n == 0) {
            return $out;
        }
        foreach ($rows as $r) {
            $out[$r['better']]++;
            foreach (['A' => $r['a'], 'B' => $r['b']] as $site => $v) {
                $q = $this->Quality($v, null);
                if ($q == 'bad' || $q == 'medium') {
                    $out[$q . $site]++;
                }
            }
        }
        $out['diff'] = array_sum(array_column($rows, 'diff')) / $n;
        $out['avgA'] = array_sum(array_column($rows, 'a')) / $n;
        $out['avgB'] = array_sum(array_column($rows, 'b')) / $n;
        // zuerst zaehlen Geraete mit schlechtem Empfang, dann der Durchschnitt
        if ($out['badA'] != $out['badB']) {
            $out['winner'] = $out['badA'] < $out['badB'] ? 'A' : 'B';
        } else {
            $out['winner'] = abs($out['diff']) < 1 ? '=' : ($out['diff'] > 0 ? 'B' : 'A');
        }
        return $out;
    }

    /** Vergleich als CSV fuer ein deutsches Excel: Semikolon, UTF-8 mit BOM, CRLF */
    private function CompareCsv(): string
    {
        $s = $this->CompareState();
        $better = ['A' => 'Standort A', 'B' => 'Standort B', '=' => 'gleich', '' => ''];
        $lines = [['ID', 'Seriennummer', 'Name', 'Typ', 'Funkzugang', 'Standort A (dBm)', 'Standort B (dBm)', 'Differenz (dB)', 'Besser',
            'A Gerät ↓', 'A CCU ↑', 'B Gerät ↓', 'B CCU ↑', 'Hinweis']];
        foreach ($this->CompareRows($s) as $r) {
            $lines[] = [$r['id'] ?: '', $r['sn'], $r['name'], $r['type'], $r['access'] ?: $r['proto'], $r['a'], $r['b'], $r['diff'], $better[$r['better']],
                $r['va'][0], $r['va'][1], $r['vb'][0], $r['vb'][1], $r['note']];
        }
        $out = "\xEF\xBB\xBF";
        foreach ($lines as $l) {
            $out .= implode(';', array_map(function ($v) {
                if (!is_string($v)) {
                    return (string) $v;
                }
                // Excel wuerde solche Namen als Formel ausfuehren
                $v = preg_match('/^[=+@\t-]/', $v) ? "'" . $v : $v;
                return preg_match('/[;"\r\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
            }, $l)) . "\r\n";
        }
        return $out;
    }

    private function RenderCompare(): void
    {
        $vid = $this->ReadPropertyBoolean('UseServiceCategory') ? $this->ReadAttributeInteger('CompareVariableID') : (int) @$this->GetIDForIdent('CompareList');
        if ($vid > 0 && IPS_VariableExists($vid)) {
            $html = Meldezentrale_Font($this->CompareHtml($this->CompareState()));
            if (GetValue($vid) !== $html) {
                SetValueString($vid, $html);
            }
        }
    }

    private function CompareHtml(array $s): string
    {
        $css = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,.25);vertical-align:middle';
        $btn = 'display:inline-block;padding:4px 10px;margin-right:6px;border-radius:6px;border:1px solid rgba(128,128,128,.5);color:inherit;text-decoration:none;font-size:.9em;white-space:nowrap';
        $hook = $this->HookBase();
        $both = isset($s['A'], $s['B']);
        $out = '<div style="font-weight:bold;margin-bottom:6px">Standortvergleich Empfang</div><div style="display:flex;gap:6px 14px;flex-wrap:wrap;margin-bottom:8px">';
        foreach (['A', 'B'] as $site) {
            $has = isset($s[$site]);
            $out .= '<div><a href="' . $hook . 'a=save' . strtolower($site) . '" onclick="return mzr(this,' . ($has ? 1 : 0) . ')" style="' . $btn . '">Standort ' . $site . ' speichern</a>'
                . '<span style="opacity:.6;font-size:.85em">' . ($has ? 'gespeichert ' . date('d.m.Y H:i', $s[$site]['time']) : 'noch nicht gespeichert') . '</span></div>';
        }
        if (isset($s['A']) || isset($s['B'])) {
            $out .= '<div><a href="' . $hook . 'a=csv" target="_blank" download="Standortvergleich.csv" style="' . $btn . '">Vergleich als CSV exportieren</a></div>';
        }
        $out .= '</div>';
        if (($s['error'] ?? '') != '') {
            $out .= '<div style="color:#e53935;margin-bottom:6px">' . htmlspecialchars($s['error']) . '</div>';
        }
        $script = '<script>function mzr(a,c){var l=a.dataset.l||a.textContent;a.dataset.l=l;if(c&&!a.dataset.s){a.dataset.s=1;a.textContent="Überschreiben?";a.style.background="#e53935";a.style.color="#fff";'
            . 'setTimeout(function(){if(a.dataset.s){delete a.dataset.s;a.textContent=l;a.style.background="";a.style.color="inherit";}},3000);return false;}'
            . 'delete a.dataset.s;a.style.background="";a.style.color="inherit";a.textContent="wird gelesen …";var i=new Image();i.onload=i.onerror=function(){a.textContent=l;};i.src=a.href+"&t="+Date.now();return false;}</script>';
        if (!isset($s['A']) && !isset($s['B'])) {
            return $out . '<div style="opacity:.7">So geht es: Standort A speichern, Gateway oder CCU umstellen, warten, bis sich die Geräte neu gemeldet haben (am besten einen Tag), dann Standort B speichern.</div>' . $script;
        }
        if (!$both) {
            $out .= '<div style="opacity:.7;margin-bottom:6px">Jetzt Gateway oder CCU umstellen und warten, bis sich die Geräte neu gemeldet haben (am besten einen Tag). Vorher liefert die CCU noch die alten Werte. Dann Standort ' . (isset($s['A']) ? 'B' : 'A') . ' speichern.</div>';
        }
        $rows = $this->CompareRows($s);
        if ($both) {
            $out .= $this->CompareSummaryHtml($rows, $css);
        }
        $val = function (array $v) {
            $p = [];
            foreach (['↓', '↑'] as $i => $arrow) {
                $p[] = $v[$i] === null ? '<span style="opacity:.55">– ' . $arrow . '</span>'
                    : '<span><i style="display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:4px;background:' . Meldezentrale_RssiColor($v[$i], $this->ReadPropertyInteger('LimitMedium'), $this->ReadPropertyInteger('LimitPoor')) . '"></i>' . $v[$i] . ' ' . $arrow . '</span>';
            }
            return '<span style="display:inline-flex;gap:10px;white-space:nowrap">' . implode('', $p) . '</span>';
        };
        $body = '';
        foreach ($rows as $r) {
            $mark = function (string $site) use ($r) {
                return $r['better'] == $site ? ';background:#34a85333' : '';
            };
            $body .= '<tr><td style="' . $css . '">' . htmlspecialchars($r['name']) . ($r['note'] != '' ? '<div style="font-size:.85em;opacity:.7">' . htmlspecialchars($r['note']) . '</div>' : '') . '</td>'
                . '<td style="' . $css . '">' . ($r['id'] ?: '') . '</td>'
                . '<td style="' . $css . ';font-family:monospace">' . htmlspecialchars($r['sn']) . '</td>'
                . '<td style="' . $css . '">' . htmlspecialchars($r['access'] ?: $r['proto']) . '</td>'
                . '<td style="' . $css . $mark('A') . '" data-s="' . $r['a'] . '">' . $val($r['va']) . '</td>'
                . '<td style="' . $css . $mark('B') . '" data-s="' . $r['b'] . '">' . $val($r['vb']) . '</td>'
                . '<td style="' . $css . ';white-space:nowrap" data-s="' . $r['diff'] . '">' . ($r['diff'] === null ? '<span style="opacity:.55">–</span>' : $this->CompareDb($r['diff'], 0)) . '</td>'
                . '<td style="' . $css . '">' . ['A' => '<b>Standort A</b>', 'B' => '<b>Standort B</b>', '=' => 'gleich', '' => '<span style="opacity:.55">–</span>'][$r['better']] . '</td></tr>';
        }
        if ($body == '') {
            $body = '<tr><td colspan="8" style="' . $css . ';opacity:.6">Keine Geräte mit Empfangswert</td></tr>';
        }
        $th = '<tr style="text-align:left;opacity:.7"><th>Gerät</th><th>ID</th><th>Seriennr.</th><th>Funkzugang</th><th>Standort A (dBm)</th><th>Standort B (dBm)</th><th>Differenz</th><th>Besser</th></tr>';
        return $out . '<table class="mzsort" data-key="cmp' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $body . '</table>'
            . '<div style="opacity:.7;font-size:.85em;margin-top:6px">↓ Gerät hört CCU, ↑ CCU hört Gerät. Die Differenz vergleicht je Gerät die schwächere Richtung, ein Plus heißt: Standort B ist besser. Der bessere Standort ist grün hinterlegt. Unter 3 dB gilt als gleich, so stark schwankt der Empfang von allein.</div>'
            . $script . Meldezentrale_SortScript();
    }

    private function CompareSummaryHtml(array $rows, string $css): string
    {
        $sum = $this->CompareSummary($rows);
        if ($sum['n'] == 0) {
            return '<div style="margin-bottom:8px">Noch kein Vergleich möglich, kein Gerät hat an beiden Standorten neue Werte.</div>';
        }
        $w = $sum['winner'];
        $db = number_format(abs($sum['diff']), 1, ',', '');
        if ($w == '=') {
            $why = 'Gleich viele Geräte im roten Bereich, im Schnitt nur ' . $db . ' dB Unterschied.';
        } else {
            $o = $w == 'A' ? 'B' : 'A';
            $gain = $w == 'B' ? $sum['diff'] : -$sum['diff'];
            $avg = abs($gain) < 0.05 ? 'im Schnitt gleich starker Empfang' : 'im Schnitt ' . $db . ' dB ' . ($gain > 0 ? 'stärkerer' : 'schwächerer') . ' Empfang';
            $why = $sum['bad' . $w] != $sum['bad' . $o]
                ? 'Weniger Geräte im roten Bereich (' . $sum['bad' . $w] . ' statt ' . $sum['bad' . $o] . '), ' . $avg . '.'
                : ucfirst($avg) . ', gleich viele Geräte im roten Bereich.';
        }
        $c = $w == '=' ? '#9e9e9e' : '#34a853';
        $out = '<div style="padding:10px 12px;border-radius:8px;border-left:6px solid ' . $c . ';background:' . $c . '22;margin-bottom:8px"><b style="font-size:1.5em">'
            . ['A' => '✓ Standort A ist besser', 'B' => '✓ Standort B ist besser', '=' => 'Beide Standorte sind etwa gleich gut'][$w] . '</b>'
            . '<div style="margin-top:2px">' . $why . '</div></div><div style="display:flex;gap:8px;margin-bottom:8px;flex-wrap:wrap">';
        foreach (['A', 'B'] as $site) {
            $line = function (string $label, string $value, string $color = '') {
                return '<div style="display:flex;justify-content:space-between;gap:10px;margin-top:3px"><span style="opacity:.75">' . $label . '</span><b' . ($color != '' ? ' style="color:' . $color . '"' : '') . '>' . $value . '</b></div>';
            };
            $out .= '<div style="flex:1;min-width:220px;padding:8px 12px;border-radius:8px;border:2px solid ' . ($w == $site ? '#34a853' : 'transparent') . ';background:rgba(128,128,128,.08)"><b style="font-size:1.1em">Standort ' . $site . '</b>'
                . $line('hier besser', $sum[$site] . ' von ' . $sum['n'] . ' Geräten')
                . $line('Empfang im Schnitt', '−' . number_format(abs($sum['avg' . $site]), 1, ',', '') . ' dBm')
                . $line('im roten Bereich (schlecht)', (string) $sum['bad' . $site], $sum['bad' . $site] > 0 ? '#e53935' : '')
                . $line('im gelben Bereich (mäßig)', (string) $sum['medium' . $site]) . '</div>';
        }
        $out .= '</div><div style="margin-bottom:8px"><div>' . $sum['n'] . ' Geräte verglichen, ' . $sum['='] . ' davon an beiden Standorten gleich.</div>';
        $missing = count($rows) - $sum['n'];
        if ($missing > 0) {
            $out .= '<div style="opacity:.7;font-size:.9em">' . $missing . ($missing == 1 ? ' Gerät ist' : ' Geräte sind') . ' nicht vergleichbar, der Grund steht in der Liste.</div>';
        }
        $same = count(array_filter($rows, function ($r) {
            return $r['better'] != '' && $r['va'] == $r['vb'] && $r['proto'] == 'BidCos';
        }));
        if ($same * 4 >= $sum['n']) {
            $out .= '<div style="margin-top:4px"><b>Achtung:</b> ' . $same . ($same == 1 ? ' Gerät hat' : ' Geräte haben') . ' an beiden Standorten exakt dieselben Werte. Vermutlich haben sie seit dem Umstellen noch nicht gesendet. Bitte später noch einmal speichern.</div>';
        }
        $out .= '</div>';
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['access'] ?: $r['proto']][] = $r;
        }
        ksort($groups);
        if (count($groups) > 1) {
            $groups['Alle'] = $rows;
        }
        $body = '';
        foreach ($groups as $name => $list) {
            $g = $this->CompareSummary($list);
            if ($g['n'] == 0) {
                continue;
            }
            $b = $name == 'Alle' ? ';font-weight:600' : '';
            $body .= '<tr>';
            foreach ([htmlspecialchars((string) $name), $g['n'], $g['A'], $g['B'], $g['='], $g['mediumA'] . ' / ' . $g['badA'], $g['mediumB'] . ' / ' . $g['badB'], $this->CompareDb($g['diff'], 1),
                ['A' => 'Standort A', 'B' => 'Standort B', '=' => 'gleich'][$g['winner']]] as $c) {
                $body .= '<td style="' . $css . $b . '">' . $c . '</td>';
            }
            $body .= '</tr>';
        }
        return $out . '<table style="width:100%;border-collapse:collapse;font-size:.9em;margin-bottom:14px"><tr style="text-align:left;opacity:.7"><th>Funkzugang</th><th>Geräte</th><th>besser an A</th><th>besser an B</th><th>gleich</th>'
            . '<th>A: mäßig / schlecht</th><th>B: mäßig / schlecht</th><th>Schnitt B − A</th><th>Besser</th></tr>' . $body . '</table>';
    }

    private function CompareDb(float $v, int $digits): string
    {
        $v = round($v, $digits);
        return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs($v), $digits, ',', '') . ' dB';
    }
}
