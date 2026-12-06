import pytest

scapy = pytest.importorskip("scapy")
from scapy.contrib.lldp import (  # noqa: E402
    LLDPDUChassisID, LLDPDUEndOfLLDPDU, LLDPDUGenericOrganisationSpecific, LLDPDUManagementAddress, LLDPDUPortDescription,
    LLDPDUPortID, LLDPDUSystemDescription, LLDPDUSystemName, LLDPDUTimeToLive,
)
from scapy.layers.l2 import Ether  # noqa: E402

from portflow_cli import lldp  # noqa: E402


def frame(with_name=True):
    pkt = (
        Ether(dst="01:80:c2:00:00:0e", src="aa:bb:cc:00:00:01", type=0x88CC)
        / LLDPDUChassisID(subtype=4, id=bytes.fromhex("aabbcc000001"))
        / LLDPDUPortID(subtype=7, id=b"Port 2")
        / LLDPDUTimeToLive(ttl=120)
        / LLDPDUPortDescription(description=b"Buero 1.04")
    )
    if with_name:
        pkt = pkt / LLDPDUSystemName(system_name=b"SW-CORE-01")
    pkt = (
        pkt
        / LLDPDUSystemDescription(description=b"USW-Pro-24-PoE, 7.1.66")
        / LLDPDUManagementAddress(management_address_subtype=1, management_address=bytes([10, 0, 0, 2]), interface_numbering_subtype=2, interface_number=1)
        / LLDPDUGenericOrganisationSpecific(org_code=0x0080C2, subtype=1, data=b"\x00\x0a")
        / LLDPDUEndOfLLDPDU()
    )
    return Ether(bytes(pkt))


def test_system_name_is_not_the_system_description():
    """B-09: System-Name kam aus der folgenden SystemDescription-TLV."""
    n = lldp.parse(frame())
    assert n.sys_name == "SW-CORE-01"
    assert n.sys_desc == "USW-Pro-24-PoE, 7.1.66"
    assert (n.chassis_id, n.port_id, n.port_desc, n.mgmt_address, n.pvid) == ("aa:bb:cc:00:00:01", "Port 2", "Buero 1.04", "10.0.0.2", 10)


def test_missing_system_name_stays_empty():
    assert lldp.parse(frame(with_name=False)).sys_name == ""


def test_capture_without_libpcap_falls_back_to_python_filter(monkeypatch):
    """B-10: ohne libpcap kein Traceback, sondern Mitschnitt ohne BPF-Filter."""
    calls = []

    def fake_sniff(**kwargs):
        calls.append(kwargs)
        if "filter" in kwargs:
            raise Exception("Cannot set filter: libpcap is not available. Cannot compile filter !")
        return [frame()]

    monkeypatch.setattr(lldp, "_import_scapy", lambda: fake_sniff)
    monkeypatch.setattr(lldp.platform, "system", lambda: "Linux")
    assert lldp.capture("eth0", timeout=1).sys_name == "SW-CORE-01"
    assert calls[1]["lfilter"](frame()) is True

    monkeypatch.setattr(lldp.platform, "system", lambda: "Windows")
    with pytest.raises(lldp.CaptureUnavailable, match="Npcap"):
        lldp.capture("eth0", timeout=1)
