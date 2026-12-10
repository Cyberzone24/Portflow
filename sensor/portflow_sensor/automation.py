"""Konfigurationsänderungen per SSH (interaktive CLI-Sitzung, z. B. Huawei VRP).

Der Master schickt fertig gerenderte Befehle je Änderung und ein Geräteprofil (Prompt, Fehlermuster, Rückfragen,
Konfigurationsmodus, Commit, Speichern). Der Sensor führt sie in einer Sitzung aus und ordnet Fehler genau dem
Befehl zu, der sie ausgelöst hat (Ausgabe bis zum nächsten Prompt).

Fehlerstrategien:
- ``continue``: alle Änderungen ausführen, Fehler melden
- ``stop``: beim ersten Fehler aufhören; mit Commit-Profil werden nicht übernommene Befehle verworfen
- ``rollback``: wie ``stop``, zusätzlich Rückbau der bereits ausgeführten Änderungen (mit Commit-Profil: verwerfen)

Anweisungen an den Sensor (Zeilen mit „@“, werden nicht gesendet):
- ``@pause N``: N Sekunden warten (höchstens 120), z. B. PoE aus → warten → an
- ``@commit``: bei Commit-Profilen den bisherigen Stand übernehmen; scheitert danach ein Befehl, wird der
  Rückbau der Änderung ausgeführt und übernommen, weil Verwerfen den ersten Teil nicht mehr zurücknimmt

Host-Key: Beim ersten Kontakt wird der Fingerprint gemeldet (Master speichert ihn), danach muss er passen.
Zugangsdaten kommen nur mit dem Auftrag und werden nie protokolliert.
"""

from __future__ import annotations

import base64
import hashlib
import io
import re
import socket
import time
from datetime import datetime, timezone
from typing import Any, Callable

try:
    import paramiko
except ImportError:  # pragma: no cover - Fähigkeit wird dann nicht gemeldet
    paramiko = None

DEFAULT_PROMPT = r"(?:[<\[][^<>\[\]\r\n]{1,80}[>\]]|[\w.\-()/]{1,80}[>#])\s*$"
DEFAULT_ERRORS = [r"(?im)^\s*Error:", r"(?im)^\s*%\s*(Invalid|Incomplete|Ambiguous|Unknown|Unrecognized)", r"(?m)^\s*\^\s*$"]


class AutomationError(RuntimeError):
    pass


MAX_PAUSE = 120
sleep = time.sleep  # in Tests ersetzbar


def available() -> bool:
    return paramiko is not None


def fingerprint(key: Any) -> str:
    """OpenSSH-Format: SHA256:<base64 ohne Padding>"""
    digest = hashlib.sha256(key.asbytes()).digest()
    return "SHA256:" + base64.b64encode(digest).decode().rstrip("=")


def _load_key(text: str, passphrase: str | None):
    for cls in (paramiko.Ed25519Key, paramiko.ECDSAKey, paramiko.RSAKey):
        try:
            return cls.from_private_key(io.StringIO(text), password=passphrase or None)
        except (paramiko.SSHException, ValueError):
            continue
    raise AutomationError("Privater Schlüssel nicht lesbar (Format oder Passphrase).")


class Session:
    """Interaktive Shell: Befehl senden, bis zum Prompt lesen, Rückfragen beantworten."""

    def __init__(self, channel: Any, prompt: str, confirms: list[tuple[str, str]], timeout: float, clock: Callable[[], float] = time.monotonic):
        self.channel = channel
        self.prompt = re.compile(prompt)
        self.confirms = [(re.compile(p), answer) for p, answer in confirms]
        self.timeout = timeout
        self.clock = clock
        self.transcript: list[str] = []

    def read_until_prompt(self, timeout: float | None = None, answers: dict[str, str] | None = None) -> str:
        deadline = self.clock() + (timeout or self.timeout)
        buffer = ""
        answered: set[int] = set()
        while self.clock() < deadline:
            if self.channel.recv_ready():
                chunk = self.channel.recv(65535).decode("utf-8", "replace")
                if not chunk:
                    break
                buffer += chunk
                tail = buffer[-300:].replace("\r", "")
                for i, (pattern, answer) in enumerate(self.confirms):
                    if i not in answered and pattern.search(tail):
                        reply = (answers or {}).get(pattern.pattern, answer)
                        self.channel.send(reply + "\n")
                        self.transcript.append(f"<< {reply}")
                        answered.add(i)
                        break
                else:
                    if self.prompt.search(tail.rstrip("\n").split("\n")[-1] + " "):
                        self.transcript.append(buffer)
                        return buffer
            elif self.channel.closed or self.channel.exit_status_ready():
                break
            else:
                time.sleep(0.05)
        self.transcript.append(buffer)
        raise AutomationError(f"Kein Prompt nach {timeout or self.timeout:.0f} s (letzte Ausgabe: {buffer[-200:].strip()!r})")

    def run(self, command: str, timeout: float | None = None, answers: dict[str, str] | None = None) -> str:
        self.transcript.append(f">> {command}")
        self.channel.send(command + "\n")
        out = self.read_until_prompt(timeout, answers)
        # Echo des Befehls und abschließenden Prompt entfernen
        lines = out.replace("\r", "").split("\n")
        if lines and command.strip() and command.strip() in lines[0]:
            lines = lines[1:]
        if lines and self.prompt.search(lines[-1] + " "):
            lines = lines[:-1]
        return "\n".join(lines).strip("\n")


def is_error(output: str, patterns: list[str]) -> bool:
    return any(re.search(p, output) for p in patterns)


def _directive(session: Session, command: str, commit_cmds: list[str], errors: list[str], entry: dict[str, Any]) -> tuple[bool, str]:
    """Anweisung ausführen; Rückgabe: (ok, Ausgabe für das Protokoll)"""
    parts = command[1:].split()
    name = parts[0].lower() if parts else ""
    if name == "pause" and len(parts) == 2 and parts[1].isdigit():
        seconds = min(int(parts[1]), MAX_PAUSE)
        sleep(seconds)
        return True, f"{seconds} s gewartet"
    if name == "commit" and len(parts) == 1:
        if not commit_cmds:
            return True, "kein Commit nötig"
        outputs = []
        for cmd in commit_cmds:
            out = session.run(cmd, timeout=120)
            outputs.append(out)
            if is_error(out, errors):
                return False, "\n".join(outputs)[-2000:]
        entry["_mid_commit"] = True
        return True, "\n".join(outputs)[-2000:]
    return False, f"Unbekannte Anweisung {command!r}"


def execute(session: Session, params: dict[str, Any]) -> dict[str, Any]:
    """Änderungen in einer bestehenden Sitzung ausführen (ohne Verbindungsaufbau, testbar)."""
    profile = params.get("profile") or {}
    errors = profile.get("errors") or DEFAULT_ERRORS
    strategy = params.get("strategy") or "stop"
    changes = params.get("changes") or []
    commit_cmds = profile.get("commit") or []
    result_changes: list[dict[str, Any]] = []
    warnings: list[str] = []

    for cmd in profile.get("pre") or []:
        session.run(cmd)  # z. B. Paging aus; Fehler hier sind unkritisch
    for cmd in profile.get("enter") or []:
        out = session.run(cmd)
        if is_error(out, errors):
            raise AutomationError(f"Konfigurationsmodus nicht erreichbar: {out.strip()[:300]}")

    try:
        return _apply(session, params, profile, errors, strategy, changes, commit_cmds, result_changes, warnings)
    except AutomationError as exc:
        # Sitzung mitten in der Ausführung abgebrochen: bisherigen Stand melden, nichts mehr senden (Zustand am Gerät prüfen)
        for entry in result_changes:
            if entry.get("_running"):
                entry["status"] = "failed"
        for entry in result_changes:
            entry.pop("_running", None)
            entry.pop("_mid_commit", None)
        done_ids = {e["id"] for e in result_changes}
        for change in changes:
            if change.get("id") not in done_ids:
                result_changes.append({"id": change.get("id"), "status": "skipped", "commands": [{"command": c, "status": "skipped"} for c in change.get("commands") or []]})
        return {"ok": False, "changes": result_changes, "committed": None, "saved": False, "warnings": warnings, "aborted": str(exc)}


def _apply(session: Session, params: dict[str, Any], profile: dict[str, Any], errors: list[str], strategy: str, changes: list[dict[str, Any]],
           commit_cmds: list[str], result_changes: list[dict[str, Any]], warnings: list[str]) -> dict[str, Any]:
    failed = False
    for change in changes:
        entry: dict[str, Any] = {"id": change.get("id"), "status": "skipped", "commands": []}
        result_changes.append(entry)
        if failed and strategy != "continue":
            entry["commands"] = [{"command": c, "status": "skipped"} for c in change.get("commands") or []]
            continue
        entry["status"] = "done"
        entry["_running"] = True
        for i, cmd in enumerate(change.get("commands") or []):
            if cmd.startswith("@"):
                ok, out = _directive(session, cmd, commit_cmds, errors, entry)
                entry["commands"].append({"command": cmd, "status": "ok" if ok else "error", "output": out})
                if not ok:
                    entry["status"] = "failed"
                    failed = True
                    if strategy != "continue":
                        entry["commands"] += [{"command": c, "status": "skipped"} for c in (change.get("commands") or [])[i + 1:]]
                        break
                continue
            try:
                out = session.run(cmd)
            except AutomationError as exc:
                entry["commands"].append({"command": cmd, "status": "error", "output": str(exc)})
                entry["commands"] += [{"command": c, "status": "skipped"} for c in (change.get("commands") or [])[i + 1:]]
                raise
            ok = not is_error(out, errors)
            entry["commands"].append({"command": cmd, "status": "ok" if ok else "error", "output": out[-2000:]})
            if not ok:
                entry["status"] = "failed"
                failed = True
                if strategy != "continue":
                    entry["commands"] += [{"command": c, "status": "skipped"} for c in (change.get("commands") or [])[i + 1:]]
                    break
        entry.pop("_running", None)

    committed = None
    if failed and strategy != "continue" and commit_cmds:
        # Commit-Profil: Kandidatenkonfiguration verwerfen statt Rückbau einzelner Befehle
        for cmd in profile.get("discard") or []:
            session.run(cmd, answers={p: "N" for p, _ in profile.get("confirm") or []})
        committed = False
        for entry, change in zip(result_changes, changes):
            if entry["status"] not in ("done", "failed"):
                continue
            entry["status"] = "discarded"
            if not entry.get("_mid_commit"):
                continue
            # Teil schon übernommen (@commit): Verwerfen reicht nicht, Rückbau ausführen und übernehmen
            rollback = change.get("rollback") or []
            if not rollback:
                warnings.append(f"Änderung {entry['id']}: teilweise übernommen, kein Rückbau hinterlegt")
                entry["status"] = "failed"
                continue
            rb_ok = True
            # Verwerfen verlässt bei manchen Geräten den Konfigurationsmodus: erneut betreten
            for cmd in (profile.get("enter") or []) + rollback + commit_cmds:
                out = session.run(cmd, timeout=120)
                rb = not is_error(out, errors)
                rb_ok = rb_ok and rb
                entry.setdefault("rollback", []).append({"command": cmd, "status": "ok" if rb else "error", "output": out[-2000:]})
            entry["status"] = "rolled_back" if rb_ok else "rollback_failed"
    else:
        if failed and strategy == "rollback":
            for entry, change in reversed(list(zip(result_changes, changes))):
                if entry["status"] not in ("done", "failed"):
                    continue
                rollback = change.get("rollback") or []
                if not rollback:
                    warnings.append(f"Änderung {entry['id']}: kein Rückbau hinterlegt")
                    continue
                rb_ok = True
                for cmd in rollback:
                    out = session.run(cmd)
                    rb = not is_error(out, errors)
                    rb_ok = rb_ok and rb
                    entry.setdefault("rollback", []).append({"command": cmd, "status": "ok" if rb else "error", "output": out[-2000:]})
                entry["status"] = "rolled_back" if rb_ok else "rollback_failed"
        if commit_cmds:
            commit_ok = True
            for cmd in commit_cmds:
                out = session.run(cmd, timeout=120)
                if is_error(out, errors):
                    commit_ok = False
                    warnings.append(f"Commit fehlgeschlagen: {out.strip()[:300]}")
            committed = commit_ok

    for cmd in profile.get("exit") or []:
        session.run(cmd, answers={p: "N" for p, _ in profile.get("confirm") or []} if committed is False else None)

    applied = any(e["status"] in ("done", "failed", "rolled_back", "rollback_failed") for e in result_changes) and committed is not False
    saved = False
    if params.get("save", True) and applied and profile.get("save"):
        saved = True
        for cmd in profile["save"]:
            out = session.run(cmd, timeout=180)
            if is_error(out, errors):
                saved = False
                warnings.append(f"Speichern fehlgeschlagen: {out.strip()[:300]}")

    for entry in result_changes:
        entry.pop("_mid_commit", None)
    ok = not failed and committed is not False and all(e["status"] == "done" for e in result_changes)
    return {"ok": ok, "changes": result_changes, "committed": committed, "saved": saved, "warnings": warnings}


def _open(params: dict[str, Any]) -> tuple[Any, Session, str, str]:
    """Verbindung aufbauen, Host-Key prüfen, anmelden, Shell bis zum ersten Prompt lesen.

    Rückgabe: Transport (vom Aufrufer zu schließen), Sitzung, Fingerprint, erster Prompt.
    """
    if paramiko is None:
        raise AutomationError("paramiko ist auf diesem Sensor nicht installiert.")
    host, port = str(params.get("host") or ""), int(params.get("port") or 22)
    username = str(params.get("username") or "")
    creds = params.get("credentials") or {}
    timeout = float(params.get("timeout") or 20)
    expected = params.get("host_key") or None
    if not host or not username:
        raise AutomationError("Adresse oder Benutzer fehlt.")

    try:
        sock = socket.create_connection((host, port), timeout=timeout)
    except OSError as exc:
        raise AutomationError(f"SSH-Verbindung zu {host}:{port} fehlgeschlagen: {exc}") from exc
    transport = paramiko.Transport(sock)
    try:
        transport.start_client(timeout=timeout)
        fp = fingerprint(transport.get_remote_server_key())
        if expected and fp != expected:
            raise AutomationError(f"Host-Key von {host} hat sich geändert (erwartet {expected}, erhalten {fp}). Nichts ausgeführt.")
        if creds.get("private_key"):
            transport.auth_publickey(username, _load_key(creds["private_key"], creds.get("passphrase")))
        else:
            transport.auth_password(username, str(creds.get("password") or ""))
        if not transport.is_authenticated():
            raise AutomationError("SSH-Anmeldung fehlgeschlagen.")
        channel = transport.open_session(timeout=timeout)
        channel.get_pty(width=511, height=1000)
        channel.invoke_shell()
        profile = params.get("profile") or {}
        session = Session(channel, profile.get("prompt") or DEFAULT_PROMPT, [tuple(c) for c in profile.get("confirm") or []], timeout)
        banner = session.read_until_prompt()
    except paramiko.AuthenticationException as exc:
        transport.close()
        raise AutomationError(f"SSH-Anmeldung an {host} fehlgeschlagen: {exc}") from exc
    except paramiko.SSHException as exc:
        transport.close()
        raise AutomationError(f"SSH-Fehler mit {host}: {exc}") from exc
    except BaseException:
        transport.close()
        raise
    prompt = banner.replace("\r", "").rstrip("\n").split("\n")[-1].strip()
    return transport, session, fp, prompt


def _finish(result: dict[str, Any], fp: str, started: datetime) -> dict[str, Any]:
    result.update({"host_key": fp, "started_at": started.isoformat(), "finished_at": datetime.now(timezone.utc).isoformat(),
                   "scanner": f"paramiko {paramiko.__version__}"})
    return result


def run_automation(params: dict[str, Any]) -> dict[str, Any]:
    started = datetime.now(timezone.utc)
    transport, session, fp, _ = _open(params)
    try:
        result = execute(session, params)
        result["transcript"] = "\n".join(session.transcript)[-50000:]
    except paramiko.SSHException as exc:
        raise AutomationError(f"SSH-Fehler mit {params.get('host')}: {exc}") from exc
    finally:
        transport.close()
    return _finish(result, fp, started)


def fetch_config(session: Session, params: dict[str, Any], prompt: str = "") -> str:
    """Laufende Konfiguration lesen (ohne Verbindungsaufbau, testbar). Nur lesende Befehle, kein Konfigurationsmodus."""
    profile = params.get("profile") or {}
    command = str(params.get("command") or "")
    if not command:
        raise AutomationError("Kein Befehl für die Sicherung angegeben.")
    if prompt:
        # Genau den Prompt der Sitzung erwarten: Konfigurationszeilen dürfen nicht als Prompt durchgehen
        session.prompt = re.compile(r"^\s*" + re.escape(prompt) + r"\s*$")
    for cmd in profile.get("pre") or []:
        session.run(cmd)  # Paging aus
    out = session.run(command, timeout=float(params.get("command_timeout") or 120))
    errors = profile.get("errors") or DEFAULT_ERRORS
    if len(out.strip().splitlines()) < 5 and is_error(out, errors):
        raise AutomationError(f"„{command}“ abgelehnt: {out.strip()[:300]}")
    if len(out.encode()) > int(params.get("max_bytes") or 5 * 1024 * 1024):
        raise AutomationError("Konfiguration ist größer als erlaubt.")
    return out


def run_backup(params: dict[str, Any]) -> dict[str, Any]:
    started = datetime.now(timezone.utc)
    transport, session, fp, prompt = _open(params)
    try:
        config = fetch_config(session, params, prompt)
    except paramiko.SSHException as exc:
        raise AutomationError(f"SSH-Fehler mit {params.get('host')}: {exc}") from exc
    finally:
        transport.close()
    return _finish({"config": config, "lines": config.count("\n") + 1}, fp, started)
