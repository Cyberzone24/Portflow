import pytest

from portflow_sensor import nmap

XML = """<?xml version="1.0"?>
<nmaprun scanner="nmap" version="7.94" args="nmap -oX - 10.0.0.0/24">
  <host><status state="up"/>
    <address addr="10.0.0.2" addrtype="ipv4"/>
    <address addr="AA:BB:CC:00:00:01" addrtype="mac" vendor="Ubiquiti"/>
    <hostnames><hostname name="sw-core" type="PTR"/></hostnames>
    <ports>
      <port protocol="tcp" portid="23"><state state="open"/><service name="telnet"/></port>
      <port protocol="tcp" portid="443"><state state="open"/><service name="http" product="lighttpd" version="1.4.59" tunnel="ssl"><cpe>cpe:/a:lighttpd:lighttpd:1.4.59</cpe></service></port>
      <port protocol="tcp" portid="8080"><state state="filtered"/></port>
    </ports>
  </host>
  <host><status state="down"/><address addr="10.0.0.3" addrtype="ipv4"/></host>
  <host><status state="up"/><address addr="10.0.0.77" addrtype="ipv4"/></host>
</nmaprun>"""


def test_parse_hosts_and_open_ports():
    hosts = nmap.parse(XML)
    assert [h["ip"] for h in hosts] == ["10.0.0.2", "10.0.0.77"]
    sw = hosts[0]
    assert (sw["mac"], sw["vendor"], sw["hostname"]) == ("AA:BB:CC:00:00:01", "Ubiquiti", "sw-core")
    assert sw["services"] == [
        {"port": 23, "proto": "tcp", "service": "telnet", "product": None, "version": None, "tunnel": None, "cpe": []},
        {"port": 443, "proto": "tcp", "service": "http", "product": "lighttpd", "version": "1.4.59", "tunnel": "ssl", "cpe": ["cpe:/a:lighttpd:lighttpd:1.4.59"]},
    ]
    assert hosts[1]["services"] == []
    assert nmap.scanner_version(XML) == "nmap 7.94"


def test_build_command_without_shell_and_with_limits():
    cmd = nmap.build_command({"targets": ["10.0.0.0/24", "10.0.1.5"], "exclude": ["10.0.0.200/32"], "top_ports": 5000, "max_rate": 50}, is_root=False)
    assert cmd[:3] == ["nmap", "-oX", "-"]
    assert cmd[-2:] == ["10.0.0.0/24", "10.0.1.5/32"]
    assert "-sT" in cmd and "-sS" not in cmd
    assert cmd[cmd.index("--top-ports") + 1] == "1000"
    assert cmd[cmd.index("--max-rate") + 1] == "50"
    assert cmd[cmd.index("--exclude") + 1] == "10.0.0.200/32"
    assert "-sS" in nmap.build_command({"targets": ["10.0.0.0/30"]}, is_root=True)
    assert "--version-light" in cmd


def test_build_command_for_vulnerability_scan():
    cmd = nmap.build_command({"targets": ["10.0.0.0/28"], "top_ports": 1000, "version_intensity": 7}, is_root=True)
    assert cmd[cmd.index("--version-intensity") + 1] == "7"
    assert "--version-light" not in cmd
    assert cmd[cmd.index("--host-timeout") + 1] == "30m"


@pytest.mark.parametrize("target", ["10.0.0.0/24; rm -rf /", "-iL /etc/passwd", "2001:db8::/64", ""])
def test_rejects_unsafe_targets(target):
    with pytest.raises(nmap.ScanError):
        nmap.build_command({"targets": [target]})


def test_run_discovery_reports_nmap_errors(tmp_path):
    fake = tmp_path / "nmap"
    fake.write_text("#!/bin/sh\necho 'Failed to resolve' >&2\nexit 1\n")
    fake.chmod(0o755)
    with pytest.raises(nmap.ScanError, match="Code 1"):
        nmap.run_discovery({"targets": ["10.0.0.0/30"]}, binary=str(fake))

    ok = tmp_path / "nmap-ok"
    ok.write_text("#!/bin/sh\ncat <<'X'\n" + XML + "\nX\n")
    ok.chmod(0o755)
    result = nmap.run_discovery({"targets": ["10.0.0.0/30"]}, binary=str(ok))
    assert result["scanner"] == "nmap 7.94"
    assert len(result["hosts"]) == 2
    assert result["command"].endswith("10.0.0.0/30")
