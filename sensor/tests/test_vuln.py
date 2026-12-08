import json

from portflow_sensor import nmap, nuclei, vuln

HOSTS = [
    {"ip": "10.0.0.2", "services": [
        {"port": 22, "proto": "tcp", "service": "ssh", "tunnel": None},
        {"port": 443, "proto": "tcp", "service": "http", "tunnel": "ssl"},
        {"port": 8080, "proto": "tcp", "service": "http-proxy", "tunnel": None},
    ]},
    {"ip": "10.0.0.9", "services": [{"port": 8443, "proto": "tcp", "service": None}, {"port": 161, "proto": "udp", "service": "snmp"}]},
]

JSONL = "\n".join([
    json.dumps({"template-id": "git-config", "info": {"name": "Git Config", "severity": "medium", "reference": ["https://example.org/git"], "description": " .git offen "},
                "matched-at": "http://10.0.0.9:8080/.git/config", "host": "10.0.0.9", "ip": "10.0.0.9", "port": "8080"}),
    json.dumps({"template-id": "CVE-2021-1234", "info": {"name": "Thing RCE", "severity": "critical", "classification": {"cve-id": ["cve-2021-1234"]}},
                "matched-at": "https://10.0.0.2/login"}),
    json.dumps({"template-id": "odd", "info": {"severity": "unknown"}, "matched-at": "https://printer.local/"}),
    "[INF] Templates loaded",
    "{kaputt",
])


def test_web_targets_from_nmap_services():
    assert nuclei.web_targets(HOSTS) == ["http://10.0.0.2:8080", "https://10.0.0.2:443", "https://10.0.0.9:8443"]


def test_parse_jsonl():
    findings = nuclei.parse(JSONL)
    assert [f["template"] for f in findings] == ["git-config", "CVE-2021-1234"]
    git, rce = findings
    assert (git["ip"], git["port"], git["severity"], git["description"], git["reference"]) == ("10.0.0.9", 8080, "medium", ".git offen", "https://example.org/git")
    assert (rce["ip"], rce["port"], rce["cves"]) == ("10.0.0.2", 443, ["cve-2021-1234"])


def test_command_is_non_invasive_and_without_callbacks():
    cmd = nuclei.build_command("/tmp/list.txt", {"max_rate": 1000})
    assert cmd[cmd.index("-l") + 1] == "/tmp/list.txt"
    assert "-ni" in cmd and "intrusive" in cmd[cmd.index("-etags") + 1] and "dos" in cmd[cmd.index("-etags") + 1]
    assert cmd[cmd.index("-rl") + 1] == "150"
    assert "info" not in cmd[cmd.index("-s") + 1]


def test_vulnerability_run_combines_nmap_and_nuclei(monkeypatch):
    seen = {}

    def fake_nmap(params):
        seen["params"] = params
        return {"scanner": "nmap 7.95", "command": "-sV", "hosts": HOSTS}

    monkeypatch.setattr(nmap, "run_discovery", fake_nmap)
    monkeypatch.setattr(nuclei, "binary", lambda: "/usr/bin/nuclei")
    monkeypatch.setattr(nuclei, "version", lambda b: "nuclei 3.11.0")
    monkeypatch.setattr(nuclei, "run", lambda urls, params, binary_path: nuclei.parse(JSONL) if len(urls) == 3 else [])

    result = vuln.run_vulnerability({"targets": ["10.0.0.0/28"], "nuclei": True})
    assert seen["params"]["version_intensity"] == 7
    assert result["scanner"] == "nmap 7.95, nuclei 3.11.0"
    assert len(result["findings"]) == 2 and result["warnings"] == []

    # Nuclei-Fehler: Versionen bleiben, Fehler wird Warnung
    def broken(*a, **k):
        raise nmap.ScanError("nuclei beendet mit Code 1")

    monkeypatch.setattr(nuclei, "run", broken)
    result = vuln.run_vulnerability({"targets": ["10.0.0.0/28"], "nuclei": True})
    assert result["findings"] == [] and result["warnings"] == ["nuclei beendet mit Code 1"] and result["hosts"] == HOSTS

    # ohne Nuclei im Auftrag kein Aufruf
    monkeypatch.setattr(nuclei, "run", lambda *a, **k: (_ for _ in ()).throw(AssertionError("darf nicht laufen")))
    assert vuln.run_vulnerability({"targets": ["10.0.0.0/28"]})["findings"] == []
