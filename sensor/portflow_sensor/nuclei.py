"""Nuclei auf den Web-Diensten aus dem nmap-Lauf: nur nicht-invasive Templates, ohne externe Callback-Server."""

from __future__ import annotations

import ipaddress
import json
import os
import shutil
import subprocess
import tempfile
from typing import Any
from urllib.parse import urlparse

from .nmap import ScanError

WEB_PORTS = {80, 81, 443, 591, 3000, 5000, 8000, 8008, 8080, 8081, 8088, 8443, 8888, 9443}
TLS_PORTS = {443, 8443, 9443}
# Keine Templates, die Last erzeugen, Eingaben durchprobieren oder Zugangsdaten raten
EXCLUDED_TAGS = "dos,fuzz,fuzzing,intrusive,bruteforce,brute-force,default-login"
SEVERITIES = {"critical", "high", "medium", "low", "info"}


def binary() -> str | None:
    return shutil.which("nuclei")


def web_targets(hosts: list[dict[str, Any]]) -> list[str]:
    """http(s)-URLs aller Web-Dienste (nach nmap-Dienstname bzw. typischen Ports)."""
    urls = []
    for host in hosts:
        for svc in host.get("services") or []:
            name = (svc.get("service") or "").lower()
            port = int(svc.get("port") or 0)
            if svc.get("proto", "tcp") != "tcp" or not port or not ("http" in name or (not name and port in WEB_PORTS)):
                continue
            tls = svc.get("tunnel") == "ssl" or "https" in name or name.startswith("ssl/") or port in TLS_PORTS
            urls.append(f"{'https' if tls else 'http'}://{host['ip']}:{port}")
    return sorted(set(urls))


def build_command(list_file: str, params: dict[str, Any], *, binary_path: str = "nuclei") -> list[str]:
    rate = max(1, min(int(params.get("max_rate") or 150), 150))
    return [
        binary_path, "-jsonl", "-silent", "-nc", "-or",
        "-l", list_file,
        "-s", "low,medium,high,critical",
        "-etags", EXCLUDED_TAGS,
        "-ni",                      # keine Interactsh-Callbacks über fremde Server
        "-rl", str(rate), "-c", "10",
        "-timeout", "10", "-retries", "1",
    ]


def _ipv4(value: Any) -> str | None:
    try:
        ip = ipaddress.ip_address(str(value))
    except ValueError:
        return None
    return str(ip) if ip.version == 4 else None


def parse(jsonl: str) -> list[dict[str, Any]]:
    findings = []
    for line in jsonl.splitlines():
        line = line.strip()
        if not line.startswith("{"):
            continue
        try:
            item = json.loads(line)
        except ValueError:
            continue
        info = item.get("info") or {}
        matched = item.get("matched-at") or item.get("host") or ""
        url = urlparse(matched if "://" in matched else f"//{matched}")
        ip = _ipv4(item.get("ip")) or _ipv4(url.hostname)
        if not ip or not item.get("template-id"):
            continue
        try:
            port = int(item.get("port") or url.port or (443 if url.scheme == "https" else 80))
        except (TypeError, ValueError):
            port = None
        cves = (info.get("classification") or {}).get("cve-id") or []
        references = info.get("reference") or []
        severity = str(info.get("severity") or "info").lower()
        findings.append({
            "ip": ip,
            "port": port,
            "template": item["template-id"],
            "name": info.get("name") or item["template-id"],
            "severity": severity if severity in SEVERITIES else "info",
            "cves": [cves] if isinstance(cves, str) else list(cves),
            "matched_at": matched[:500] or None,
            "description": (info.get("description") or "").strip()[:1000] or None,
            "reference": (references[0] if isinstance(references, list) and references else references if isinstance(references, str) else None),
        })
    return findings


def version(binary_path: str) -> str | None:
    try:
        proc = subprocess.run([binary_path, "-version"], capture_output=True, text=True, timeout=30, check=False)
    except (OSError, subprocess.TimeoutExpired):
        return None
    for line in (proc.stderr + proc.stdout).splitlines():
        if "Engine Version" in line:
            return "nuclei " + line.split()[-1].lstrip("v")
    return None


def run(urls: list[str], params: dict[str, Any], *, binary_path: str | None = None, timeout: int = 2 * 3600) -> list[dict[str, Any]]:
    binary_path = binary_path or binary()
    if not binary_path:
        raise ScanError("nuclei ist nicht installiert.")
    if not urls:
        return []
    # Templates liegen im Zustandsverzeichnis des Sensors (Volume), nicht im Abbild
    env = dict(os.environ)
    state = os.environ.get("PORTFLOW_STATE_DIR")
    if state and os.access(state, os.W_OK):
        env["HOME"] = state
    with tempfile.NamedTemporaryFile("w", suffix=".txt", delete=False) as fh:
        fh.write("\n".join(urls) + "\n")
        list_file = fh.name
    try:
        proc = subprocess.run(build_command(list_file, params, binary_path=binary_path), capture_output=True, text=True, timeout=timeout, check=False, env=env)
    except subprocess.TimeoutExpired as exc:
        raise ScanError(f"nuclei nach {timeout} s abgebrochen.") from exc
    finally:
        os.unlink(list_file)
    if proc.returncode != 0:
        raise ScanError(f"nuclei beendet mit Code {proc.returncode}: {(proc.stderr or proc.stdout)[-1000:]}")
    return parse(proc.stdout)
