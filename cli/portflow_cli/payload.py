"""Dosen-Namen und Nutzlast für POST /api/v1/customers/{id}/links (ohne Ein-/Ausgabe, testbar)."""

from __future__ import annotations

import re
from typing import Any

from .lldp import LldpNeighbour

SCHEMA_VERSION = 3

# Gerätetypen der Portflow-API (config/network.php → device_types)
DEVICE_TYPES: list[tuple[str, str]] = [
    ("notebook", "Notebook"),
    ("desktop", "Desktop"),
    ("thinclient", "Thin Client"),
    ("phone", "Telefon"),
    ("printer", "Drucker"),
    ("access_point", "Access Point"),
    ("camera", "Kamera"),
    ("iot", "IoT/Sensor"),
    ("server", "Server"),
    ("storage", "Storage"),
    ("switch", "Switch"),
    ("router", "Router"),
    ("firewall", "Firewall"),
    ("ups", "USV"),
    ("pdu", "PDU"),
    ("other", "Sonstiges"),
]
DEVICE_TYPE_LABELS = dict(DEVICE_TYPES)

# Typen aus Datensätzen älterer CLI-Versionen
LEGACY_TYPES = {"accesspoint": "access_point", "sensor": "iot", "loadbalancer": "other"}

_MAC_HEX = re.compile(r"[^0-9a-fA-F]")


def device_type(value: str | None, default: str = "other") -> str:
    normalized = str(value or "").strip().lower()
    normalized = LEGACY_TYPES.get(normalized, normalized)
    return normalized if normalized in DEVICE_TYPE_LABELS else default


def device_label(value: str | None) -> str:
    return DEVICE_TYPE_LABELS.get(device_type(value, ""), "Gerät")


def normalize_mac(value: str | None) -> str | None:
    """Beliebige Schreibweise → AA:BB:CC:DD:EE:FF, None wenn ungültig."""
    hexdigits = _MAC_HEX.sub("", str(value or "")).upper()
    if len(hexdigits) != 12:
        return None
    return ":".join(hexdigits[i : i + 2] for i in range(0, 12, 2))


def expand_outlet_ports(raw_outlet: str) -> list[str]:
    """„1.4/G.15-16“ → [„1.4/G.15“, „1.4/G.16“]"""
    text = re.sub(r"\s+", "", str(raw_outlet or "").strip())
    if text == "":
        return []
    match = re.match(r"^(?P<prefix>.*?)(?P<start>\d+)-(?P<end>\d+)$", text)
    if not match:
        return [text]
    prefix, start_text, end_text = match.group("prefix"), match.group("start"), match.group("end")
    start, end = int(start_text), int(end_text)
    if abs(end - start) > 47:
        return [text]
    step = 1 if end >= start else -1
    width = max(len(start_text), len(end_text))
    return [f"{prefix}{number:0{width}d}" for number in range(start, end + step, step)]


def paired_outlet(raw_outlet: str) -> tuple[str, list[str]] | None:
    """Einzelport einer Doppeldose: „G.16“ → („G.15-16“, [„G.15“, „G.16“])"""
    text = re.sub(r"\s+", "", str(raw_outlet or "").strip())
    match = re.match(r"^(?P<prefix>.*?)(?P<number>\d+)$", text)
    if text == "" or match is None:
        return None
    prefix, number_text = match.group("prefix"), match.group("number")
    number = int(number_text)
    first = number if number % 2 == 1 else number - 1
    if first <= 0:
        return None
    width = len(number_text)
    ports = [f"{prefix}{first:0{width}d}", f"{prefix}{first + 1:0{width}d}"]
    return f"{prefix}{first:0{width}d}-{first + 1:0{width}d}", ports


def normalize_outlet(raw_outlet: str, preferred_recorded_port: str | None = None) -> tuple[str, list[str], str]:
    """Eingabe → (Dosen-Bezeichnung, Dosen-Ports, aufgenommener Port). Semantik wie Server (PortNames)."""
    text = re.sub(r"\s+", "", str(raw_outlet or "").strip())
    outlet_ports = expand_outlet_ports(text)
    if not outlet_ports:
        return "", [], ""
    caption = text
    if len(outlet_ports) == 1:
        paired = paired_outlet(outlet_ports[0])
        if paired is not None:
            caption, outlet_ports = paired
    recorded = preferred_recorded_port or (text if text in outlet_ports else outlet_ports[0])
    if recorded not in outlet_ports:
        recorded = outlet_ports[0]
    return caption, outlet_ports, recorded


def build(
    *,
    room: str,
    outlet_caption: str,
    recorded_port: str,
    outlet_ports: list[str],
    neighbour: LldpNeighbour | None = None,
    expected_device: dict[str, Any] | None = None,
    force: bool = False,
    customer: str | None = None,
) -> dict[str, Any]:
    """Lokaler Datensatz der Warteschlange (customer = Kunden-ID, -Nummer oder -Name; wird beim Sync aufgelöst)."""
    payload: dict[str, Any] = {
        "schema_version": SCHEMA_VERSION,
        "room": room,
        "outlet_caption": outlet_caption,
        "recorded_port": recorded_port,
        "outlet_ports": outlet_ports,
        "lldp": neighbour.as_lldp_dict() if neighbour is not None else {},
    }
    if expected_device:
        payload["expected_device"] = expected_device
    if force:
        payload["force"] = True
    if customer:
        payload["customer"] = customer
    return payload


def upgrade(payload: dict[str, Any]) -> dict[str, Any]:
    """Datensätze älterer CLI-Versionen (schema_version 2, DEV-API) auf das aktuelle Format heben."""
    p = dict(payload or {})
    if "recorded_outlet_port" in p and "recorded_port" not in p:
        p["recorded_port"] = p.pop("recorded_outlet_port")
    p.pop("recorded_outlet_port", None)
    p.pop("reserved_outlet_ports", None)
    expected = p.get("expected_device")
    if isinstance(expected, dict):
        expected = dict(expected)
        if "caption" in expected and "name" not in expected:
            expected["name"] = expected.pop("caption")
        expected.pop("caption", None)
        expected["type"] = device_type(expected.get("type"))
        p["expected_device"] = expected
    p["schema_version"] = SCHEMA_VERSION
    return p


def to_api(payload: dict[str, Any], *, dry_run: bool = False, force: bool | None = None) -> dict[str, Any]:
    """Datensatz → Request-Body der API (nur bekannte Felder)."""
    p = upgrade(payload)
    lldp = {k: v for k, v in (p.get("lldp") or {}).items() if k in ("chassis_id", "sys_name", "mgmt_address", "port_id", "port_desc") and v}
    body: dict[str, Any] = {
        "room": p.get("room") or None,
        "outlet_caption": p.get("outlet_caption") or None,
        "recorded_port": p.get("recorded_port") or None,
        "outlet_ports": p.get("outlet_ports") or [],
        "source": "cli",
        "dry_run": dry_run,
        "force": bool(p.get("force")) if force is None else force,
    }
    if lldp:
        body["lldp"] = lldp
    expected = p.get("expected_device")
    if isinstance(expected, dict) and str(expected.get("name") or "").strip():
        body["expected_device"] = {k: v for k, v in expected.items() if k in ("name", "type", "mac") and v}
    return body
