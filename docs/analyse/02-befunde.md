# Befunde: Bugs und Sicherheit

Getestet auf einer frischen Installation von `DEV@b30287e` per `installer.sh` (Ubuntu 24.04, PHP 8.3, PostgreSQL 16, Lighttpd 1.4.74).

Legende:
- **Getestet**: in der laufenden Instanz reproduziert
- **Code**: aus dem Quellcode abgeleitet, nicht praktisch reproduziert

Schweregrade:
- **Kritisch**: blockiert Kernnutzung oder erlaubt unberechtigte Änderungen
- **Hoch**: falsche Daten oder deutliche Sicherheitsschwäche
- **Mittel**: eingeschränkte Funktion
- **Niedrig**: kosmetisch oder Hinweis

---

## Sicherheit

### S-01 · Kritisch · Getestet — CLI-Endpoint ohne Rechteprüfung
`POST /api/cli/record_link` prüft nur, ob ein Benutzer angemeldet ist (`requireAuthenticatedSession`), nicht seine Rechte (`checkAccessRights`).

Reproduktion:
1. Benutzer `eve` mit Rolle `user` anlegen (API-Recht `0`).
2. `GET /api/device` liefert `403`.
3. `POST /api/cli/record_link` liefert `200 {"ok":true,…}`: Verbindung angelegt, bestehende Konflikte gelöscht.

Folge: Jeder Account kann die Verkabelungsdokumentation überschreiben. In Kombination mit S-02 gilt das bei konfiguriertem Mailserver für jeden, der sich registrieren kann.
Betroffen: `api/index.php` (Route `cli/record_link`), `api/cli_record_link.php`.

### S-02 · Hoch · Getestet — Selbstregistrierung nach dem Setup offen
Der Installer schreibt `PORTFLOW_REGISTER=FALSE`. Nach dem Web-Setup steht in der `.env` `PORTFLOW_REGISTER=TRUE`, und die Login-Seite zeigt „register instead“.
Neue Accounts bekommen die Rolle `user`. Die Aktivierung läuft per Mail. Sobald ein Mailserver konfiguriert ist, kann sich jeder mit Netzzugriff einen Account anlegen.
Betroffen: `setup.php` (Schritt 3 / `createEnvFile`).

### S-03 · Hoch · Getestet — `.env` nach Web-Setup world-readable
Der Installer setzt `.env` auf `0640`. Das Web-Setup schreibt die Datei neu mit `0644`, der eigene Security-Check meldet das als „KRITISCH“.
Die Datei enthält DB-Passwort, Mail-Passwort, LDAP-Bind-Passwort und das `AUTOMATION_SECRET`, mit dem die Switch-Zugangsdaten unter `data/automation/settings.json` verschlüsselt sind.

### S-04 · Mittel · Getestet — Interne Dateien per Web erreichbar
Ergebnisse unter Lighttpd (Installer-Konfiguration):

| Pfad | Status |
|---|---|
| `/cli/scripts/schema_smoke.php` | 500 (wird als PHP **ausgeführt**) |
| `/includes/core/db_tables.json` | 200 (vollständiges Schema) |
| `/includes/core/automation.json` | 200 |
| `/AI_GUIDE.md`, `/cli/README.md`, `/Mockup.html` | 200 |
| `/.env`, `/.git/config`, `/data/` | 403 (korrekt gesperrt) |

Ursache: Das ganze Repo ist Document-Root. Wartungsskripte und interne Dateien gehören nicht in den Webroot.

### S-05 · Mittel · Code + Getestet — First-Run-Race
Solange `PORTFLOW_FIRST_RUN=true` gilt, wird der **erste** Benutzer, der sich registriert, Admin. Zwischen Installer-Ende und Web-Setup kann das jeder mit Netzzugriff sein.

### S-06 · Mittel · Code — Rechte pro Tabelle faktisch wirkungslos
`getAccessRights()` lädt alle `access`-Zeilen `api/%` einer Rolle, wertet aber nur die **erste** Zeile aus. Damit sind feingranulare Rechte (`api/device` lesen, `api/connection` schreiben) nicht verlässlich.
Dazu kommt: Das Rechtemodell kennt keinen Kunden- bzw. Mandantenbezug.

### S-07 · Mittel · Getestet — Eingaben werden HTML-escaped gespeichert
`handleTableRequest()` wendet `strip_tags()` und `htmlspecialchars()` auf alle Eingaben an, *bevor* sie gespeichert werden.
Test: Caption `Rack A&B <Test>` wird gespeichert als `Rack A&amp;B `.
Folgen:
- Daten werden verfälscht.
- Doppel-Escaping in anderen Ausgabekanälen (CSV, CLI, API-Clients).
- Scheinsicherheit: Escaping gehört in die Ausgabe, nicht in die Speicherung.

### S-08 · Niedrig · Code — Secrets in der Prozessliste
SNMP-Community bzw. v3-Passphrasen werden als Kommandozeilenargumente an `snmpget`/`snmpwalk` übergeben und sind per `ps` sichtbar. SSH nutzt inzwischen korrekt `sshpass -e`.

### S-09 · Niedrig · Code — Webprozess darf eigenen Code ändern
Der Updater führt aus dem Webprozess `git fetch/reset --hard` aus. Dafür braucht `www-data` Schreibrechte auf den gesamten Code. Bei einer Kompromittierung der Web-App ist damit auch der Code kompromittierbar.

---

## Funktion

### B-01 · Kritisch · Getestet — Installer bricht bei jeder Neuinstallation ab
In `installer.sh`, `configure_lighttpd()`, steht im unquoted Heredoc `$HTTP["url"]`. Unter `set -u` endet das mit `HTTP: unbound variable` und Abbruch in Schritt 5/12.
Fix: `\$HTTP` escapen oder ein gequotetes Heredoc (`<<'EOF'`) mit gezielter Variablenersetzung für den Socket nutzen.
Hinweis: Die README verweist auf den Installer von `main` (99 Zeilen, ältere Version).

### B-02 · Hoch · Getestet — Keine Transaktionen, Fehler hinterlassen Teil-Datensätze
`record_link` mit neuer Dose `1.4/G.18` und unbekanntem Switch-Port `99` liefert `404 Switch port could not be resolved`. Die Dose `1.4/G.17-18` samt Ports ist danach **trotzdem angelegt**.
Ebenso:
- Konfliktverbindungen werden gelöscht, *bevor* die neue Verbindung erfolgreich angelegt ist.
- Die generische UI legt erst `metadata` an, dann die Entität. Schlägt der zweite POST fehl, bleiben verwaiste Metadaten (siehe Issue #55 „verwaiste Einträge“).

### B-03 · Kritisch · Getestet — Erster Admin ohne Mailserver ausgesperrt
Auch der allererste Account (Admin) braucht eine E-Mail-Aktivierung. Ohne erreichbaren Mailserver scheitert der Versand („Account successfully created. An error occured while sending an activation code“), und der Login schlägt dauerhaft fehl.
Workaround im Test: `UPDATE users SET activation_code='activated'` per SQL.

### B-04 · Mittel · Getestet — Installer im Non-Interactive-Modus scheitert am Standardpfad
Das vom Installer installierte Paket `lighttpd` legt `/var/www/html/index.lighttpd.html` an. Damit ist der Standard-Zielordner nie leer. `--non-interactive` bricht ab mit „Zielverzeichnis ist nicht leer“.

### B-05 · Kritisch · Getestet — Lighttpd-Rewrite verwirft den Query-String
Regel des Installers: `"^/api(?:/.*)?$" => "/api/index.php"`. Lighttpd hängt den Query-String dabei nicht an.

| Aufruf | Erwartet | Ergebnis |
|---|---|---|
| `/api/device_details?search=PP-A` | 1 Treffer | 5 (Suche ignoriert) |
| `/api/?table=device_details&…` | JSON | leere Antwort (`Content-Length: 0`) |
| `/api/index.php?table=…` | JSON | ok |

Auswirkung in der UI (per Playwright bestätigt): Die ITAM-Suche nach „PP-A“ zeigt weiter alle Geräte. Filter, Paging und Sortierung greifen nicht.
Alle UI-Aufrufe der Form `/api/?table=…` bekommen leere Antworten. Das betrifft Journal, Lifecycle, Metadaten-Updates und -Löschungen (`itam.php`, rund 10 Stellen).
Fix: `"/api/index.php${qsa}"`. In der Testinstanz damit verifiziert. Apache mit `.htaccess` ist vermutlich nicht betroffen, das ist aber nicht getestet.

### B-06 · Kritisch · Getestet — Drift- und Stale-Report immer leer
`reports.php` nutzt an 5 Stellen `d.metadata->>'caption'`. `metadata` ist aber eine **UUID**-Spalte und kein JSON. PostgreSQL antwortet mit `operator does not exist: uuid ->> unknown`.
Die Exception wird gefangen, die Seite zeigt „No SNMP data available yet“, und der Fehler landet nur als **INFO** im Log.
Gegenprobe: Die View `device_port_drift` enthält nach dem Scan korrekt 3× `speed-mismatch` sowie `missing-scan-state`-Einträge.
Damit funktioniert auch die Behebung aus dem Report heraus (`corrective_enqueue`, `accept_*_expected`) nicht (siehe Issue #62).

### B-07 · Hoch · Getestet — `--force` ist wirkungslos, Konflikte werden immer überschrieben
Der Server setzt `force` standardmäßig auf `true`, wenn das Feld fehlt. Das CLI sendet `force` nur bei `--force`.
Test: Dose `1.4/G.16` war mit Switch `Port 2` verbunden. Neue Erfassung mit `Port 3` **ohne** `--force` ergab „switch replaced“, und die alte Verbindung ist gelöscht.
Das kann gewollt sein („CLI-Daten sind autoritativ“). Dann ist aber das Flag irreführend, und ein Schutz gegen Fehl-Scans fehlt (z. B. Rückfrage oder Dry-Run mit Diff).

### B-08 · Hoch · Getestet — Anhänge nicht abrufbar
Ein Upload nach `/api/upload` funktioniert und liefert eine `file_url` unter `/data/attachments/…`. Ein `GET` darauf liefert **403**, weil der Installer `/data` komplett sperrt (was für den Rest von `data/` richtig ist).
Anhänge brauchen einen authentifizierten Download-Endpoint.

### B-09 · Hoch · Getestet — CLI liest als System-Namen die System-Beschreibung
Test-Frame: SysName `SW-CORE-01`, SysDesc `USW-Pro-24-PoE, 7.1.66`. Das CLI zeigt und überträgt `sys_name = "USW-Pro-24-PoE, 7.1.66"`.
Ursache: `lldp.py` liest bei `LLDPDUSystemName` das Attribut `description`. Scapy löst unbekannte Attribute über den Payload auf und liefert damit das Feld der *folgenden* SystemDescription-TLV.
Der Switch wurde nur über den Chassis-MAC-Fallback gefunden. Ohne gepflegte MAC am Switch scheitert die Zuordnung.
Fix: `layer.system_name` statt `layer.description` lesen bzw. Felder TLV-spezifisch auslesen.

### B-20 · Hoch · Code — Raum-Auflösung global, ohne Typ- und Kundenbezug
`cli_find_room()` sucht `location` per `LOWER(caption) = :room LIMIT 1`, über **alle** Locations (auch Racks und Gebäude) und **alle** Kunden.
Gibt es „1.04“ bei zwei Kunden, landet die Erfassung beim zufällig zuerst gefundenen Datensatz. Die nachgelagerte Gebäudefilterung von Patchpanel und Switch orientiert sich dann am falschen Gebäude.
Das ist der konkrete Blocker für den Einsatz bei mehreren Kundenumgebungen.

### B-10 · Mittel · Getestet — CLI-Absturz ohne libpcap
Unter Linux ohne `libpcap` endet `pfcli record` mit einem Python-Traceback (`Cannot set filter: libpcap is not available`). Die README nennt diese Abhängigkeit nicht, eine verständliche Fehlermeldung fehlt.

### B-11 · Mittel · Code + Getestet — MAC des Endgeräts nicht erfassbar
Der Server verarbeitet `expected_device.mac`, das CLI hat aber keine Option dafür (`--expected-mac` führt zu „unrecognized arguments“). Die README im hochgeladenen ZIP-Stand dokumentiert `--expected-mac`.

### B-12 · Mittel · Getestet — Portview zeigt Teilketten unvollständig
Verbindungen Switch ↔ Patchpanel ohne Dose (z. B. `Port 1` ↔ `1.4/G.15`) erscheinen in der Portview nur mit dem Switch-Port, die Spalte „PP Port“ bleibt leer.
`PortviewChains::build()` baut Ketten nur ausgehend von Patchpanel ↔ Dose.

### B-13 · Mittel · Getestet — „Alles laden“ statt serverseitiger Abfragen
Beim Öffnen von ITAM lädt die UI `metadata` (limit 20.000), `device`, `location` und `device_port` (limit 50.000) komplett.
`portview_chains` lädt die gesamte View und baut die Ketten in einer O(n²)-Schleife. Bei mehreren Kundenumgebungen skaliert das nicht.

### B-14 · Mittel · Code — Setup verändert Passwörter
`setup.php` filtert DB-, Mail- und LDAP-Passwörter mit `FILTER_SANITIZE_SPECIAL_CHARS`. Passwörter mit `& < > " '` werden verfälscht in die `.env` geschrieben.

### B-15 · Mittel · Getestet — Automation out-of-the-box nicht lauffähig
Der Installer installiert weder `openssh-client` noch `sshpass`. SSH-Test, Automation und Huawei-Modul funktionieren nach der Installation nicht.

### B-16 · Niedrig · Getestet — Anzeige von Codes statt Labels
- ITAM-Geräteliste: Status `0` (Active) wird als `--` angezeigt.
- Location-Details: Typ `6` statt „Room“.

### B-17 · Niedrig · Getestet — Gemischte Sprachen
Bei Sprache „English“ sind Teile von Reports, Changelog und Updater-Meldungen deutsch (siehe Issue #11).

### B-18 · Niedrig · Getestet — SQL-Fehler werden als INFO geloggt
`DatabaseAdapter::db_query()` loggt `error during query execution` mit Level INFO. Echte Fehler wie in B-06 fallen dadurch nicht auf (siehe Issue #15).

### B-19 · Niedrig · Code — Feste Kabeltypen im CLI-Pfad
`record_link` legt alle Verbindungen als `Cat 6a` an, ohne `cable_name`. Der Kabeltyp lässt sich nicht pro Kunde bzw. Standort vorgeben.
