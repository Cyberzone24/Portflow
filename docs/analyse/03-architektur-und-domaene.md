# Architektur, Datenmodell und Domänenlogik

Dieses Dokument trennt zwei Dinge:
1. **Was nicht übernommen wird**: die technische Architektur.
2. **Was übernommen werden muss**: Datenmodell, Semantik und Algorithmen. Diese Teile sind die eigentliche Spezifikation für den Rewrite.

---

## 1. Ist-Architektur (wird ersetzt)

| Aspekt | Ist-Zustand | Problem |
|---|---|---|
| Struktur | Seiten-PHP: `itam.php` 8.259, `settings.php` 7.926, `automation.php` 2.276, `reports.php` 2.222, `portview.php` 2.370 Zeilen. Controller, SQL, HTML und JS in einer Datei. | Nicht testbar, schwer änderbar. Jede Änderung berührt riesige Dateien. |
| Routing | Je Seite `?action=`/`$_POST['action']`, API über eigenen Router in `api/index.php` | Kein zentrales Routing, keine Middleware für Auth, Rechte oder Validierung |
| API | Generisches Tabellen-CRUD (Tabellenname aus der URL, Spalten aus dem Request) plus einige fachliche Endpoints | Clients müssen fachliche Vorgänge selbst orchestrieren (Metadata, dann Entität). Es gibt keine Transaktionen und keine fachliche Validierung. |
| Persistenz | `DatabaseAdapter::db_query()` (PDO, prepared), Audit-Trail per SQL-Parsing des Query-Strings | Keine Transaktionen, Fehler als INFO geloggt, Audit hängt am Query-Text |
| Schema | `db_tables.json` plus `db_views.txt`, Abgleich und „Repair“ zur Laufzeit | Keine versionierten Migrationen, keine Daten-Migrationen, Rollback unmöglich |
| Konfiguration | `.env` (wird von der App selbst neu geschrieben), `data/automation/settings.json` (verschlüsselt), `data/notifications/*.json`, `data/system/*.json`, DB | Mehrere Wahrheiten. Backups und Mehrinstanzbetrieb sind schwierig. Datei-Queues haben keine Sperren. |
| Externe Kommandos | SSH 4× implementiert (`automation.php`, `settings.php`, `pending_changes_queue.php`, Huawei-Modul), SNMP über CLI-Tools | Duplikate, schwer testbar |
| Frontend | Inline-JS (ITAM rund 3.000+ Zeilen), Tailwind per CDN, Lucide, Three.js für 3D | CDN-Abhängigkeit, kein Build, keine Komponenten |
| Tests | Keine automatisierten Tests, nur Smoke-Skripte | Regressionen wie B-05 und B-06 fallen nicht auf |
| Mandanten | Nicht vorhanden | Siehe B-20 |

## 2. Datenmodell (wird übernommen und bereinigt)

### Kernentitäten

```
metadata (caption, status, description, specification, tags, users, created, changed)
   ▲ 1:1 (jede Entität hat ein metadata-Objekt)
   │
location ──parent_location──▶ location           Typ: 0 Region · 2 Komplex · 4 Gebäude · 6 Raum · 8 Rack
   ▲
device ──location / expected_location──▶ location
   │      type (text), item_group (Stack/Gruppe), template, position/rotation/size (3D)
   ▼
device_port ──device_port_ip──▶ device_port_ip (ip/expected_ip, hostname/expected_hostname, dhcp/expected_dhcp)
   │   speed/expected_speed, mac_address, poe, coupling, type (Code)
   ├──▶ device_port_vlan (1:n): vlan/expected_vlan, tagged/expected_tagged
   ├──▶ device_port_snmp_state (1:1, Scan-Cache)
   ├──▶ device_port_node (n: MAC/IP/Hostname/VLAN, first/last_seen)
   └──▶ device_port_neighbor (n: LLDP remote sys/chassis/port)

connection: device_port_source/destination (Ist) + expected_device_port_source/destination (Soll),
            cable_name, type, length, crossover, speed, item_group

ip_range ◀── vlan
journal (metadata → beliebige Entität), device_lifecycle (event_type, value_date)
snmp_scan_run, pending_changes, changelog, users/role/access
```

### Konventionen, die übernommen werden müssen
- **Soll/Ist-Prinzip**: Jede Eigenschaft, die ein Scan beobachten kann, hat eine `expected_*`-Spalte.
  - Scans schreiben **nur Ist**.
  - Soll ist Operator-Wissen und ändert sich nur durch bewusste Aktionen.
  - Drift ergibt sich aus dem Vergleich Ist ≠ Soll.
- **Patchpanel-Modell**: Ein Patchpanel-Port ist **ein** `device_port` mit **zwei** Verbindungen (zum Switch und zur Dose). Dasselbe gilt für Dosen (`net_outlet`) und Kupplungen (`coupling = true`). Diese Geräte bzw. Ports sind „Durchreichen“.
- **Doppeldose**: Eine Dose ist **ein** Gerät mit mehreren Ports. `1.4/G.15` wird normalisiert zu Gerät `1.4/G.15-16` mit den Ports `1.4/G.15` und `1.4/G.16`.
- **Stacks**: Ein `device` pro Stack-Member, gruppiert über `item_group`. Die Unit-Nummer wird aus der Caption abgeleitet (`-U<n>`), Ports aus `X<unit>/<slot>/<port>`.
- **Status-Codes** (`metadata.status`): 0 Active · 2 Deactivated · 4 Offline · 6 Unused.
- **Port-Typ-Codes** (`device_port.type`): 0 C14 · 1 C20 · 10 RJ45 · 11 SFP · 12 QSFP · 13 MPO · 20 Mgmt · 21 Console · 30 LC · 31 SC · 40 BNC · 99 Other.

### Bereinigungen im Rewrite
- Kodierte Typen (`FLOAT`) werden zu Enums bzw. Referenztabellen. Gerätetyp ist heute Freitext.
- `metadata` als 1:1-Tabelle für jede Entität erzwingt zwei Inserts pro Objekt. Besser ist es, die Felder direkt auf die Entität zu legen (oder ein polymorphes Trait), plus Tags als eigene Tabelle.
- **Neu: Mandant.** `customer` → `site` → bestehende Location-Hierarchie. Alle Entitäten werden kundengebunden, ebenso Rechte pro Kunde.
- Fremdschlüssel-Indizes ergänzen (heute nicht vorhanden).

## 3. Domänenlogik, die 1:1 übernommen und mit Tests abgesichert wird

### 3.1 `record_link` (CLI-Erfassung): `api/cli_record_link.php`

Eingabe: Raum, Dosen-Bezeichnung, aufgenommener Port, Dosen-Ports, optional LLDP-Block, optional Endgerät (Name, Typ, MAC), `force`.

Ablauf:
1. **Dose normalisieren**: Ein einzelner Port wird zum Paar (ungerade/gerade), ein Bereich `15-16` wird in seine Ports aufgelöst.
2. **Raum auflösen**: per Caption (Rewrite: **nur Typ Raum, nur im Kunden bzw. Standort**). Das Gebäude ergibt sich aus der Hierarchie.
3. **Patchpanel-Port auflösen**: Caption = aufgenommener Port bzw. Dosen-Bezeichnung, Scoring nach Nähe in der Location-Hierarchie, eingeschränkt auf das Gebäude.
4. **Dose sicherstellen**: Existiert sie nicht, wird ein `net_outlet` mit allen Ports im Raum angelegt.
5. **Switch auflösen** (falls LLDP vorhanden): SysName, dann Mgmt-IP, dann Chassis-MAC, jeweils mit Gebäude-Präferenz. Danach Stack-Member über `item_group` und Unit aus `X/Y/Z`. Port-Match zuerst exakt auf PortID, PortDesc und PortID ohne Präfix, dann eindeutiges `LIKE`.
   - **Rewrite**: Chassis-MAC zuerst, weil sie am stabilsten ist. Bei UniFi zusätzlich die Controller-Geräte-ID.
6. **Verbindungen setzen**, jeweils „matched / created / replaced“:
   - PP ↔ Switch-Port: Konflikte am PP-Port Richtung Switch bzw. am Switch-Port werden ersetzt.
   - PP ↔ Dosen-Port: Konflikte werden ersetzt, das andere Bein am PP bleibt erhalten.
   - Dosen-Port ↔ Endgerät-Port: Ist und Soll werden gleich gesetzt. Das Endgerät wird wiederverwendet (gleicher Name, Typ, Raum bzw. MAC) oder neu mit `eth0` angelegt.
7. Status der beteiligten Objekte auf „Active“ setzen und einen Journal-Eintrag schreiben.

Für den Rewrite verbindlich:
- **Eine Transaktion** (B-02).
- **Rechteprüfung** (S-01).
- **Kundenkontext** (B-20).
- `force` explizit mit sicherem Default und Dry-Run-Antwort mit Diff (B-07).
- Kabeltyp pro Standort konfigurierbar (B-19).

### 3.2 Cable-Trace: `includes/core/cable_trace.php`
- Start bei Port, Verbindung, Kabel oder Gerät. Richtung `both`/`forward`/`backward`, maximal 16 Hops, Zyklenschutz.
- Ein Port wird „durchquert“, wenn `coupling = true` gilt oder das Gerät eine Durchreiche ist (`patchpanel`, `net_outlet`, `outlet`, `coupler`). Dann wird zur **anderen** Verbindung desselben Ports gesprungen.
- `prefer_expected`: Sind Ist-Endpunkte leer, werden die Soll-Endpunkte genommen.

### 3.3 Portview-Ketten: `includes/core/portview_chains.php`
- Kette = PP ↔ Dose plus passende Verbindung Switch ↔ PP plus Dose ↔ Endgerät.
- Rewrite: Ketten serverseitig per Cable-Trace bzw. rekursivem CTE berechnen und Teilketten vollständig darstellen (B-12, B-13).

### 3.4 SNMP-Scan und Reconciler: `snmp_scanner.php`, `port_reconciler.php`, `AI_SNMP.md`
- OID-Sets: IF-MIB, Q-BRIDGE (PVID, statische und aktuelle Egress/Untagged-Bitmaps), BRIDGE (Port → ifIndex), FDB (MAC → Port), ARP/ipNetToPhysical/ipNetToMedia, ipAddrTable, LLDP-MIB `lldpRemTable`, POWER-ETHERNET-MIB, ENTITY-MIB.
- Matching: `ifName` → Profil-Normalisierung → Port-Caption. Stack-Unit aus `X/Y/Z`. Fallbacks: Alias, Slot-Form, nachgestellte Nummer, mit Ausschluss virtueller Interfaces.
- Schreibt nur Ist-Werte: Speed, MAC, IP, VLANs (PVID und tagged), Nodes (FDB+ARP), Nachbarn (LLDP), Snapshot mit Countern.
- „Heute genutzt“: Counter-Delta > 0 oder oper=up setzt `last_seen_active = heute`. Ab 14 Tagen Inaktivität gilt ein Port als „stale“.
- Endgeräte hinter Durchreichen bekommen die beobachtete MAC/IP gespiegelt.

### 3.5 Drift-Klassen: View `device_port_drift`
`speed-mismatch`, `pvid-mismatch`, `tagged-vlan-mismatch`, `ip-mismatch`, `ip-missing`, `hostname-mismatch`, `dhcp-mismatch`, `name-mismatch`, `neighbor-mismatch`, `neighbor-missing`, `unexpected-neighbor`, `oper-down`, `orphaned-port`, `missing-scan-state`, jeweils mit Schweregrad, Ist- und Soll-Wert.
Aktionen pro Drift: **Soll übernehmen** (Ist wird zu Soll) oder **Korrektur** (Template in die Automation-Queue).

### 3.6 Automation: `automation.json`, `automation.php`, `pending_changes_queue.php`
- Profil = Enter-, Commit- und Save-Sequenz plus SNMP-Defaults. Template = Kommandos mit `{{variablen}}` plus optionalen `rollback_commands`.
- Pipeline in einer Session. Strategien `continue_with_report`, `stop_on_error` (pro Template), `stop_with_rollback`.
- Statusmarker pro Kommando aus einer Fehler-Heuristik über den CLI-Output.
- Rewrite: Treiber-Abstraktion `DeviceDriver` (`SshCliDriver` für Huawei/Aruba/…, `UnifiControllerDriver` für UniFi). Ausführung als Queue-Job mit Lock pro Switch. Die heute hartcodierte Huawei-Zeile `screen-length 0 temporary` wandert ins Profil.

### 3.7 Audit
Jede Änderung mit Benutzer, Quelle, IP, User-Agent, Vorher/Nachher-Diff. Rewrite: auf Modell-Ebene (Events bzw. Observer) statt per SQL-Parsing.
