<?php

declare(strict_types=1);

/**
 * Updates IP-Symcon (fuer die Systempruefung), nur die Software selbst
 *
 *  - IP-Symcon: installierte Version, Update im eigenen Kanal (IPS_GetAvailableUpdates),
 *    andere Kanaele soweit vom Updateserver lesbar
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
        $this->RegisterPropertyBoolean('UpdateForward', true);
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
        return [
            'type'    => 'ExpansionPanel',
            'caption' => 'Updates IP-Symcon',
            'items'   => [
                ['type' => 'CheckBox', 'name' => 'UpdateCheck', 'caption' => 'Auf Updates von IP-Symcon prüfen (Liste "Updates IP-Symcon")'],
                ['type' => 'NumberSpinner', 'name' => 'UpdateInterval', 'caption' => 'Prüfen alle', 'suffix' => 'Stunden', 'minimum' => 1],
                ['type' => 'Select', 'name' => 'UpdateChannel', 'caption' => 'Update-Kanal von IP-Symcon für die Meldung', 'options' => $opts],
                ['type' => 'CheckBox', 'name' => 'UpdateOtherChannels', 'caption' => 'Andere Kanäle zur Info mit anzeigen'],
                ['type' => 'CheckBox', 'name' => 'UpdateForward', 'caption' => 'Neue Updates ins Meldeprotokoll IP-Symcon schreiben (Hinweis, Thema System)']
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
        } else {
            Meldezentrale_WriteSummary($this->InstanceID, 'symcon', ['update' => null, 'channel' => '', 'version' => '', 'installed' => '', 'disabled' => true]);
        }
    }

    /** IP-Symcon auf Updates pruefen */
    public function CheckUpdates()
    {
        if (!$this->ReadPropertyBoolean('UpdateCheck')) {
            return;
        }
        $old = json_decode($this->ReadAttributeString('Updates'), true) ?: [];
        $data = ['checked' => time(), 'kernel' => $this->CheckKernel($old['kernel'] ?? [])];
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

    /** Letzten Stand "Updates IP-Symcon" fuer den Tagesbericht neu ablegen, ohne neue Abfrage */
    private function WriteUpdatesState(): void
    {
        if ($this->ReadPropertyBoolean('UpdateCheck')) {
            $this->RenderUpdates(json_decode($this->ReadAttributeString('Updates'), true) ?: []);
        } else {
            Meldezentrale_WriteSummary($this->InstanceID, 'symcon', ['update' => null, 'channel' => '', 'version' => '', 'installed' => '', 'disabled' => true]);
        }
    }

    private function RenderUpdates(array $data): void
    {
        $k = $data['kernel'] ?? [];
        Meldezentrale_WriteSummary($this->InstanceID, 'symcon', ['update' => $k['update'] ?? null, 'channel' => $k['channel'] ?? '', 'version' => $k['version'] ?? '', 'installed' => $k['installed'] ?? '']);
        $vid = $this->UpdatesVariable();
        $html = Meldezentrale_Font($this->UpdatesHtml($data));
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
            . '<a href="' . $this->HookBase() . 'a=updcheck" onclick="return mzu(this)" style="' . $btn . ';font-weight:normal;margin-left:6px">Jetzt prüfen</a></div>';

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

        return $out;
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
