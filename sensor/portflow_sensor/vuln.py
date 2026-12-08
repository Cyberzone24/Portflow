"""Schwachstellen-Scan: nmap mit voller Versionserkennung (CPEs → CVE-Abgleich im Master), danach Nuclei auf Web-Diensten."""

from __future__ import annotations

from typing import Any

from . import nmap, nuclei


def run_vulnerability(params: dict[str, Any]) -> dict[str, Any]:
    result = nmap.run_discovery({**params, "version_intensity": params.get("version_intensity") or 7})
    result["findings"] = []
    result["warnings"] = []
    if not params.get("nuclei"):
        return result

    binary_path = nuclei.binary()
    if not binary_path:
        result["warnings"].append("Nuclei ist auf diesem Sensor nicht installiert; nur Versionsabgleich.")
        return result
    urls = nuclei.web_targets(result["hosts"])
    try:
        result["findings"] = nuclei.run(urls, params, binary_path=binary_path)
    except nmap.ScanError as exc:
        # Versionen sind trotzdem verwertbar: Fehler als Warnung melden
        result["warnings"].append(str(exc)[:500])
    scanner = nuclei.version(binary_path)
    if scanner:
        result["scanner"] = ", ".join(filter(None, [result.get("scanner"), scanner]))
    result["command"] = f"{result.get('command', '')} | nuclei auf {len(urls)} Web-Diensten"
    return result
