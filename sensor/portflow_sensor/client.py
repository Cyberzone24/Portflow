"""Maschinen-API des Masters (/api/sensor/v1). Der Sensor baut nur ausgehende Verbindungen auf."""

from __future__ import annotations

import platform
import socket
from typing import Any

import requests

from . import __version__, automation, nuclei, snmp
from .config import Settings


class MasterError(RuntimeError):
    def __init__(self, status: int, message: str):
        self.status = status
        super().__init__(f"HTTP {status}: {message}" if status else message)


class Unauthorized(MasterError):
    """Token ungültig oder Sensor gesperrt: neu einschreiben."""


def describe() -> dict[str, Any]:
    return {
        "hostname": socket.gethostname(),
        "version": __version__,
        "platform": f"{platform.system()} {platform.release()} ({platform.machine()})",
        "capabilities": ["discovery", "vulnerability"] + (["nuclei"] if nuclei.binary() else []) + (["snmp"] if snmp.binary() else []) + (["automation", "automation_directives", "config_backup"] if automation.available() else []),
    }


class MasterClient:
    def __init__(self, settings: Settings, token: str | None = None, session: requests.Session | None = None):
        self.settings = settings
        self.token = token
        self.session = session or requests.Session()
        self.session.headers.update({"Accept": "application/json", "User-Agent": f"portflow-sensor/{__version__}"})
        self.session.verify = settings.verify_tls

    def _request(self, method: str, path: str, *, timeout: float = 30, **kwargs: Any) -> requests.Response:
        headers = kwargs.pop("headers", {})
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        try:
            response = self.session.request(method, f"{self.settings.url}/api/sensor/v1/{path}", headers=headers, timeout=timeout, allow_redirects=False, **kwargs)
        except requests.RequestException as exc:
            raise MasterError(0, f"Master nicht erreichbar: {exc}") from exc
        if response.status_code == 401:
            raise Unauthorized(401, self._message(response))
        if response.status_code >= 300:
            raise MasterError(response.status_code, self._message(response))
        return response

    @staticmethod
    def _message(response: requests.Response) -> str:
        try:
            body = response.json()
        except ValueError:
            return response.text[:300]
        return str(body.get("message") or body)[:300] if isinstance(body, dict) else str(body)[:300]

    def enroll(self, enrollment_token: str) -> dict[str, Any]:
        data = self._request("POST", "enroll", json={"token": enrollment_token, **describe()}).json()["data"]
        self.token = data["token"]
        return data

    def heartbeat(self) -> dict[str, Any]:
        return self._request("POST", "heartbeat", json=describe()).json()["data"]

    def rotate(self) -> str:
        self.token = self._request("POST", "rotate").json()["data"]["token"]
        return self.token

    def next_job(self, wait: int) -> dict[str, Any] | None:
        response = self._request("GET", "jobs/next", params={"wait": wait}, timeout=wait + 15)
        if response.status_code == 204:
            return None
        return response.json()["data"]

    def send_result(self, job_id: str, status: str, result: dict[str, Any] | None = None, error: str | None = None) -> dict[str, Any]:
        body: dict[str, Any] = {"status": status, "result": result or {}}
        if error:
            body["error"] = error[:20000]
        return self._request("POST", f"jobs/{job_id}/result", json=body, timeout=120).json()["data"]
