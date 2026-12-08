"""SNMP-Abfrage mit net-snmp (snmpbulkwalk).

Der Sensor läuft generisch: Der Master gibt die zu lesenden Teilbäume vor (``walks``) und wertet die Rohdaten
selbst aus (IF-MIB, Q-BRIDGE, LLDP …). Herstellerbesonderheiten lassen sich so ohne Sensor-Update nachziehen.

Zugangsdaten kommen nur im Auftrag (im Speicher) und gehen über eine temporäre snmp.conf (Modus 0600) an
net-snmp, nie über die Kommandozeile (wäre in der Prozessliste sichtbar).
"""

from __future__ import annotations

import ipaddress
import os
import re
import shutil
import subprocess
import tempfile
import time
from datetime import datetime, timezone
from typing import Any

WALK = "snmpbulkwalk"

AUTH_PROTOCOLS = {"MD5", "SHA", "SHA-224", "SHA-256", "SHA-384", "SHA-512"}
PRIV_PROTOCOLS = {"DES", "AES", "AES-192", "AES-256"}

_LINE = re.compile(r"^(\.?\d+(?:\.\d+)*) = (.*)$")
_OID = re.compile(r"^\.?\d+(?:\.\d+)*$")
_HEX = re.compile(r"^(?:[0-9A-Fa-f]{2}\s*)+")
_NO_VALUE = ("No Such Object", "No Such Instance", "No more variables")


class SnmpError(RuntimeError):
    pass


def binary() -> str | None:
    return shutil.which(WALK)


def version() -> str | None:
    if not binary():
        return None
    try:
        out = subprocess.run([WALK, "-V"], capture_output=True, text=True, timeout=10)
    except (OSError, subprocess.SubprocessError):
        return None
    match = re.search(r"(\d+(?:\.\d+)*)", out.stdout + out.stderr)
    return f"net-snmp {match.group(1)}" if match else "net-snmp"


def config_lines(version: str, credentials: dict[str, Any]) -> list[str]:
    """snmp.conf für die Zugangsdaten (v2c: Community, v3: USM)."""
    def clean(value: Any) -> str:
        text = str(value or "")
        if any(c in text for c in "\r\n\0"):
            raise SnmpError("Ungültige Zeichen in den Zugangsdaten.")
        return text

    if version == "2c":
        community = clean(credentials.get("community"))
        if not community:
            raise SnmpError("Keine Community übergeben.")
        return ["defVersion 2c", f"defCommunity {community}"]
    if version != "3":
        raise SnmpError(f"SNMP-Version „{version}“ wird nicht unterstützt (2c oder 3).")

    user = clean(credentials.get("username"))
    if not user:
        raise SnmpError("Kein SNMPv3-Benutzer übergeben.")
    lines = ["defVersion 3", f"defSecurityName {user}"]
    auth, priv = clean(credentials.get("auth_password")), clean(credentials.get("priv_password"))
    if auth:
        auth_proto = clean(credentials.get("auth_protocol") or "SHA").upper()
        if auth_proto not in AUTH_PROTOCOLS:
            raise SnmpError(f"Unbekanntes Auth-Protokoll „{auth_proto}“.")
        lines += [f"defAuthType {auth_proto}", f"defAuthPassphrase {auth}"]
    if auth and priv:
        priv_proto = clean(credentials.get("priv_protocol") or "AES").upper()
        if priv_proto not in PRIV_PROTOCOLS:
            raise SnmpError(f"Unbekanntes Priv-Protokoll „{priv_proto}“.")
        lines += [f"defPrivType {priv_proto}", f"defPrivPassphrase {priv}"]
    lines.append("defSecurityLevel " + ("authPriv" if auth and priv else "authNoPriv" if auth else "noAuthNoPriv"))
    return lines


def agent(host: str, port: int) -> str:
    try:
        ip = ipaddress.ip_address(host)
    except ValueError as exc:
        raise SnmpError(f"Ungültige Adresse „{host}“.") from exc
    return f"udp6:[{ip}]:{port}" if ip.version == 6 else f"udp:{ip}:{port}"


def parse_value(text: str) -> tuple[str, Any] | None:
    """Wert einer Zeile im Format von ``-On -Oe -Ot -OU -Ox``: (Typ, Wert) oder None für „kein Wert“."""
    text = text.strip()
    if text.startswith(_NO_VALUE):
        return None
    if text == '""':
        return ("x", "")
    kind, _, rest = text.partition(": ")
    if not rest:
        # ohne Typangabe: Timeticks mit -Ot bzw. Zahlen
        return ("i", int(text)) if re.fullmatch(r"-?\d+", text) else ("s", text)
    if kind in ("Hex-STRING", "BITS"):
        match = _HEX.match(rest)
        return ("x", re.sub(r"\s+", "", match.group(0)).lower() if match else "")
    if kind == "STRING":
        return ("s", rest[1:-1] if len(rest) >= 2 and rest[0] == rest[-1] == '"' else rest)
    if kind == "OID":
        return ("o", rest.lstrip("."))
    if kind == "IpAddress":
        return ("a", rest)
    if kind in ("INTEGER", "Gauge32", "Counter32", "Counter64", "UInteger32", "Unsigned32", "Timeticks"):
        match = re.match(r"-?\d+", rest)
        return ("i", int(match.group(0))) if match else ("s", rest)
    return ("s", rest)


def parse_walk(output: str, base: str, max_rows: int) -> tuple[list[list[Any]], bool]:
    """Ausgabe von snmpbulkwalk in Zeilen [Suffix, Typ, Wert]; Folgezeilen (lange Hex-Werte) werden angehängt."""
    base = base.strip(".")
    records: list[list[str]] = []
    for line in output.splitlines():
        match = _LINE.match(line)
        if match:
            records.append([match.group(1).lstrip("."), match.group(2)])
        elif records and line.strip():
            records[-1][1] += " " + line.strip()

    rows: list[list[Any]] = []
    for oid, raw in records:
        if oid != base and not oid.startswith(base + "."):
            continue
        parsed = parse_value(raw)
        if parsed is None:
            continue
        if len(rows) >= max_rows:
            return rows, True
        rows.append([oid[len(base) + 1:], *parsed])
    return rows, False


def run_snmp(params: dict[str, Any]) -> dict[str, Any]:
    if not binary():
        raise SnmpError("net-snmp (snmpbulkwalk) ist auf diesem Sensor nicht installiert.")
    host = str(params.get("host") or "")
    port = int(params.get("port") or 161)
    version_ = str(params.get("version") or "2c")
    walks = params.get("walks") or {}
    if not isinstance(walks, dict) or not walks:
        raise SnmpError("Keine Teilbäume zum Lesen angegeben.")
    timeout = max(1, min(int(params.get("timeout") or 3), 30))
    retries = max(0, min(int(params.get("retries") or 1), 5))
    max_rows = max(1, int(params.get("max_rows") or 50000))
    target = agent(host, port)
    started = datetime.now(timezone.utc)
    t0 = time.monotonic()

    result: dict[str, Any] = {"walks": {}, "errors": {}, "warnings": []}
    with tempfile.TemporaryDirectory(prefix="pf-snmp-") as conf_dir:
        conf = os.path.join(conf_dir, "snmp.conf")
        fd = os.open(conf, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(fd, "w") as fh:
            fh.write("\n".join(config_lines(version_, params.get("credentials") or {})) + "\n")
        env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "SNMPCONFPATH": conf_dir, "MIBS": "", "HOME": conf_dir}

        for name, base in walks.items():
            base = str(base).strip(".")
            if not _OID.match(base):
                result["errors"][name] = "Ungültige OID"
                continue
            cmd = [WALK, "-On", "-Oe", "-Ot", "-OU", "-Ox", "-Cc", "-t", str(timeout), "-r", str(retries), target, base]
            try:
                proc = subprocess.run(cmd, capture_output=True, text=True, errors="replace", env=env, timeout=300)
            except subprocess.TimeoutExpired:
                result["errors"][name] = "Zeitüberschreitung (300 s)"
                continue
            stderr = proc.stderr.strip()
            if "Timeout" in stderr or "No Response" in stderr:
                if not result["walks"]:
                    # Erste Abfrage ohne Antwort: Gerät nicht erreichbar oder Zugangsdaten falsch
                    raise SnmpError(f"Keine Antwort von {host}:{port} (Erreichbarkeit, Version und Zugangsdaten prüfen).")
                result["errors"][name] = "Zeitüberschreitung"
                continue
            if proc.returncode != 0 and not proc.stdout.strip():
                if not result["walks"] and re.search(r"authentication|authorization|unknown user|USM|decrypt", stderr, re.I):
                    raise SnmpError(f"SNMPv3-Anmeldung an {host} fehlgeschlagen: {stderr[:300]}")
                result["errors"][name] = stderr[:300] or f"Exit-Code {proc.returncode}"
                continue
            rows, truncated = parse_walk(proc.stdout, base, max_rows)
            result["walks"][name] = rows
            if truncated:
                result["warnings"].append(f"{name}: nach {max_rows} Einträgen abgeschnitten")

    result.update({
        "scanner": version(), "host": host,
        "started_at": started.isoformat(), "finished_at": datetime.now(timezone.utc).isoformat(),
        "duration_ms": int((time.monotonic() - t0) * 1000),
    })
    if not result["errors"]:
        del result["errors"]
    return result
