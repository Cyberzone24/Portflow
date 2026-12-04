# Testprotokoll

Testzeitraum: 04.12.2026 · Testgegenstand: Branch `DEV` (`b30287e`) · Umgebung: Debian-Container ohne systemd, Lighttpd 1.4.74, PHP 8.3-FPM, PostgreSQL

## 1. Installation per `installer.sh`

| Schritt | Ergebnis | Befund |
|---|---|---|
| Container hat kein systemd | Shim `/usr/local/bin/systemctl` → `service` (nur Testumgebung) | – |
| `installer.sh --non-interactive --git-ref DEV --target-dir /var/www/html ...` | Abbruch `HTTP: unbound variable` | B-01. Workaround: `HTTP='$HTTP' bash installer.sh ...` |
| Zweiter Lauf | Abbruch: Zielverzeichnis nicht leer (`index.lighttpd.html` des Pakets) | B-04. Workaround: Verzeichnis geleert |
| Dritter Lauf | Installation durch, DB `portflow` angelegt, Lighttpd plus PHP-FPM aktiv | – |
| Prüfung | `ssh`/`sshpass` nicht installiert, Automation-SSH ist damit nicht nutzbar | B-15 |

## 2. Web-Setup (Playwright, Screens `setup_0..5.png`)
- Setup-Assistent durchlaufen: DB-Verbindung, Basis-URL, Admin-Konto.
- Danach: `.env` ist `0644` (S-03), `PORTFLOW_REGISTER=TRUE` (S-02).
- Admin-Login schlägt fehl, weil das Konto auf Mail-Aktivierung wartet (B-03). Workaround: `UPDATE users SET activation_code='activated'`.
- Sonderzeichen im Passwort werden durch `FILTER_SANITIZE_SPECIAL_CHARS` verändert (B-14).

## 3. Testdaten (`seed.py`, generische API)
- Kunde „Kunde Muster GmbH“ (Region) → Hauptgebäude → 0.01 Serverraum → Rack A; Raum 1.04
- `SW-CORE-01` (switch) mit Port 1–8 plus Mgmt-Port (MAC `aa:bb:cc:00:00:01`)
- `PP-A` (patchpanel) mit Ports `1.4/G.15`–`1.4/G.18`, Verbindung SW Port 1 ↔ PP `1.4/G.15`
- **Aufwand: 43 API-Calls** für diese Grunddaten (Metadata und Entität jeweils getrennt)
- Testbenutzer `eve` mit Rolle `user` ohne API-Rechte

## 4. UI-Durchlauf (Playwright, Screens `page_*.png`, `set_*.png`, `rep_*.png`)
| Bereich | Ergebnis |
|---|---|
| ITAM Listen und Formulare | Laden ok. **Suche ohne Wirkung** (10 → 10 Zeilen), weil Lighttpd den Query-String verwirft (B-05). Nach dem Fix `${qsa}` in der Lighttpd-Config: 10 → 2 Zeilen. |
| ITAM Initial-Load | Lädt u. a. `metadata?limit=20000`, `device_port?limit=50000` (B-13) |
| Verbindung anlegen per UI | **9 Aktionen, 2 POSTs** (Metadata, dann Connection), nicht transaktional. Dropdown „Source“ zeigt nur freie Ports. |
| Portview | Ketten werden angezeigt, Teilkette ohne PP-Port (B-12) |
| 3D-Ansicht | Rack, Geräte, Gewicht ok |
| Reports | Runs, Nodes, Topologie ok. **Drift und Stale leer** (B-06), obwohl die View `device_port_drift` 3 Einträge hat |
| Settings | Account, Access Management, Notifications, Changelog, Updater, Configuration erreichbar. Inventory-Speichern nur per JS-Funktion. |
| Automation | Profile und Templates sichtbar, SSH-Test scheitert ohne `sshpass` (B-15) |
| Anhänge | Upload ok, Abruf unter `/data/...` liefert **403** (B-08) |
| Interne Dateien | `schema_smoke.php` (führt aus, 500), `db_tables.json`, `automation.json`, `AI_*.md`, `Mockup.html` abrufbar (S-04) |

## 5. CLI mit echtem LLDP-Frame
Aufbau:
- veth-Paar `pf-a`/`pf-b` (`iproute2`).
- `lldp_send.py` (scapy) sendet LLDP mit Chassis-MAC `aa:bb:cc:00:00:01`, SysName `SW-CORE-01`, SysDesc `USW-Pro-24-PoE, 7.1.66`, PortID/PortDesc variabel.
- CLI (`pfcli`) in einer venv gegen `http://localhost`.

| Test | Aufruf | Ergebnis |
|---|---|---|
| 0 | Erster Start ohne libpcap | Traceback in `scapy.sniff` (B-10). Danach `libpcap0.8` installiert. |
| 1 | `record --room 1.04 --outlet 1.4/G.16 --expected-device "Drucker EG" --expected-type printer`, LLDP Port 2 | ✅ 1 Call: Dose `1.4/G.15-16` angelegt (net_outlet), PP `1.4/G.16` ↔ Dose, PP ↔ SW Port 2, Dose ↔ „Drucker EG“/eth0 (Ist=Soll). **Anzeige „System name“ = sysDescr** (B-09). |
| A | Gleiche Dose, LLDP Port 3, **ohne** `--force` | „switch replaced“: alte Verbindung zu Port 2 ersetzt, obwohl kein `--force` angegeben war (B-07) |
| B | Neue Dose `1.4/G.18`, LLDP Port 99 (existiert nicht) | HTTP 404 „Switch port could not be resolved“. **Trotzdem Dose `1.4/G.17-18` angelegt** (Geräte 4 → 5), Teilschreibung (B-02) |
| Rechte | Benutzer `eve` (Rolle user): `GET /api/device` → 403, `POST record_link` → **200**, Verbindung geschrieben | S-01 |
| Raum | Code-Review `cli_find_room`: global, ohne Typfilter, `LIMIT 1` | B-20 |

Ergebnis Test 1 in der DB:
```
 src_dev     | src_port | dst_dev     | dst_port | has_expected
 1.4/G.15-16 | 1.4/G.16 | Drucker EG  | eth0     | t
 PP-A        | 1.4/G.16 | 1.4/G.15-16 | 1.4/G.16 | f
 PP-A        | 1.4/G.16 | SW-CORE-01  | Port 2   | f
 SW-CORE-01  | Port 1   | PP-A        | 1.4/G.15 | f
```

## 6. SNMP
- Aufbau: `snmpd` auf 127.0.0.1, Community `public`, `sysName LAB-SW`. Switch in den Automation-Settings mit SNMP v2c eingetragen.
- Scan: 6 Interfaces erkannt, 3 Befunde. Speed und MAC wurden in `device_port` übernommen, `device_port_snmp_state` ist gefüllt.
- View `device_port_drift`: 3× `speed-mismatch`. Report-UI zeigt sie nicht an (B-06). Der Fehler steht nur als INFO im Log (B-18).
- Secrets sind in der Prozessliste sichtbar (`snmpwalk -c ...` bzw. `-A/-X`) (S-08).

## 7. Nicht getestet
| Funktion | Grund |
|---|---|
| Mailversand, Passwort vergessen, Telegram | Kein Mailserver bzw. keine Tokens im Test |
| SSH-Automation gegen echten Switch | Keine Hardware. Logik per Code-Review geprüft, siehe 03 § 3.6. |
| Huawei-Erweiterungsmodul | Keine Hardware |
| Updater (Git-Pull) | Bewusst nicht ausgeführt, nur Code-Review (S-09) |
| UniFi | DEV hat keine UniFi-API-Anbindung, nur SSH-Profil `ubiquiti_unifi` |

Hinweis: Alle Workarounds (systemctl-Shim, Lighttpd-`${qsa}`, Aktivierung per SQL) betreffen nur die Testinstanz. Im Repository wurde nichts geändert.
