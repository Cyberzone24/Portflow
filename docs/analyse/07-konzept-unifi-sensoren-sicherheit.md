# Konzept: UniFi-Selbstdokumentation, Sensoren, Schwachstellen- und Konfigurationsprüfung

Stand: 04.12.2026 · Status: Konzept. Die UniFi-API-Details werden im ersten Spike gegen echte Kundenkonsolen verifiziert.

## 1. Gemeinsame Grundlage: Collector-Schicht

Alle Datenquellen liefern **Ist-Daten** in dasselbe Modell. Der Abgleich (Reconciler) und die Drift-Erkennung aus 03 § 3.4–3.5 bleiben quellenunabhängig.

```
Quelle (Treiber)            liefert
──────────────────────────  ────────────────────────────────────────────────────
UniFi (Controller-API)      Geräte, Ports, Port-Profile/VLANs, LLDP, Clients, PoE, Firmware, Netze, WLANs
SNMP                        wie heute (IF-MIB, Q-BRIDGE, FDB, ARP, LLDP, PoE, ENTITY)
SSH-CLI                     Config-Backup (#53), Änderungen (Automation)
Discovery (nmap)            lebende Hosts, offene Dienste je IP-Bereich (#63)
Schwachstellen-Scanner      Befunde je Host/Dienst (siehe § 3)
```

Jede Ausführung ist ein **Job**: Ziel, Treiber, Zugangsdaten-Referenz und Ergebnis. Jobs laufen entweder im Portflow-Server (eingebauter „lokaler Sensor“) oder auf einem Sensor beim Kunden. Beides nutzt denselben Codepfad.

## 2. UniFi-Integration (Selbstdokumentation)

### 2.1 Zugriffswege
| Weg | Beschreibung | Einsatz |
|---|---|---|
| **Cloud Connector** über `api.ui.com` | Site-Manager-API-Key. Aufrufe an `https://api.ui.com/v1/connector/consoles/{console-id}/…` werden zur Konsole beim Kunden durchgereicht. Es ist **kein Sensor und keine Portfreigabe nötig**. Die Latenz ist höher (Community-Angaben: ca. 0,8 s pro Aufruf). | Standard für alle UniFi-Kunden mit Konsole im UI-Account |
| **Lokale Network-API** (`/proxy/network/integration/v1/…`, `X-API-Key`) | API-Key aus der Konsole (Network → Integrations) | Über Sensor beim Kunden oder bei direkt erreichbaren bzw. selbst gehosteten Controllern |
| **Klassische, inoffizielle Controller-API** (`/proxy/network/api/s/{site}/…`) | Deutlich mehr Details (u. a. `port_table` mit LLDP je Port, Port-Overrides, MAC-Tabellen). Inoffiziell, kann sich mit Updates ändern. | Nur wo die offizielle API Daten nicht liefert, gekapselt in einem eigenen Adapter |

**Spike-Aufgabe (M1, vor Implementierung):** Gegen 2–3 echte Kundenkonsolen prüfen, welche Daten die offizielle Integration-API (lokal und über den Connector) liefert:
- Port-Liste je Switch
- VLAN bzw. Port-Profil je Port
- LLDP-Nachbarn
- Clients mit Switch-Port
- Uplink-Topologie
- Firmware

Daraus folgt, wie viel der inoffizielle Adapter abdecken muss.

### 2.2 Was automatisch dokumentiert wird
| UniFi-Daten | Portflow-Modell | Regel |
|---|---|---|
| Konsole bzw. Site | `site` des Kunden (einmalige Zuordnung Konsole/Site → Kunde/Standort) | Manuell zuordnen, danach automatisch |
| Switches, APs, Gateways (Modell, MAC, Seriennummer, IP, Firmware, Name) | `device` plus Mgmt-Port (Ist) | Neues Gerät wird angelegt, Raum bzw. Rack bleibt leer, bis jemand es zuordnet („Eingangskorb“). Der Abgleich mit Cybertools-Inventar läuft über Seriennummer bzw. MAC. |
| Ports (Name, Speed, Up/Down, PoE-Leistung, Port-Profil, native VLAN, tagged VLANs) | `device_port`, `device_port_vlan`, `device_port_snmp_state` | Schreibt nur Ist. Soll wird bei der Ersterfassung einmalig übernommen, danach erzeugt jede Abweichung Drift. |
| LLDP je Port, Uplink-Topologie | `device_port_neighbor`, Topologiekarte (#54) | Logische Verbindung. Der physische Kabelweg (PP, Dose) bleibt Erfassungsaufgabe. |
| Clients (MAC, IP, Hostname, VLAN, Switch-Port bzw. AP) | `device_port_node` | Wie FDB/ARP heute |
| Netzwerke (VLAN-ID, Subnetz, DHCP-Bereich, Gateway) | `vlan`, `ip_range` | Vollautomatisch |
| WLANs (SSID, Sicherheit, VLAN, Gast-Isolation) | Neu: `wlan` | Vollautomatisch, Grundlage für Config-Checks |
| Firmware-Stände | `device` plus Lifecycle | Grundlage für Update- und CVE-Prüfung |

Änderungen zwischen zwei Abgleichen erscheinen im Journal (z. B. „Port 12: Profil Office → Gast“, „neues Gerät USW-Lite-8 aufgetaucht“) und optional als Benachrichtigung (#49).

### 2.3 Erfassung ohne LLDP-Laptop
Bei UniFi kennt der Controller die MAC jedes Clients samt Switch-Port. Daraus ergibt sich ein Erfassungsweg nur mit dem Smartphone (PWA, offlinefähig wie Cybertools):
1. Techniker wählt Raum und Dose und tippt „Erfassen“.
2. Er steckt ein beliebiges Gerät (Notebook, Tester, Drucker) an die Dose.
3. Portflow beobachtet den Controller. Taucht eine neue MAC auf, sind Switch und Port aufgelöst, und `record_link` läuft serverseitig.

Das CLI mit LLDP bleibt für Nicht-UniFi-Umgebungen erhalten.

### 2.4 Schreiben über UniFi (M2)
- Port-Profil bzw. VLAN setzen, Port deaktivieren, PoE-Cycle (#14), Gerät neu starten.
- Immer über den Controller, weil er lokale Änderungen am Switch überschreibt.
- Eingebunden in die bestehende Automation-Queue mit Vorschau, Rechten, Audit und Rollback (vorheriges Profil merken).

## 3. Schwachstellen- und Konfigurationsprüfung

### 3.1 Zwei Stufen
| Stufe | Was | Aufwand und Risiko | Prio |
|---|---|---|---|
| **Konfigurationsprüfung (passiv)** | Regeln über die Daten, die Portflow ohnehin sammelt (UniFi, SNMP, Config-Backups) | Gering, kein zusätzlicher Netzwerkverkehr beim Kunden | **M2** |
| **Schwachstellen-Scan (aktiv)** | Discovery und Dienst-Scan pro IP-Bereich, Abgleich mit CVE-Daten, gezielte Checks | Höher. Braucht Sensor, Scan-Fenster und Beauftragung durch den Kunden | **M3** (Discovery #63 bereits M2) |

### 3.2 Konfigurationsprüfung: Beispielregeln
Regeln sind versioniert, haben einen Schweregrad und sind je Kunde abschaltbar bzw. akzeptierbar (mit Begründung und Ablaufdatum).
- Firmware älter als N Versionen bzw. mit bekannter CVE (Abgleich Modell plus Version gegen Hersteller-Advisories bzw. NVD-CPE)
- SNMP v1/v2c mit Community `public`/`private`, Telnet bzw. HTTP-Management aktiv, SSH mit Passwort statt Schlüssel
- Management-VLAN = Client-VLAN, Geräte-Management im Gast-VLAN erreichbar
- WLAN: WPA2-TKIP/offen, Gast-WLAN ohne Client-Isolation, Gast-VLAN nicht getrennt
- Ungenutzte Ports aktiv und im Standard- bzw. Office-VLAN (Abgleich mit Portflow: Port ohne dokumentierte Verbindung)
- Unbekannte Geräte im Netz (Client-MAC weder im Portflow-Soll noch im Cybertools-Inventar)
- Config-Drift zum letzten freigegebenen Backup (#53)

### 3.3 Aktiver Scan
- Discovery: `nmap` Ping- bzw. ARP-Scan und Top-Ports je `ip_range`. Ergebnis: Hosts und Dienste werden mit `device_port_ip` bzw. Clients abgeglichen.
- Schwachstellen: in dieser Reihenfolge prüfen und im Spike bewerten:
  1. `nmap` mit Versionserkennung plus CVE-Abgleich (leichtgewichtig)
  2. Nuclei (Templates für Web und Dienste)
  3. Greenbone/OpenVAS als optionales Schwergewicht für Kunden mit entsprechendem Vertrag
- Befunde: Host, Dienst, CVE/Regel, Schweregrad, Erstfund, letzter Fund, Status (offen / akzeptiert / behoben). Sie werden als Aufgabe nach Cybertools übernommen (06 § 3).

### 3.4 Master/Sensor-Architektur
```
Portflow (Master)  ◀── HTTPS, nur ausgehend vom Sensor ──  Sensor beim Kunden (Docker, VM, Raspberry Pi, Proxmox-LXC)
  - Job-Planung, Zugangsdaten (verschlüsselt)               - holt Jobs (Long-Polling), führt aus
  - Ergebnisse, Befunde, Reports                            - SNMP, SSH, lokale UniFi-API, nmap, Scanner
  - eingebauter lokaler Sensor                              - liefert Ergebnisse, Heartbeat, Version
```
- **Nur ausgehende Verbindungen** vom Sensor. Beim Kunden sind keine Portfreigaben nötig.
- **Enrollment**: Einmal-Token mit 24 h Gültigkeit, gebunden an Kunde bzw. Standort. Danach hat der Sensor einen eigenen Token, der rotierbar und sofort sperrbar ist.
- **Zugangsdaten**: liegen verschlüsselt im Master. Der Sensor bekommt sie nur je Job und hält sie nur im Speicher.
- **Begrenzung**: Ein Sensor darf nur Ziele seines Kunden bzw. Standorts scannen (Server-seitige Prüfung der IP-Bereiche).
- **Updates**: signierte Container-Images, Version im Heartbeat sichtbar.
- **Implementierung**: Python. Das bestehende CLI (`scapy`, LLDP, Offline-Queue) wird wiederverwendet, dazu `pysnmp`, `nmap`, `httpx`. Ausgeliefert als Docker-Image.

### 3.5 Rechtliches und Betrieb
- Aktive Scans nur mit **schriftlicher Beauftragung**. Technisch abgesichert über die Vertragsmerkmale aus Cybertools (`network_scan` für Discovery, `vulnerability_scan` für Schwachstellen-Scans, siehe 06 § 2). Ohne das jeweilige Merkmal sperrt Portflow die Job-Typen für den Kunden.
- Scan-Fenster und Rate-Limits je Standort. Ausschlusslisten (z. B. Medizintechnik, Produktions-SPS).
- Jeder Scan wird mit Auftraggeber, Zeitraum, Zielen und Ergebnis protokolliert. Daraus entsteht ein PDF-Bericht für den Kunden.
