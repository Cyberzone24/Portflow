"""Einstellungen aus Umgebungsvariablen; das Sensor-Token liegt in einer Datei (0600) im Zustandsverzeichnis."""

from __future__ import annotations

import os
from dataclasses import dataclass
from pathlib import Path


def _bool(value: str | None, default: bool) -> bool:
    if value is None or value == "":
        return default
    return value.strip().lower() in {"1", "true", "yes", "on", "ja"}


@dataclass
class Settings:
    url: str
    state_dir: Path
    enrollment_token: str | None = None
    verify_tls: bool | str = True
    poll_wait: int = 20
    heartbeat_seconds: int = 60

    @classmethod
    def from_env(cls, env: dict[str, str] | None = None) -> "Settings":
        env = dict(os.environ if env is None else env)
        url = (env.get("PORTFLOW_URL") or "").rstrip("/")
        if not url:
            raise SystemExit("PORTFLOW_URL fehlt (z. B. https://portflow.example.de).")
        ca = env.get("PORTFLOW_CA_BUNDLE")
        return cls(
            url=url,
            state_dir=Path(env.get("PORTFLOW_STATE_DIR") or "/var/lib/portflow-sensor"),
            enrollment_token=env.get("PORTFLOW_ENROLLMENT_TOKEN") or None,
            verify_tls=ca if ca else _bool(env.get("PORTFLOW_VERIFY_TLS"), True),
            poll_wait=int(env.get("PORTFLOW_POLL_WAIT") or 20),
            heartbeat_seconds=int(env.get("PORTFLOW_HEARTBEAT_SECONDS") or 60),
        )

    @property
    def token_file(self) -> Path:
        return self.state_dir / "token"

    def load_token(self) -> str | None:
        try:
            token = self.token_file.read_text(encoding="utf-8").strip()
        except FileNotFoundError:
            return None
        return token or None

    def save_token(self, token: str) -> None:
        self.state_dir.mkdir(parents=True, exist_ok=True)
        tmp = self.token_file.with_suffix(".tmp")
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            fh.write(token)
        os.replace(tmp, self.token_file)
