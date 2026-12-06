from portflow_cli import payload as pl
from portflow_cli.lldp import LldpNeighbour


def test_single_port_becomes_double_outlet():
    assert pl.normalize_outlet("1.4/G.16") == ("1.4/G.15-16", ["1.4/G.15", "1.4/G.16"], "1.4/G.16")
    assert pl.normalize_outlet(" 1.4/G. 15 ") == ("1.4/G.15-16", ["1.4/G.15", "1.4/G.16"], "1.4/G.15")
    assert pl.normalize_outlet("G.09") == ("G.09-10", ["G.09", "G.10"], "G.09")


def test_range_and_unnumbered_outlets():
    assert pl.normalize_outlet("1.4/G.15-16", "1.4/G.16") == ("1.4/G.15-16", ["1.4/G.15", "1.4/G.16"], "1.4/G.16")
    assert pl.normalize_outlet("Dose-A") == ("Dose-A", ["Dose-A"], "Dose-A")
    assert pl.normalize_outlet("") == ("", [], "")


def test_mac_and_device_types():
    assert pl.normalize_mac("de-ad-be-ef-00-01") == "DE:AD:BE:EF:00:01"
    assert pl.normalize_mac("deadbeef0001") == "DE:AD:BE:EF:00:01"
    assert pl.normalize_mac("xyz") is None
    assert pl.device_type("accesspoint") == "access_point"
    assert pl.device_type("Drucker") == "other"
    assert pl.device_label("printer") == "Drucker"


def test_api_body_contains_only_known_fields():
    record = pl.build(
        room="1.04", outlet_caption="1.4/G.15-16", recorded_port="1.4/G.16", outlet_ports=["1.4/G.15", "1.4/G.16"],
        neighbour=LldpNeighbour(sys_name="SW-CORE-01", sys_desc="USW", chassis_id="aa:bb:cc:00:00:01", port_id="Port 2", captured_at="x"),
        expected_device={"name": "Drucker EG", "type": "printer", "mac": "DE:AD:BE:EF:00:01"}, customer="10042",
    )
    body = pl.to_api(record, dry_run=True)
    assert body == {
        "room": "1.04", "outlet_caption": "1.4/G.15-16", "recorded_port": "1.4/G.16", "outlet_ports": ["1.4/G.15", "1.4/G.16"],
        "source": "cli", "dry_run": True, "force": False,
        "lldp": {"chassis_id": "aa:bb:cc:00:00:01", "sys_name": "SW-CORE-01", "port_id": "Port 2"},
        "expected_device": {"name": "Drucker EG", "type": "printer", "mac": "DE:AD:BE:EF:00:01"},
    }
    assert pl.to_api({**record, "force": True}, force=None)["force"] is True


def test_records_of_older_versions_are_upgraded():
    legacy = {
        "schema_version": 2, "room": "1.04", "outlet_caption": "1.4/G.15-16", "recorded_outlet_port": "1.4/G.15",
        "outlet_ports": ["1.4/G.15", "1.4/G.16"], "reserved_outlet_ports": ["1.4/G.16"],
        "lldp": {"sys_name": "SW", "port_id": "Port 1"}, "expected_device": {"caption": "AP Flur", "type": "accesspoint"},
    }
    body = pl.to_api(legacy)
    assert body["recorded_port"] == "1.4/G.15"
    assert body["expected_device"] == {"name": "AP Flur", "type": "access_point"}
    assert "reserved_outlet_ports" not in body
