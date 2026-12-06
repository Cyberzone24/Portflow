"""HTTP-Client für die Portflow-API (/api/v1, Bearer-Token)."""

from __future__ import annotations

import re
from contextlib import AbstractContextManager
from typing import Any

import requests

from . import __version__
from .config import Config

UUID_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$", re.I)


class ApiError(RuntimeError):
    def __init__(self, status: int, body: Any):
        self.status = status
        self.body = body
        super().__init__(self.message)

    @property
    def message(self) -> str:
        text = self.body.get("message") if isinstance(self.body, dict) else None
        if isinstance(self.body, dict) and self.body.get("errors"):
            details = "; ".join(f"{k}: {', '.join(v) if isinstance(v, list) else v}" for k, v in self.body["errors"].items())
            text = f"{text} ({details})" if text else details
        if not text:
            text = str(self.body)[:300] if self.body else ""
        return f"HTTP {self.status}: {text}" if self.status else text


def _decode(response: requests.Response) -> Any:
    try:
        return response.json()
    except ValueError:
        return response.text


class ApiClient(AbstractContextManager["ApiClient"]):
    def __init__(self, cfg: Config, timeout: float = 20.0):
        self.cfg = cfg
        self.timeout = timeout
        self.session = requests.Session()
        self.session.headers.update({
            "Accept": "application/json",
            "Authorization": f"Bearer {cfg.token}",
            "User-Agent": f"pfcli/{__version__}",
        })
        self.session.verify = cfg.verify_tls

    def __exit__(self, exc_type, exc, exc_tb) -> None:
        self.session.close()

    def url(self, path: str) -> str:
        return self.cfg.base_url.rstrip("/") + "/" + path.lstrip("/")

    def request(self, method: str, path: str, **kwargs: Any) -> Any:
        try:
            response = self.session.request(method, self.url(path), timeout=self.timeout, allow_redirects=False, **kwargs)
        except requests.RequestException as exc:
            raise ApiError(0, f"Server nicht erreichbar ({self.cfg.base_url}): {exc}") from exc
        if response.status_code in (301, 302, 303, 307, 308):
            raise ApiError(response.status_code, {"message": f"Weiterleitung nach {response.headers.get('Location', '?')} – stimmt die URL (https, Pfad)?"})
        body = _decode(response)
        if response.status_code >= 400:
            if response.status_code == 401:
                body = {"message": "Token ungültig oder abgelaufen. Neues Token in Portflow erstellen und `pfcli login` ausführen."}
            raise ApiError(response.status_code, body)
        if not isinstance(body, (dict, list)):
            raise ApiError(response.status_code, {"message": "Antwort ist kein JSON – zeigt die URL auf Portflow?"})
        return body

    # ------------------------------------------------------------------ Endpunkte

    def me(self) -> dict:
        return self.request("GET", "/api/user").get("data", {})

    def customers(self, search: str | None = None) -> list[dict]:
        params = {"per_page": 200}
        if search:
            params["search"] = search
        return self.request("GET", "/api/v1/customers", params=params).get("data", [])

    def customer(self, customer_id: str) -> dict:
        return self.request("GET", f"/api/v1/customers/{customer_id}").get("data", {})

    def resolve_customer(self, ref: str) -> dict:
        """Kunde über ID, Kundennummer oder (eindeutigen) Namen."""
        ref = str(ref or "").strip()
        if UUID_RE.match(ref):
            return self.customer(ref)
        matches = self.customers(ref)
        exact = [c for c in matches if ref.lower() in (str(c.get("customer_number") or "").lower(), str(c.get("name") or "").lower())]
        if len(exact) == 1:
            return exact[0]
        if len(matches) == 1:
            return matches[0]
        if not matches:
            raise ApiError(404, {"message": f"Kunde „{ref}“ nicht gefunden."})
        names = ", ".join(f"{c.get('customer_number') or '–'} {c.get('name')}" for c in matches[:8])
        raise ApiError(409, {"message": f"Kunde „{ref}“ ist nicht eindeutig: {names}"})

    def record_link(self, customer_id: str, body: dict) -> dict:
        return self.request("POST", f"/api/v1/customers/{customer_id}/links", json=body).get("data", {})
