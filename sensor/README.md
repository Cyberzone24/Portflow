# Portflow-Sensor

Der Sensor läuft beim Kunden (Docker, VM, Raspberry Pi, Proxmox-LXC) oder als lokaler Sensor neben dem Master.
Er baut **nur ausgehende HTTPS-Verbindungen** zu Portflow auf: Beim Kunden sind keine Portfreigaben nötig.

Ablauf:

1. In Portflow beim Kunden unter *Scans → Sensor einrichten* einen Sensor anlegen. Das Enrollment-Token ist 24 h gültig und nur einmal nutzbar.
2. Sensor starten. Er tauscht das Enrollment-Token gegen ein eigenes Sensor-Token (gespeichert mit Rechten 0600 im Zustandsverzeichnis).
3. Der Sensor meldet sich per Heartbeat, holt Aufträge per Long-Polling (`GET /api/sensor/v1/jobs/next`), führt sie aus und liefert das Ergebnis.

Gesperrte Sensoren (Portflow: *Sperren*) verlieren sofort den Zugang und beenden sich.

## Start mit Docker

```bash
docker run -d --name portflow-sensor --restart unless-stopped --network host \
  -e PORTFLOW_URL=https://portflow.example.de \
  -e PORTFLOW_ENROLLMENT_TOKEN=pfe_… \
  -v portflow-sensor:/var/lib/portflow-sensor \
  ghcr.io/cyberzone24/portflow-sensor:edge
```

`--network host` ist nötig, damit nmap das Kundennetz direkt sieht (ARP, MAC-Adressen). Das Abbild selbst bauen: `docker build -t portflow-sensor sensor/`.

## Ohne Docker

```bash
apt install nmap snmp   # snmp = net-snmp-Werkzeuge für SNMP-Aufträge
pip install ./sensor
PORTFLOW_URL=https://portflow.example.de PORTFLOW_STATE_DIR=/var/lib/portflow-sensor portflow-sensor enroll --token pfe_…
portflow-sensor run
```

| Variable | Bedeutung |
|---|---|
| `PORTFLOW_URL` | Adresse des Masters (Pflicht) |
| `PORTFLOW_ENROLLMENT_TOKEN` | Einmal-Token; nur nötig, solange kein Sensor-Token gespeichert ist |
| `PORTFLOW_STATE_DIR` | Zustandsverzeichnis mit dem Sensor-Token, Standard `/var/lib/portflow-sensor` |
| `PORTFLOW_VERIFY_TLS` / `PORTFLOW_CA_BUNDLE` | TLS-Prüfung abschalten (nur Test) bzw. eigene CA |
| `PORTFLOW_POLL_WAIT` | Long-Polling in Sekunden (Standard 20, der Master begrenzt) |

Befehle: `run` (Dauerbetrieb), `once` (ein Abruf, z. B. zum Testen), `enroll`, `rotate` (neues Token, altes sofort ungültig), `info`.

## Aufträge

| Typ | Ausführung |
|---|---|
| `discovery` | `nmap -oX - -T4 --max-rate … --top-ports … --open -sS|-sT -sV --version-light --exclude … <Ziele>`; Ergebnis: Hosts mit IP, MAC, Hersteller, Hostname und offenen Ports |
| `vulnerability` | wie Discovery, aber Top 1000 Ports und `-sV --version-intensity 7`; Ergebnis zusätzlich mit CPEs je Dienst (CVE-Abgleich im Master). Ist Nuclei installiert und im Auftrag gewünscht, folgt `nuclei` auf allen Web-Diensten (siehe unten) |
| `snmp` | `snmpbulkwalk` je vom Master vorgegebenem Teilbaum (v2c oder v3); Ergebnis: Rohdaten `[Suffix, Typ, Wert]`, ausgewertet im Master. Zugangsdaten kommen nur mit dem Auftrag, liegen während der Abfrage in einer temporären `snmp.conf` (0600) und nie in der Prozessliste. Fähigkeit `snmp`, wenn net-snmp installiert ist |
| `automation` | SSH-Sitzung (paramiko, interaktive Shell) zum Gerät: Profil-Befehle (Paging aus, Konfigurationsmodus), die vom Master gerenderten Befehle je Änderung, Commit, Verlassen, Speichern; Rückfragen wie `[Y/N]` beantwortet das Profil. Fehler werden dem auslösenden Befehl zugeordnet (Ausgabe bis zum nächsten Prompt), Strategie `stop`, `rollback` oder `continue`. Host-Key: Fingerprint wird gemeldet und bei Folgeaufträgen erzwungen. Ergebnis: Status und Ausgabe je Befehl, Protokoll der Sitzung. Zugangsdaten kommen nur mit dem Auftrag. Fähigkeit `automation`, wenn paramiko installiert ist (Abhängigkeit des Pakets) |

### Nuclei

Das Docker-Abbild enthält Nuclei (Version fest im Dockerfile, Prüfsumme des Releases wird beim Bau geprüft). Ohne Docker: Nuclei-Binary in den `PATH` legen. Der Sensor meldet dann die Fähigkeit `nuclei`.

- Nur Web-Dienste aus dem nmap-Lauf (`http(s)://IP:Port`), Schweregrade low bis critical.
- Ausgeschlossen sind Templates mit den Tags `dos`, `fuzz`, `intrusive`, `bruteforce` und `default-login`: kein Lasttest, kein Durchprobieren von Eingaben, kein Raten von Zugangsdaten.
- `-ni`: keine Interactsh-Callbacks über fremde Server, es verlassen keine Daten das Kundennetz außer zum Master.
- Rate höchstens 150 Anfragen/s (bzw. die Rate der Scan-Richtlinie).
- Templates lädt Nuclei beim ersten Lauf von GitHub in das Zustandsverzeichnis (Volume) und hält sie aktuell. Ohne Internetzugang des Sensors bleibt es beim Versionsabgleich, der Master meldet eine Warnung.

Scheitert Nuclei, liefert der Sensor die erkannten Versionen trotzdem und meldet den Fehler als Warnung.

Ziele und Ausschlüsse kommen vom Master und werden dort gegen die dokumentierten IP-Bereiche des Kunden geprüft. Der Sensor akzeptiert zusätzlich nur IPv4-Adressen und -Netze und ruft nmap ohne Shell auf. Ergebnisse für Adressen außerhalb des Auftrags verwirft der Master.

## Entwicklung

```bash
pip install -e . pytest
python -m pytest -q tests
```
