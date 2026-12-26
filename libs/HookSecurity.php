<?php

declare(strict_types=1);

/**
 * Absicherung der WebHooks fuer die Listen-Buttons.
 *
 * Jede Instanz hat einen zufaelligen geheimen Schluessel (Attribut HookToken). Er steckt in jedem Button-Link
 * der Listen (Parameter k). Der WebHook fuehrt eine Aktion nur aus, wenn der Schluessel stimmt; sonst 403.
 * Wer die Listen sehen darf (Visualisierung), darf also auch die Buttons benutzen; wer nur die Hook-Adresse kennt
 * (LAN, Symcon Connect), kann nichts ausloesen. Die Hooks antworten nur mit "OK" oder einem
 * Statuscode. Einzige Ausnahme: der CSV-Export des Standortvergleichs (Funkqualitaet), ebenfalls nur mit Schluessel.
 */
trait MeldezentraleHookSecurity
{
    /** Im Create() der Instanz aufrufen */
    protected function RegisterHookToken(): void
    {
        $this->RegisterAttributeString('HookToken', '');
    }

    /** Geheimer Schluessel der Instanz; wird beim ersten Bedarf erzeugt */
    protected function HookToken(): string
    {
        $t = $this->ReadAttributeString('HookToken');
        if (!preg_match('/^[0-9a-f]{32}$/', $t)) {
            $t = bin2hex(random_bytes(16));
            $this->WriteAttributeString('HookToken', $t);
        }
        return $t;
    }

    /** Anfang eines Button-Links: "/hook/...?k=<Schluessel>&" (danach folgt "a=...") */
    protected function HookBase(): string
    {
        return $this->HookPath() . '?k=' . $this->HookToken() . '&';
    }

    /**
     * Prueft eine WebHook-Anfrage. Liefert die Aktion (nur Buchstaben, max. 20 Zeichen) oder null.
     * Bei null ist die Antwort (403/400) schon geschrieben.
     */
    protected function HookCheck(array $allowed): ?string
    {
        $k = $_GET['k'] ?? '';
        if (!is_string($k) || !hash_equals($this->HookToken(), $k)) {
            http_response_code(403);
            echo 'Zugriff verweigert';
            $this->SendDebug('WebHook', 'abgewiesen: falscher oder fehlender Schlüssel', 0);
            return null;
        }
        $a = $_GET['a'] ?? '';
        if (!is_string($a) || !in_array($a, $allowed, true)) {
            http_response_code(400);
            echo 'unbekannte Aktion';
            return null;
        }
        // Protokoll ohne den Schluessel
        $log = $_GET;
        unset($log['k']);
        $this->SendDebug('WebHook', json_encode($log), 0);
        return $a;
    }

    /** Positive Ganzzahl aus der Anfrage, sonst 0 */
    protected function HookInt(string $name): int
    {
        $v = $_GET[$name] ?? '';
        return (is_string($v) && preg_match('/^[1-9][0-9]{0,9}$/', $v)) ? (int) $v : 0;
    }

    /** Seriennummer (Buchstaben, Ziffern, - und _), sonst '' */
    protected function HookSerial(string $name): string
    {
        $v = $_GET[$name] ?? '';
        return (is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v)) ? $v : '';
    }

    /** Aufwendige Aktionen (Abfragen bei eQ-3, GitHub, Symcon) hoechstens alle $seconds Sekunden */
    protected function HookCooldown(string $action, int $seconds): bool
    {
        $last = (int) $this->GetBuffer('HookLast_' . $action);
        if ($last > 0 && time() - $last < $seconds) {
            return false;
        }
        $this->SetBuffer('HookLast_' . $action, (string) time());
        return true;
    }

    /** Neuen Schluessel erzeugen (alte Links funktionieren danach nicht mehr) und Listen neu zeichnen */
    public function NewHookToken()
    {
        $this->WriteAttributeString('HookToken', bin2hex(random_bytes(16)));
        $this->WriteState();
    }
}
