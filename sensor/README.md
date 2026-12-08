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
apt install nmap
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

Ziele und Ausschlüsse kommen vom Master und werden dort gegen die dokumentierten IP-Bereiche des Kunden geprüft. Der Sensor akzeptiert zusätzlich nur IPv4-Adressen und -Netze und ruft nmap ohne Shell auf. Ergebnisse für Adressen außerhalb des Auftrags verwirft der Master.

## Entwicklung

```bash
pip install -e . pytest
python -m pytest -q tests
```
