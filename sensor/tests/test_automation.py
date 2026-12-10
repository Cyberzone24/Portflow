"""SSH-Automation gegen einen nachgebauten Huawei-Switch (paramiko-Server im Thread)."""

import re
import socket
import threading

import paramiko
import pytest

from portflow_sensor import automation

HUAWEI = {
    "prompt": automation.DEFAULT_PROMPT,
    "pre": ["screen-length 0 temporary"],
    "enter": ["system-view"],
    "commit": [],
    "discard": [],
    "exit": ["return"],
    "save": ["save"],
    "confirm": [[r"\[Y/N\]:?\s*$", "Y"]],
    "errors": automation.DEFAULT_ERRORS,
}
HUAWEI_COMMIT = {**HUAWEI, "commit": ["commit"], "discard": ["abort"]}


class FakeHuawei:
    """Minimaler VRP-Nachbau: Prompts je Modus, Fehler bei ungültigen VLANs, Rückfrage bei save, Commit-Kandidat."""

    def __init__(self):
        self.received: list[str] = []
        self.running: list[str] = []
        self.candidate: list[str] = []
        self.saved = False
        self.mode = "user"
        self.iface = None
        self.fail_poe_once = False

    def prompt(self):
        return {"user": "<SW1>", "system": "[SW1]", "iface": f"[SW1-{self.iface}]"}[self.mode]

    def handle(self, line: str, commit_mode: bool) -> str:
        self.received.append(line)
        if line == "screen-length 0 temporary":
            return "Info: The configuration takes effect on the current user terminal interface only."
        if line == "system-view":
            self.mode = "system"
            return "Enter system view, return user view with return command."
        if line.startswith("interface ") and self.mode != "user":
            self.mode, self.iface = "iface", line.split(" ", 1)[1]
            return ""
        if line == "quit":
            self.mode = "system" if self.mode == "iface" else "user"
            return ""
        if line == "return":
            self.mode = "user"
            return ""
        if line == "commit":
            self.running += self.candidate
            self.candidate = []
            return ""
        if line == "abort":
            self.candidate, self.mode = [], "user"
            return ""
        m = re.match(r"port default vlan (\d+)", line)
        if m and not 1 <= int(m.group(1)) <= 4094:
            return f"{self.prompt()}{line}\n" + " " * 20 + "^\nError: Wrong parameter found at '^' position."
        if line == "poe enable" and self.fail_poe_once:
            self.fail_poe_once = False
            return f"{self.prompt()}{line}\nError: PoE chip is busy."
        if line == "save":
            return "__CONFIRM__"
        if line == "hang":
            return "__HANG__"
        if line == "display current-configuration":
            # Zeilen, die dem allgemeinen Prompt-Muster ähneln, dürfen die Ausgabe nicht abschneiden
            return "!Software Version V200R019C10SPC500\n#\nsysname SW1\n#\ninterface GigabitEthernet0/0/1\n description Uplink-Core#\n port default vlan 20\n#\n[SW1-Notiz]\n#\nreturn"
        if line == "display nonsense":
            return f"{self.prompt()}{line}\n" + " " * 10 + "^\nError: Unrecognized command found at '^' position."
        if self.mode == "iface":
            (self.candidate if commit_mode else self.running).append(f"{self.iface}: {line}")
        return ""


class Server(paramiko.ServerInterface):
    def __init__(self):
        self.event = threading.Event()

    def check_auth_password(self, username, password):
        return paramiko.AUTH_SUCCESSFUL if (username, password) == ("admin", "Geheim-123") else paramiko.AUTH_FAILED

    def check_channel_request(self, kind, chanid):
        return paramiko.OPEN_SUCCEEDED

    def check_channel_pty_request(self, *args):
        return True

    def check_channel_shell_request(self, channel):
        self.event.set()
        return True

    def get_allowed_auths(self, username):
        return "password"


def start_fake_switch(port: int = 0) -> dict:
    """Fake-Switch im Hintergrund-Thread starten (auch für manuelle End-to-End-Läufe)."""
    host_key = paramiko.RSAKey.generate(2048)
    device = FakeHuawei()
    listener = socket.socket()
    listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    listener.bind(("127.0.0.1", port))
    listener.listen(5)
    state = {"commit_mode": False}

    def serve():
        while True:
            try:
                conn, _ = listener.accept()
            except OSError:
                return
            threading.Thread(target=session, args=(conn,), daemon=True).start()

    def session(conn):
        transport = paramiko.Transport(conn)
        transport.add_server_key(host_key)
        server = Server()
        try:
            transport.start_server(server=server)
        except paramiko.SSHException:
            return
        chan = transport.accept(10)
        if chan is None:
            return
        server.event.wait(5)
        chan.send("Info: The max number of VTY users is 5.\r\n<SW1>")
        buf = ""
        awaiting_confirm = False
        while not chan.closed:
            data = chan.recv(1024)
            if not data:
                break
            buf += data.decode()
            while "\n" in buf:
                line, buf = buf.split("\n", 1)
                line = line.strip()
                if awaiting_confirm:
                    awaiting_confirm = False
                    device.saved = line == "Y"
                    chan.send(f"{line}\r\nInfo: Save the configuration successfully.\r\n{device.prompt()}")
                    continue
                out = device.handle(line, state["commit_mode"])
                if out == "__HANG__":
                    continue
                if out == "__CONFIRM__":
                    awaiting_confirm = True
                    chan.send(f"{line}\r\nWarning: The current configuration will be written to the device. Continue? [Y/N]:")
                    continue
                chan.send(f"{line}\r\n" + (out.replace("\n", "\r\n") + "\r\n" if out else "") + device.prompt())

    threading.Thread(target=serve, daemon=True).start()
    return {"port": listener.getsockname()[1], "device": device, "key": host_key, "state": state, "close": listener.close}


@pytest.fixture()
def switch():
    sw = start_fake_switch()
    yield sw
    sw["close"]()


def params(sw, changes, **extra):
    return {"host": "127.0.0.1", "port": sw["port"], "username": "admin", "credentials": {"password": "Geheim-123"}, "timeout": 5,
            "profile": HUAWEI, "strategy": "stop", "changes": changes, **extra}


VLAN_OK = {"id": "c1", "commands": ["interface GigabitEthernet0/0/1", "port link-type access", "port default vlan 20", "quit"],
           "rollback": ["interface GigabitEthernet0/0/1", "undo port default vlan", "quit"]}
VLAN_BAD = {"id": "c2", "commands": ["interface GigabitEthernet0/0/2", "port default vlan 5000", "quit"], "rollback": []}
DESC = {"id": "c3", "commands": ["interface GigabitEthernet0/0/3", "description PF|Büro 1.04", "quit"], "rollback": []}


def test_success_saves_and_reports_host_key(switch):
    result = automation.run_automation(params(switch, [VLAN_OK, DESC]))
    assert result["ok"] and result["saved"] and result["committed"] is None
    assert [c["status"] for c in result["changes"]] == ["done", "done"]
    assert all(c["status"] == "ok" for c in result["changes"][0]["commands"])
    assert result["host_key"] == automation.fingerprint(switch["key"])
    dev = switch["device"]
    assert "GigabitEthernet0/0/1: port default vlan 20" in dev.running and dev.saved
    assert "Geheim-123" not in result["transcript"]


def test_stop_on_error_skips_rest_and_does_not_save_failed_only(switch):
    result = automation.run_automation(params(switch, [VLAN_BAD, DESC]))
    assert not result["ok"]
    assert [c["status"] for c in result["changes"]] == ["failed", "skipped"]
    bad = result["changes"][0]["commands"]
    assert [c["status"] for c in bad] == ["ok", "error", "skipped"]
    assert "Wrong parameter" in bad[1]["output"]
    assert "description PF|Büro 1.04" not in switch["device"].received
    assert "return" in switch["device"].received  # Konfigurationsmodus sauber verlassen


def test_continue_runs_everything(switch):
    result = automation.run_automation(params(switch, [VLAN_BAD, DESC], strategy="continue"))
    assert [c["status"] for c in result["changes"]] == ["failed", "done"]
    assert "description PF|Büro 1.04" in switch["device"].received


def test_rollback_reverts_previous_changes(switch):
    result = automation.run_automation(params(switch, [VLAN_OK, VLAN_BAD, DESC], strategy="rollback"))
    assert [c["status"] for c in result["changes"]] == ["rolled_back", "failed", "skipped"]
    assert result["changes"][0]["rollback"][1]["command"] == "undo port default vlan"
    assert "Änderung c2: kein Rückbau hinterlegt" in result["warnings"]


def test_commit_profile_discards_on_error(switch):
    switch["state"]["commit_mode"] = True
    result = automation.run_automation(params(switch, [VLAN_OK, VLAN_BAD], profile=HUAWEI_COMMIT))
    assert result["committed"] is False and not result["saved"]
    assert [c["status"] for c in result["changes"]] == ["discarded", "discarded"]
    assert "abort" in switch["device"].received and switch["device"].running == []

    ok = automation.run_automation(params(switch, [VLAN_OK], profile=HUAWEI_COMMIT))
    assert ok["ok"] and ok["committed"] is True and "GigabitEthernet0/0/1: port default vlan 20" in switch["device"].running


def test_host_key_pinning_and_auth(switch):
    with pytest.raises(automation.AutomationError, match="Host-Key"):
        automation.run_automation(params(switch, [DESC], host_key="SHA256:anders"))
    assert "description PF|Büro 1.04" not in switch["device"].received
    with pytest.raises(automation.AutomationError, match="Anmeldung"):
        automation.run_automation(params(switch, [DESC], credentials={"password": "falsch"}))


def test_abort_mid_run_reports_partial_state(switch):
    hang = {"id": "c4", "commands": ["interface GigabitEthernet0/0/4", "hang", "quit"], "rollback": []}
    result = automation.run_automation(params(switch, [VLAN_OK, hang, DESC], timeout=1))
    assert not result["ok"] and "Kein Prompt" in result["aborted"]
    assert [c["status"] for c in result["changes"]] == ["done", "failed", "skipped"]
    assert [c["status"] for c in result["changes"][1]["commands"]] == ["ok", "error", "skipped"]
    assert not result["saved"] and "save" not in switch["device"].received


def test_backup_reads_full_configuration_with_exact_prompt(switch):
    result = automation.run_backup({**params(switch, []), "command": "display current-configuration"})
    assert result["config"].startswith("!Software Version") and result["config"].endswith("return")
    assert " description Uplink-Core#" in result["config"] and "[SW1-Notiz]" in result["config"]
    assert result["lines"] == 11 and result["host_key"].startswith("SHA256:")
    # Nur lesend: kein system-view, kein save
    assert "system-view" not in switch["device"].received and "save" not in switch["device"].received


def test_backup_rejects_unknown_command(switch):
    with pytest.raises(automation.AutomationError, match="abgelehnt"):
        automation.run_backup({**params(switch, []), "command": "display nonsense"})


POE_CYCLE = {"id": "p1", "commands": ["interface GigabitEthernet0/0/5", "undo poe enable", "quit", "@commit", "@pause 3",
                                     "interface GigabitEthernet0/0/5", "poe enable", "quit"],
             "rollback": ["interface GigabitEthernet0/0/5", "poe enable", "quit"]}


def test_directives_pause_and_commit_between_steps(switch, monkeypatch):
    slept = []
    monkeypatch.setattr(automation, "sleep", slept.append)
    switch["state"]["commit_mode"] = True
    result = automation.run_automation(params(switch, [POE_CYCLE], profile=HUAWEI_COMMIT))
    assert result["ok"] and result["committed"] is True
    assert slept == [3]
    dev = switch["device"]
    # Aus ist vor der Pause übernommen, An danach
    assert dev.running == ["GigabitEthernet0/0/5: undo poe enable", "GigabitEthernet0/0/5: poe enable"]
    assert not [line for line in dev.received if line.startswith("@")]
    assert [c["output"] for c in result["changes"][0]["commands"] if c["command"] == "@pause 3"] == ["3 s gewartet"]


def test_failure_after_mid_commit_runs_rollback_instead_of_discard(switch, monkeypatch):
    monkeypatch.setattr(automation, "sleep", lambda s: None)
    switch["state"]["commit_mode"] = True
    switch["device"].fail_poe_once = True
    result = automation.run_automation(params(switch, [POE_CYCLE], profile=HUAWEI_COMMIT))
    assert not result["ok"] and result["committed"] is False
    entry = result["changes"][0]
    assert entry["status"] == "rolled_back"
    assert [r["command"] for r in entry["rollback"]] == ["system-view", "interface GigabitEthernet0/0/5", "poe enable", "quit", "commit"]
    assert switch["device"].running[-1] == "GigabitEthernet0/0/5: poe enable"
    assert "_mid_commit" not in entry


def test_unknown_directive_and_pause_limit(switch, monkeypatch):
    slept = []
    monkeypatch.setattr(automation, "sleep", slept.append)
    result = automation.run_automation(params(switch, [{"id": "x", "commands": ["@pause 999", "@reboot"], "rollback": []}]))
    assert slept == [automation.MAX_PAUSE]
    assert [c["status"] for c in result["changes"][0]["commands"]] == ["ok", "error"]
    assert result["changes"][0]["status"] == "failed"
