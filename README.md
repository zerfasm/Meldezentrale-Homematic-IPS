# Meldezentrale für IP-Symcon

Professionelles Meldesystem mit zwei getrennten Protokollen:

| Instanz | Quellen |
|---|---|
| **Meldeprotokoll IP-Symcon** | Alle Logmeldungen von Symcon (Fehler, Warnung, Erfolg, Hinweis, Custom), Instanzen im Fehlerzustand, optional Batterie-Variablen anderer Geräte (Zigbee, Shelly, …) |
| **Batteriemonitor** | Batterieliste, Wechsel-Historie und Batteriestatistik aller batteriebetriebenen Homematic-Geräte |
| **Systemprüfung IP-Symcon** | Defekte Objekte: Instanzen im Fehlerzustand oder ohne Modul, fehlerhafte Skripte, Ereignisse/Links mit gelöschtem Ziel, fehlende Profile, Medien ohne Datei |
| **Funkqualität** | Empfangsstärke (RSSI) aller Homematic-Geräte und Duty Cycle der CCU und Gateways |
| **Tagesbericht** | Tägliche Zusammenfassung per Push und optional E-Mail |
| **Meldeprotokoll CCU / RaspberryMatic** | Servicemeldungen der CCU, Wartungskanal aller Homematic-Geräte (LOWBAT, UNREACH, CONFIG_PENDING, SABOTAGE, DUTY_CYCLE, ERROR_…), optional Systemprotokoll (Syslog) der CCU |

Voraussetzung: IP-Symcon **7.1 oder neuer** (für die eigene Kachel).

## Kategorien

**Schweregrad** (Filterleiste in der Kachel):

| Anzeige | Code | Beispiele |
|---|---|---|
| Fehler | `ERROR` | Symcon-Fehler, Gerät nicht erreichbar, Sabotage, Gerätefehler, Syslog err |
| Warnung | `WARNING` | Symcon-Warnung, Batterie schwach, Konfiguration ausstehend, Duty Cycle |
| Hinweis | `NOTIFY` | Symcon-Notify, Firmware-Update steht an, Syslog notice |
| Behoben | `SUCCESS` | Symcon-Erfolg, „Gerät wieder erreichbar“, „Batterie wieder in Ordnung“ |
| Eigene | `CUSTOM` | Symcon-Custom und eigene Meldungen aus Skripten |

**Thema** (zweite Filterzeile): Batterie `BATTERY`, Erreichbarkeit `REACH`, Sicherheit `SECURITY`, Wartung `MAINTENANCE`, System `SYSTEM`, Skript `SCRIPT`, Sonstiges `OTHER`.

**Ereignis oder Zustand:** Ereignisse (z. B. eine Logmeldung) werden nur protokolliert. Zustände (z. B. Batterie schwach) bleiben unter **Aktiv** sichtbar, bis sie behoben sind. Dann wird automatisch eine „Behoben“-Meldung geschrieben.

## Installation

1. Den Ordner `Meldezentrale` auf den Symcon-Server kopieren:
   - Linux / SymBox / Raspberry Pi: `/var/lib/symcon/modules/Meldezentrale`
   - Windows: `C:\ProgramData\Symcon\modules\Meldezentrale`
2. In der Konsole unter **Kern Instanzen → Modules** auf „Neu laden“ klicken, oder Symcon neu starten.
3. Instanz hinzufügen: **Meldeprotokoll IP-Symcon** und **Meldeprotokoll CCU / RaspberryMatic** (Hersteller „Meldezentrale“).
4. In der Kachel-Visu die beiden Instanzen als Kachel hinzufügen.

## Einstellungen

**Was wird geloggt?** (Instanz-Konfiguration): Schweregrade und Themen an- oder abwählen, dazu Ausnahmen nach Quelle/Gerät oder Text. Muster: einfacher Text mit `*` als Platzhalter (Groß-/Kleinschreibung egal) oder `/Regex/`.

**Was wird angezeigt?** (Kachel): Jede Meldung hat die Buttons *OK* (quittieren) und *Löschen*, oben gibt es *Alle quittieren* und *Leeren*. Löschen braucht zwei Taps. Außerdem: Filter nach Schweregrad und Thema, Suche, Umschalten zwischen *Aktiv* und *Protokoll*. Die Auswahl merkt sich die Kachel pro Gerät.

**Speicherung:** Pro Instanz eine JSON-Datei in `<Symcon-Verzeichnis>/Meldezentrale/<InstanzID>.json`. Standard: höchstens 1000 Einträge und 30 Tage. Gleiche Meldungen innerhalb von 5 Minuten werden zu einem Eintrag mit Zähler (z. B. „12×“) zusammengefasst.

**Push** (ab 1.17, in beiden Meldeprotokollen unter *Push-Benachrichtigungen*):

- **Hauptschalter** „Push-Benachrichtigungen senden“, auch als Schalter `Push-Benachrichtigungen` in der Visu. Aus = keine einzige Push-Nachricht, wartende werden verworfen.
- **Auswahl:** Push kommt nur, wenn Schweregrad **und** Thema angehakt sind. Standard: nur *Fehler*, bei den Themen Batterie, Erreichbarkeit, Sicherheit und Wartung.
- **Nur Störungen:** Einzelne Logmeldungen (Symcon-Meldungsfenster, CCU-Systemprotokoll) werden standardmäßig nicht gepusht, nur neue Störungen. Eigene Meldungen per `MZC_AddMessage`/`MZS_AddMessage` zählen nicht als Logmeldung.
- **Wiederholsperre:** Dieselbe Meldung höchstens einmal in 60 Minuten (z. B. ein Gerät, das ständig kurz nicht erreichbar ist).
- **Batterie schwach** (ab 1.18): Ein LOWBAT aus dem Wartungskanal wird nicht mehr sofort gemeldet, sondern nach 30 s bei der CCU nachgeprüft. Nur wenn die CCU die Servicemeldung führt, entsteht eine Meldung (und ggf. ein Push). Kurzes Flackern auf „schwach“ löst so keinen Alarm mehr aus.
- **Sammeln:** Alle Meldungen aus 10 Minuten kommen als eine Nachricht („3 neue Meldungen“). Was bis dahin schon behoben ist, fällt weg. Alternativ „Jede Meldung sofort einzeln“.
- **Ruhezeit** 22–7 Uhr (Schalter `Push: Ruhezeit` in der Visu): nachts wird gesammelt und um 7 Uhr als eine Nachricht geschickt. Fehler zum Thema Sicherheit (Sabotage) kommen immer sofort.
- **Tageslimit:** höchstens 20 Push-Nachrichten pro Tag, danach eine Nachricht „Push-Limit erreicht“ und Ruhe bis morgen (Sabotage ausgenommen).
- **Push-Ausnahmen:** Muster für Quelle oder Text, die geloggt, aber nie gepusht werden.
- Im Formular stehen die Zahlen von heute (gesendet, unterdrückt, wartend), dazu die Buttons *Test-Push senden* und *Wartende Meldungen verwerfen*.

Hinweis zum Update auf 1.17: Die Push-Auswahl hat neue Standardwerte, die alte Auswahl (Fehler oder Batterie) wird nicht übernommen. Die gewählte Visualisierung bleibt.

### CCU-Systemprotokoll (optional)

Die Log-Level der CCU werden so übernommen: Fatal und Error als *Fehler*, Warning als *Warnung*, Notification, Info, Debug und Trace als *Hinweis*. Das Original-Level steht in eckigen Klammern vor dem Text, z. B. `[Fatal]`. In der Instanz stellst du ein, ab welchem Level übernommen wird.

1. In der CCU-Instanz unter „Übergeordnete Instanz“ einen **UDP-Socket** anlegen: Bind-Port z. B. `1514`, Host leer lassen, Socket öffnen.
2. In der RaspberryMatic-WebUI die Weiterleitung des Systemprotokolls (Remote-Syslog) an die IP des Symcon-Servers und Port `1514` einschalten. Bei RaspberryMatic findest du das unter *Einstellungen → Systemsteuerung*. Der genaue Menüname kann je nach Version abweichen.
3. Optional in der Instanz „Nur von dieser IP annehmen“ auf die CCU-IP setzen.

## Ordner "Servicemeldungen"

Standardmäßig legt jede Instanz beim Übernehmen den Ordner `Servicemeldungen` an (falls noch nicht vorhanden), verschiebt sich selbst dorthin und legt dort die Variable `Meldungsliste CCU / RaspberryMatic` bzw. `Meldungsliste IP-Symcon` an. Abschaltbar oder anderer Ordner unter *Ablage im Objektbaum*.

**Gelöschte Störungen:** Löschst du eine Störung, die noch besteht (oder leerst das Protokoll), bleibt sie ausgeblendet, bis sie behoben ist. Danach wird sie beim nächsten Auftreten wieder gemeldet. Über der Liste steht dann, wie viele Störungen ausgeblendet sind, mit dem Button *Wieder anzeigen* (Skript: `MZC_RestoreDismissed($id)`). Ausgeblendete Störungen bestehen weiter und zählen deshalb bei *Aktive Störungen* mit, genau wie die Servicemeldungen in der CCU. Wird eine Liste oder der Ordner im Objektbaum gelöscht, legt das Modul sie automatisch neu an.

**Sortieren:** Ein Klick auf einen Spaltenkopf sortiert jede Liste (Meldungen, Batterieliste, Wechsel-Historie) aufsteigend, ein zweiter Klick absteigend. Die gewählte Sortierung merkt sich der Browser.

## Variablen der Instanz

`Aktive Störungen`, `Aktive Fehler`, `Batterie-Servicemeldungen (LOWBAT)`, `Nicht erreichbar`, `Unquittierte Meldungen` (Zähler), darunter `Meldungen` mit den Buttons *Alle quittieren* und *Protokoll löschen* und im Ordner Servicemeldungen die `Meldungsliste`: alle Meldungen als Tabelle, neueste zuerst, mit Datum, Uhrzeit, Objekt-ID und den Buttons *OK* und *Löschen* je Zeile. Die Buttons der Liste laufen über einen WebHook (`/hook/meldezentrale<InstanzID>`), den die Instanz selbst anlegt.

**Sicherheit der Buttons:** Jede Instanz (Meldeprotokolle, Batteriemonitor, Systemprüfung, Funkqualität) hat einen zufälligen geheimen Schlüssel. Er steckt in jedem Button-Link der Listen. Der WebHook führt eine Aktion nur mit dem richtigen Schlüssel aus, sonst antwortet er mit 403. Wer nur die Hook-Adresse kennt (im LAN oder über Symcon Connect), kann also nichts auslösen. Erlaubt sind nur die Aktionen der Buttons, IDs und Seriennummern werden streng geprüft, und der Hook gibt keine Daten heraus, nur „OK“. Einzige Ausnahme ist der CSV-Export des Standortvergleichs, auch er nur mit Schlüssel. „Jetzt prüfen“ (Firmware, Updates) läuft höchstens einmal pro Minute. Neuen Schlüssel erzeugen, falls ein Link weitergegeben wurde: `MZC_NewHookToken($id)` (bzw. `MZS_`, `MZB_`, `MZY_`, `MZR_`). Die Listen werden dann neu gezeichnet, alte Links funktionieren nicht mehr.

## Batteriemonitor

Dritte Instanz **Batteriemonitor** (Präfix `MZB_`). Sie legt im Ordner Servicemeldungen zwei Variablen an:

- **Batterieliste:** alle batteriebetriebenen Homematic-Geräte (BidCos und HmIP), die schwächsten oben. Je Gerät stehen dort Zustand, ID, Seriennummer, Typ, Batterie, Spannung, Trend, letzter Wechsel, wie lange die Batterie gehalten hat (zuletzt und im Durchschnitt), geschätzte Restlaufzeit und der Button *Gewechselt*. Die Übersicht darüber (schwach / beobachten / OK / Geräte gesamt) lässt sich in der Instanz-Konfiguration ausschalten, sie steht auch in der Batteriestatistik.
- **Batteriewechsel-Historie:** jeder Wechsel mit Datum, Spannung vorher und nachher, wie lange die alte Batterie gehalten hat (mit Zeitraum). Mit `Historie: Gerät` und `Historie: Zeitraum` filterst du die Liste. Ein versehentlich erfasster Wechsel lässt sich per `Löschen` entfernen (auch in der Historie je Gerät); die Haltedauer der übrigen Wechsel wird danach neu berechnet.

Außerdem gibt es die Variable **Batteriestatistik**. Sie zeigt den aktuellen Zustand, eine Einkaufsliste für die nächsten 3 Monate, den Bestand je Batterietyp mit dem Verbrauch der letzten 12 Monate, die Wechsel pro Monat und Jahr, die Ø Haltedauer je Gerätetyp und die 3 Geräte mit der kürzesten Laufzeit.

Spannung: HmIP über `OPERATING_VOLTAGE`, BidCos-Thermostate über `BATTERY_STATE`. Andere BidCos-Geräte liefern nur `LOWBAT`.
**Zustand** (ab 1.18): *schwach* nur, wenn die CCU für das Gerät eine LOWBAT-Servicemeldung führt (Abfrage jede Minute). Damit stimmen Batterieliste, Zähler, Tagesbericht, CCU-Protokoll und CCU überein. *Beobachten* (ab 1.23) heißt: Die Spannung liegt höchstens 0,2 V (einstellbar) über der LOWBAT-Schwelle des Geräts, z. B. bis 2,30 V bei einer Schwelle von 2,10 V. Ist keine Schwelle bekannt, gelten 1,1 V je Zelle als leer. Die LOWBAT-Variable in Symcon gilt nur, wenn die CCU nicht lesbar ist. Abschaltbar mit dem Schalter *„Batterie schwach“ nur bei LOWBAT-Servicemeldung der CCU*.

**Wechsel eintragen** (ab 1.24): ausschließlich über den Button *Gewechselt* in der Batterieliste. Eine automatische Erkennung gibt es nicht. Eingetragen wird der Zeitpunkt des Klicks, je Gerät höchstens einmal in 24 Stunden.

Die Schwelle „Batterie leer“ (`LOW_BAT_LIMIT`) wertet das Gerät selbst aus und meldet nur das Ergebnis als LOWBAT. Das Modul nutzt sie also indirekt. Nicht jedes Gerät hat diese Einstellung, der HM-Sec-SCo z. B. nicht.

Prognose: aus dem Spannungstrend seit dem letzten Wechsel (das Archiv wird automatisch eingeschaltet) und der bisherigen Laufzeit des Geräts. Die Prognose ist eine grobe Schätzung.
Alle batteriebetriebenen Homematic-Geräte werden automatisch erkannt. Das sind alle Geräte mit LOWBAT/LOW_BAT. Den Gerätetyp liest das Modul von der CCU: zuerst per ReGa-Skript über Port 8181, sonst per XML-RPC über die Ports 2001, 2010 und 2000. Die Batterie ermittelt das Modul aus der eingebauten Tabelle `libs/batteries.json` mit rund 130 Homematic-Typen. Die Tabelle basiert auf der Geräte-Bibliothek von [Battery Notes](https://github.com/andrew-codechimp/HA-Battery-Notes), MIT-Lizenz, © Andrew Jackson. Die Instanz-Konfiguration zeigt alle erkannten Geräte. Was dort fehlt, trägst du unter *Fehlende Batterietypen nachtragen* ein.

```php
MZB_BatteryChanged($id, 'MEQ1172093');   // Wechsel von Hand eintragen
$liste = json_decode(MZB_GetBatteries($id), true);
$hist  = json_decode(MZB_GetHistory($id, ''), true);  // '' = alle Geräte
```

## Firmware-Updates (Meldeprotokoll CCU)

Das Meldeprotokoll CCU prüft alle 6 Stunden (einstellbar, Button *Jetzt prüfen*) die Firmware aller Homematic-Geräte und legt im Ordner Servicemeldungen die Variable `Firmware-Updates` an.

- Installierte Firmware, Status und auf der CCU liegende Firmware kommen per XML-RPC (`listDevices`, Port 2010 HmIP, 2001 BidCos, 2000 Wired).
- Die neueste Firmware je Gerätetyp holt das Modul wie die WebUI der CCU einmal täglich vom eQ-3-Updateserver (update.homematic.com). So erscheinen Updates auch, bevor du sie auf die CCU geladen hast: Status *auf CCU herunterladen* (rot) bzw. *liegt auf der CCU* (orange), *wird übertragen*, *bereit zur Installation*, *aktuell*.
- OpenCCU / RaspberryMatic: installierte Version über ReGa (Port 8181), neueste Version einmal täglich aus den OpenCCU-Releases auf GitHub.
- Jedes neue Update erscheint einmal als Hinweis (Thema Wartung) im CCU-Protokoll.

## Systemprüfung IP-Symcon

Vierte Instanz **Systemprüfung** (Präfix `MZY_`). Sie prüft alle 5 Minuten (einstellbar) den Objektbaum und legt im Ordner Servicemeldungen die Variable `Systemprüfung` an.

| Art | Was gefunden wird | Schweregrad |
|---|---|---|
| Instanz | Fehlerzustand (Status ab 200, mit Statustext des Moduls), Modul nicht mehr installiert, optional deaktivierte Instanzen | Fehler |
| Skript | Syntaxfehler, Skriptdatei fehlt | Fehler |
| Ereignis | Auslöser-Variable, Ziel der Aktion oder Variable einer Bedingung gelöscht | Warnung |
| Link | Ziel gelöscht | Warnung |
| Variable | eigenes Profil existiert nicht, Aktionsskript gelöscht | Hinweis |
| Medium | Datei fehlt | Hinweis |

Die Liste ist sortierbar und zeigt Seit, Schweregrad, Art, ID, Objekt, Ort und Problem. Repariertes verschwindet bei der nächsten Prüfung von selbst. Mit *Ignorieren* wird ein Objekt nicht mehr gemeldet; in der Konfiguration (oder mit *Ignorierte wieder prüfen*) lässt sich das zurücknehmen. Optional schreibt die Instanz neue Funde zusätzlich ins Meldeprotokoll IP-Symcon (Thema System).

### Updates IP-Symcon

Die Systemprüfung legt zusätzlich die Liste `Updates IP-Symcon` im Ordner Servicemeldungen an (alle 6 Stunden, einstellbar). Sie zeigt nur die Software IP-Symcon selbst; Modul-Updates gibt es im Module Store.

- **IP-Symcon:** Installierte Version und das Update im eingestellten Kanal (Symcon-Befehl `IPS_GetAvailableUpdates`). In der Konfiguration wählst du, welcher Kanal gemeldet wird (wie in Symcon eingestellt, Stable, Beta oder Testing). Andere Kanäle zeigt die Liste zur Info, soweit der Updateserver sie herausgibt.
- Neue Updates erscheinen einmal als Hinweis im Meldeprotokoll IP-Symcon.

```php
MZY_Check($id);                                   // sofort prüfen
MZY_CheckUpdates($id);                            // Updates sofort prüfen
$funde = json_decode(MZY_GetFindings($id), true); // aktuelle Funde
MZY_Ignore($id, 12345);  MZY_Unignore($id, 12345);
```

## Funkqualität

Eigene Instanz **Funkqualitaet** (Präfix `MZR_`), Liste `Funkqualität Homematic` im Ordner Servicemeldungen.

- Empfang je Gerät in beide Richtungen: *Empfang Gerät ↓* (RSSI_DEVICE, wie gut das Gerät die CCU hört) und *Empfang CCU ↑* (RSSI_PEER, wie gut die CCU das Gerät hört). Die Pfeile sind dieselben wie in der Geräteliste der CCU. Näher an 0 ist besser.
- Quelle (ab 1.25): BidCos-Geräte live per XML-RPC `rssiInfo` (Port 2001), wie in der CCU-Oberfläche. HmIP-Geräte über ReGa (Port 8181). Sind beide nicht lesbar, gelten die RSSI-Variablen in Symcon. *Wert vom* ist bei `rssiInfo` der Zeitpunkt des Abrufs, sonst der Zeitpunkt der letzten Übertragung an die CCU (blass, wenn älter als ein Tag).
- Abruf alle 15 Minuten (einstellbar, mindestens 5), sofort mit *Jetzt aktualisieren*. Die Batterieliste zeigt dieselben Werte in der Spalte *Empfang*.
- Funkzugang (ab 1.28): zeigt je BidCos-Gerät, ob es am *Standard (CCU)*, also am Funkmodul der CCU, oder an einem *LAN-Gateway* hängt. Das ist die in der CCU eingestellte Zuordnung (XML-RPC `listDevices`, Feld `INTERFACE`). Darf ein Gerät selbst wechseln, steht *wechselt automatisch* dabei, den momentanen Zugang meldet die CCU dann nicht. Der Empfang gilt für den zugeordneten Zugang; hat die CCU dafür keinen Wert, für den mit dem besten Empfang (*Empfang von anderem Zugang*). HmIP-Geräte haben keine solche Zuordnung („–“). Die Gateway-Namen kommen aus `rfd.conf` der CCU (nur Name und Seriennummer, nicht der Schlüssel), sonst steht die Seriennummer da.
- Farben und Einstufung (ab 1.27): grün = gut, gelb = mäßig (schlechter als −80 dBm), rot = schlecht (schlechter als −100 dBm). Die CCU hat keine festen Stufen, sie blendet von Grün (−20) über Gelb (−100) nach Rot (−120) über. Die Grenzen sind einstellbar und gelten auch für Zähler, Tagesbericht und den Hinweis im Meldeprotokoll. BidCos-Geräte liefern nicht immer beide Werte (dann „–“).
- Duty Cycle der CCU (BidCos per XML-RPC, HmIP per DUTY_CYCLE_LEVEL) und der LAN-Gateways.
- Schalter (Konfiguration und Visu „Anzeige: …“): Geräte ohne Empfangswert („kein Wert“) und Geräte ohne Symcon-Objekt (ohne ID, z. B. virtuelle Kanäle INT…, HMIP-RCV-50) ein- oder ausblenden. Standard: ausgeblendet. Zähler und Tagesbericht zählen dieselben Geräte wie die Liste.
- Ist ein Gerät mehrere Prüfungen hintereinander schlecht, kommt ein Hinweis ins Meldeprotokoll CCU (abschaltbar).
- `MZR_Update($id)`, `MZR_GetQuality($id)`, `MZR_StartAirtime($id)`, `MZR_StopAirtime($id)`, `MZR_SaveSite($id, 'A')`, `MZR_ExportCompare($id)`.

### Sendezeit je Gerät (ab 1.29)

Die CCU nennt den Duty Cycle nur je Funkmodul oder Gateway, nicht je Gerät. Der Schalter *Sendezeit messen* (oder der Knopf in der Instanz) wertet deshalb das Protokoll der CCU aus:

- Für die Dauer der Messung (Standard 1 Stunde, einstellbar bis 24) stellt das Modul den BidCos-Dienst der CCU auf die Protokollstufe DEBUG und liest jede Minute `/var/log/messages`. Danach stellt es die vorherige Stufe wieder ein, auch nach einem Neustart von Symcon. Wird die Instanz während einer Messung gelöscht, bleibt die Stufe bis zum Neustart der CCU auf DEBUG.
- Die Liste *Sendezeit je Gerät (Duty Cycle)* zeigt je Gerät die Befehle des Funkzugangs, wie viele davon einen Weckruf (Burst) brauchten, wie viele ohne Antwort blieben und wie viele Telegramme quittiert wurden.
- Die Sendezeit ist eine Schätzung: Befehl 20 ms, Weckruf zusätzlich 360 ms, ohne Antwort dreifach, Quittung 17 ms (mit AES 37 ms). Zum Vergleich steht der echte Duty Cycle der CCU darüber.
- Nur BidCos. HmIP-Geräte laufen über einen anderen Dienst der CCU.

### Standortvergleich (ab 1.30)

Die Liste *Standortvergleich Empfang* vergleicht zwei Standorte, zum Beispiel eines LAN-Gateways oder der CCU.

- *Standort A speichern*, umstellen, warten, *Standort B speichern*. Beim Speichern wird der Empfang neu gelesen. Nach dem Umstellen liefert die CCU den alten Wert, bis das Gerät wieder sendet, deshalb am besten einen Tag warten.
- Oben steht der bessere Standort, darunter die Zahlen je Standort und je Funkzugang, dann alle Geräte mit Differenz. Zuerst zählt, wo weniger Geräte im roten Bereich sind, bei Gleichstand der Durchschnitt (unter 1 dB: gleich gut).
- Je Gerät zählt die schwächere Richtung. Verglichen werden nur Richtungen, die an beiden Standorten einen Wert haben. Unter 3 dB gilt als gleich.
- HmIP-Geräte ohne neuen Wert seit dem ersten Speichern werden nicht verglichen. BidCos-Werte haben keinen Zeitstempel, dort steht nur ein Hinweis, wenn alle Werte exakt gleich sind.
- *Vergleich als CSV exportieren* lädt die Tabelle für Excel herunter (Semikolon, UTF-8 mit BOM). Der Knopf in der Instanz legt dieselbe Datei auf dem Symcon-Server im Ordner `Meldezentrale` ab.

## Tagesbericht

Eigene Instanz **Tagesbericht** (Präfix `MZT_`). Einmal täglich zur eingestellten Uhrzeit (Standard 8:00):

- Push-Nachricht mit den Zahlen über die gewählte Visualisierung (abschaltbar mit „Tagesbericht per Push senden“).
- Optional E-Mail mit allen Details über eine SMTP-Instanz (Empfänger wie in der SMTP-Instanz oder eigener).
- Inhalt je Abschnitt schaltbar: aktive Störungen, Batterien, Firmware- und Symcon-Updates, Systemprüfung, Funk. Optional nur senden, wenn es etwas gibt.
- Der letzte Bericht steht als Variable `Tagesbericht` im Ordner Servicemeldungen.
- **Eine Quelle pro Zahl:** Jede Instanz legt beim Aktualisieren ihrer Liste genau den angezeigten Stand ab (`Meldezentrale/summary_<ID>_<Teil>.json` im Symcon-Verzeichnis). Der Tagesbericht liest nur diese Stände. Batterie schwach/beobachten kommen also immer aus dem Batteriemonitor, Störungen aus den Meldeprotokollen, Updates aus der Firmware-Liste und „Updates IP-Symcon“, defekte Objekte aus der Systemprüfung, Funk aus der Funkqualität. Hat eine Instanz noch keinen Stand, steht das als Hinweis im Bericht.
- `MZT_Send($id)` sendet sofort, `MZT_Preview($id)` aktualisiert nur die Variable, `MZT_GetReport($id)` liefert den Text.

## Befehle für Skripte

Für IP-Symcon gilt das Präfix `MZS_`, für die CCU `MZC_`.

```php
// Eigene Meldung
MZS_AddMessage($id, 'CUSTOM', 'SECURITY', 'Haustür', 'Tür seit 10 Minuten offen');

// Eigener Zustand, bleibt aktiv bis ClearState
MZS_SetState($id, 'fenster_bad', 'WARNING', 'OTHER', 'Bad', 'Fenster offen bei Regen');
MZS_ClearState($id, 'fenster_bad', 'Fenster geschlossen');

// Abfragen (JSON)
$fehler = json_decode(MZC_GetEntries($id, 'ERROR', '', 50), true);
$aktiv  = json_decode(MZC_GetActive($id), true);

// Quittieren / Aufräumen
MZC_AcknowledgeAll($id);
MZC_DeleteEntry($id, 123);      // einzelne Meldung löschen
MZC_ClearLog($id);              // Protokoll leeren, aktive Störungen bleiben

// Nur CCU
MZC_UpdateServiceMessages($id); // sofort abfragen
MZC_Rescan($id);                // neue Geräte einlesen
```

## Hinweise

- Symcon-Meldungen werden per `IPS_GetSnapshotChanges` gelesen, Standard alle 5 Sekunden. Eigene Meldungen der Meldezentrale werden ignoriert, damit keine Endlosschleife entsteht.
- Neue Homematic-Geräte werden beim Neustart oder über „Geräte neu einlesen“ erkannt.
- Servicemeldungen, die die CCU löscht, werden automatisch als „Behoben“ abgeschlossen.

## Änderungen

### 1.30.1

- Alle Listen haben jetzt eine feste Schrift (Poppins, in jeder Liste enthalten). Bisher galt die Schrift, die die Visualisierung gerade vorgab, sie konnte nach dem Aktualisieren wechseln. Lizenz der Schrift: `libs/font-LICENSE.txt` (SIL OFL 1.1).

### 1.30

- Funkqualität: neue Liste *Standortvergleich Empfang*. Sie speichert den Empfang aller Geräte an Standort A und B, zeigt den besseren Standort und exportiert den Vergleich als CSV für Excel.

### 1.29

- Funkqualität: neue Messung *Sendezeit je Gerät*. Sie zeigt, welche BidCos-Geräte den Duty Cycle der CCU und der LAN-Gateways verursachen.

### 1.28.1

- Funkqualität und Batterieliste: Hat die CCU für eine Richtung gerade keinen Empfangswert (zum Beispiel nach einem Neustart), steht statt „–“ der letzte bekannte Wert blass und mit Datum da. Einstufung, Zähler und Hinweise richten sich weiter nur nach aktuellen Werten.
- Funkqualität: Hinweis über der Liste, wenn der CCU der Wert „Empfang Gerät ↓“ bei mindestens der Hälfte der BidCos-Geräte fehlt.

### 1.28

- Funkqualität: neue Spalte *Funkzugang* (Standard (CCU) oder LAN-Gateway mit Name) für BidCos-Geräte, sortierbar. Die Batterieliste zeigt ihn unter den Empfangswerten.
- Funkqualität: Hören mehrere Zugänge ein Gerät, zählt jetzt der Empfang am zugeordneten Zugang. Bisher zählte immer der beste.
- Duty Cycle: LAN-Gateways erscheinen mit ihrem Namen aus der CCU statt mit der Seriennummer.

### 1.27

- Funkqualität und Batterieliste: Empfangswerte wieder in festen, dezenten Farben. Grün bis −80 dBm, gelb bis −100 dBm, darunter rot (Grenzen einstellbar, gelten für beide Listen).

### 1.26

- Funkqualität und Batterieliste: Empfangswerte haben dieselben Farben wie in der Geräteliste der CCU.
- Funkqualität: „schlecht“ gilt jetzt erst unter −100 dBm (vorher −90). Das gilt nach dem Update auch in bestehenden Instanzen, eine eigene Einstellung dieser Grenze bitte neu eintragen.

### 1.25

- Funkqualität: Empfangswerte von BidCos-Geräten waren veraltet. Die CCU überträgt geänderte RSSI-Werte nicht in ihre gespeicherten Datenpunkte. Das Modul liest sie jetzt direkt (`rssiInfo`), wie die Geräteliste der CCU.
- Funkqualität: Pfeile ↓ (Gerät hört CCU) und ↑ (CCU hört Gerät) wie in der CCU. Die Spalte *Letzte Meldung* heißt jetzt *Wert vom*, sie zeigte nur das Alter des RSSI-Datenpunkts.
- Batterieliste: neue Spalte *Empfang* mit beiden Werten (braucht die Instanz Funkqualität).

### 1.24

- Batteriemonitor: Die automatische Wechsel-Erkennung (LOWBAT, Spannungssprung) ist komplett entfernt, samt ihren Einstellungen. Wechsel entstehen nur noch über den Button *Gewechselt*. Vorhandene Einträge in der Historie bleiben unverändert.
- Batteriemonitor: Die Liste *LOWBAT-Schwelle von Hand eintragen* ist entfernt. Die Spalte *LOWBAT ab* zeigt nur noch die Schwelle, die das Gerät selbst meldet.

### 1.23

- Batteriemonitor: „beobachten“ richtet sich nach der LOWBAT-Schwelle des Geräts und kommt erst ab 0,2 V darüber (einstellbar). Bisher galt fest „unter 1,26 V je Zelle“, also schon unter 2,52 V bei zwei Batterien.
- Balken und Restlaufzeit rechnen ebenfalls mit der Schwelle des Geräts. Von Hand eingetragene Schwellen gelten dafür auch.

### 1.22

- Batterieliste: neue Spalte *LOWBAT ab* neben der Spannung. Das ist die im Gerät eingestellte Schwelle „Batterie leer“ (`LOW_BAT_LIMIT`), einmal täglich per XML-RPC von der CCU gelesen (Port 2001 BidCos, 2010 HmIP). Geräte ohne diese Einstellung zeigen „–“. Dort lässt sich in der Konfiguration unter *LOWBAT-Schwelle von Hand eintragen* ein Wert hinterlegen (nur Anzeige).

### 1.21

- Batteriemonitor: Je Gerät wird innerhalb von 24 Stunden nur ein Wechsel per Button eingetragen, weitere Klicks werden ignoriert. Statt des Buttons steht dort so lange „✓ (Datum, Uhrzeit) eingetragen“. Nach dem Löschen des Eintrags in der Historie ist der Button sofort wieder da.

### 1.20

- Batteriemonitor: Batteriewechsel werden nur noch über den Button *Gewechselt* eingetragen (neuer Schalter, Standard ein). Die Automatik lässt sich dort wieder einschalten.

### 1.19

- Batteriemonitor: Schwankt LOWBAT bei einer schwachen Batterie zwischen „schwach“ und „OK“, entsteht kein falscher Batteriewechsel mehr.
- Batteriemonitor: Kurze Spannungseinbrüche und ungültige Messwerte (0 V) lösen keinen Wechsel mehr aus.
- Falsche Einträge früherer Versionen (mehrere „LOWBAT behoben“ desselben Geräts innerhalb von 30 Tagen) werden beim ersten Start einmalig entfernt. Vorher wird die Datei als `<InstanzID>….vor-1.19.bak` im Ordner `Meldezentrale` gesichert.
