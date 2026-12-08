import os
import shutil
import subprocess
import time

import pytest

from portflow_sensor import snmp

OUTPUT = "\n".join([
    '.1.3.6.1.2.1.1.1.0 = Hex-STRING: 54 65 73 74 20 53 77 69 74 63 68 ',
    '.1.3.6.1.2.1.1.2.0 = OID: .1.3.6.1.4.1.8072.3.2.10',
    '.1.3.6.1.2.1.1.3.0 = 928',
    '.1.3.6.1.2.1.1.9.1.3.3 = Hex-STRING: 54 68 65 20 6D 61 6E 61 67 65 6D 65 6E 74 20 69 ',
    '6E 66 6F 72 6D 61 74 69 6F 6E ',
    '.1.3.6.1.2.1.1.4.0 = ""',
    '.1.3.6.1.2.1.1.7.0 = INTEGER: 72',
    '.1.3.6.1.2.1.1.8.0 = No Such Instance currently exists at this OID',
    '.1.3.6.1.2.1.10.0 = INTEGER: 1',
]) + "\n"


def test_parse_walk_types_continuation_and_scope():
    rows, truncated = snmp.parse_walk(OUTPUT, "1.3.6.1.2.1.1", 100)
    assert not truncated
    assert rows == [
        ["1.0", "x", "5465737420537769746368"],
        ["2.0", "o", "1.3.6.1.4.1.8072.3.2.10"],
        ["3.0", "i", 928],
        ["9.1.3.3", "x", "546865206d616e6167656d656e7420696e666f726d6174696f6e"],
        ["4.0", "x", ""],
        ["7.0", "i", 72],
    ]


def test_parse_walk_truncates():
    rows, truncated = snmp.parse_walk(OUTPUT, "1.3.6.1.2.1.1", 2)
    assert truncated and len(rows) == 2


@pytest.mark.parametrize("text,expected", [
    ("Counter64: 16019088", ("i", 16019088)),
    ("Gauge32: 1000000000", ("i", 1000000000)),
    ("IpAddress: 192.0.2.2", ("a", "192.0.2.2")),
    ('STRING: "GigabitEthernet0/0/1"', ("s", "GigabitEthernet0/0/1")),
    ("BITS: 80 00 ", ("x", "8000")),
    ("No more variables left in this MIB View (It is past the end of the MIB tree)", None),
])
def test_parse_value(text, expected):
    assert snmp.parse_value(text) == expected


def test_config_lines_v2c_and_v3():
    assert snmp.config_lines("2c", {"community": "pub"}) == ["defVersion 2c", "defCommunity pub"]
    v3 = snmp.config_lines("3", {"username": "mon", "auth_protocol": "sha-256", "auth_password": "a" * 10, "priv_protocol": "AES", "priv_password": "p" * 10})
    assert "defAuthType SHA-256" in v3 and "defPrivType AES" in v3 and v3[-1] == "defSecurityLevel authPriv"
    assert snmp.config_lines("3", {"username": "mon"})[-1] == "defSecurityLevel noAuthNoPriv"
    with pytest.raises(snmp.SnmpError):
        snmp.config_lines("2c", {"community": "pub\ndefVersion 1"})
    with pytest.raises(snmp.SnmpError):
        snmp.config_lines("1", {"community": "pub"})


def test_agent_address():
    assert snmp.agent("10.0.0.1", 161) == "udp:10.0.0.1:161"
    assert snmp.agent("2001:db8::1", 1161) == "udp6:[2001:db8::1]:1161"
    with pytest.raises(snmp.SnmpError):
        snmp.agent("switch.local; rm -rf /", 161)


@pytest.fixture(scope="module")
def snmpd(tmp_path_factory):
    if not (shutil.which("snmpd") or os.path.exists("/usr/sbin/snmpd")) or not snmp.binary():
        pytest.skip("snmpd/net-snmp nicht installiert")
    d = tmp_path_factory.mktemp("snmpd")
    (d / "snmpd.conf").write_text(
        "agentAddress udp:127.0.0.1:16199\nrocommunity pf-test 127.0.0.1\n"
        'createUser pfv3 SHA "auth-pass-123" AES "priv-pass-123"\nrouser pfv3 priv\nsysName pf-test-switch\n'
    )
    proc = subprocess.Popen([shutil.which("snmpd") or "/usr/sbin/snmpd", "-C", "-c", str(d / "snmpd.conf"), "-f", "-Lf", str(d / "log"),
                             "-p", str(d / "pid"), "-I", "-smux", "--persistentDir=" + str(d)])
    time.sleep(1.5)
    yield
    proc.terminate()
    proc.wait(5)


def test_run_snmp_against_snmpd(snmpd):
    params = {"host": "127.0.0.1", "port": 16199, "version": "2c", "credentials": {"community": "pf-test"},
              "walks": {"system": "1.3.6.1.2.1.1", "ifName": "1.3.6.1.2.1.31.1.1.1.1", "missing": "1.3.6.1.2.1.17.7.1.4.5.1.1"}}
    result = snmp.run_snmp(params)
    name = next(r for r in result["walks"]["system"] if r[0] == "5.0")
    assert bytes.fromhex(name[2]).decode() == "pf-test-switch"
    assert result["walks"]["ifName"] and result["walks"]["missing"] == []
    assert result["scanner"].startswith("net-snmp")

    v3 = snmp.run_snmp({**params, "version": "3", "walks": {"system": "1.3.6.1.2.1.1.5"},
                        "credentials": {"username": "pfv3", "auth_protocol": "SHA", "auth_password": "auth-pass-123", "priv_protocol": "AES", "priv_password": "priv-pass-123"}})
    assert v3["walks"]["system"][0][0] == "0"


def test_run_snmp_wrong_community_fails(snmpd):
    with pytest.raises(snmp.SnmpError, match="Keine Antwort"):
        snmp.run_snmp({"host": "127.0.0.1", "port": 16199, "version": "2c", "credentials": {"community": "wrong"}, "timeout": 1, "retries": 0,
                       "walks": {"system": "1.3.6.1.2.1.1"}})
