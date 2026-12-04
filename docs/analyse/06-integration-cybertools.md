# Integration mit Cybertools

Stand: 04.12.2026 · Cybertools-Seite M1 umgesetzt (Cybertools-Commit `ac2ba7e`, Doku dort in `docs/API.md`) · Grundlage: Beschreibung des Cybertools-Aufbaus (Laravel 12, PHP 8.4, nwidart-Module, Vue-3-SPA, Sanctum, spatie/permission, LdapRecord gegen FreeIPA)

## 1. Grundsatzentscheidungen

| Frage | Entscheidung | Begründung |
|---|---|---|
| Eigenes Projekt oder Cybertools-Modul? | **Eigenes Projekt**, gleicher Stack | Portflow speichert Zugangsdaten zu Kundennetzen und Scan-Ergebnisse (Schwachstellen). Das gehört nicht in dieselbe Datenbank und dieselbe Angriffsfläche wie Buchhaltung und Abrechnung. Sensoren brauchen außerdem einen eigenen, von außen erreichbaren Endpoint. Durch den gleichen Stack bleibt ein späterer Umzug als Modul möglich. |
| Stack | Laravel 12 / PHP 8.4, nwidart-Module, PostgreSQL, Vue 3 + Vite + Tailwind 4 + Pinia, Sanctum, spatie/permission, LdapRecord, Docker (FrankenPHP: web/queue/scheduler/db) | Identisch zu Cybertools: ein Betriebsmodell, gegenseitige Wiederverwendung, gleiche Konventionen |
| Benutzer | Anmeldung gegen **dasselbe FreeIPA** (LdapRecord, Verknüpfung über LDAP-GUID), plus lokales Notfall-Admin-Konto. Rollen verwaltet Portflow selbst. FreeIPA-Gruppen können auf Rollen abgebildet werden. | Gleiche Konten, keine eigene Passwortverwaltung. SSO (z. B. Keycloak vor FreeIPA, OIDC für beide Apps) ist eine spätere Option (M3). |
| Kundenschlüssel | **Kundennummer** (fachlich, in FreeIPA und Cybertools vorhanden) plus `cybertools_customer_id` für Deep-Links | Beide Systeme ordnen ohne Abgleichtabelle zu |
| Kundenquelle | Portflow liest Kunden **über die Cybertools-API**, nicht direkt aus FreeIPA. Portflow legt keine Kunden selbst an. | Eine Integrationsstelle statt zwei. Verträge und Inventar kommen ohnehin aus Cybertools. |

Zum Stand heute: Portflow DEV hat eine eigene Benutzertabelle in PostgreSQL (Passwort-Hash, Mail-Aktivierung, eigene Rollen). Es gibt weder LDAP noch SSO.

## 2. Was Portflow von Cybertools liest

| Daten | Wofür in Portflow | Recht (Token-Ability) | Prio |
|---|---|---|---|
| Kunden: ID, Kundennummer, Name, aktiv, Adressen bzw. Standorte, `updated_at` | Mandanten anlegen, deaktivieren, umbenennen. Adressen werden als Vorschlag für Standorte (`site`) genutzt. | `customers:read` | M1 |
| Ansprechpartner je Kunde (Name, Rolle, Telefon, Mail) | Anzeige am Standort, z. B. „wer schließt den Serverraum auf“ | `contacts:read` | M2 |
| Inventargeräte: ID, Kunde, Hersteller, Modell, Seriennummer, **MAC-Adresse(n)**, Status, Kauf- und Garantiedatum, Lizenzen | Netzwerkgeräte mit Inventar verknüpfen (Seriennummer bzw. MAC). Lifecycle- und Garantiedaten anzeigen statt doppelt pflegen. | `inventory:read` | M1 |
| Wartungsverträge: Typ, Status, Laufzeit, **Leistungsmerkmale** | Steuert, was Portflow beim Kunden darf, z. B. „Monitoring“, „Schwachstellen-Scan beauftragt“ (siehe 07 § 3.5) | `contracts:read` | M1 |

Klärung mit Cybertools (04.12.2026):
- **MAC-Adressen**: Sie sind jetzt am Inventargerät hinterlegt, mehrere möglich. Die API gibt sie normalisiert als `AA:BB:CC:DD:EE:FF` aus, `?mac=` findet ein Gerät unabhängig von der Schreibweise.
- **Adressen**: Sie sind strukturiert (Straße, Zusatz, PLZ, Ort, Land, Koordinaten), dazu optional eine Lieferanschrift. **Es gibt nur einen Standort pro Kunde.** Einsatzorte hängen in Cybertools an Projekten.
  - Folge für Portflow: Die Tabelle `site` gehört Portflow.
  - Beim ersten Abgleich eines Kunden wird ein Standard-Standort aus der Kundenadresse angelegt (inkl. Koordinaten). Weitere Standorte werden in Portflow gepflegt.
  - Mehrere Standorte pro Kunde in Cybertools sind dort für M2 vorgemerkt. Dann wird der Abgleich auf diese Standorte umgestellt.
- **Leistungsmerkmale**: Sie sind jetzt an Vertrag und Vertragsvorlage anklickbar. Vorgaben: `monitoring`, `network_scan`, `vulnerability_scan`, `backup`, `patch_management`, `remote_support`, `onsite_support`, `network_documentation`, dazu eigene Merkmale.

Verwendung der Leistungsmerkmale in Portflow:

| Merkmal | Wirkung in Portflow |
|---|---|
| `network_documentation` | Kennzeichnung „Doku vertraglich vereinbart“. Kein Sperrkriterium, denn interne Doku ist für alle Kunden erlaubt. Steuert den Kundenreport (PDF) und die Wiki-Seite (M2). |
| `monitoring` | Regelmäßige Abgleiche (UniFi/SNMP) mit automatischen Benachrichtigungen bei Drift bzw. Ausfall |
| `network_scan` | Erlaubt aktive Discovery-Jobs (nmap, #63) |
| `vulnerability_scan` | Erlaubt aktive Schwachstellen-Scans (07 § 3.3) |

Ohne das jeweilige Merkmal sperrt Portflow die zugehörigen Job-Typen serverseitig für den Kunden. Lesende Abfragen, die ein Techniker selbst auslöst (UniFi bzw. SNMP), sind nicht gesperrt.

## 3. Was Portflow in Cybertools schreibt

| Daten | Zweck | Recht | Prio |
|---|---|---|---|
| Doku-Link je Kunde bzw. Standort (Upsert über `source` + `external_key`) | Im Kunden-Wiki steht automatisch „Netzwerkdokumentation → Portflow“ | `documentation-links:write` | M1 |
| Generierte Wiki-Seite „Netzwerkübersicht“ je Standort (Markdown: Racks, Switches, VLANs, IP-Bereiche, letzter Scan) | Durch die Wiki-Versionierung entsteht nebenbei eine Historie. Lesbar auch für Kollegen ohne Portflow-Zugang. | `documentation-pages:write` (nur eigener Ordner, z. B. `Netzwerk/`) | M2 |
| Aufgaben aus Befunden (Schwachstelle, Drift, Firmware veraltet) mit `external_ref` (idempotent) | Befunde landen im normalen Arbeitsfluss bzw. in der Zeiterfassung | `tasks:write` | M2 |

Nicht vorgesehen: Portflow schreibt keine Kunden und keine Inventarstammdaten. Unbekannte Geräte, die UniFi oder ein Scan findet, stehen in Portflow in einer Liste „nicht im Inventar“ und werden in Cybertools bewusst angelegt.

## 4. Token-API in Cybertools (umgesetzt, M1)

Maßgeblich ist `docs/API.md` im Cybertools-Repository. Die Abweichungen gegenüber dem ursprünglichen Vorschlag sind übernommen.

- **Basis**: `/api/v1/…`, ausschließlich per Sanctum-Token. Eine Browser-Sitzung allein bekommt dort 401.
- **Zugang**: In Cybertools unter Einstellungen → Integrationen → API-Zugänge, Name „Portflow“. Der Token wird nur einmal angezeigt, kann neu ausgestellt und gesperrt werden.
- **Endpunkte**:
  ```
  GET    /api/v1/customers                    customers:read
  GET    /api/v1/customers/{id|kundennummer}
  GET    /api/v1/customers/{id}/contacts      contacts:read   (bereits in M1 verfügbar)
  GET    /api/v1/devices?customer_id=&serial=&mac=   Inventar lesen
  GET    /api/v1/contracts?customer_id=       contracts:read
  PUT    /api/v1/documentation-links          Doku-Links schreiben (Upsert)
  DELETE /api/v1/documentation-links          Doku-Link entfernen
  ```
  Die genauen Ability-Namen stehen in `docs/API.md`.
- **Abgleich**:
  - Listen mit `page`/`per_page` (max. 200), `updated_since`, `include_deleted=1`.
  - **`meta.server_time`** aus der Antwort wird als nächster `updated_since` gespeichert. Portflow nutzt also die Server-Uhr von Cybertools und nie die eigene, das vermeidet Lücken durch Zeitversatz.
- **Doku-Links**:
  - Eindeutig über Zugang + `external_key`, erneutes Senden aktualisiert den Link.
  - In Cybertools erscheinen sie als Schaltflächen auf der Kundenseite.
  - Portflow verwendet `external_key = "portflow:customer"` bzw. `"portflow:site:{uuid}"`.

### Sync-Job in Portflow (Rewrite, M1)
1. Scheduler alle 15 Minuten: `customers`, `contracts` und `devices` jeweils mit `updated_since` = letzte gespeicherte `meta.server_time` je Ressource. Alles läuft durch alle Seiten.
2. Kunden: Upsert über die Cybertools-ID, die Kundennummer wird angezeigt. Ein gelöschter bzw. inaktiver Kunde wird in Portflow **archiviert** (Daten bleiben, Sensoren und Jobs werden gestoppt), nicht gelöscht.
3. Verträge: Leistungsmerkmale je Kunde zusammenfassen (Vereinigung aller aktiven Verträge).
4. Inventar: Abgleich mit Portflow-Geräten über MAC, dann Seriennummer. Treffer werden verknüpft (`cybertools_device_id`). Geräte ohne Treffer kommen in die Liste „nicht im Inventar“.
5. Nach dem ersten erfolgreichen Abgleich eines Kunden wird der Doku-Link per `PUT documentation-links` gesetzt.
6. Fehler (401, 5xx, Timeout): Retry mit Backoff. Bei 401 erhält der Admin eine Benachrichtigung („Cybertools-Token gesperrt oder abgelaufen“). Der gespeicherte Zeitpunkt wird erst nach vollständigem Erfolg weitergeschoben.

Token-Ablage: `CYBERTOOLS_URL` und `CYBERTOOLS_TOKEN` in der `.env` des Rewrites (Dateirechte `0600`, siehe S-03).

### Noch nicht gebaut (Cybertools, M2)
Doku-Seiten schreiben, Aufgaben anlegen, Webhooks, Abfragen von Cybertools an Portflow, mehrere Standorte pro Kunde.

## 5. Was Cybertools von Portflow lesen kann (Gegenrichtung, M2)

Portflow bietet dieselbe Token-Logik an:
- `GET /api/v1/customers/{kundennummer}/summary`: Anzahl Geräte und Ports, offene Drift, letzter Scan, Schwachstellen-Zusammenfassung → Kachel auf der Kundenseite in Cybertools.
- `GET /api/v1/lookup?serial=|mac=`: „Wo hängt dieses Gerät?“ (Switch, Port, Dose, Raum) → Anzeige auf der Inventarseite in Cybertools.

Deep-Links in beide Richtungen: Cybertools `/customer/{id}` bzw. Gerät, Portflow `/customers/{kundennummer}` bzw. Gerät.
