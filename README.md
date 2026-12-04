# Portflow

Netzwerkdokumentation für Cyberzone: Kunden, Standorte, Switches, Ports, Patchfelder, VLANs.
Daten kommen per UniFi-API, SNMP und dem LLDP-CLI. Kunden, Verträge und Inventar werden mit Cybertools abgeglichen.

> **Branch `rewrite`**: Neuaufbau auf dem Stack von Cybertools. Der Stand ist **M1 (Grundgerüst)**.
> Analyse des alten Stands, Konzept und Planung stehen in [`docs/analyse/`](docs/analyse/).

## Stand M1

| Bereich | Inhalt |
|---|---|
| Grundgerüst | Laravel 12, PHP 8.4, nwidart-Module, PostgreSQL, Vue 3 + Vite + Tailwind 4 + Pinia, Docker (FrankenPHP: web, queue, scheduler, db), CI |
| Anmeldung | FreeIPA per LdapRecord (gleiche Konten wie Cybertools), FreeIPA-Gruppen → Rollen, lokales Notfall-Admin-Konto, API-Tokens (`read`/`write`) |
| Rechte | Rollen Administrator, Techniker, Leser. Kundenzugriff je Benutzer einschränkbar. Alle Änderungen landen im Aktivitätsprotokoll. |
| Kunden und Standorte | Kunden kommen aus Cybertools, sonst lokal. Mehrere Standorte je Kunde, der Hauptstandort wird aus der Kundenanschrift angelegt. |
| Cybertools | Abgleich alle 15 min: Kunden, Verträge (→ Leistungsmerkmale), Inventar mit MACs. Doku-Link je Kunde wird in Cybertools gesetzt. |
| UniFi | Konsolen je Kunde (lokal oder Cloud Connector), Verbindungstest, Spike-Befehl `unifi:probe` |

Noch nicht portiert (folgt in M2): Netzwerkdomäne (Räume, Racks, Geräte, Ports, Patchfelder, Verbindungen, `record_link`), SNMP, Journal, Anbindung des CLI an die neue API.

## Module

```
Modules/
  UserManagement   Anmeldung (FreeIPA/lokal), Rollen, Benutzer, API-Tokens
  Customers        Kunden, Standorte, Zuordnung Benutzer ↔ Kunde
  Cybertools       Token-API-Client, Abgleich, Doku-Links
  Unifi            Konsolen, API-Client, Probe (Spike)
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

## CLI

Das LLDP-Erfassungswerkzeug liegt unverändert in [`cli/`](cli/). Die Anbindung an die neue API (`/api/v1`, Token aus *API-Tokens*) folgt mit der Netzwerkdomäne in M2.

## Lizenz

Siehe [LICENSE](LICENSE).
