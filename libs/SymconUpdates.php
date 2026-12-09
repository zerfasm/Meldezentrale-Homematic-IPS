<?php

declare(strict_types=1);

/**
 * Updates IP-Symcon (fuer die Systempruefung)
 *
 *  - IP-Symcon: installierte Version, Update im eigenen Kanal (IPS_GetAvailableUpdates),
 *    andere Kanaele soweit vom Updateserver lesbar
 *  - Module: alle installierten Bibliotheken mit Quelle (Store / Git), Branch und Version.
 *    Git-Module auf GitHub werden gegen den gewaehlten Branch geprueft (library.json und letzter Commit).
 */
trait SymconUpdates
{
    private static $channels = ['stable' => 'Stable', 'beta' => 'Beta', 'testing' => 'Testing'];

    private function RegisterUpdateProperties(): void
    {
        $this->RegisterPropertyBoolean('UpdateCheck', true);
        $this->RegisterPropertyInteger('UpdateInterval', 6);
        $this->RegisterPropertyString('UpdateChannel', '');
        $this->RegisterPropertyBoolean('UpdateOtherChannels', true);
        $this->RegisterPropertyBoolean('UpdateShowCurrent', true);
        $this->RegisterPropertyBoolean('UpdateForward', true);
        $this->RegisterPropertyString('ModuleChannels', '[]');
        $this->RegisterAttributeString('Updates', '{}');
        $this->RegisterAttributeInteger('UpdatesVariableID', 0);
        $this->RegisterTimer('Updates', 0, 'MZY_CheckUpdates($_IPS[\'TARGET\']);');
    }

    private function UpdateFormPanel(): array
    {
        $own = $this->OwnChannel();
        $opts = [['caption' => 'wie in Symcon eingestellt (' . (self::$channels[$own] ?? $own) . ')', 'value' => '']];
        foreach (self::$channels as $k => $l) {
            $opts[] = ['caption' => $l, 'value' => $k];
        }
        // Module fuer die Kanalauswahl
        $data = json_decode($this->ReadAttributeString('Updates'), true) ?: [];
        $values = [];
        $saved = [];
        foreach (json_decode($this->ReadPropertyString('ModuleChannels'), true) ?: [] as $r) {
            $saved[$r['Module']] = $r['Channel'];
        }
        foreach ($data['modules'] ?? [] as $m) {
            $values[] = ['Module' => $m['name'], 'Source' => $m['source'], 'Installed' => $m['branch'] ?: '–', 'Channel' => $saved[$m['name']] ?? ''];
        }
        return [
            'type'    => 'ExpansionPanel',
            'caption' => 'Updates IP-Symcon und Module',
            'items'   => [
                ['type' => 'CheckBox', 'name' => 'UpdateCheck', 'caption' => 'Auf Updates von IP-Symcon und Modulen prüfen (Liste "Updates IP-Symcon")'],
                ['type' => 'NumberSpinner', 'name' => 'UpdateInterval', 'caption' => 'Prüfen alle', 'suffix' => 'Stunden', 'minimum' => 1],
                ['type' => 'Select', 'name' => 'UpdateChannel', 'caption' => 'Update-Kanal von IP-Symcon für die Meldung', 'options' => $opts],
                ['type' => 'CheckBox', 'name' => 'UpdateOtherChannels', 'caption' => 'Andere Kanäle zur Info mit anzeigen'],
                ['type' => 'CheckBox', 'name' => 'UpdateShowCurrent', 'caption' => 'Aktuelle Module in der Liste anzeigen'],
                ['type' => 'CheckBox', 'name' => 'UpdateForward', 'caption' => 'Neue Updates ins Meldeprotokoll IP-Symcon schreiben (Hinweis, Thema System)'],
                ['type' => 'Label', 'caption' => 'Kanal je Modul: leer = installierter Branch. Bei Git-Modulen den Branch eintragen (z. B. main, beta). Store-Module lassen sich nicht per Skript prüfen.'],
                [
                    'type'     => 'List',
                    'name'     => 'ModuleChannels',
                    'caption'  => 'Kanal je Modul (Liste füllt sich nach der ersten Prüfung)',
                    'rowCount' => min(12, max(3, count($values))),
                    'add'      => false,
                    'delete'   => false,
                    'columns'  => [
                        ['caption' => 'Modul', 'name' => 'Module', 'width' => 'auto'],
                        ['caption' => 'Quelle', 'name' => 'Source', 'width' => '140px'],
                        ['caption' => 'Installiert', 'name' => 'Installed', 'width' => '120px'],
                        ['caption' => 'Melden für Kanal / Branch', 'name' => 'Channel', 'width' => '200px', 'edit' => ['type' => 'ValidationTextBox']]
                    ],
                    'values' => $values
                ]
            ]
        ];
    }

    private function StartUpdates(): void
    {
        $on = $this->ReadPropertyBoolean('UpdateCheck');
        $this->SetTimerInterval('Updates', $on ? max(1, $this->ReadPropertyInteger('UpdateInterval')) * 3600 * 1000 : 0);
        if ($on) {
            try {
                $this->CheckUpdates();
            } catch (Throwable $e) {
                $this->LogMessage('Updates prüfen: ' . $e->getMessage(), KL_WARNING);
            }
        }
    }

    /** IP-Symcon und Module auf Updates pruefen */
    public function CheckUpdates()
    {
        if (!$this->ReadPropertyBoolean('UpdateCheck')) {
            return;
        }
        $old = json_decode($this->ReadAttributeString('Updates'), true) ?: [];
        $data = ['checked' => time(), 'kernel' => $this->CheckKernel($old['kernel'] ?? []), 'modules' => []];
        $oldMods = [];
        foreach ($old['modules'] ?? [] as $m) {
            $oldMods[$m['name']] = $m;
        }
        foreach ($this->CheckModules($oldMods) as $m) {
            $data['modules'][] = $m;
            $o = $oldMods[$m['name']] ?? null;
            if ($m['state'] == 'update' && (!$o || $o['state'] != 'update' || ($o['avail'] ?? '') != $m['avail'])) {
                $this->ForwardUpdate('Modul ' . $m['name'] . ': Update verfügbar ' . $m['version'] . ' → ' . $m['avail'] . ($m['branch'] != '' ? ' (' . $m['branch'] . ')' : ''));
            }
        }
        $k = $data['kernel'];
        if (!empty($k['update']) && ($old['kernel']['notified'] ?? '') != $k['update']['label']) {
            $this->ForwardUpdate('IP-Symcon: Update verfügbar ' . $k['installed'] . ' → ' . $k['update']['label'] . ' (' . (self::$channels[$k['channel']] ?? $k['channel']) . ')');
            $data['kernel']['notified'] = $k['update']['label'];
        } else {
            $data['kernel']['notified'] = $old['kernel']['notified'] ?? '';
        }
        $this->WriteAttributeString('Updates', json_encode($data));
        $this->RenderUpdates($data);
    }

    public function GetUpdates()
    {
        return $this->ReadAttributeString('Updates');
    }

    private function OwnChannel(): string
    {
        $c = function_exists('IPS_GetUpdateChannel') ? strtolower((string) @IPS_GetUpdateChannel()) : '';
        return $c != '' ? $c : 'stable';
    }

    private function CheckKernel(array $old): array
    {
        $own = $this->OwnChannel();
        $sel = $this->ReadPropertyString('UpdateChannel') ?: $own;
        $k = [
            'installed' => IPS_GetKernelVersion() . (function_exists('IPS_GetLiveUpdateVersion') ? ' (' . @IPS_GetLiveUpdateVersion() . ')' : ''),
            'version'   => IPS_GetKernelVersion(),
            'own'       => $own,
            'channel'   => $sel,
            'channels'  => [],
            'update'    => null
        ];
        // eigener Kanal: offizielle Pruefung von Symcon
        if (function_exists('IPS_GetAvailableUpdates')) {
            try {
                $u = IPS_GetAvailableUpdates();
                $k['channels'][$own] = ['ok' => true, 'label' => '', 'date' => 0];
                if (is_array($u) && count($u) > 0) {
                    $e = array_values($u)[0];
                    $k['channels'][$own] = ['ok' => true, 'label' => $e['Version'] . ' (Build ' . $e['Build'] . ')', 'date' => (int) ($e['Date'] ?? 0), 'new' => true];
                }
            } catch (Throwable $e) {
                $k['channels'][$own] = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
        // andere Kanaele: Paketliste des Updateservers (best effort)
        if ($this->ReadPropertyBoolean('UpdateOtherChannels') || $sel != $own) {
            foreach (array_keys(self::$channels) as $ch) {
                if ($ch == $own) {
                    continue;
                }
                $info = $this->AptChannelVersion($ch, $old['channels'][$ch] ?? []);
                $k['channels'][$ch] = $info;
            }
        }
        $c = $k['channels'][$sel] ?? null;
        if ($c && !empty($c['ok']) && $c['label'] != '' && ($sel == $own ? !empty($c['new']) : $this->IsNewerKernel($c['label'], $k['version']))) {
            $k['update'] = ['label' => $c['label'], 'date' => $c['date'] ?? 0];
        }
        return $k;
    }

    /** Neueste Version eines Kanals aus der APT-Paketliste von apt.symcon.de (einmal taeglich) */
    private function AptChannelVersion(string $ch, array $old): array
    {
        if (!empty($old['checked']) && $old['checked'] > time() - 86400 + 600) {
            return $old;
        }
        $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => 'User-Agent: Meldezentrale-IPSymcon']]);
        foreach (['amd64', 'arm64', 'armhf'] as $arch) {
            $res = @file_get_contents('https://apt.symcon.de/dists/' . $ch . '/main/binary-' . $arch . '/Packages', false, $ctx);
            if ($res === false || $res == '') {
                continue;
            }
            $best = '';
            foreach (preg_split('/\n\s*\n/', $res) as $block) {
                if (preg_match('/^Package:\s*symcon\s*$/mi', $block) && preg_match('/^Version:\s*(\S+)/mi', $block, $m)) {
                    if ($best == '' || version_compare($this->NormVersion($m[1]), $this->NormVersion($best), '>')) {
                        $best = $m[1];
                    }
                }
            }
            if ($best != '') {
                return ['ok' => true, 'label' => $best, 'date' => 0, 'checked' => time()];
            }
        }
        return ['ok' => false, 'error' => 'nicht abfragbar', 'checked' => time()];
    }

    private function NormVersion(string $v): string
    {
        preg_match_all('/\d+/', $v, $m);
        return implode('.', $m[0]);
    }

    private function IsNewerKernel(string $label, string $installed): bool
    {
        return version_compare($this->NormVersion($label), $this->NormVersion($installed), '>');
    }

    // ---------------------------------------------------------------------
    // Module
    // ---------------------------------------------------------------------

    /** Ordner jeder installierten Bibliothek: LibraryID => [Pfad, Quelle] */
    private function LibraryFolders(): array
    {
        $base = rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . 'modules';
        $map = [];
        $scan = function (string $dir, string $source) use (&$map) {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $d) {
                $lib = json_decode((string) @file_get_contents($d . DIRECTORY_SEPARATOR . 'library.json'), true);
                if (is_array($lib) && !empty($lib['id'])) {
                    $map[strtoupper($lib['id'])] = ['path' => $d, 'source' => $source, 'lib' => $lib];
                }
            }
        };
        $scan($base, 'Git');
        $scan($base . DIRECTORY_SEPARATOR . '.store', 'Store');
        return $map;
    }

    private function CheckModules(array $oldMods): array
    {
        $folders = $this->LibraryFolders();
        $chan = [];
        foreach (json_decode($this->ReadPropertyString('ModuleChannels'), true) ?: [] as $r) {
            if (trim((string) ($r['Channel'] ?? '')) != '') {
                $chan[$r['Module']] = trim((string) $r['Channel']);
            }
        }
        $out = [];
        foreach (IPS_GetLibraryList() as $lid) {
            $l = @IPS_GetLibrary($lid);
            if (!$l || stripos((string) $l['Author'], 'Symcon GmbH') !== false) {
                continue;
            }
            $f = $folders[strtoupper($lid)] ?? null;
            $m = [
                'name'    => (string) $l['Name'],
                'version' => (string) $l['Version'] . (!empty($l['Build']) ? ' (' . $l['Build'] . ')' : ''),
                'source'  => $f ? $f['source'] : 'unbekannt',
                'branch'  => '',
                'avail'   => '',
                'state'   => 'unknown',
                'note'    => '',
                'since'   => 0
            ];
            if ($f && $f['source'] == 'Git') {
                $this->CheckGitModule($f['path'], $m, $chan[$m['name']] ?? '', $l);
            } elseif ($f && $f['source'] == 'Store') {
                $m['note'] = 'Store: Update und Kanal nur im Store sichtbar';
            } else {
                $m['note'] = 'Ordner nicht gefunden';
            }
            $o = $oldMods[$m['name']] ?? null;
            $m['since'] = $m['state'] == 'update' ? (($o && $o['state'] == 'update' && $o['avail'] == $m['avail']) ? $o['since'] : time()) : 0;
            $out[] = $m;
        }
        usort($out, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $out;
    }

    /** Git-Modul: Branch und Commit aus .git, neueste library.json des Branches von GitHub */
    private function CheckGitModule(string $path, array &$m, string $wanted, array $lib): void
    {
        $git = $path . DIRECTORY_SEPARATOR . '.git';
        if (!is_dir($git)) {
            $m['source'] = 'lokal';
            $m['note'] = 'ohne Git (manuell kopiert), nicht prüfbar';
            return;
        }
        $head = trim((string) @file_get_contents($git . DIRECTORY_SEPARATOR . 'HEAD'));
        $branch = preg_match('#^ref:\s*refs/heads/(.+)$#', $head, $hm) ? $hm[1] : '';
        $m['branch'] = $branch;
        $local = $branch != '' ? trim((string) @file_get_contents($git . DIRECTORY_SEPARATOR . 'refs' . DIRECTORY_SEPARATOR . 'heads' . DIRECTORY_SEPARATOR . $branch)) : $head;
        if ($local == '' && $branch != '') {
            // gepackte Referenzen
            $packed = (string) @file_get_contents($git . DIRECTORY_SEPARATOR . 'packed-refs');
            if (preg_match('#^([0-9a-f]{40}) refs/heads/' . preg_quote($branch, '#') . '$#m', $packed, $pm)) {
                $local = $pm[1];
            }
        }
        $config = (string) @file_get_contents($git . DIRECTORY_SEPARATOR . 'config');
        $target = $wanted != '' ? $wanted : $branch;
        if ($wanted != '' && $wanted != $branch) {
            $m['branch'] = $branch . ' → meldet ' . $wanted;
        }
        if (!preg_match('#github\.com[:/]([^/\s]+)/([^/\s]+?)(?:\.git)?\s*$#mi', $config, $gm) || $target == '') {
            // nicht auf GitHub: Pruefung der Modulverwaltung nutzen (nicht dokumentiert)
            $m['note'] = 'nicht auf GitHub';
            $this->CheckViaModuleControl($m, basename($path));
            return;
        }
        $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "User-Agent: Meldezentrale-IPSymcon\r\nAccept: application/vnd.github+json"]]);
        $res = @file_get_contents('https://api.github.com/repos/' . $gm[1] . '/' . $gm[2] . '/branches/' . rawurlencode($target), false, $ctx);
        $j = $res !== false ? json_decode($res, true) : null;
        if (!is_array($j) || empty($j['commit']['sha'])) {
            $m['note'] = 'GitHub nicht erreichbar oder Branch "' . $target . '" unbekannt';
            $this->CheckViaModuleControl($m, basename($path));
            return;
        }
        $remoteSha = $j['commit']['sha'];
        $remoteLib = json_decode((string) @file_get_contents('https://raw.githubusercontent.com/' . $gm[1] . '/' . $gm[2] . '/' . $remoteSha . '/library.json', false, $ctx), true);
        $remoteVer = is_array($remoteLib) ? ((string) ($remoteLib['version'] ?? '') . (!empty($remoteLib['build']) ? ' (' . $remoteLib['build'] . ')' : '')) : '';
        if ($remoteSha == $local) {
            $m['state'] = 'current';
        } else {
            $m['state'] = 'update';
            $m['avail'] = $remoteVer != '' ? $remoteVer : substr($remoteSha, 0, 7);
            if ($remoteVer == $m['version']) {
                $m['avail'] .= ' · neuere Änderungen';
            }
        }
    }

    /** Pruefung der Modulverwaltung (nicht dokumentiert, kann sich mit Symcon-Updates aendern) */
    private function CheckViaModuleControl(array &$m, string $folder): void
    {
        $mc = IPS_GetInstanceListByModuleID('{B8A5067A-AFC2-3798-FEDC-BCD02A45615E}');
        if (count($mc) == 0 || !function_exists('MC_IsModuleUpdateAvailable')) {
            return;
        }
        try {
            $m['state'] = MC_IsModuleUpdateAvailable($mc[0], $folder) ? 'update' : 'current';
            if ($m['state'] == 'update') {
                $m['avail'] = 'neuer';
            }
            $m['note'] = '';
        } catch (Throwable $e) {
            $this->SendDebug('Updates', 'MC_IsModuleUpdateAvailable: ' . $e->getMessage(), 0);
        }
    }

    private function ForwardUpdate(string $text): void
    {
        if (!$this->ReadPropertyBoolean('UpdateForward') || !function_exists('MZS_AddMessage')) {
            return;
        }
        foreach (IPS_GetInstanceListByModuleID('{2981929E-BBF8-489C-B1CC-B9063CF10CF4}') as $log) {
            @MZS_AddMessage($log, 'NOTIFY', 'SYSTEM', 'Updates', $text);
        }
    }

    // ---------------------------------------------------------------------
    // Ausgabe
    // ---------------------------------------------------------------------

    private function RenderUpdates(array $data): void
    {
        $vid = $this->UpdatesVariable();
        $html = $this->UpdatesHtml($data);
        if ($vid > 0 && GetValue($vid) !== $html) {
            SetValueString($vid, $html);
        }
    }

    private function UpdatesHtml(array $data): string
    {
        $css = 'padding:4px 6px;border-bottom:1px solid rgba(128,128,128,.25);vertical-align:middle';
        $btn = 'display:inline-block;padding:2px 8px;border-radius:6px;border:1px solid rgba(128,128,128,.5);color:inherit;text-decoration:none;font-size:.9em;white-space:nowrap';
        $tag = 'font-size:.8em;padding:0 6px;border-radius:8px;border:1px solid rgba(128,128,128,.6);opacity:.85;white-space:nowrap';
        $td = '<td style="' . $css . '">';
        $out = '<script>function mzu(a){var i=new Image();i.src=a.href+"&t="+Date.now();a.textContent="✓ wird geprüft";return false;}</script>'
            . '<div style="font-weight:bold;margin-bottom:6px">Updates IP-Symcon <span style="opacity:.6;font-weight:normal;font-size:.85em">· zuletzt geprüft '
            . (!empty($data['checked']) ? date('d.m.Y H:i', $data['checked']) : '–') . '</span> '
            . '<a href="' . $this->HookPath() . '?a=updcheck" onclick="return mzu(this)" style="' . $btn . ';font-weight:normal;margin-left:6px">Jetzt prüfen</a></div>';

        // IP-Symcon je Kanal
        $k = $data['kernel'] ?? [];
        $out .= '<table style="width:100%;border-collapse:collapse;font-size:.95em;margin-bottom:10px"><tr style="text-align:left;opacity:.7"><th>IP-Symcon Kanal</th><th>Installiert</th><th>Neueste Version</th><th>Veröffentlicht</th><th>Status</th></tr>';
        foreach (self::$channels as $ch => $label) {
            $c = $k['channels'][$ch] ?? null;
            $isSel = $ch == ($k['channel'] ?? '');
            $isOwn = $ch == ($k['own'] ?? '');
            if (!$isSel && !$isOwn && !$this->ReadPropertyBoolean('UpdateOtherChannels')) {
                continue;
            }
            $newest = '–';
            $status = '<span style="opacity:.7">nicht abfragbar</span>';
            if ($c && !empty($c['ok'])) {
                if ($isOwn && $c['label'] == '') {
                    $newest = htmlspecialchars((string) ($k['version'] ?? ''));
                } else {
                    $newest = htmlspecialchars($c['label']);
                }
                $upd = $isSel && !empty($k['update']);
                $status = $upd ? '<b style="color:#f08c2b">Update verfügbar</b>' : ($isSel ? '<b style="color:#34a853">aktuell</b>' : '<span style="opacity:.7">nur zur Info</span>');
                if ($upd) {
                    $newest = '<b>' . $newest . '</b>';
                }
            } elseif ($c && !$c['ok'] && !empty($c['error']) && $isOwn) {
                $status = '<span style="opacity:.7">' . htmlspecialchars($c['error']) . '</span>';
            }
            $bg = $isSel && !empty($k['update']) ? 'background:#f08c2b22;' : '';
            $out .= '<tr style="' . $bg . '"><td style="' . $css . '">' . ($isSel ? '<b>' . $label . '</b>' : $label)
                . ($isOwn ? ' <span style="' . $tag . '">dein Kanal</span>' : '') . ($isSel && !$isOwn ? ' <span style="' . $tag . '">wird gemeldet</span>' : '') . '</td>'
                . $td . ($isOwn ? htmlspecialchars((string) ($k['installed'] ?? '')) : '–') . '</td>'
                . $td . $newest . '</td>'
                . $td . (!empty($c['date']) ? date('d.m.Y', $c['date']) : '') . '</td>'
                . $td . $status . '</td></tr>';
        }
        $out .= '</table>';

        // Module
        $states = ['update' => ['Update verfügbar', '#f08c2b', 0], 'unknown' => ['nicht prüfbar', '#9e9e9e', 1], 'current' => ['aktuell', '#34a853', 2]];
        $count = ['update' => 0, 'current' => 0, 'unknown' => 0];
        $mods = $data['modules'] ?? [];
        foreach ($mods as $m) {
            $count[$m['state']]++;
        }
        usort($mods, function ($a, $b) use ($states) {
            return [$states[$a['state']][2], strtolower($a['name'])] <=> [$states[$b['state']][2], strtolower($b['name'])];
        });
        $out .= '<div style="display:flex;gap:8px;margin-bottom:8px">';
        foreach ([['update', 'Modul-Updates', '#f08c2b'], ['current', 'Module aktuell', '#34a853'], ['unknown', 'nicht prüfbar', '#9e9e9e']] as [$s, $l, $c]) {
            $out .= '<div style="flex:1;padding:6px;border-radius:8px;text-align:center;background:' . $c . '22"><b style="display:block;font-size:1.4em;color:' . $c . '">' . $count[$s] . '</b>' . $l . '</div>';
        }
        $out .= '</div>';
        $rows = '';
        foreach ($mods as $m) {
            if ($m['state'] == 'current' && !$this->ReadPropertyBoolean('UpdateShowCurrent')) {
                continue;
            }
            [$label, $c, $rank] = $states[$m['state']];
            $rows .= '<tr>'
                . '<td style="' . $css . '" data-s="' . $rank . '"><span style="display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:6px;background:' . $c . '"></span>' . $label . '</td>'
                . $td . htmlspecialchars($m['name']) . '</td>'
                . $td . '<span style="' . $tag . '">' . htmlspecialchars($m['source']) . '</span></td>'
                . $td . htmlspecialchars($m['branch'] ?: '–') . '</td>'
                . $td . htmlspecialchars($m['version']) . '</td>'
                . $td . ($m['state'] == 'update' ? '<b>' . htmlspecialchars($m['avail']) . '</b>' : '–') . '</td>'
                . '<td style="' . $css . '" data-s="' . (int) $m['since'] . '">' . ($m['since'] ? date('d.m.Y', $m['since']) : '') . '</td>'
                . $td . '<span style="opacity:.7">' . htmlspecialchars($m['note']) . '</span></td>'
                . '</tr>';
        }
        if ($rows == '') {
            $rows = '<tr><td colspan="8" style="' . $css . ';opacity:.6">' . (count($mods) ? 'Alle Module sind aktuell ✓' : 'Keine zusätzlichen Module installiert') . '</td></tr>';
        }
        $th = '<tr style="text-align:left;opacity:.7"><th>Status</th><th>Modul</th><th>Quelle</th><th>Kanal / Branch</th><th>Installiert</th><th>Verfügbar</th><th>Seit</th><th>Hinweis</th></tr>';
        return $out . '<table class="mzsort" data-key="upd' . $this->InstanceID . '" style="width:100%;border-collapse:collapse;font-size:.9em">' . $th . $rows . '</table>' . Meldezentrale_SortScript();
    }

    private function UpdatesVariable(): int
    {
        if (!$this->ReadPropertyBoolean('UseServiceCategory')) {
            $this->RegisterVariableString('UpdatesList', 'Updates IP-Symcon', '~HTMLBox', 31);
            return $this->GetIDForIdent('UpdatesList');
        }
        $vid = $this->ReadAttributeInteger('UpdatesVariableID');
        if ($vid > 0 && IPS_VariableExists($vid)) {
            return $vid;
        }
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return 0;
        }
        $cat = Meldezentrale_FindServiceCategory($this->ReadPropertyInteger('ServiceCategoryID'));
        $ident = 'Updates' . $this->InstanceID;
        $vid = @IPS_GetObjectIDByIdent($ident, $cat);
        if (!$vid) {
            $vid = IPS_CreateVariable(3);
            IPS_SetParent($vid, $cat);
            IPS_SetIdent($vid, $ident);
            IPS_SetName($vid, 'Updates IP-Symcon');
            IPS_SetVariableCustomProfile($vid, '~HTMLBox');
            IPS_SetPosition($vid, 121);
        }
        $this->WriteAttributeInteger('UpdatesVariableID', $vid);
        $this->RegisterReference($vid);
        $this->UnregisterVariable('UpdatesList');
        return $vid;
    }
}
