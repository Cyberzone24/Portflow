# Portflow CLI (`pfcli`)

Werkzeug für die Dosen-Erfassung vor Ort: Laptop an die Dose, einen LLDP-Frame des Switches mitschneiden, Raum
und Dose eingeben, optional das Endgerät notieren, später übertragen. Die Datensätze liegen bis zum Übertragen
in einer lokalen Warteschlange und lassen sich prüfen, ändern oder löschen.

```
Laptop ──[LLDP]── Switch                      Portflow
   │                                             ▲
   │   pfcli record (offline möglich)            │  POST /api/v1/customers/{id}/links
   │   …                                         │  pfcli sync (erst Vorschau, dann schreiben)
   └──────────────── SQLite-Warteschlange ───────┘
```

## Installation

### Linux / macOS

```bash
cd cli
python3 -m venv .venv && source .venv/bin/activate
python -m pip install --upgrade pip          # editierbare Installation braucht pip ≥ 21.3
pip install -e .
```

Für den Mitschnitt braucht der Python-Interpreter unter Linux Raw-Socket-Rechte (einmalig):

```bash
sudo setcap cap_net_raw,cap_net_admin=eip "$(readlink -f "$(which python3)")"
```

libpcap wird empfohlen (Debian/Ubuntu: `sudo apt install libpcap0.8`). Ohne libpcap schneidet das CLI unter
Linux trotzdem mit und filtert die Frames selbst.

### Windows

1. [Npcap](https://npcap.com/) mit „WinPcap API-compatible mode“ installieren.
2. Python **3.10 oder neuer** installieren, z. B. `winget install Python.Python.3.12`
   (bei der Installation „Add python.exe to PATH“ anhaken).
3. PowerShell **als Administrator** öffnen (der Mitschnitt braucht das unter Windows):

   ```powershell
   cd pfad\zu\Portflow\cli
   python -m venv .venv
   .\.venv\Scripts\activate
   python -m pip install --upgrade pip setuptools wheel
   pip install -e .
   ```

   `pip install -e .` muss im Ordner **`cli`** laufen, dort liegt die `pyproject.toml`.

## Anmeldung

Das CLI meldet sich mit einem **API-Token** an, nicht mit Benutzername und Passwort.

1. In Portflow: *Profil → API-Tokens → Neues Token*, Berechtigung **Lesen und schreiben**.
2. Einrichten (das Token wird verdeckt abgefragt und im Schlüsselbund des Betriebssystems gespeichert,
   unter Linux in `~/.config/portflow-cli/config.json` mit Rechten `600`):

   ```bash
   pfcli login --url https://portflow.example
   pfcli customer            # Standardkunde auswählen (oder: pfcli customer 10042)
   ```

Ein Token mit nur „Lesen“ wird beim Übertragen mit `403` abgelehnt.

## Ablauf

```bash
# vor Ort, Laptop an der Dose
pfcli record --iface eth0 --room 1.04 --outlet 1.4/G.15
#   fragt nach Endgerät (Typ, Name, MAC) und wartet auf einen LLDP-Frame

# mehrere Dosen hintereinander, ohne Serververbindung
pfcli record --iface eth0 --room 1.04 --outlet 1.4/G.17
pfcli record --iface eth0 --room 1.05 --outlet 1.4/G.19 --customer 10043

# zurück im Netz
pfcli sync --dry-run        # nur Vorschau vom Server
pfcli sync                  # übertragen
```

Weitere Befehle:

```bash
pfcli status                # Server, Benutzer, Standardkunde, Warteschlange
pfcli list [--status failed]
pfcli show 12
pfcli edit 12               # alles außer dem LLDP-Mitschnitt ändern, danach wieder „offen“
pfcli edit 12 --force       # Ersetzen bestehender Verbindungen für diesen Datensatz erlauben
pfcli delete 12
pfcli purge                 # übertragene Datensätze entfernen
pfcli logout
```

Ohne Rückfragen (Skripte):

```bash
pfcli record --iface eth0 --room 1.04 --outlet 1.4/G.15 \
    --expected-device "Drucker EG" --expected-type printer --expected-mac 00:11:22:33:44:55 --sync
```

Gerätetypen: `notebook`, `desktop`, `thinclient`, `phone`, `printer`, `access_point`, `camera`, `iot`, `server`,
`storage`, `switch`, `router`, `firewall`, `ups`, `pdu`, `other`.

## Was beim Erfassen passiert

- Ein einzelner Dosen-Port wie `1.4/G.16` wird zur Doppeldose `1.4/G.15-16` ergänzt. Beide Ports landen an
  einem Gerät vom Typ „Netzwerkdose“, verbunden wird nur der aufgenommene Port.
- Bei direkter Eingabe einer Doppeldose (`1.4/G.15-16`) fragt das CLI, welcher Port aufgenommen wurde.
- `--no-lldp` erfasst ohne Mitschnitt (nur Dose ↔ Patchpanel), z. B. für tote Dosen.
- Der Server sucht den Raum beim gewählten Kunden, das Patchpanel nach Nähe zum Raum und den Switch über
  Chassis-MAC, System-Name oder Management-IP aus dem LLDP-Frame.

## Konflikte

`pfcli sync` fragt den Server je Datensatz zuerst nach einer **Vorschau** (`dry_run`). Würden bestehende
Verbindungen ersetzt (z. B. Patchpanel-Port bisher an Switch-Port 2, jetzt an Port 3), zeigt das CLI die
betroffenen Verbindungen und fragt nach. Ohne Zustimmung bleibt der Datensatz „fehlgeschlagen“ mit Hinweis.

- `pfcli sync --force` ersetzt ohne Rückfrage.
- `pfcli sync --yes` fragt nie; Konflikte bleiben dann offen.
- `pfcli record --force` bzw. `pfcli edit <id> --force` erlaubt das Ersetzen für einen Datensatz.

Fehler wie „Raum nicht gefunden“ oder „Switch aus LLDP nicht gefunden“ kommen als Klartext zurück. Der
Datensatz bleibt dann zum Korrigieren mit `pfcli edit` erhalten.

## Schnittstelle

| Methode | Pfad | Zweck |
|---|---|---|
| GET | `/api/user` | Token prüfen |
| GET | `/api/v1/customers?search=` | Kunde über Nummer oder Name finden |
| POST | `/api/v1/customers/{id}/links` | Dose erfassen (`room`, `outlet_caption`, `recorded_port`, `outlet_ports`, `lldp`, `expected_device{name,type,mac}`, `force`, `dry_run`, `source=cli`) |

Datensätze älterer CLI-Versionen (DEV-API) werden beim Übertragen automatisch umgesetzt.

## Dateien

| Zweck | Linux | Windows |
|---|---|---|
| Einstellungen | `~/.config/portflow-cli/config.json` | `%APPDATA%\portflow-cli\config.json` |
| Warteschlange | `~/.local/share/portflow-cli/queue.sqlite3` | `%LOCALAPPDATA%\portflow-cli\queue.sqlite3` |

## Tests

```bash
pip install pytest
python -m pytest tests
```

## Einzelne ausführbare Datei

```bash
pip install pyinstaller
pyinstaller --onefile -n pfcli portflow_cli/__main__.py
```

`dist/pfcli` bzw. `dist/pfcli.exe` läuft ohne Python-Installation, braucht für den Mitschnitt aber weiterhin
Raw-Socket-Rechte.
