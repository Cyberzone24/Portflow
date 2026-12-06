"""Gespeicherte Einstellungen: Server, API-Token, Standardkunde."""

from __future__ import annotations

import json
import os
from dataclasses import asdict, dataclass
from pathlib import Path

from platformdirs import user_config_dir, user_data_dir

APP_NAME = "portflow-cli"


def config_dir() -> Path:
    p = Path(user_config_dir(APP_NAME))
    p.mkdir(parents=True, exist_ok=True)
    return p


def data_dir() -> Path:
    p = Path(user_data_dir(APP_NAME))
    p.mkdir(parents=True, exist_ok=True)
    return p


CONFIG_PATH = lambda: config_dir() / "config.json"  # noqa: E731


def _keyring():
    try:
        import keyring  # type: ignore

        return keyring
    except Exception:
        return None


@dataclass
class Config:
    base_url: str = ""
    # API-Token aus Portflow (Profil → API-Tokens, Berechtigung „write“). Liegt im Schlüsselbund des
    # Betriebssystems, sonst in der Konfigurationsdatei (nur für den Benutzer lesbar).
    token: str = ""
    user: str = ""
    customer_id: str = ""
    customer_name: str = ""
    verify_tls: bool = True

    def save(self) -> None:
        data = asdict(self)
        kr = _keyring()
        if data.get("token") and kr is not None:
            try:
                kr.set_password(APP_NAME, self.base_url, data["token"])
                data["token"] = ""
            except Exception:
                pass
        path = CONFIG_PATH()
        fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(fd, "w") as fh:
            fh.write(json.dumps(data, indent=2))
        try:
            os.chmod(path, 0o600)
        except OSError:
            pass

    @classmethod
    def load(cls) -> "Config":
        path = CONFIG_PATH()
        if not path.exists():
            return cls()
        raw = json.loads(path.read_text() or "{}")
        # Felder älterer Versionen (username/password der DEV-API) werden ignoriert
        cfg = cls(**{k: v for k, v in raw.items() if k in cls.__annotations__})
        if not cfg.token and cfg.base_url:
            kr = _keyring()
            if kr is not None:
                try:
                    cfg.token = kr.get_password(APP_NAME, cfg.base_url) or ""
                except Exception:
                    pass
        return cfg

    def forget(self) -> None:
        kr = _keyring()
        if kr is not None and self.base_url:
            try:
                kr.delete_password(APP_NAME, self.base_url)
            except Exception:
                pass
        path = CONFIG_PATH()
        if path.exists():
            path.unlink()


def require_configured(cfg: Config) -> None:
    if not cfg.base_url or not cfg.token:
        raise SystemExit("Noch nicht angemeldet. Bitte zuerst:  pfcli login --url https://portflow.example")
