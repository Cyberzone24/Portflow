"""Hauptschleife: einschreiben, Heartbeat, Aufträge per Long-Polling holen, ausführen, Ergebnis melden."""

from __future__ import annotations

import logging
import time
from typing import Any, Callable

from . import automation, nmap, snmp, vuln
from .client import MasterClient, MasterError, Unauthorized
from .config import Settings

log = logging.getLogger("portflow_sensor")

Handler = Callable[[dict[str, Any]], dict[str, Any]]

HANDLERS: dict[str, Handler] = {
    "discovery": nmap.run_discovery,
    "vulnerability": vuln.run_vulnerability,
    "snmp": snmp.run_snmp,
    "automation": automation.run_automation,
    "config_backup": automation.run_backup,
}


class Sensor:
    def __init__(self, settings: Settings, client: MasterClient | None = None, handlers: dict[str, Handler] | None = None, sleep: Callable[[float], None] = time.sleep):
        self.settings = settings
        self.client = client or MasterClient(settings, settings.load_token())
        self.handlers = handlers or HANDLERS
        self.sleep = sleep
        self._last_heartbeat: float | None = None  # erster Heartbeat sofort, auch kurz nach dem Systemstart

    def ensure_enrolled(self) -> None:
        if self.client.token:
            return
        if not self.settings.enrollment_token:
            raise SystemExit("Kein Sensor-Token gespeichert und kein PORTFLOW_ENROLLMENT_TOKEN gesetzt.")
        data = self.client.enroll(self.settings.enrollment_token)
        self.settings.save_token(data["token"])
        log.info("Eingeschrieben als „%s“ (%s)", data.get("name"), data.get("sensor_id"))

    def heartbeat(self, force: bool = False) -> None:
        if force or self._last_heartbeat is None or time.monotonic() - self._last_heartbeat >= self.settings.heartbeat_seconds:
            self.client.heartbeat()
            self._last_heartbeat = time.monotonic()

    def execute(self, job: dict[str, Any]) -> None:
        job_id, job_type = job["id"], job.get("type")
        handler = self.handlers.get(job_type)
        log.info("Auftrag %s (%s) gestartet", job_id, job_type)
        if handler is None:
            self.client.send_result(job_id, "failed", error=f"Job-Typ „{job_type}“ wird von diesem Sensor nicht unterstützt.")
            return
        try:
            result = handler(job.get("params") or {})
        except Exception as exc:  # noqa: BLE001 – jeder Fehler wird an den Master gemeldet
            log.warning("Auftrag %s fehlgeschlagen: %s", job_id, exc)
            self.client.send_result(job_id, "failed", error=str(exc))
            return
        self.client.send_result(job_id, "done", result=result)
        log.info("Auftrag %s fertig", job_id)

    def once(self) -> bool:
        """Ein Durchlauf: Heartbeat (falls fällig), Auftrag holen und ausführen. True, wenn ein Auftrag lief."""
        self.heartbeat()
        job = self.client.next_job(self.settings.poll_wait)
        if job is None:
            return False
        self.execute(job)
        return True

    def run(self, max_iterations: int | None = None) -> None:
        self.ensure_enrolled()
        backoff = 5
        i = 0
        while max_iterations is None or i < max_iterations:
            i += 1
            try:
                self.once()
                backoff = 5
            except Unauthorized:
                raise SystemExit("Sensor-Token ungültig oder Sensor gesperrt. Neues Enrollment-Token in Portflow erzeugen.")
            except MasterError as exc:
                log.warning("%s – neuer Versuch in %d s", exc, backoff)
                self.sleep(backoff)
                backoff = min(backoff * 2, 300)
