"""Discovery mit nmap: Befehl bauen (ohne Shell) und XML-Ausgabe in Hosts übersetzen."""

from __future__ import annotations

import ipaddress
import os
import shutil
import subprocess
import xml.etree.ElementTree as ET
from datetime import datetime, timezone
from typing import Any


class ScanError(RuntimeError):
    pass


def _networks(values: list[str]) -> list[str]:
    """Nur IPv4-Adressen bzw. -Netze zulassen (Verteidigung in der Tiefe, der Master prüft ebenfalls)."""
    out = []
    for value in values or []:
        try:
            net = ipaddress.ip_network(str(value), strict=False)
        except ValueError as exc:
            raise ScanError(f"Ungültiges Ziel: {value!r}") from exc
        if net.version != 4:
            raise ScanError(f"Nur IPv4 wird gescannt: {value}")
        out.append(str(net))
    return out


def privileged() -> bool:
    return hasattr(os, "geteuid") and os.geteuid() == 0


def build_command(params: dict[str, Any], *, binary: str = "nmap", is_root: bool | None = None) -> list[str]:
    targets = _networks(params.get("targets") or [])
    if not targets:
        raise ScanError("Auftrag ohne Ziele.")
    exclude = _networks(params.get("exclude") or [])
    top_ports = max(1, min(int(params.get("top_ports") or 100), 1000))
    max_rate = max(1, min(int(params.get("max_rate") or 300), 10000))
    root = privileged() if is_root is None else is_root

    intensity = params.get("version_intensity")
    host_timeout = "30m" if intensity else "10m"

    cmd = [binary, "-oX", "-", "-T4", "--max-rate", str(max_rate), "--top-ports", str(top_ports), "--host-timeout", host_timeout, "--open"]
    # Ohne Root kein SYN-/ARP-Scan: TCP-Connect
    cmd.append("-sS" if root else "-sT")
    if intensity:
        # Schwachstellen-Scan: gründliche Versionserkennung, liefert die CPEs für den CVE-Abgleich
        cmd += ["-sV", "--version-intensity", str(max(0, min(int(intensity), 9)))]
    elif params.get("service_detection", True):
        cmd += ["-sV", "--version-light"]
    if exclude:
        cmd += ["--exclude", ",".join(exclude)]
    return cmd + targets


def parse(xml_text: str) -> list[dict[str, Any]]:
    try:
        root = ET.fromstring(xml_text)
    except ET.ParseError as exc:
        raise ScanError(f"nmap-Ausgabe nicht lesbar: {exc}") from exc

    hosts = []
    for host in root.findall("host"):
        status = host.find("status")
        if status is None or status.get("state") != "up":
            continue
        entry: dict[str, Any] = {"ip": None, "mac": None, "vendor": None, "hostname": None, "services": []}
        for addr in host.findall("address"):
            if addr.get("addrtype") == "ipv4":
                entry["ip"] = addr.get("addr")
            elif addr.get("addrtype") == "mac":
                entry["mac"] = addr.get("addr")
                entry["vendor"] = addr.get("vendor")
        name = host.find("hostnames/hostname")
        if name is not None:
            entry["hostname"] = name.get("name")
        osmatch = host.find("os/osmatch")
        if osmatch is not None:
            entry["os"] = osmatch.get("name")
        for port in host.findall("ports/port"):
            state = port.find("state")
            if state is None or state.get("state") != "open":
                continue
            svc = port.find("service")
            entry["services"].append({
                "port": int(port.get("portid", 0)),
                "proto": port.get("protocol", "tcp"),
                "service": svc.get("name") if svc is not None else None,
                "product": svc.get("product") if svc is not None else None,
                "version": svc.get("version") if svc is not None else None,
                "tunnel": svc.get("tunnel") if svc is not None else None,
                "cpe": [c.text.strip() for c in svc.findall("cpe") if c.text] if svc is not None else [],
            })
        if entry["ip"]:
            hosts.append(entry)
    return hosts


def scanner_version(xml_text: str) -> str | None:
    try:
        root = ET.fromstring(xml_text)
    except ET.ParseError:
        return None
    return f"nmap {root.get('version')}" if root.get("version") else None


def run_discovery(params: dict[str, Any], *, binary: str | None = None, timeout: int = 6 * 3600) -> dict[str, Any]:
    binary = binary or shutil.which("nmap")
    if not binary:
        raise ScanError("nmap ist nicht installiert.")
    cmd = build_command(params, binary=binary)
    started = datetime.now(timezone.utc).isoformat()
    try:
        proc = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, check=False)
    except subprocess.TimeoutExpired as exc:
        raise ScanError(f"nmap nach {timeout} s abgebrochen.") from exc
    if proc.returncode != 0:
        raise ScanError(f"nmap beendet mit Code {proc.returncode}: {(proc.stderr or proc.stdout)[-2000:]}")
    return {
        "scanner": scanner_version(proc.stdout),
        "command": " ".join(cmd[1:]),
        "started_at": started,
        "finished_at": datetime.now(timezone.utc).isoformat(),
        "hosts": parse(proc.stdout),
    }
