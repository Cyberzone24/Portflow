# Portflow

Netzwerkdokumentation für Cyberzone: Kunden, Standorte, Switches, Ports, Patchfelder, VLANs.
Daten kommen per UniFi-API, SNMP und dem LLDP-CLI. Kunden, Verträge und Inventar werden mit Cybertools abgeglichen.

> **Branch `rewrite`**: Neuaufbau auf dem Stack von Cybertools. Offene Punkte stehen als Issues mit dem Label `rewrite`.
> Analyse des alten Stands, Konzept und Planung stehen in [`docs/analyse/`](docs/analyse/).

## Stand

| Bereich | Inhalt |
|---|---|
| Grundgerüst | Laravel 12, PHP 8.4, nwidart-Module, PostgreSQL, Vue 3 + Vite + Tailwind 4 + Pinia, Docker (FrankenPHP: web, queue, scheduler, db), CI |
| Anmeldung | FreeIPA per LdapRecord (gleiche Konten wie Cybertools), FreeIPA-Gruppen → Rollen, lokales Notfall-Admin-Konto, API-Tokens (`read`/`write`) |
| Rechte | Rollen Administrator, Techniker, Leser sowie eigene Rollen. Kundenzugriff je Benutzer einschränkbar. Verwaltung in der Oberfläche. Alle Änderungen landen im Aktivitätsprotokoll. |
| Konto | Design hell/dunkel/System, Zeitzone, Sprache (Deutsch/Englisch), Spaltenauswahl je Tabelle, Expertenmodus, Passwort lokaler Konten, Benachrichtigungen |
| Kunden und Standorte | Kunden kommen aus Cybertools, sonst lokal. Mehrere Standorte je Kunde, der Hauptstandort wird aus der Kundenanschrift angelegt. |
| Cybertools | Abgleich alle 15 min: Kunden, Verträge (→ Leistungsmerkmale), Inventar mit MACs. Doku-Link je Kunde wird in Cybertools gesetzt. |
| Netzwerk | Gebäude/Etagen/Räume/Racks, Geräte mit Ports (Patchpanel/Switch in einem Schritt), Verbindungen, Dose erfassen (`record_link`), Kabelverfolgung, Topologie als Raster-Grafik, Portview, Soll/Ist-Abweichungen (Drift), Journal, Suche (auch Client-MAC) |
| UniFi | Konsolen je Kunde (lokal oder Cloud Connector), lesender Abgleich alle 30 min (Geräte, Ports, VLANs, LLDP, Clients, Netze, WLANs), Spike-Befehl `unifi:probe` |
| Netze | VLANs, IP-Bereiche und WLANs (SSID, Absicherung, Gast/Isolation) je Kunde, aus UniFi oder von Hand |
| Sicherheit | Konfigurationsprüfung: versioniertes Regelwerk über die Doku und Scan-Ergebnisse, Befunde mit Schweregrad, Akzeptieren mit Begründung und Ablaufdatum, Regeln je Kunde abschaltbar |
| Sensoren und Scans | Sensor beim Kunden oder lokal (nur ausgehendes HTTPS, Enrollment-Token, sperrbar), Job-Warteschlange mit Long-Polling, Discovery-Scan (nmap) mit Vertragsmerkmal `network_scan`, Schwachstellen-Scan (Versionen → CVEs aus der NVD, Nuclei auf Web-Diensten) mit `vulnerability_scan`, Scan-Richtlinie je Standort (Ausschlüsse, Zeitfenster, Rate) |
| SNMP | Switches ohne UniFi (z. B. Huawei) per SNMP v2c/v3 über den Sensor: Interfaces, VLANs, MAC-/ARP-Tabellen, LLDP, PoE, Modell/Seriennummer, Stacks |
| Berichte | Ungenutzte Ports, Clients je Port, LLDP-Topologie gegen die Kabeldoku, unbekannte Interfaces, Lauf-Historie aller Sensor-Jobs |
| Gerätevorlagen | Vorlagen für alle Kunden (aus einem Gerät oder neu), Standardports je Gerätetyp (z. B. Dose 2× RJ45, PDU mit C20-Eingang und C13-Abgängen), Verbindungsvorschläge mit freien Ports in Rack/Raum/Etage |
| 3D | Raum oder Rack in 3D (Three.js): Racks mit Lage, Maßen und Drehung, Geräte mit Namen, Kabel nach Medium (Kupfer, Glas, Strom; geplante durchscheinend, Ist ≠ Soll markiert), Färbung nach Typ, Gewicht/Traglast oder Phase, Leistung je Rack und Phase, Last je USV/PDU, Kamera-Presets |
| Ansichten | 2D-Rack mit HE-Belegung, Gewicht und Traglast (unter *Orte* und beim Einbauen: freie HE anklicken, Konflikte vor dem Speichern sichtbar), Frontansicht der Ports je Gerät mit Färbung nach Status, VLAN oder Kabel, Stacks zweireihig nach Einheit |
| Anhänge | Fotos und Dokumente an Geräten und Orten: Upload per Auswahl, Ziehen oder Handykamera, Bildvorschau mit Betrachter, Download nur mit Rechten am Objekt |
| Import/Export | Orte, VLANs, IP-Bereiche, WLANs, Geräte, Ports und Verbindungen je Kunde als CSV (je Bereich) oder JSON (gesamt); Import mit Vorschau, Fehlern je Zeile und alles-oder-nichts |
| Datenübernahme | `portflow:import-legacy` übernimmt Bestandsdaten aus der alten Portflow-Datenbank (DEV/main) |
| Automation | Konfigurationsänderungen per SSH über den Sensor: Vorlagen je Geräteprofil (Huawei mit/ohne Commit, Cisco IOS), Vorschau, Warteschlange, Fehlerstrategien mit Rückbau, Host-Key-Prüfung; Rollouts über mehrere Switches; Konfigurationssicherung mit Versionen und Diff |
| Benachrichtigungen | Mail, Telegram und Eingang in der Oberfläche; Stufe und Kundenauswahl je Benutzer; Befunde, Abweichungen, verwaiste Ports, Abgleich- und Sensorfehler, Fehlversuche am eigenen Konto, Tageszusammenfassung |

| API | REST unter `/api/v1` (Sitzung oder Token), Sensor-API unter `/api/sensor/v1`, OpenAPI-3.1-Beschreibung aus dem Code (Scramble) mit Referenz in der Oberfläche |

Noch offen: siehe Issues mit dem Label `rewrite`.

## Module

```
Modules/
  UserManagement   Anmeldung (FreeIPA/lokal), Rollen, Benutzer, API-Tokens
  Customers        Kunden, Standorte, Zuordnung Benutzer ↔ Kunde
  Cybertools       Token-API-Client, Abgleich, Doku-Links
  Network          Orte, Geräte, Ports, Verbindungen, VLANs/IP-Bereiche, record_link, Trace, Portview, Drift, Journal
  Unifi            Konsolen, API-Client, Abgleich, Probe (Spike)
  Security         Prüfregeln, Befunde, Prüfläufe
  Sensors          Sensoren, Enrollment, Jobs, Scan-Richtlinien, Discovery-Ergebnisse
  Snmp             SNMP-Zugänge, Abfrage über den Sensor, Abgleich in Ist-Daten
  Automation       SSH-Zugänge, Vorlagen, Änderungswarteschlange, Ausführung über den Sensor
  Notifications    Benachrichtigungen (Mail, Telegram, Oberfläche), Überwachung, Tageszusammenfassung
sensor/            Python-Sensor (Docker-Abbild mit nmap)
cli/               LLDP-Erfassung vor Ort (pfcli)
```

Jedes Modul bringt Migrationen, Routen (`/api/v1/…`), Konfiguration und Tests mit. Die Basis dafür ist `App\Support\ModuleServiceProvider`.

## Entwicklung

Voraussetzungen: PHP 8.4 (pdo_pgsql, intl, ldap, zip, bcmath), Composer, Node 22, PostgreSQL 17 (für Tests reicht SQLite).

```bash
composer setup                               # .env, Schlüssel, Migrationen, npm install
php artisan portflow:create-admin admin      # lokales Konto (ohne FreeIPA), Passwort wird abgefragt
composer dev                                 # API :8000, Queue, Vite :5173
```

Das Frontend liegt in `frontend/`. Vite leitet `/api`, `/sanctum`, `/login-spa` und `/logout-spa` an `PORTFLOW_BACKEND` weiter (Standard: `http://localhost:8000`).

```bash
php artisan test                             # alle Tests (SQLite im Speicher)
DB_CONNECTION=pgsql DB_DATABASE=portflow_test php artisan test
vendor/bin/pint                              # Code-Stil
```

Oberfläche:

- **Expertenmodus** (Konto → Darstellung, je Benutzer):
  - Gerät und Port zeigen „Technische Details“: IDs zum Kopieren (für API und CLI), Quelle, externe ID (ifIndex/UniFi), Zeitstempel und die Rohdaten der API als JSON.
  - Das Journal zeigt Vorgang, Objekt-ID und gespeicherte Daten.
  - Die Geräteliste bietet zusätzlich die Spalten ID, Externe ID und Geändert an.
- **Symbol-Knöpfe**: Jeder Knopf oder Link, der nur ein Symbol zeigt, braucht `title` (Tooltip) und `aria-label` (Screenreader). `npm run check:labels` in `frontend/` prüft das, die CI auch.
- **Abgeschnittener Text** (`truncate`) zeigt den vollen Text als Tooltip, ohne eigenes `:title`.
- **Bewegung**: Ansichtswechsel, Handy-Menü, aufklappende Formulare und Details blenden kurz ein (unter 200 ms). Bei „Bewegung reduzieren“ im Betriebssystem bleibt alles still.

## Betrieb mit Docker

Ein Image für alle Rollen. Migrationen laufen beim Start des Web-Containers (`PORTFLOW_AUTO_MIGRATE=1`).

```bash
mkdir /opt/portflow && cd /opt/portflow
cp <repo>/deploy/docker/compose.yml .
cp <repo>/deploy/docker/instance.env.example .env && chmod 600 .env    # Werte ausfüllen
docker compose up -d
docker compose exec web php artisan portflow:create-admin notfall-admin
```

- Die Instanz lauscht auf `127.0.0.1:8090`, HTTPS übernimmt ein vorgeschalteter Proxy.
- Caddy im Container gibt nur `/api`, `/sanctum`, `/login-spa`, `/logout-spa` und `/up` an PHP weiter. Alles andere ist die SPA, interne Dateien sind nicht abrufbar.
- Image selbst bauen: `docker build --build-arg APP_VERSION=0.1.0 -t ghcr.io/cyberzone24/portflow:0.1.0 .`
- Fertige Abbilder (amd64 und arm64) veröffentlicht die CI nach grünem Durchlauf unter `ghcr.io/cyberzone24/portflow` und `ghcr.io/cyberzone24/portflow-sensor`:
  - Push auf `main` → Tag `edge`
  - Git-Tag `v1.2.3` → Tags `1.2.3`, `1.2` und `latest` (Vorabversionen wie `v1.3.0-rc1` ohne `latest`)
  - Arbeitszweige und Pull Requests veröffentlichen nichts.
  - In der `.env` der Instanz wählt `PORTFLOW_TAG` die Version.

### Aufbewahrung und Aufräumen

`portflow:cleanup` läuft täglich um 03:50 (Scheduler-Container) und löscht Verlauf und Protokolle nach Ablauf der Frist. Die Dokumentation selbst (Geräte, Ports, Verbindungen, Befunde, Anhänge) wird nie gelöscht. Vorschau: `php artisan portflow:cleanup --dry-run`.

| Bereich | Variable | Standard |
|---|---|---|
| Änderungsjournal | `RETENTION_JOURNAL_DAYS` | 730 |
| Aktivitätsprotokoll (Benutzer, Rollen, Anmeldungen) | `RETENTION_ACTIVITY_DAYS` | 365 |
| Gelesene Benachrichtigungen | `RETENTION_NOTIFICATIONS_DAYS` | 90 |
| Abgeschlossene Sensor-Jobs mit Ergebnis | `RETENTION_SENSOR_JOBS_DAYS` | 90 |
| Abgeschlossene Automation-Änderungen | `RETENTION_AUTOMATION_DAYS` | 365 |
| Läufe der Konfigurationsprüfung | `RETENTION_CHECK_RUNS_DAYS` | 180 |
| Nicht mehr gesehene Scan-Hosts und Schwachstellen | `RETENTION_SCAN_RESULTS_DAYS` | 180 |
| Tageswerte der Statistik | `RETENTION_STATS_DAYS` | 730 |

`0` heißt: nie löschen. Clients an Ports (UniFi/SNMP) fallen beim Abgleich nach 90 Tagen ohne Sichtung heraus, verwaiste Anhangsdateien nachts.

## FreeIPA

```dotenv
LDAP_ENABLED=true
LDAP_HOST=ipa.example.local
LDAP_BASE_DN="cn=users,cn=accounts,dc=example,dc=local"
LDAP_USERNAME="uid=portflow,cn=sysaccounts,cn=etc,dc=example,dc=local"
LDAP_PASSWORD=…
PORTFLOW_LDAP_ROLE_GROUPS="portflow-admins:Administrator,portflow-techniker:Techniker"
PORTFLOW_LDAP_DEFAULT_ROLES=Leser
```

- Benutzer werden beim ersten Login angelegt und über `ipaUniqueID` verknüpft.
- Rollen aus zugeordneten Gruppen werden bei jedem Login neu gesetzt. Rollen, die keiner Gruppe zugeordnet sind, pflegt man in Portflow.
- Gesperrte FreeIPA-Konten (`nsaccountlock`) und Konten aus `LDAP_EXCLUDE_USERS` werden deaktiviert.
- `php artisan portflow:ldap-sync` gleicht alle Konten ab.

## Benutzer, Rollen und Zwei-Faktor

Verwaltung unter *Benutzer* (Recht `users.manage`):

- Rollen zuordnen, Konten sperren (API-Tokens werden dabei widerrufen), Kunden zuordnen. Kunden zuordnen ist nur für Rollen ohne `customers.view-all` nötig.
- Die Standardrollen Administrator, Techniker und Leser sind fest; jede Migration setzt ihre Rechte neu. Eigene Rollen stellt man aus den Rechten frei zusammen.
- Name, Mail und Passwort von FreeIPA-Konten pflegt FreeIPA. Für einen FreeIPA-Benutzer lässt sich ein Notfall-Login mit lokalem Passwort freischalten, falls FreeIPA ausfällt.
- Lokale Konten (ohne FreeIPA) legt man in der Oberfläche oder mit `portflow:create-admin` an.

**Zwei-Faktor (#6)**: Portflow hat keinen eigenen zweiten Faktor. OTP richtet man in FreeIPA ein (`ipa user-mod <uid> --user-auth-type=otp`); bei der Anmeldung werden Passwort und Einmalcode direkt hintereinander eingegeben, FreeIPA prüft beides beim LDAP-Bind. Lokale Konten haben keinen zweiten Faktor und sind deshalb nur für den Notfall gedacht: wenige Konten, lange Passwörter (mindestens 12 Zeichen), Fehlversuche werden gedrosselt, protokolliert (fail2ban-taugliche Logzeile) und dem Kontoinhaber gemeldet.

**Zeitzone (#4)**: Die Datenbank speichert in UTC. `PORTFLOW_TIMEZONE` (Standard `Europe/Berlin`) gilt für Mails, Telegram und geplante Aufgaben, z. B. die Tageszusammenfassung. Die Oberfläche zeigt Zeiten in der Zeitzone des Browsers oder der im Konto gewählten.

## Cybertools

In Cybertools unter *Einstellungen → Integrationen → API-Zugänge* einen Zugang „Portflow“ anlegen. Benötigte Rechte: `customers:read`, `contacts:read`, `inventory:read`, `contracts:read`, `documentation-links:write`.

```dotenv
CYBERTOOLS_URL=https://tools.example.de
CYBERTOOLS_TOKEN=…
```

- Der Scheduler gleicht alle 15 Minuten ab (`CYBERTOOLS_SYNC_MINUTES`).
- Manuell: `php artisan cybertools:sync` (oder `--full`) bzw. *Integrationen → Jetzt abgleichen*.
- Delta über `updated_since` = `meta.server_time` des letzten erfolgreichen Laufs. Bei einem Fehler wird der Stand nicht weitergeschoben.
- Gelöschte Kunden werden in Portflow archiviert, nicht gelöscht. Lieferanten werden übersprungen.
- Leistungsmerkmale (`monitoring`, `network_scan`, `vulnerability_scan`, …) werden aus den heute aktiven Verträgen zusammengefasst.

## UniFi-Spike: `unifi:probe`

Ziel: Gegen 2–3 echte Kundenkonsolen herausfinden, welche Daten die offizielle API liefert und wofür der inoffizielle Adapter nötig ist (siehe [`docs/analyse/07`](docs/analyse/07-konzept-unifi-sensoren-sicherheit.md) § 2.1).

```bash
# Lokal (API-Key aus Network → Settings → Control Plane → Integrations)
php artisan unifi:probe --url=https://192.168.1.1 --insecure

# Über den Cloud Connector (Site-Manager-API-Key, Konsolen-ID aus unifi.ui.com)
php artisan unifi:probe --console-id=<ID>

# Selbst gehosteter Controller (ohne /proxy/network)
php artisan unifi:probe --url=https://unifi.example.de:8443 --network-path=

# Gespeicherte Konsole eines Kunden
php artisan unifi:probe <konsolen-uuid>
```

- Der Schlüssel wird abgefragt (verdeckt) oder aus `UNIFI_PROBE_KEY` gelesen. Er landet nicht in der Shell-History.
- Der Bericht liegt unter `storage/app/private/unifi-probe/probe-*.json`. Er enthält Feldpfade und Fähigkeiten (Port-Liste, PoE, VLAN, LLDP, Client-Port, Uplink, Firmware, Netze, WLANs), aber **keine Werte**.
- Mit `--samples` kommen maskierte Beispielwerte dazu (MACs, IPs, Namen gekürzt).
- `--no-legacy` überspringt die inoffizielle API.

## UniFi-Abgleich: `unifi:sync`

Der Abgleich schreibt nur **Ist-Daten**. Soll (Dokumentation) bleibt unangetastet, Abweichungen zeigt die Drift-Ansicht.

```bash
php artisan unifi:sync                  # alle Konsolen mit aktivem Abgleich
php artisan unifi:sync "UDM Zentrale"   # eine Konsole (Name oder ID)
```

- Geräte werden über MAC, Seriennummer oder eindeutigen Namen zugeordnet. Neue Geräte landen ohne Ort im *Eingangskorb* (`GET …/devices?unplaced=1`), mit Journal-Eintrag. Name, Ort und Typ bestehender Geräte ändert der Abgleich nicht.
- Ports: Status, Geschwindigkeit, PoE-Leistung und VLANs (Port-Profil bzw. Override). Neu angelegte Ports übernehmen die VLANs zusätzlich als Soll.
- LLDP-Nachbarn und Uplinks (auch bei Access Points ohne LLDP), Clients als Sichtung *MAC an Port* (Aufbewahrung 90 Tage).
- Netze werden zu VLANs und IP-Bereichen. Eigene Einträge werden nur ergänzt.
- Bevorzugt wird die Controller-API, weil nur sie VLANs, LLDP und Client-Ports liefert. Ist sie nicht nutzbar, reicht die offizielle API für Geräte und Ports; der Status steht dann auf `partial`.
- Mehrere UniFi-Sites: je Site eine Konsole mit `unifi_site` anlegen.
- Intervall über `UNIFI_SYNC_EVERY_MINUTES` (0 = nur manuell), in der Oberfläche bzw. per `POST /api/v1/unifi-consoles/{id}/sync` sofort.

Die Feldzuordnung steht vollständig in `Modules/Unifi/Services/UnifiMapper.php` und wird mit den Probe-Berichten echter Konsolen abgeglichen.

## Konfigurationsprüfung: `security:check`

Regeln laufen über die vorhandene Dokumentation (keine aktiven Zugriffe ins Kundennetz): nachts für alle Kunden (`SECURITY_CHECK_AT`, Standard 02:17), nach jedem UniFi-Abgleich und auf Knopfdruck (Tab *Sicherheit*).

```bash
php artisan security:check          # alle aktiven Kunden
php artisan security:check 10042    # ein Kunde (Kundennummer oder ID)
php artisan security:check --no-cve  # ohne NVD-Abfragen, nur mit zwischengespeicherten CVE-Daten
```

| Regel | Schwere | Prüft |
|---|---|---|
| `wlan.open` | hoch (Gast: niedrig) | WLAN ohne Verschlüsselung |
| `wlan.weak_crypto` | hoch, WEP kritisch | WEP, WPA (v1), TKIP |
| `wlan.guest_isolation` | mittel | Gast-WLAN ohne Client-Isolation bzw. im Firmen-VLAN |
| `network.mgmt_shared` | mittel | Management-IPs der Infrastruktur im selben Netz wie Clients |
| `device.firmware_behind` | mittel | ältere Firmware als andere Geräte desselben Modells (kundenübergreifend) |
| `port.unused_active` | niedrig | Switch-Port eingeschaltet, ohne Link und ohne dokumentierte Verbindung |
| `client.unknown` | niedrig | MAC weder in Portflow noch im Cybertools-Inventar (Gast-VLANs ausgenommen) |
| `scan.insecure_service` | hoch/mittel | Telnet, FTP, TFTP, r-Dienste offen; HTTP-Management an Infrastrukturgeräten |
| `scan.unknown_host` | niedrig | Discovery fand einen Host ohne dokumentiertes Gerät, Client oder Inventareintrag |
| `vuln.cve` | höchste CVE, mit KEV mind. hoch | Softwareversion aus dem Schwachstellen-Scan mit bekannten CVEs (NVD), ein Befund je Dienst, Option `min_severity` (Standard mittel) |
| `vuln.nuclei` | laut Template | Nuclei-Treffer auf einem Web-Dienst, ein Befund je Dienst und Template, Option `min_severity` (Standard niedrig) |

Befunde sind über Kunde, Regel und Fingerprint eindeutig: Ein Befund, der nicht mehr auftritt, wird *behoben*, tritt er wieder auf, ist er wieder *offen*. *Akzeptiert* (Recht `security.manage`) bleibt er bis zum Ablaufdatum. Neue Regeln: Klasse mit `Modules\Security\Checks\Rule` und Eintrag in `security.rules`.

## Sensoren, Discovery und Schwachstellen-Scan

Aktive Scans laufen nie vom Master direkt ins Kundennetz, sondern über einen **Sensor** ([`sensor/`](sensor/README.md)). Der Sensor verbindet sich nur ausgehend per HTTPS mit Portflow, holt Aufträge per Long-Polling und liefert die Ergebnisse.

- **Einrichten**: Kunde → *Scans* → *Sensor einrichten*. Portflow zeigt einmalig ein Enrollment-Token (24 h) und den `docker run`-Befehl. Der Sensor tauscht es gegen ein eigenes Token; Tokens liegen nur als SHA-256 in der Datenbank. *Sperren* wirkt sofort.
- **Lokaler Sensor** des Masters (für Kunden ohne eigenen Sensor, z. B. über VPN erreichbar): `php artisan sensor:local` gibt ein Enrollment-Token aus, Start mit `docker compose --profile sensor up -d` und `SENSOR_ENROLLMENT_TOKEN` in der `.env`.
- **Rechtliches**: Discovery ist nur möglich, wenn der Kunde in Cybertools einen aktiven Vertrag mit dem Merkmal `network_scan` hat. Ziele müssen in dokumentierten IP-Bereichen des Kunden (bzw. des Standorts des Sensors) liegen, höchstens 4096 Adressen je Auftrag. Ausschlüsse, Scan-Fenster und Rate stehen in der Scan-Richtlinie je Kunde bzw. Standort. Jeder Auftrag wird mit Auftraggeber, Zielen, Zeitraum und Ergebnis im Journal protokolliert.
- **Ergebnisse**: Hosts mit MAC, Hersteller und offenen Ports, zugeordnet zu dokumentierten Geräten. Danach läuft die Konfigurationsprüfung (`scan.*`-Regeln).
- **Schwachstellen-Scan** (Merkmal `vulnerability_scan`, Sensor ab dieser Version): Top 1000 Ports mit gründlicher Versionserkennung, höchstens 1024 Adressen je Auftrag. Kann der Sensor Nuclei (im Docker-Abbild enthalten), prüft er die Web-Dienste mit nicht-invasiven Templates. Der Stand des letzten Schwachstellen-Scans gilt je Adresse, bis ein neuer Scan ihn ersetzt; Discovery-Scans ändern ihn nicht.
- **CVE-Abgleich**: Der Master fragt je Softwareversion (CPE aus nmap) die CVE-API der NVD (`services.nvd.nist.gov`) ab und prüft jeden Treffer lokal gegen Version bzw. Versionsbereich; Einträge für „alle Versionen“ ohne Bereich zählen nicht. CVSS 3.1 vor 3.0, 4.0 und 2; CVEs aus dem CISA-Katalog aktiv ausgenutzter Lücken (KEV) sind markiert. Ergebnisse liegen 7 Tage im Cache (kundenübergreifend), die Abfragen laufen im Prüf-Job vor den Regeln. Ohne Schlüssel erlaubt die NVD 5 Anfragen je 30 s; mit `NVD_API_KEY` in der `.env` (kostenlos bei der NVD) zehnmal so viele. Abschalten: `SECURITY_CVE_LOOKUP=false`. Abweichende Herstellernamen (nmap `igor_sysoev:nginx`, NVD `f5:nginx`) stehen in `security.cve.aliases`.
- **Grenzen**: Der Abgleich ist versionsbasiert. Distributionen (Debian, Ubuntu, RHEL …) spielen Korrekturen oft zurück, ohne die Versionsnummer zu ändern; solche Befunde tragen einen Hinweis und sind zu prüfen und ggf. begründet zu akzeptieren. Dienste ohne erkennbare Version werden nicht bewertet.
- Maschinen-API: `POST /api/sensor/v1/enroll`, `POST …/heartbeat`, `POST …/rotate`, `GET …/jobs/next?wait=20`, `POST …/jobs/{id}/result`.

## SNMP

Für Switches ohne UniFi-Controller (z. B. Huawei, Cisco, HPE/Aruba). Die Abfrage läuft wie die Scans über einen **Sensor** (beim Kunden oder der lokale Sensor des Masters); der Master greift nie selbst ins Kundennetz.

- **Einrichten**: Kunde → *Übersicht* → *SNMP* → *Gerät* (Recht `integrations.manage`). Je Gerät v2c (Community) oder v3 (Benutzer, Auth SHA/SHA-2/MD5, Priv AES/DES), Adresse (Standard: Management-IP), Module, Intervall und optional ein fester Sensor. Community und Passwörter liegen verschlüsselt in der Datenbank und werden nie ausgegeben.
- **Ablauf**: Der Planer reiht alle 5 Minuten fällige Geräte ein (`snmp:poll --due`, Standardintervall `SNMP_INTERVAL_MINUTES=60`), höchstens ein offener Job je Gerät. Der Sensor bekommt die Zugangsdaten erst bei der Abholung, übergibt sie net-snmp über eine temporäre `snmp.conf` (nicht über die Kommandozeile) und liefert die Rohdaten der vorgegebenen Teilbäume. Ausgewertet wird auf dem Master, Herstellerbesonderheiten brauchen also kein Sensor-Update.
- **Gelesen**: IF-MIB (Name, Alias, Status, Speed, Zähler), Q-BRIDGE (PVID, tagged/untagged), MAC-Tabelle, ARP/ipNetToPhysical (IPv4/IPv6), LLDP-Nachbarn, PoE-Status, ENTITY-MIB (Modell, Seriennummer, Firmware).
- **Abgleich** (nur Ist-Werte): Ports werden über den Namen zugeordnet, Kurz- und Langform gelten gleich („GE0/0/1“ = „GigabitEthernet0/0/1“, „Gi1/0/1“, „XGE“ = „Te“). Hat ein Gerät noch keine Ports, legt die erste Abfrage die physischen Interfaces an; später neue Interfaces erscheinen im Bericht *Unbekannte Interfaces*. Ein Port gilt als heute aktiv, wenn er oben ist oder sich seine Oktett-Zähler seit der letzten Abfrage geändert haben. Client-MACs werden ohne Uplinks (Port mit LLDP-Nachbar oder mehr als 16 MACs) übernommen, die IP kommt aus den ARP-Tabellen aller SNMP-Geräte des Kunden.
- **Stacks**: SNMP-Zugang am Stack-Master; die übrigen Mitglieder als Geräte mit derselben Stack-Gruppe und Stack-Unit anlegen. Interfaces „X/0/n“ gehen an Mitglied X (Zählung ab 0 oder 1 wird erkannt), Chassis-Seriennummern in Reihenfolge an die Mitglieder. Fehlt ein Mitglied, steht das als Warnung am Gerät.
- **Sensor**: Fähigkeit `snmp`, sobald `snmpbulkwalk` (net-snmp) installiert ist; im Docker-Abbild enthalten.

## SSH-Automation

Konfigurationsänderungen auf Switches (DEV `automation.php`). Wie Scans und SNMP läuft auch das über den **Sensor**: Der Master verbindet sich nie selbst mit einem Gerät.

- **Zugang** (Recht `integrations.manage`): Gerät → *SSH-Automation* → *Zugang*. Profil, Adresse (Standard: Management-IP), Port, Benutzer und Passwort oder privater Schlüssel (mit Passphrase). Geheimnisse liegen verschlüsselt in der Datenbank, werden nie ausgegeben und nicht ins Änderungsprotokoll geschrieben. Bei Stacks reicht der Zugang am Stack-Master; Ports der Mitglieder laufen darüber.
- **Host-Key**: Beim ersten Kontakt meldet der Sensor den Fingerprint (SHA256), der Master speichert ihn (Eintrag im Journal). Danach bricht der Sensor bei einem anderen Schlüssel ab, bevor er einen Befehl sendet. Zurücksetzen über das Schlüssel-Symbol; ändert sich die Adresse, wird er neu gelernt.
- **Änderungen** (Recht `automation.execute`, Administrator und Techniker): am Port *Auf dem Gerät ändern* oder im Abschnitt *Änderung*. Vorlagen: Access-VLAN (mit bzw. ohne Loopback-Schutz und DHCP-Snooping), Trunk mit erlaubten VLANs und PVID, Beschreibung, Port ab- und einschalten, PoE neu starten, Port freigeben. *Soll-VLANs übernehmen* erzeugt aus dem dokumentierten Soll automatisch Access oder Trunk. Die Vorschau zeigt die ganze Sitzung (Vorbereitung, Konfigurationsmodus, Befehle, Commit, Speichern) und den Rückbau.
- **Prüfung der Werte**: Jede Variable wird nach ihrem Typ geprüft, bevor sie in eine Befehlszeile kommt: Interface-Namen nur `[A-Za-z0-9-/.:]`, VLANs 1–4094, VLAN-Listen („10,20,30-40“ oder „10 20 30 to 40“) werden im Format des Profils neu geschrieben, Texte nur ASCII ohne Steuerzeichen und ohne „?“ (löst in VRP und IOS die Hilfe aus). Leere optionale Werte lassen die ganze Zeile entfallen.
- **Beschreibung** nach Konvention `AUTOMATION_DESCRIPTION` (Standard `PF|{{patch}}|{{outlet}}|{{remote}}`): Patchfeld-Port, Dose und Endgerät aus der Kabelverfolgung, Umlaute umgeschrieben, höchstens 80 Zeichen. Ohne dokumentierten Kabelweg muss die Beschreibung angegeben werden.
- **Ausführung**: *Vormerken* sammelt Änderungen je Gerät, *Alle ausführen* bzw. *Sofort ausführen* übergibt sie in einem Auftrag an den Sensor (höchstens ein offener Auftrag je Gerät). Zugangsdaten und Host-Key kommen erst bei der Abholung dazu und stehen nie in `sensor_jobs`. Der Sensor ordnet Fehler (`Error:`, `% Invalid …`, Fehlermarke `^`) genau dem auslösenden Befehl zu.
- **Fehlerstrategien** (Standard je Zugang oder `AUTOMATION_STRATEGY`): *anhalten*, *anhalten und zurückbauen* (Rückbau-Befehle der bereits ausgeführten Änderungen in umgekehrter Reihenfolge; nur wenn der vorherige Ist-Zustand aus SNMP oder UniFi bekannt ist) und *alle ausführen*. Mit Commit-Profil (Huawei CE) wird bei einem Fehler nicht übernommen, sondern verworfen. Gespeichert (`save`, Rückfrage mit Y) wird nur, wenn etwas angewendet wurde.
- **Danach**: Ergebnis je Befehl mit Ausgabe im Verlauf (30 Tage) und im Journal von Port bzw. Gerät; ist das Gerät per SNMP eingebunden, wird sofort eine Abfrage eingereiht, damit das Ist stimmt. Scheitert die Verbindung (Netz, Anmeldung, Host-Key), bleiben die Änderungen vorgemerkt. Bricht die Sitzung mitten in der Ausführung ab, meldet der Sensor den bis dahin erreichten Stand und speichert nicht; der Zustand am Gerät ist dann zu prüfen.
- **PoE neu starten** (am Port mit PoE laut Doku oder Ist-Daten): schaltet PoE ab, wartet (Standard 5 s, 1–120) und schaltet wieder ein; Huawei `undo poe enable`/`poe enable`, Cisco `power inline never`/`power inline auto`. Bei Huawei mit Commit wird das Abschalten vor der Pause übernommen. Scheitert das Einschalten, schaltet der Rückbau PoE wieder ein und übernimmt das. Braucht einen Sensor ab dieser Version (Fähigkeit `automation_directives`), sonst bleibt die Änderung vorgemerkt. Noch nicht an echten Switches getestet.
- **Anweisungen an den Sensor** in Vorlagen: Zeilen `@pause N` (warten) und `@commit` (Zwischenstand übernehmen) gehen nicht ans Gerät.
- **Profile und Vorlagen** stehen in `Modules/Automation/config/config.php` (Familie `huawei` bzw. `cisco`, Prompts, Rückfragen, Fehlermuster). Die Huawei-Profile entsprechen DEV; *mit Commit* verwirft nicht übernommene Änderungen über `return` mit Antwort N. Vor dem ersten produktiven Einsatz je Gerätefamilie an einem Testgerät prüfen.
- **UniFi**: Schreibende Änderungen über den UniFi-Controller sind noch nicht umgesetzt (UniFi-Switches haben keine CLI-Konfiguration).
- API: `GET|PUT|DELETE /api/v1/devices/{id}/automation`, `POST …/automation/preview`, `POST …/automation/changes` (`execute: true` = sofort), `POST …/automation/execute`, `DELETE /api/v1/automation-changes/{id}`, `GET /api/v1/customers/{id}/automation/changes?status=open`.

### Rollouts über mehrere Switches

Kunde → *Automation* → *Neuer Rollout*: dieselbe Änderung auf vielen Geräten, z. B. „VLAN 30 anlegen und auf allen Uplinks erlauben“.

- **Schritte**: jeder Schritt ist eine Vorlage mit Variablen und Zielen. Geräte-Vorlagen (*VLAN anlegen*) wirken auf ganze Geräte, Port-Vorlagen auf gewählte Ports. Zusätzlich gibt es *Trunk: VLANs zusätzlich erlauben* bzw. *entfernen*, die die bestehende Liste nicht ersetzen. Die Port-Auswahl schlägt Trunks vor (getaggte VLANs im Soll oder Ist bzw. als Kopplung dokumentiert); bei Stacks laufen die Ports der Mitglieder über den Zugang des Masters.
- **Vorschau**: je Gerät die ganze Sitzung mit allen Schritten in Reihenfolge, Fehler je Port (ungültiger Wert, fehlender Zugang, Vorlage für das Profil nicht vorhanden). Ein Rollout mit Fehlern lässt sich nicht anlegen.
- **Ausführung**: Gerät für Gerät, je Gerät eine SSH-Sitzung über den Sensor. Das nächste Gerät kommt erst dran, wenn das vorige fertig ist; ein Zeitplan (jede Minute) holt verfallene Aufträge und gesperrte Geräte nach.
- **Fehler**: Mit *Nach dem ersten Gerät mit Fehler anhalten* (Standard) bleibt der Rollout stehen, die übrigen Änderungen bleiben vorgemerkt; *Fortsetzen* macht beim nächsten Gerät weiter. Ohne diese Option werden Geräte, deren Sitzung nicht zustande kam, übersprungen und der Rollout endet „mit Fehlern“; erneutes Starten holt nur die nie ausgeführten Änderungen nach. Die Fehlerstrategie je Sitzung (anhalten, zurückbauen, alle) gilt wie am Gerät.
- Rollout-Änderungen stehen auch am Gerät, laufen aber nur über den Rollout (nicht über *Alle ausführen*). *Abbrechen* entfernt alle vorgemerkten Änderungen; eine laufende Sitzung läuft zu Ende.
- API: `GET /api/v1/customers/{id}/automation/devices`, `GET|POST /api/v1/customers/{id}/automation/batches` (`start: true` = sofort), `POST …/automation/batches/preview`, `GET /api/v1/automation-batches/{id}`, `POST …/start`, `POST …/cancel`.

### Konfigurationssicherung

Der Sensor liest über denselben SSH-Zugang die laufende Konfiguration (`display current-configuration` bzw. `show running-config`), nur lesend: kein Konfigurationsmodus, kein Speichern.

- **Wann**: nachts um `AUTOMATION_BACKUP_AT` (Standard 02:30, leer = aus) für jeden Zugang mit *Konfiguration nachts sichern* (Standard an), außerdem über *Jetzt sichern* am Gerät. Höchstens eine offene Sicherung je Gerät.
- **Versionen**: Eine neue Version entsteht nur, wenn sich die Konfiguration geändert hat; sonst wird der letzte Stand als bestätigt markiert. Wechselnde Zeilen (Zeitstempel, „Current configuration : … bytes“, Paging-Reste) werden vorher entfernt (`automation.backup.families.*.ignore`).
- **Schutz**: Der Inhalt liegt verschlüsselt in `device_configs` und nie in `sensor_jobs`. Sehen, vergleichen und herunterladen dürfen ihn nur Benutzer mit `automation.execute` oder `integrations.manage`, weil Configs Passwort-Hashes und Communities enthalten.
- **Vergleich**: Gerät → *Konfiguration*: Stände mit +/− Zeilen, Vergleich zweier beliebiger Stände mit Kontext, Download als Datei bzw. Unified Diff.
- **Meldung**: Änderung → Journal und Benachrichtigung (Stufe *Fortschritt*; nach einer Änderung über Portflow nur Stufe *alles*). Scheitert eine Sicherung nach vorher erfolgreichem Lauf → Benachrichtigung (Stufe *minimal*).
- Wiederherstellen ist bewusst nicht eingebaut; dafür den Stand herunterladen und am Gerät einspielen.
- API: `GET /api/v1/devices/{id}/configs`, `POST …/configs/fetch`, `GET /api/v1/device-configs/{id}` (`?download=1`), `GET /api/v1/device-configs/{id}/diff` (`against`, `context`, `format=unified`).

## Benachrichtigungen

Jeder Benutzer stellt unter *Konto* ein, was er bekommt (DEV: Stufen in den Benutzereinstellungen). In der Oberfläche (*Benachrichtigungen*, Zähler in der Navigation) erscheint jede Benachrichtigung seiner Stufe; Mail und Telegram kommen nach Wahl dazu.

| Stufe | Ereignisse |
|---|---|
| Minimal | Abgleich fehlgeschlagen (UniFi, SNMP, Cybertools), Sensor offline, Scan oder Änderung fehlgeschlagen, neue Befunde ab Schweregrad hoch (`NOTIFICATIONS_FINDING_SEVERITY`), fehlgeschlagene Anmeldung am eigenen Konto |
| Fortschritt | zusätzlich neue Abweichungen Soll/Ist und verwaiste Ports (nach jedem Abgleich), Tageszusammenfassung |
| Alles | zusätzlich abgeschlossene Scans und Änderungen, Entwarnungen (Abgleich wieder ok, Sensor wieder online) |

- **Empfänger**: aktive Benutzer mit Zugriff auf den Kunden; optional auf ausgewählte Kunden eingeschränkt. Kundenübergreifende Ereignisse (Cybertools, lokaler Sensor) gehen an Benutzer mit `integrations.manage`. Fehlversuche bei der Anmeldung nur an den Kontoinhaber.
- **Überwachung**: `notifications:watch` alle 5 Minuten (Befunde, Sensor-Aufträge, Statuswechsel), Abweichungen nach jedem Abgleich. Gemeldet werden Wechsel, nicht Zustände: ein dauerhaft fehlschlagender Abgleich meldet sich einmal, die Entwarnung ebenfalls einmal. Gleiche Ereignisse werden `NOTIFICATIONS_DEBOUNCE_MINUTES` (60) entprellt. Der erste Lauf merkt sich nur den Stand, eine neue Installation meldet keine Altlasten (bestehende Fehler schon).
- **Tageszusammenfassung** um `NOTIFICATIONS_DAILY_AT` (07:30, leer = aus) je Benutzer über seine Kunden: offene kritische/hohe Befunde, neue Befunde, Abweichungen, verwaiste Ports, fehlgeschlagene Aufträge und Änderungen, vorgemerkte Änderungen, Fehlversuche am eigenen Konto. Ohne Auffälligkeiten wird nichts versendet. Von Hand: `php artisan notifications:daily --user=<name>`.
- **Mail** über die Laravel-Mail-Konfiguration (`MAIL_*`), an die Adresse des Kontos (FreeIPA).
- **Telegram**: Bot bei @BotFather anlegen, Token als `TELEGRAM_BOT_TOKEN`. Jeder Benutzer schreibt dem Bot einmal und trägt seine Chat-ID ein (z. B. über @userinfobot), *Test* prüft den Versand.
- Versand über die Queue (Container `queue`), drei Versuche. Gelesene Einträge in der Oberfläche werden nach 90 Tagen gelöscht.
- API: `GET|PUT /api/v1/me/notification-settings`, `POST …/test`, `GET /api/v1/me/notifications`, `POST /api/v1/me/notifications/read`, `POST /api/v1/me/notifications/{id}/read`.

## Import und Export

Reiter *Import/Export* beim Kunden oder per API:

```bash
# Export: alles als JSON oder ein Bereich als CSV (Semikolon, UTF-8 mit BOM für Excel)
curl -H "Authorization: Bearer $TOKEN" "$URL/api/v1/customers/$ID/export" -o doku.json
curl -H "Authorization: Bearer $TOKEN" "$URL/api/v1/customers/$ID/export?format=csv&entity=ports" -o ports.csv
# Import: erst Vorschau (apply=0), dann übernehmen (apply=1); braucht ein Token mit „write“
curl -H "Authorization: Bearer $TOKEN" -F file=@ports.csv -F entity=ports -F apply=0 "$URL/api/v1/customers/$ID/import"
```

- Bereiche in Abhängigkeitsreihenfolge: `locations`, `vlans`, `ip_ranges`, `wlans`, `devices`, `ports`, `connections`. Spalten und Beispiele liefert `GET /api/v1/network/exchange-schema`; die Oberfläche bietet je Bereich eine Vorlage.
- Verweise laufen über Namen: Standort, Ortspfad („Haus A / 1. OG / Serverraum“), Gerätename, Portname, VLAN-ID. Damit lässt sich eine Datei auch in einen anderen Kunden übernehmen.
- Zeilen werden über `id` oder den Namen gefunden und aktualisiert, sonst angelegt. Gelöscht wird nie. Bei gleichnamigen Geräten entscheidet die `id`.
- Nur vorhandene Spalten werden übernommen; eine leere Zelle leert das Feld, Pflichtfelder bleiben. Ja/Nein-Felder verstehen `ja`, `nein`, `1`, `0`, `x`.
- Ein Fehler in einer Zeile verwirft den ganzen Import, die Antwort nennt Zeile und Grund. Doppelte Zeilen in einer Datei sind ein Fehler.
- Verbindungen: Ist- und Soll-Enden getrennt (`a_device`/`a_port` …, `expected_a_device`/`expected_a_port` …). Ein Port an einem Endgerät oder Switch darf nur ein Kabel haben; vorhandene Verbindungen ersetzt der Import nicht.
- Jeder Import steht im Journal des Kunden.

## Portview

Kunde → *Portview*: je Netzwerkdose die Kette Dose → Patchpanel → Switch-Port → Endgerät, aus der Kabelverfolgung berechnet. Patchpanel-Ports mit Switch, aber ohne Dose erscheinen als Teilkette.

- **Zähler** je Zustand (vollständig, Teilkette, ohne Verbindung); ein Klick filtert.
- **Filter**: Suche über Dose, Raum, Patchpanel, Switch, Endgerät sowie MAC, IP und Hostname der am Switch-Port gesehenen Clients. Dazu Ort, Porttyp (Standard RJ45) und Kabeltyp.
- **Sortieren** nach Raum/Dose, Patchpanel, Switch (Portreihenfolge), VLAN, Endgerät oder Zustand, per Klick auf die Spaltenüberschrift. Bei Raum, Patchpanel und Switch gruppiert die Liste mit Zwischenüberschriften.
- **Switch-Port**: VLAN untagged als Farbfeld, tagged daneben. Gezeigt wird das Ist; gibt es nur Soll, erscheint es blass. *≠ Soll*, wenn Ist und Soll abweichen. Link-Status als Punkt, Speed/PoE als zuschaltbare Spalte.
- **Endgerät**: das dokumentierte Gerät, sonst die am Switch-Port gesehenen Clients (Hostname, MAC, IP; markiert mit *Ist*).
- Spaltenauswahl, 50 bis 1000 Einträge je Seite, **CSV-Export** der gefilterten Liste (alle Seiten, Semikolon, für Excel).
- API: `GET /api/v1/customers/{id}/portview?q=&state=&location_id=&port_type=&cable_type=&sort=&order=&per_page=&format=csv`.

## Auf dem Handy

Die Oberfläche ist für Smartphones ausgelegt (ab 360 px Breite, getestet im iPhone-Format):

- Kopfzeile mit Suche, Benachrichtigungen und Menü (alle Bereiche mit Beschriftung). Beim Kunden wählt eine Auswahlliste den Bereich statt der langen Reiterleiste.
- Kunden, Geräte und Portview erscheinen als Karten statt Tabellen. In der Geräteansicht zeigt die Portliste Port und Gegenstelle; Speed und VLAN stehen klein unter dem Port, LLDP und Clients in den Port-Details.
- Vor Ort: *Dose erfassen* mit großen Schaltflächen, *Portview* zum Nachschlagen (Dose, MAC, IP), *Foto* bei den Anhängen öffnet direkt die Kamera.
- Topologie lässt sich per Finger verschieben, Zoom über die Schaltflächen.
- Als App auf den Startbildschirm: im Browser „Zum Home-Bildschirm“ (Manifest und Symbole liegen bei, startet ohne Browserleiste).

## Eigene Felder

*Eigene Felder* in der Navigation: zusätzliche Angaben an Geräten, Orten, Ports und Verbindungen, z. B. Kostenstelle, Wartung bis, Dosen-Nr. oder Ticket-Link.

- **Geltungsbereich**: global (alle Kunden, braucht `network.write`) oder nur für einen Kunden (braucht Schreibrecht auf dessen Netzwerkdoku). Ein Schlüssel kommt je Objektart nur einmal vor, global und beim Kunden zusammen.
- **Typen**: Text, Zahl (Komma oder Punkt), Datum (`JJJJ-MM-TT`), Auswahl (feste Werte), Link (nur `http(s)`), Ja/Nein. *Pflichtfeld* wird beim Anlegen geprüft und darf beim Ändern nicht geleert werden. Arbeitsabläufe wie *Dose erfassen* legen Objekte ohne diese Prüfung an.
- Objektart, Schlüssel und Typ sind nach dem Anlegen fest; Bezeichnung, Auswahlwerte, Hinweis, Reihenfolge und Pflicht lassen sich ändern. Löschen entfernt auch alle gespeicherten Werte.
- **Anzeige**: in den Formularen und Detailansichten von Gerät, Port, Kabel und Ort. Gerätefelder mit *In der Geräteliste zeigen* erscheinen als Spalte, alle anderen lassen sich über *Spalten* zuschalten.
- **Suche**: Werte werden in der Geräteliste und in der globalen Suche gefunden.
- **Import/Export**: je Feld eine Spalte `custom.<schlüssel>`, Ja/Nein als `ja`/`nein`. Eine leere Zelle entfernt den Wert, unbekannte Felder sind ein Fehler.
- **API**: Werte als Objekt `custom` an Geräten, Orten, Ports und Verbindungen; beim Ändern werden nur mitgeschickte Schlüssel geändert, `null` entfernt einen Wert. Definitionen über `GET|POST /api/v1/custom-fields` (`?customer_id=&entity=`), `PATCH|DELETE /api/v1/custom-fields/{id}`.

```bash
curl -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -X POST "$URL/api/v1/custom-fields" \
  -d '{"entity":"device","key":"wartung_bis","label":"Wartung bis","type":"date","show_in_list":true}'
curl -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -X PATCH "$URL/api/v1/devices/$ID" \
  -d '{"custom":{"wartung_bis":"2027-06-30"}}'
```

## 3D-Ansicht

*Orte* → Würfel bei einem Raum oder Rack (`/locations/{id}/3d`, Daten aus `GET /api/v1/locations/{id}/scene`).

- Lage im Raum: beim Rack *Lage x/y* (linke vordere Ecke in cm, Ursprung ist die linke vordere Raumecke), *Drehung* (0 = Front nach vorn, im Uhrzeigersinn), *Breite/Tiefe* (Standard 60 × 100 cm). Beim Raum *Breite/Tiefe*, sonst aus der Fläche bzw. den Racks. Racks ohne Lage stehen automatisch in einer Reihe.
- Gewicht: `weight_kg` je Gerät gegen `max_load_kg` des Racks.
- Strom: `power_w` je Gerät. Die Phase kommt über das dokumentierte Stromkabel (Port-Typen C13/C14/C19/C20/Schuko/CEE) von der USV/PDU, deren `phase` gesetzt ist (`L1`, `L2`, `L3`, `3P`). Ohne Kabel gilt die eigene Phase des Geräts. Redundant gespeiste Geräte werden anteilig verteilt, `3P` gleichmäßig auf L1–L3.
- Kabel zwischen Racks laufen über eine Trasse oberhalb der Racks; Kabel zu Geräten außerhalb des Raums enden oben mit Angabe des Orts im Tooltip.
- Three.js wird nur auf dieser Seite geladen (~140 kB gzip).

## Anhänge

Fotos, Datenblätter, Pläne und Konfigurationen hängen an einem Gerät (Abschnitt *Anhänge* in der Geräteansicht) oder an einem Ort (Büroklammer in *Orte*).

- Dateien liegen auf einem nicht öffentlichen Laufwerk (`ATTACHMENTS_DISK`, Standard `local` → `storage/app/private/attachments/<Kunde>/`, im Docker-Volume `storage`). Ausgeliefert wird nur über `GET /api/v1/attachments/{id}/file` mit derselben Rechteprüfung wie für das Gerät oder den Ort. Das behebt DEV B-08, wo Downloads mit 403 endeten.
- Hochladen, Umbenennen und Löschen brauchen `network.write` und einen nicht archivierten Kunden. Leser mit Kundenzugriff dürfen ansehen und herunterladen.
- Erlaubt sind Bilder (JPG, PNG, GIF, WebP, HEIC), PDF, Text- und Konfigurationsdateien, Office-Dokumente, Visio/draw.io, Archive und Paketmitschnitte. SVG und HTML sind gesperrt.
- Nur Bilder und PDF werden im Browser angezeigt (Typ aus dem Dateiinhalt, nicht vom Browser), alles andere kommt als Download mit `nosniff`.
- Größe: `ATTACHMENTS_MAX_KB` (Standard 20480). Für mehr auch `upload_max_filesize` und `post_max_size` in `docker/php.ini` erhöhen. Höchstens 100 Anhänge je Objekt.
- Löschen eines Geräts oder Orts löscht seine Anhänge. Dateien, die nach dem Löschen eines Standorts übrig bleiben, entfernt `attachments:prune` jede Nacht (`--dry-run` zeigt nur an).
- S3 statt lokal: Laufwerk `s3` in `config/filesystems.php` (`AWS_*`) und `ATTACHMENTS_DISK=s3`. Dafür braucht es zusätzlich das Paket `league/flysystem-aws-s3-v3`, das nicht im Abbild enthalten ist.

```bash
curl -H "Authorization: Bearer $TOKEN" -F file=@rack.jpg -F description="Front" "$URL/api/v1/devices/$ID/attachments"
curl -H "Authorization: Bearer $TOKEN" "$URL/api/v1/locations/$ID/attachments"
curl -H "Authorization: Bearer $TOKEN" -OJ "$URL/api/v1/attachments/$AID/file?download=1"
```

## Berichte

Kunde → *Berichte*:

| Bericht | Inhalt |
|---|---|
| Ungenutzte Ports | Beobachtete Ports von Switches, Routern, Firewalls und APs ohne Aktivität seit X Tagen (Standard 14), mit Hinweis auf dokumentierte Kabel |
| Clients je Port | MAC, IP, Hostname, VLAN aus UniFi und SNMP, Suche auch nach MAC-Teilen |
| LLDP-Topologie | Nachbarn aus UniFi, SNMP und CLI; Gegenüber über Chassis-MAC, Management-IP oder Namen aufgelöst und mit der Kabelverfolgung verglichen (dokumentiert, endet woanders, nicht dokumentiert); als Grafik unter *Topologie* |
| Unbekannte Interfaces | Interfaces der letzten SNMP-Abfrage ohne Port: physisch, Management, virtuell (VLAN-Interface, LAG, Tunnel), System |
| Läufe | Alle Sensor-Jobs (Discovery, Schwachstellen, SNMP) mit Dauer, Ergebnis, Warnungen und Fehlern je Teilbaum |

## Statistik

Reiter „Statistik“ je Kunde (#20):

- **Kennzahlen**:
  - Geräte;
  - Portauslastung: aktive von beobachteten Ports, ohne Ist-Daten verkabelte von allen;
  - freie Ports;
  - vollständige Ketten in der Portview;
  - Abweichungen;
  - offene Befunde;
  - Clients der letzten 24 Stunden.

  Jede Kachel zeigt einen kleinen Verlauf und die Veränderung im gewählten Zeitraum (30 Tage, 90 Tage, 1 Jahr). Ein Klick führt in die passende Ansicht.
- **Verlauf** einer wählbaren Kennzahl als Diagramm (Fadenkreuz, Pfeiltasten) oder als Tabelle.
- **Portauslastung je Gerät** für Switches, Router, Firewalls und Access Points, dazu Geräte je Typ und offene Befunde nach Schwere.

`portflow:stats` speichert die Kennzahlen jede Nacht um 02:50. Der heutige Tag zeigt immer den aktuellen Stand. Die Tageswerte bleiben 730 Tage (`RETENTION_STATS_DAYS`).

## Sprachen

Oberfläche und API gibt es auf Deutsch und Englisch (#11):

- **Auswahl** unter Konto → Darstellung → Sprache: Deutsch, English oder „Wie der Browser“ (Standard). Ohne passende Browsersprache gilt Deutsch. Der Wechsel lädt die Seite neu.
- **API**: Meldungen, Prüfmeldungen und Beschriftungen (Gerätetypen, Status, Rechte …) kommen in der Sprache aus `Accept-Language`. Ohne Header gilt `APP_LOCALE` (Standard `de`). Die Oberfläche schickt die gewählte Sprache mit.
- **Gespeicherte Texte** bleiben in der Sprache, in der sie entstanden sind: Journal, Befunde und Benachrichtigungen. Was nachts oder per Befehl entsteht, ist in `APP_LOCALE`.
- **Datum und Zahlen** folgen der Sprache (Englisch: britisches Format, z. B. 10/12/2026).

Übersetzen (wie gettext: der deutsche Text ist der Schlüssel):

```js
// Frontend: frontend/src/i18n/en.json
t('Gerät löschen')                        // in Vorlagen: $t('Gerät löschen')
t('{n} Ports aktiv', { n: 3 })
tn('{n} Gerät', '{n} Geräte', count)
```

```php
// Backend: lang/en.json
__('Port „:name“ gibt es am Gerät schon.', ['name' => $port->name])
```

- Beschriftungen in Konstanten und Konfigurationsdateien bleiben deutsch und werden bei der Ausgabe übersetzt (`App\Support\Labels::tr()`).
- Fehlt eine Übersetzung, erscheint der deutsche Text.
- `npm run check:i18n` (Frontend) und `TranslationsTest` (Backend) prüfen in der CI:
  - keine festen Texte in Vorlagen;
  - jeder Text hat eine englische Fassung mit denselben Platzhaltern;
  - keine verwaisten Einträge.
- `npm run check:i18n -- --missing` bzw. `I18N_DUMP=1 vendor/bin/phpunit --filter=TranslationsTest` listen fehlende Schlüssel auf.

## Topologie

Kunde → *Topologie*: aktive Geräte (Router, Firewalls, Switches, Access Points) als Grafik, Kanten aus der Kabelverfolgung (auch über Patchfelder) und aus LLDP/UniFi.

- **Festes Raster statt Zufallslayout**: Die Ebenen entstehen per Breitensuche ab dem Router (dahinter Firewall, Core, Distribution, Access, APs). Kinder stehen in der Reihenfolge ihres Uplink-Ports am übergeordneten Gerät, der Elternknoten mittig darüber, alles auf ganzzahligen Rasterplätzen. Gleiche Daten ergeben immer dasselbe Bild. Teilnetze ohne Router beginnen in der Core-Zeile; Geräte ohne Verbindung stehen in einem eigenen Block darunter.
- **Raster nach Räumen**: Spalten je Raum (Racks zählen zu ihrem Raum), Zeilen wie oben. Die Räume stehen in Netzreihenfolge, der Raum mit dem obersten Gerät zuerst.
- **Kanten** sind orthogonal: Geräte einer Ebene tiefer hängen an einer gemeinsamen Sammelleitung, längere Wege laufen in der Lücke zwischen den Spalten. Parallele Verbindungen (LAG, Soll neben Ist) bekommen je eine eigene Leitung.
- **Soll/Ist**: grün = dokumentiert und gemeldet, grau = nur dokumentiert, gelb gestrichelt = gemeldet, aber nicht dokumentiert, rot gestrichelt = dokumentiert, aber am Port meldet LLDP ein anderes Gegenüber.
- **Zuschaltbare Ebenen** (bleiben im Browser gespeichert): Status, Portnamen (↑ = Port am übergeordneten Gerät), Medium/Kabeltyp (LWL als Doppellinie), Geschwindigkeit (Linienstärke), VLANs (U = ungetaggt, T = getaggt; Ist vor Soll), Patchweg, IP-Adressen, Modell, Standort, Endgeräte (sonst als Zähler am Switch), unbekannte LLDP-Nachbarn.
- Filter nach Standort (Gegenstellen an anderen Standorten bleiben gestrichelt sichtbar), Suche, *Abweichungen hervorheben*, Zoom und Verschieben, Details zu Gerät und Verbindung, Export als SVG.
- API: `GET /api/v1/customers/{id}/topology?site_id=&endpoints=1&unknown=1` liefert Knoten mit Rasterplätzen (`grid`, `location_grid`), Kanten, Zeilen und Raumspalten.

## Datenübernahme aus dem alten Portflow: `portflow:import-legacy`

Liest die Datenbank des alten Stands (DEV/main, PostgreSQL) über die Verbindung `legacy` und legt Standorte, Geräte, Ports (mit IP/MAC/Soll-Werten), VLANs, IP-Bereiche, Port-VLANs, Verbindungen, Journal und Lebenszyklus an. Ohne `--commit` ist es ein Probelauf: alles läuft in einer Transaktion, die am Ende zurückgerollt wird, die Ausgabe zeigt Mengen und Warnungen.

```bash
# .env: Zugang zur alten Datenbank (nur lesend nötig)
LEGACY_DB_HOST=alt-server
LEGACY_DB_DATABASE=portflow
LEGACY_DB_USERNAME=portflow
LEGACY_DB_PASSWORD=…

php artisan portflow:import-legacy --map="Kunde Muster GmbH=10042"           # Probelauf
php artisan portflow:import-legacy --map="Kunde Muster GmbH=10042" --commit  # übernehmen
```

- **Kunden**: Jede Region der alten Datenbank wird einem Kunden zugeordnet: `--map="Regionsname=Kundennummer"` (mehrfach möglich), sonst über Kundennummer oder Namen, sonst `--customer=Kundennummer` für alle übrigen. Regionen ohne Zuordnung werden mit Warnung übersprungen.
- **Struktur**: Gebäudekomplex → Standort (sonst der Hauptstandort des Kunden), Gebäude/Raum/Rack → Location. Status, Beschreibung und Typen werden übersetzt; unbekannte Gerätetypen werden zu „Sonstiges“ (Warnung).
- **Wiederholbar**: Die Zuordnung alt → neu liegt in `legacy_import_map`. Ein zweiter Lauf aktualisiert statt doppelt anzulegen. Gerätevorlagen werden nur mit `--include-templates` übernommen. Positionen aus der alten 3D-Ansicht bleiben in der Zuordnungstabelle erhalten.

## API und OpenAPI

Die Beschreibung entsteht aus Routen, Validierungsregeln und Resources ([Scramble](https://scramble.dedoc.co)) und ist damit immer auf dem Stand des Codes.

- **Oberfläche**: *API-Doku* in der Navigation: Endpunkte nach Bereich, filterbar, mit Parametern, Body-Feldern (Pflichtfelder mit `*`) und Antwortcodes; Download als `openapi.json`.
- **Datei**: `GET /api/openapi.json` mit Anmeldung (Sitzung oder Token), z. B. für Postman, Bruno, Swagger Editor oder Client-Generatoren:
  ```bash
  curl -H "Authorization: Bearer $TOKEN" https://portflow.example.de/api/openapi.json -o portflow-openapi.json
  ```
- **Offline**: `php artisan scramble:export --path=portflow-openapi.json`; Prüfung auf Lücken mit `php artisan scramble:analyze`.
- Der Web-Container erzeugt die Beschreibung beim Start einmal (`scramble:cache`), danach wird sie aus dem Cache ausgeliefert.

## CLI

Das LLDP-Erfassungswerkzeug `pfcli` liegt in [`cli/`](cli/) und spricht `/api/v1` mit einem API-Token (Profil → API-Tokens, „Lesen und schreiben“). Beim Übertragen zeigt es erst die Vorschau des Servers und fragt nach, bevor bestehende Verbindungen ersetzt werden. Details: [`cli/README.md`](cli/README.md).

## Lizenz

Siehe [LICENSE](LICENSE).
