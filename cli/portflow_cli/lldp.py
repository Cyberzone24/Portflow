"""LLDP-Erfassung mit scapy.

Wartet auf der gewählten Schnittstelle auf den nächsten LLDP-Frame (EtherType 0x88cc) und liefert die
Nachbar-Daten. Braucht Raw-Socket-Rechte (Linux: CAP_NET_RAW, Windows: Npcap).
"""

from __future__ import annotations

import platform
from dataclasses import dataclass, field
from typing import Any, Optional

LLDP_ETHERTYPE = 0x88CC


class CaptureUnavailable(RuntimeError):
    """Mitschnitt auf diesem System nicht möglich (fehlende Bibliothek oder Rechte)."""


def _import_scapy():
    try:
        from scapy.all import sniff  # noqa: F401
        from scapy.contrib import lldp as _lldp  # noqa: F401  (registriert die LLDP-Schichten)
    except ImportError as exc:  # pragma: no cover - Installationsfehler
        raise CaptureUnavailable(f"scapy ist nicht installiert ({exc}). Bitte `pip install -e .` im Ordner cli ausführen.") from exc
    return sniff


@dataclass
class LldpNeighbour:
    sys_name: str = ""
    sys_desc: str = ""
    chassis_id: str = ""
    port_id: str = ""
    port_desc: str = ""
    mgmt_address: str = ""
    pvid: Optional[int] = None
    vlans: list[int] = field(default_factory=list)
    captured_at: str = ""

    def as_lldp_dict(self) -> dict:
        d = {
            "sys_name": self.sys_name,
            "sys_desc": self.sys_desc,
            "chassis_id": self.chassis_id,
            "port_id": self.port_id,
            "port_desc": self.port_desc,
            "mgmt_address": self.mgmt_address,
            "captured_at": self.captured_at,
        }
        if self.pvid is not None:
            d["pvid"] = self.pvid
        if self.vlans:
            d["vlans"] = self.vlans
        return {k: v for k, v in d.items() if v not in ("", None, [])}


def _format_mac(raw: bytes) -> str:
    return ":".join(f"{b:02x}" for b in raw)


def _field(layer: Any, name: str) -> Any:
    """Feld genau dieser TLV lesen.

    getattr() löst unbekannte Attribute in scapy über die folgenden Schichten auf. So landete früher die
    System-Beschreibung im System-Namen (B-09). Deshalb nur die eigenen Felder der Schicht lesen.
    """
    fields = getattr(layer, "fields", {}) or {}
    if name in fields:
        return fields[name]
    return (getattr(layer, "default_fields", {}) or {}).get(name)


def _text(value: Any) -> str:
    if value is None:
        return ""
    if isinstance(value, bytes):
        return value.decode("utf-8", errors="ignore").strip("\x00").strip()
    return str(value).strip("\x00").strip()


def _decode_id(layer: Any, mac_subtype: int) -> str:
    value = _field(layer, "id")
    if isinstance(value, bytes) and _field(layer, "subtype") == mac_subtype and len(value) == 6:
        return _format_mac(value)
    return _text(value)


def _decode_mgmt(layer: Any) -> str:
    addr = _field(layer, "management_address") or b""
    sub = _field(layer, "management_address_subtype")
    if isinstance(addr, str):
        return addr
    if sub == 1 and len(addr) == 4:  # IPv4
        return ".".join(str(b) for b in addr)
    if sub == 2 and len(addr) == 16:  # IPv6
        return ":".join(addr.hex()[i : i + 4] for i in range(0, 32, 4))
    if len(addr) == 6:
        return _format_mac(addr)
    return addr.hex() if addr else ""


def parse(pkt: Any, captured_at: str = "") -> LldpNeighbour:
    """LLDP-Frame (scapy-Paket) in Nachbar-Daten übersetzen."""
    n = LldpNeighbour(captured_at=captured_at)
    layer = pkt
    while layer is not None and layer.__class__.__name__ != "NoPayload":
        cls = layer.__class__.__name__
        if cls == "LLDPDUChassisID":
            n.chassis_id = _decode_id(layer, mac_subtype=4)
        elif cls == "LLDPDUPortID":
            n.port_id = _decode_id(layer, mac_subtype=3)
        elif cls == "LLDPDUPortDescription":
            n.port_desc = _text(_field(layer, "description"))
        elif cls == "LLDPDUSystemName":
            n.sys_name = _text(_field(layer, "system_name"))
        elif cls == "LLDPDUSystemDescription":
            n.sys_desc = _text(_field(layer, "description"))
        elif cls == "LLDPDUManagementAddress" and not n.mgmt_address:
            n.mgmt_address = _decode_mgmt(layer)
        elif cls == "LLDPDUGenericOrganisationSpecific":
            # IEEE 802.1 Port VLAN ID: OUI 00-80-c2, Subtyp 1, 2 Byte PVID
            oui = _field(layer, "org_code")
            data = _field(layer, "data") or b""
            if oui in (0x0080C2, b"\x00\x80\xc2") and _field(layer, "subtype") == 1 and len(data) >= 2:
                n.pvid = int.from_bytes(data[:2], "big")
        layer = getattr(layer, "payload", None)
    return n


def _is_lldp(pkt: Any) -> bool:
    return getattr(pkt, "type", None) == LLDP_ETHERTYPE


def capture(iface: str, timeout: int = 120) -> LldpNeighbour:
    """Blockiert, bis ein LLDP-Frame ankommt oder die Wartezeit abläuft."""
    from datetime import datetime, timezone

    sniff = _import_scapy()
    try:
        pkts = sniff(iface=iface, filter=f"ether proto {LLDP_ETHERTYPE:#06x}", timeout=timeout, count=1, store=True)
    except PermissionError:
        raise
    except Exception as exc:
        if "libpcap" not in str(exc).lower() and "filter" not in str(exc).lower():
            raise CaptureUnavailable(f"Mitschnitt auf {iface!r} nicht möglich: {exc}") from exc
        # Ohne libpcap kein BPF-Filter (B-10): unter Linux trotzdem mitschneiden und in Python filtern
        if platform.system() != "Linux":
            raise CaptureUnavailable(
                "Npcap fehlt oder ist nicht im WinPcap-kompatiblen Modus installiert (https://npcap.com/)."
                if platform.system() == "Windows"
                else f"libpcap fehlt ({exc}). Bitte libpcap installieren."
            ) from exc
        try:
            pkts = sniff(iface=iface, lfilter=_is_lldp, timeout=timeout, count=1, store=True)
        except PermissionError:
            raise
        except Exception as exc2:
            raise CaptureUnavailable(
                f"Mitschnitt auf {iface!r} nicht möglich: {exc2}. Abhilfe: libpcap installieren "
                "(Debian/Ubuntu: sudo apt install libpcap0.8)."
            ) from exc2

    if not pkts:
        raise TimeoutError(
            f"Kein LLDP-Frame auf {iface!r} innerhalb von {timeout}s. "
            "Ist das Kabel gesteckt und sendet der Switch LLDP?"
        )
    return parse(pkts[0], datetime.now(timezone.utc).isoformat(timespec="seconds"))


def list_interfaces() -> list[str]:
    """Verfügbare Netzwerkschnittstellen (bestmöglich)."""
    try:
        from scapy.all import get_if_list  # type: ignore

        return [i for i in get_if_list() if i not in ("lo", "any")]
    except Exception:
        if platform.system() == "Linux":
            import os

            try:
                return [i for i in os.listdir("/sys/class/net") if i != "lo"]
            except OSError:
                pass
        return []
