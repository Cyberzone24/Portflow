# Issues und Anforderungen an den Rewrite

Prioritäten: **M1** = Minimum für die Ablösung von DEV (Feature-Parität plus Befundbehebung) · **M2** = direkt danach · **M3** = später.
„Parität“ bedeutet: Die Funktion existiert in DEV und wird portiert. Abgeschlossene Issues stehen hier als Paritäts-Anforderung.

## 1. Offene Issues

| # | Titel | Einordnung im Rewrite | Prio |
|---|---|---|---|
| 62 | Expected-Auswertung und Behebung anbieten | Drift-Center: Liste aller `device_port_drift`-Einträge, pro Eintrag „Soll übernehmen“ oder „Korrektur einplanen“ (Template plus Queue). Voraussetzung ist B-06. | M1 |
| 49 | Mismatch-Alert | Drift-Ereignis an die Notification-Schicht (Schwelle, Entprellung, pro Kunde) | M1 |
| 55 | Verwaiste Einträge alert | Drift-Klassen `orphaned-port`/`missing-scan-state` plus eigener Check (Verbindungen ohne Endpunkte, Ports ohne Gerät, Metadaten ohne Entität). Mit FKs teils schon per Datenmodell ausgeschlossen. | M1 |
| 51 | Globale Suche | Eine Suche über Geräte, Ports, MAC, IP, Kabel und Dosen, kundengefiltert. PostgreSQL `pg_trgm` bzw. Volltext, Endpoint `/api/search`. | M1 |
| 60 | Bessere Portview | Serverseitige Ketten (siehe 03 § 3.3), Teilketten sichtbar (B-12), Paging (B-13) | M1 |
| 28 | Portview: Filter Kabeltyp | Filter in der Portview-API (Default RJ45) | M1 |
| 57 | Warnung bei belegter Position, 2D-Rack beim Befüllen | Validierung der HE-Belegung serverseitig, 2D-Rack im Formular | M1 |
| 50 | Syntaxprüfung aller Eingabefelder | Laravel Form Requests (MAC, IP/CIDR, VLAN 1–4094, HE, Caption-Muster) | M1 |
| 2 | Regex-Prüfung für Felder | Konfigurierbare Muster pro Kunde bzw. Feld, z. B. Dosen-Schema `\d\.\d+/[A-Z]\.\d+` | M2 |
| 15 | Logs standardisieren | Strukturiertes Logging (Laravel Log-Channels, JSON), Fehler als ERROR (B-18) | M1 |
| 4 | Zeitzone im Setup | `APP_TIMEZONE` im Installer bzw. Setup, Anzeige pro Benutzer | M1 |
| 6 | TFA/MFA | TOTP plus Recovery-Codes (Laravel Fortify), Pflicht für Admins einstellbar | M1 |
| 11 | Übersetzungen | Laravel i18n DE/EN, alle Texte über Sprachdateien (B-17) | M2 |
| 24 | System-Cleanup | Scheduler-Job mit Aufbewahrungsfristen (Logs, Journal, Scan-Snapshots, Changelog) | M2 |
| 21 | Über alle Switche ausführen | Bulk-Job: Template plus Zielauswahl (Kunde/Standort/Tag) → n Jobs mit Gesamtbericht | M2 |
| 53 | Switch-Config-Backup und Diff | Treiber-Methode `fetchConfig()`, versioniert gespeichert, Diff-Ansicht, Zeitplan pro Gerät | M2 |
| 26 | Ports nach Kabel und VLAN einfärben | Farbschema in 2D-Switch und Portview (VLAN-Farbe pro Kunde) | M2 |
| 9 | Switch-Auslastung visualisieren | Belegt/frei/aktiv/stale pro Switch aus Scan-Daten | M2 |
| 20 | Statistiken | Dashboard pro Kunde (Ports, Belegung, Drift, Lifecycle-Fälligkeiten) | M2 |
| 54 | Topologiekarte | Graph aus LLDP-Nachbarn plus Uplink-Verbindungen (Cytoscape.js o. ä.) | M2 |
| 14 | PoE-Powercycle | Treiber-Methode `powerCyclePort()`, UniFi über Controller-API, SSH über Template | M2 |
| 58 | USV-Phasen einzeln ansteuern | Treiber für PDU/USV (SNMP-SET bzw. NMC-API), mit Bestätigung und Rechten | M3 |
| 59 | Benutzerdefinierte Felder | Feld-Definitionen pro Entität bzw. Kunde, Werte als JSONB plus Validierung | M2 |
| 39 | Expertenmodus | Detailansicht mit allen Rohdaten (Scan-State, Nodes, Audit). Normalansicht bleibt schlank. | M2 |
| 63 | nmap-Scans | Discovery-Job (Ping-/Port-Scan pro IP-Range) zum Abgleich mit `device_port_ip` | M3 |
| 5 | SAML | Laravel Socialite bzw. SAML2. Alternativ SSO über Cybertools (siehe 2.2). | M3 |
| 8 | Mobile | Responsives Frontend. Zuerst Mobil-Workflow „Dose erfassen“ (Ersatz für CLI ohne Laptop). | M2 |
| 10 | Tooltips | UI-Komponentenbibliothek | M2 |
| 13 | Animationen | UI-Komponentenbibliothek | M3 |

## 2. Abgeschlossene Issues (Paritätsanforderungen)

| # | Funktion | Status DEV (Test) | Hinweis Rewrite |
|---|---|---|---|
| 3 | CSV/JSON Import/Export | ✅ | Import transaktional, mit Vorschau |
| 7 | Passwort vergessen | 📄 (kein Mailserver im Test) | Laravel Standard |
| 12 | Automation (Skripte) | ✅ | Treiber-Abstraktion |
| 16 | Leere Verbindungen löschen | ✅ | Wird mit FK-Constraints teils obsolet |
| 17 | Queue-Listenauswahl, Preview überspringen | ✅ | |
| 18, 22, 33 | SSH-Test, SSH-Key, Zugangsdaten pro Switch | ✅ | Secrets verschlüsselt in der DB (Laravel `encrypted` Cast) |
| 19 | Rechte in Automation | ⚠️ (siehe S-01, S-06) | Policies pro Aktion |
| 23, 36 | Updater mit Git und Version | ✅ | Im Rewrite: Deployment statt Selbst-Update (S-09) |
| 25 | Rack-Gewicht und Traglast | ✅ | |
| 27 | Pflichtfelder markieren | ✅ | Aus Form-Request-Regeln abgeleitet |
| 29 | Changelog mit DB-Diff | ✅ | Audit auf Modell-Ebene |
| 30 | Hierarchie-Ansicht, 2D-Switch | ✅ | |
| 31 | Template-Editor | ✅ | Mit Variablen-Vorschau und Syntax-Check |
| 32, 34 | Security-Checks im Installer, Sicherheitstest | ⚠️ (S-02, S-03, S-04) | |
| 35 | Einstellungen | ✅ | Settings in der DB, nicht in Dateien |
| 37, 52 | SNMP-Abfrage, IP-Import | ✅ (Report-UI ❌, B-06) | |
| 38, 44 | Spalten konfigurieren und sortieren | ✅ | Serverseitige Sortierung |
| 40 | Darkmode-Logo | ✅ | |
| 41, 42 | Benachrichtigungen, Cron-Starter | ✅ (Mail/Telegram), Slack nur Stub | Laravel Notifications plus Scheduler |
| 43 | PDU/USV mit Phasen | ✅ | |
| 45 | Auto-Ports bei vorhandener Location | ✅ | |
| 46, 47, 48 | 3D: Schrankname, Raumfläche, Blindpanel | ✅ | Three.js-Ansicht wird portiert |
| 56 | Lifecycle | ✅ | |
| 61 | CLI: lokale Einträge bearbeiten/löschen | ✅ | |

## 3. Anforderungen aus der Analyse (keine Issues)

### 3.1 Muss (M1)
1. **Mandantenfähigkeit**: `customer` → `site` → Location-Hierarchie.
   - Alle Abfragen laufen kundengebunden (Global Scope).
   - Rechte gelten pro Kunde (z. B. Techniker nur für bestimmte Kunden).
2. **Workflow-API statt Tabellen-CRUD**: Zusätzlich zu REST-Ressourcen gibt es fachliche Endpoints, jeweils in **einer Transaktion**:
   - `POST /api/v1/links` (entspricht `record_link`, für CLI, UI und Mobile)
   - `POST /api/v1/patch-panels` mit Portanzahl und Schema → PP plus Ports
   - `POST /api/v1/switches` aus Template → Gerät plus Ports plus Stack
   - `GET /api/v1/ports/{id}/trace`, `GET /api/v1/portview`
   - `GET/POST /api/v1/drift`, `.../accept`, `.../remediate`

   Ziel: Eine Verbindung Switch → PP → Dose → Gerät braucht in jeder Oberfläche genau **eine** Aktion (heute in der UI 9 Aktionen und 2 POSTs).
3. **Auth**: Laravel Sanctum, persönliche API-Tokens mit Abilities (z. B. `links:write`) für das CLI statt Session-Cookies.
4. **Alle Befunde aus [02](02-befunde.md)** sind behoben und mit Regressionstests abgedeckt.
5. **Tests**: Pest. Die Domänenlogik aus 03 § 3 wird mit Fixtures getestet: Doppeldose, Stack, Konfliktersatz, Durchreichen, Drift-Klassen.
6. **Migrationen und Seeder** statt `db_tables.json`. Ein Import-Skript übernimmt Bestandsdaten aus DEV bzw. main (Mapping Region → Kunde, falls gewünscht).
7. **Jobs und Queue** (Redis plus Horizon oder DB-Queue) für SNMP-Scans, Automation und Benachrichtigungen. Lock pro Gerät.
8. **Installer bzw. Deployment**: Docker Compose (App, Worker, Scheduler, PostgreSQL, Redis) **und** ein Bare-Metal-Skript. Setup ohne Mailpflicht, Registrierung standardmäßig aus.
9. **CLI-Anpassung** (`cli/`, Python bleibt):
   - Token-Auth
   - Kundenkontext (`--customer` bzw. aus Profil)
   - Fix B-09 (`system_name`), Dry-Run per Default (B-07), `--expected-mac` (B-11)
   - Sauberer Fehler ohne libpcap (B-10)

### 3.2 UniFi und Cybertools (M1/M2)
- **UniFi-Treiber (M1)**: Read-only zuerst, über die UniFi Network Application API (lokal oder Site Manager/Cloud).
  - Geräte, Ports, Port-Profile/VLANs, LLDP, Clients (MAC/IP/Hostname) und PoE-Status.
  - Ersetzt bei UniFi-Kunden SNMP und SSH, die auf UniFi-Switches nur eingeschränkt nutzbar sind.
  - Liefert dieselben Ist-Daten wie der SNMP-Scanner, dadurch funktioniert der Reconciler unverändert.
- **UniFi-Schreibzugriff (M2)**: Port-Profil bzw. VLAN setzen, Port deaktivieren, PoE-Cycle (#14) über den Controller statt per SSH auf dem Switch. Das ist bei UniFi die einzige saubere Option, weil der Controller lokale Änderungen überschreibt.
- **Cybertools (M1: Grundlagen, M2: Ausbau)**:
  - Kunden-Stammdaten kommen aus Cybertools. Portflow speichert die `cybertools_customer_id` und synchronisiert per API bzw. Webhook.
  - Deep-Links in beide Richtungen (Kunde, Gerät, Ticket).
  - Optional SSO bzw. Token-Austausch, falls Cybertools dieselbe Benutzerbasis hat.
  - Optional: Hardware-Verkauf in Cybertools legt ein Gerät in Portflow an (Lifecycle: Kaufdatum, Garantie).
  - Architekturfrage: eigenes Laravel-Projekt mit API-Kopplung (empfohlen, getrenntes Deployment) oder Package bzw. Modul in Cybertools. Hängt vom Cybertools-Aufbau ab (offen).

### 3.3 Soll (M2)
- Kunden-Report als PDF (Netzwerkdokumentation pro Standort: Racks, Portbelegung, VLANs, IP-Ranges)
- Etikettendruck (Dosen, Patchkabel, Geräte) als PDF bzw. Labeldrucker-Format
- Export im NetBox-kompatiblen Format (Ausstiegsoption, Datenaustausch)

## 4. Neue Ideen (vom Auftraggeber zu ergänzen)

> Platzhalter. Hier werden die zusätzlichen Ideen aufgenommen und anschließend in M1, M2 oder M3 eingeordnet.

| Idee | Beschreibung | Prio |
|---|---|---|
| | | |
