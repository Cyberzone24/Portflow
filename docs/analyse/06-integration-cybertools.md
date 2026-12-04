# Integration mit Cybertools

Stand: 04.12.2026 · Grundlage: Beschreibung des Cybertools-Aufbaus (Laravel 12, PHP 8.4, nwidart-Module, Vue-3-SPA, Sanctum, spatie/permission, LdapRecord gegen FreeIPA)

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

Offene Fragen an Cybertools:
- Speichert das Inventar MAC-Adressen? Falls nicht: Feld ergänzen. Das ist der zuverlässigste Schlüssel für den Abgleich mit UniFi- und SNMP-Daten.
- Haben Kunden strukturierte Adressen bzw. Standorte?
- Können Verträge Leistungsmerkmale (Flags) tragen?

## 3. Was Portflow in Cybertools schreibt

| Daten | Zweck | Recht | Prio |
|---|---|---|---|
| Doku-Link je Kunde bzw. Standort (Upsert über `source` + `external_key`) | Im Kunden-Wiki steht automatisch „Netzwerkdokumentation → Portflow“ | `documentation-links:write` | M1 |
| Generierte Wiki-Seite „Netzwerkübersicht“ je Standort (Markdown: Racks, Switches, VLANs, IP-Bereiche, letzter Scan) | Durch die Wiki-Versionierung entsteht nebenbei eine Historie. Lesbar auch für Kollegen ohne Portflow-Zugang. | `documentation-pages:write` (nur eigener Ordner, z. B. `Netzwerk/`) | M2 |
| Aufgaben aus Befunden (Schwachstelle, Drift, Firmware veraltet) mit `external_ref` (idempotent) | Befunde landen im normalen Arbeitsfluss bzw. in der Zeiterfassung | `tasks:write` | M2 |

Nicht vorgesehen: Portflow schreibt keine Kunden und keine Inventarstammdaten. Unbekannte Geräte, die UniFi oder ein Scan findet, stehen in Portflow in einer Liste „nicht im Inventar“ und werden in Cybertools bewusst angelegt.

## 4. Vorschlag für die Token-API in Cybertools

Allgemein:
- Sanctum Personal Access Tokens mit den Abilities oben, ein Token pro Fremdsystem.
- Paging (`page`, `per_page`).
- Delta-Abfrage über `updated_since` (ISO 8601), gelöschte bzw. deaktivierte Datensätze über `include_inactive=1` oder Tombstones.

```
GET  /api/customer/customers?updated_since=&page=          customers:read
GET  /api/customer/customers/{id}
GET  /api/customer/customers/{id}/contacts                 contacts:read
GET  /api/inventory/devices?customer_id=&updated_since=&serial=&mac=   inventory:read
GET  /api/contracts/contracts?customer_id=&active=1        contracts:read
PUT  /api/documentation/external-links                     documentation-links:write
     { customer_id, source: "portflow", external_key, title, url }   → Upsert
PUT  /api/documentation/pages                              documentation-pages:write (M2)
     { customer_id, source: "portflow", external_key, folder, title, markdown }
POST /api/tasks/tasks                                      tasks:write (M2)
     { customer_id, title, body, priority, source: "portflow", external_ref, url }  → idempotent über external_ref
```

Webhooks (M2, HMAC-signiert, mit Retry): `customer.created|updated|deactivated`, `inventory.device.assigned|returned` (Gerät beim Kunden ausgegeben → Portflow legt es als **Soll-Gerät** am Kundenstandort an, Status „geplant“), `contract.updated`.
Bis dahin genügt ein Delta-Abgleich alle 15 Minuten über `updated_since`.

## 5. Was Cybertools von Portflow lesen kann (Gegenrichtung, M2)

Portflow bietet dieselbe Token-Logik an:
- `GET /api/v1/customers/{kundennummer}/summary`: Anzahl Geräte und Ports, offene Drift, letzter Scan, Schwachstellen-Zusammenfassung → Kachel auf der Kundenseite in Cybertools.
- `GET /api/v1/lookup?serial=|mac=`: „Wo hängt dieses Gerät?“ (Switch, Port, Dose, Raum) → Anzeige auf der Inventarseite in Cybertools.

Deep-Links in beide Richtungen: Cybertools `/customer/{id}` bzw. Gerät, Portflow `/customers/{kundennummer}` bzw. Gerät.
