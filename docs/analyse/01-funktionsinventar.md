# Funktionsinventar Portflow DEV

Das ist die Checkliste dafür, was der Rewrite **mindestens** können muss (Feature-Parität).

Spalte „Test“:
- ✅ in der Instanz geprüft und funktioniert
- ⚠️ funktioniert mit Einschränkungen (siehe Befund)
- ❌ defekt
- 📄 nur im Code gesichtet, nicht praktisch getestet

## 1. Installation, Setup, Betrieb

| Funktion | Beschreibung | Test |
|---|---|---|
| Installer (`installer.sh`) | Debian/Ubuntu, 12 Schritte: Pakete, PHP-FPM, Lighttpd, Git-Clone, `.env`, PostgreSQL, Schema, Rechte, Cron. Interaktiv oder per Flags. | ❌ B-01, ⚠️ B-04, B-15 |
| Docker/Podman | `Dockerfile` (nginx + php-fpm, Alpine), `podman-compose.yml` | 📄 |
| Web-Setup (`setup.php`) | Selbsttest (PHP-Module, Rechte), DB, Server/URL, Zeit, Mail, LDAP, Automation-Secret. Überspringt Werte, die schon in der `.env` stehen. Nach Abschluss gesperrt (403). | ⚠️ S-02, S-03, B-14 |
| Schema-Verwaltung | Schema in `db_tables.json`, Views in `db_views.txt`. Abgleich und „Repair“ per `cli/scripts/schema_smoke.php --repair` oder Button in den Settings. | ✅ |
| Updater | Git-basiert: Update-Check gegen den Tracking-Branch, Update mit Wartungsmodus und Auto-Rollback beim Fehler, manueller Rollback | ✅ Check (Update selbst nicht ausgeführt) |
| Wartungsmodus | Sperrt UI und API während Updates (`data/system/maintenance.json`) | 📄 |
| System-/Security-Check | Prüft `.env`-Rechte, `data/`-Rechte, Schema, Webzugriff auf sensible Pfade | ✅ (erkennt S-03 korrekt) |
| Scheduler (`scheduler.php`, Cron alle 5 min) | Abarbeitung der Automation-Queue, zyklischer SNMP-Scan (Intervall, Module: ARP/LLDP/PoE/Entity), Benachrichtigungs-Queue, Tageszusammenfassung | 📄 (manuell per Settings auslösbar) |
| Logging | Datei-Log mit Level 0–4, Level per Settings änderbar | ⚠️ B-18 |
| Changelog/Audit | Automatischer Audit-Trail aller INSERT/UPDATE/DELETE mit Diff, Benutzer, Quelle (API/UI), Filter nach Tabelle/Operation/User | ✅ |

## 2. Benutzer, Auth, Rechte

| Funktion | Beschreibung | Test |
|---|---|---|
| Lokale Registrierung und Login | Benutzername/Passwort (`password_hash`), E-Mail-Aktivierung, CSRF-Token | ⚠️ B-03, S-02 |
| Erster Benutzer = Admin | Legt Rollen `admin`, `user`, `ldap` und Standardrechte an | ✅ / S-05 |
| Passwort vergessen | Token-basiertes Zurücksetzen per Mail | 📄 |
| Login-Sperre | Zähler für Fehlversuche, Zeitfenster | 📄 |
| LDAP-Login | Bind optional, Filter, „Trust“-Modus, eigene Rolle `ldap` | 📄 |
| HTTP Basic für API/CLI | Gleiche Credentials wie Web-Login, erzeugt eine Session | ✅ |
| Rollen und Rechte | Rollen frei anlegbar. Rechte pro Ressource als Bitmaske (4 lesen, 2 schreiben, 1 löschen bzw. ausführen) für `api/*` und `automation` | ⚠️ S-06 |
| Account-Verwaltung (Admin) | Aktivieren, Deaktivieren, Löschen, Rolle zuweisen | ✅ Anzeige |
| Eigenes Konto | Username, E-Mail, Passwort ändern, Konto löschen | ✅ Anzeige |
| 2FA | Bibliothek `includes/TwoFactorAuth` liegt bei, Spalte `users.tfa_secret` existiert, **nicht angebunden** (Issue #6 offen) | ❌ fehlt |
| Session-Härtung | `HttpOnly`, `SameSite=Strict`, `use_strict_mode`, `Secure` bei HTTPS | ✅ |

## 3. ITAM (`itam.php`)

Generische Tabellenansichten, gesteuert über `includes/forms.json`:

| Ressource | Felder (Auszug) | Test |
|---|---|---|
| Locations | Hierarchie Region → Gebäudekomplex → Gebäude → Raum → Rack (Typ 0/2/4/6/8), Position, Rotation, Größe (für 3D) | ✅ |
| IPAM (`ip_range`) | Netz, Gateway, Broadcast, DNS-Server und -Zone, DHCP-Server | 📄 |
| VLAN | VLAN-ID, Bezug zum IP-Range | 📄 |
| Devices | Typ (Switch, Patchpanel, Dose, Notebook, Drucker, USV, PDU, Blindpanel, …), Hersteller, Modell, Seriennummer, Asset-Nr., Location und Expected-Location, Position/Größe, Item-Group (Stacks), Template-Flag, Gewicht | ✅ |
| Device Ports | Typ-Code (RJ45, SFP, QSFP, LC, …, Strom C14/C20), Speed und Expected, MAC, PoE, Coupling (Durchreiche), IP/Hostname/DHCP jeweils mit Expected | ✅ |
| Port VLANs | 1:n pro Port, untagged (PVID) und tagged, jeweils mit Expected | 📄 |
| Connections | Quelle und Ziel jeweils Ist und Soll, Kabelname, Kabeltyp, Länge, Crossover, Speed, Item-Group | ✅ (9 UI-Aktionen und 2 POSTs pro Verbindung) |

Querschnittsfunktionen in ITAM:

| Funktion | Beschreibung | Test |
|---|---|---|
| Suche, Filter, Sortierung, Paging | Serverseitig über die API, Filter aus `forms.json` | ⚠️ B-05 (unter Lighttpd defekt, mit Fix ✅) |
| Spalten anpassen | Sichtbarkeit und Reihenfolge pro Benutzer und Tabelle gespeichert (`/api/user_table_columns`) | 📄 |
| CSV-Export und -Import | Mit Beispieldatei und Schema | 📄 |
| Geräte-Templates | Gerät als Vorlage markieren, Ports beim Anlegen übernehmen | 📄 |
| Auto-Port-Anlage | Ports automatisch nach Typfamilie anlegen | 📄 |
| Verbindungs-Vorschläge | Reiter „Suggestions“ im Verbindungsformular | 📄 |
| Detailansicht | Stammdaten, Journal (Einträge anlegen und bearbeiten), Anhänge/Bilder-Upload, Lifecycle-Ereignisse | ⚠️ B-08 (Download), B-05 (Journal/Lifecycle unter Lighttpd) |
| 3D-Ansicht | Raum/Rack in 3D (Three.js): Geräte, Ports, Kabel mit Labels, Verkabelung zwischen Racks, Strom (USV/PDU mit Phasen), Temperatur, Gewicht/Traglast, Kamera-Presets | ✅ Rack und Kabel geladen |
| 2D-Switch-Ansicht | Front-Ansicht der Switch-Ports (`PortflowSwitch2D.js`) | 📄 |
| Cable-Trace | Verfolgt einen Pfad über Patchpanels, Dosen und Kupplungen bis zu den Endpunkten (`/api/cable_trace`, `PortflowCableTrace.js`) | ⚠️ B-05 (Parameter gehen unter Lighttpd verloren) |
| Status-Darstellung | Active/Deactivated/Offline/Unused, Port-Farben | ⚠️ B-16 |

## 4. Portview (`portview.php`)

| Funktion | Beschreibung | Test |
|---|---|---|
| Ketten-Ansicht | Eine Zeile pro Kette: Switch, Switch-Port, PP-Port, Raum, Dosen-Port, Endgerät, IP, MAC, VLAN tagged/untagged, Speed, Status-Icon nach Gerätetyp | ✅ / ⚠️ B-12 |
| Filter | Raum, Endgerätetyp, VLAN, Volltextsuche | ✅ Anzeige |
| Spalten anpassen, CSV-Export | | 📄 |
| Port-Shortcuts | Konfigurierbare Buttons pro Port (z. B. Shutdown, Cleanup), sofort ausführen oder in die Queue | 📄 |

## 5. CLI (`cli/`, `pfcli`)

| Funktion | Beschreibung | Test |
|---|---|---|
| `login`/`logout` | URL und Benutzer, Passwort im OS-Keyring, Fallback `chmod 600` | ✅ |
| `record` | Raum und Dose abfragen. Doppeldose wird normalisiert (`G.16` → `G.15-16`). Optional Endgerät (Typ und Name). Optional LLDP-Capture (ein Frame). Ergebnis geht in die SQLite-Queue. | ✅ / ⚠️ B-09, B-10, B-11 |
| `sync` | Queue an `/api/cli/record_link` senden, Status `synced`/`failed` | ✅ |
| `list`/`show`/`edit`/`delete`/`purge`/`status` | Lokale Queue verwalten, fehlgeschlagene Einträge korrigieren und erneut senden | ✅ list/show |
| Server: `record_link` | Löst Raum (gebäudebezogen) und Patchpanel-Port über die Dosenbezeichnung auf. Legt die Dose als 2-Port-Gerät an, falls sie fehlt. Löst den Switch über SysName, Mgmt-IP oder Chassis-MAC auf, inklusive Stack-Member über `item_group` und `-U<n>`. Legt die Verbindungen PP↔Dose, PP↔Switch und Dose↔Endgerät (Ist = Soll) an und ersetzt dabei konfliktbehaftete Teilstücke. Schreibt einen Journal-Eintrag. | ✅ / ⚠️ S-01, B-02, B-07 |

## 6. Automation (`automation.php`, Settings → Scripts)

| Funktion | Beschreibung | Test |
|---|---|---|
| Switch-Inventar | Name, Mgmt-IP, Profil, ITAM-Device, Item-Group (Stack). Zugangsdaten global oder pro Switch (Passwort oder SSH-Key). SNMP v2c/v3 pro Switch. Gespeichert verschlüsselt (AES-256-CBC + HMAC) in `data/automation/settings.json`. | ✅ |
| Profile | `huawei_core_commit`, `huawei_access_no_commit`, `ubiquiti_unifi` (ohne SSH-Konfiguration). Enter-, Commit- und Save-Sequenzen, SNMP-Defaults. | ✅ Anzeige |
| Templates | `set_port_description`, `set_port_vlan`, `shutdown_port`, `no_shutdown_port`, `set_port_pvid`, `set_trunk_allowed_vlans`, `cleanup_port`. Variablen, optional `rollback_commands`. Editor für Overrides. | ✅ Preview |
| Ausführung | Preview, sofort ausführen oder in die Queue. Batch über mehrere Interfaces und Pipeline über mehrere Templates in einer SSH-Session. Fehlerstrategien `continue_with_report`, `stop_on_error`, `stop_with_rollback`. Save-Strategie. Statusmarker pro Kommando. | 📄 (kein SSH-Ziel im Test) |
| Queue (`pending_changes`) | Einzeln oder pro Switch ausführen, löschen, Badge mit offenen Änderungen | 📄 |
| SSH-/SNMP-Test | Pro Switch aus dem Inventar | 📄 (B-15) |
| Historie | Änderungen an Inventar und Templates im Changelog, mit Filter | 📄 |

## 7. SNMP-Discovery und Reports (`reports.php`)

| Funktion | Beschreibung | Test |
|---|---|---|
| Scan | Manuell, per API (`POST /api/snmp_scan`, einzeln oder `all`) oder per Scheduler. Liest IF-MIB, Q-BRIDGE (PVID, egress/untagged), FDB (MAC → Port), ARP/ipNetToPhysical, ipAddrTable, LLDP-Nachbarn, PoE, ENTITY-MIB (Seriennummer/Modell). | ✅ (snmpd: 6 Interfaces, 3 Findings) |
| Reconciler | Schreibt nur Ist-Spalten: Speed, MAC, IP, VLANs, Port-Status über Counter-Delta („heute genutzt“), Nodes und Nachbarn. Stack-Member-Auflösung. | ✅ Speed und MAC übernommen |
| Hersteller-Erweiterung | Huawei-Modul (u. a. CLI-Fallback für Client-IPs über DHCP-Snooping bzw. ARP) | 📄 |
| Report Drift | Abweichungen Ist/Soll mit Aktionen „Soll übernehmen“ bzw. „Korrektur in Queue“ | ❌ B-06 |
| Report Unknown Ports | Interfaces ohne passenden Port, getrennt nach virtuell/System | ✅ |
| Report Stale Ports | Ports ohne Aktivität seit X Tagen | ❌ B-06 |
| Report Nodes | MAC/IP/Hostname je Port, Suche | ✅ |
| Report Topology | LLDP-Nachbarn und Uplinks zwischen Geräten | ✅ (leer, snmpd ohne LLDP) |
| Report Scan Runs | Historie mit Detaildiagnostik pro Lauf | ✅ |

## 8. Benachrichtigungen

| Funktion | Beschreibung | Test |
|---|---|---|
| Kanäle | Mail (PHPMailer), Telegram (mit Link-Flow), Slack (Stub) | ✅ Anzeige |
| Stufen pro Benutzer | Aus, Minimal (fehlgeschlagene Logins), Fortschritt (Tageszusammenfassung, Abweichungen), Alle | ✅ Anzeige |
| Queue | Datei-basiert (`data/notifications/queue.json`), Retry, Cleanup, Test-Versand | 📄 |

## 9. Einstellungen pro Benutzer

Sprache (de/en), Farbschema (hell/dunkel), Schriftart, Schriftgröße, Spaltenauswahl pro Tabelle. ✅

## 10. API (Überblick)

| Endpoint | Zweck |
|---|---|
| `GET/POST/PUT/PATCH/DELETE /api/<tabelle>[/<uuid>]` und `?table=` | Generisches CRUD auf alle Tabellen aus `db_tables.json` (außer `users`, `access`) |
| `GET /api/<tabelle>_details`, `<a>_join_<b>` | Lesezugriff auf generierte Views |
| `GET /api/portview` | View für die Portview |
| `GET /api/portview_chains` | Fertig gebaute Ketten |
| `GET /api/cable_trace?from=&kind=&direction=&max_hops=` | Kabelverfolgung |
| `POST /api/cli/record_link` | CLI-Erfassung |
| `POST /api/snmp_scan` | SNMP-Scan auslösen |
| `POST /api/upload` | Anhang hochladen |
| `POST /api/user_table_columns` | Spaltenauswahl speichern |
| `api/openapi.json` | OpenAPI-Beschreibung, nur teilweise vollständig |
