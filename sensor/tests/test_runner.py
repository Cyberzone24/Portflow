import stat

import pytest

from portflow_sensor.client import MasterError, Unauthorized
from portflow_sensor.config import Settings
from portflow_sensor.runner import Sensor


class FakeClient:
    def __init__(self, jobs=None, token=None, fail=None):
        self.token = token
        self.jobs = list(jobs or [])
        self.results = []
        self.heartbeats = 0
        self.fail = list(fail or [])

    def enroll(self, enrollment_token):
        assert enrollment_token == "pfe_x"
        self.token = "pfs_new"
        return {"token": "pfs_new", "name": "Sensor", "sensor_id": "s1"}

    def heartbeat(self):
        self.heartbeats += 1

    def next_job(self, wait):
        if self.fail:
            raise self.fail.pop(0)
        return self.jobs.pop(0) if self.jobs else None

    def send_result(self, job_id, status, result=None, error=None):
        self.results.append((job_id, status, result, error))


def settings(tmp_path, **kw):
    return Settings(url="https://pf.example", state_dir=tmp_path / "state", **kw)


def test_enrollment_stores_token_private(tmp_path):
    s = settings(tmp_path, enrollment_token="pfe_x")
    sensor = Sensor(s, client=FakeClient())
    sensor.ensure_enrolled()
    assert s.load_token() == "pfs_new"
    assert stat.S_IMODE(s.token_file.stat().st_mode) == 0o600


def test_without_token_and_enrollment_it_stops(tmp_path):
    with pytest.raises(SystemExit):
        Sensor(settings(tmp_path), client=FakeClient()).ensure_enrolled()


def test_jobs_are_executed_and_errors_reported(tmp_path):
    client = FakeClient(token="pfs_t", jobs=[
        {"id": "j1", "type": "discovery", "params": {"targets": ["10.0.0.0/30"]}},
        {"id": "j2", "type": "discovery", "params": {}},
        {"id": "j3", "type": "vulnerability", "params": {}},
    ])

    def discovery(params):
        if not params.get("targets"):
            raise RuntimeError("Auftrag ohne Ziele.")
        return {"hosts": [{"ip": "10.0.0.1", "services": []}]}

    sensor = Sensor(settings(tmp_path), client=client, handlers={"discovery": discovery})
    assert sensor.once() and sensor.once() and sensor.once()
    assert not sensor.once()
    assert [(r[0], r[1]) for r in client.results] == [("j1", "done"), ("j2", "failed"), ("j3", "failed")]
    assert client.results[0][2]["hosts"][0]["ip"] == "10.0.0.1"
    assert "nicht unterstützt" in client.results[2][3]
    assert client.heartbeats == 1  # nur einmal je Intervall


def test_first_heartbeat_right_after_boot(tmp_path, monkeypatch):
    monkeypatch.setattr("portflow_sensor.runner.time.monotonic", lambda: 3.0)  # Uptime 3 s
    client = FakeClient(token="pfs_t")
    Sensor(settings(tmp_path), client=client).once()
    assert client.heartbeats == 1


def test_network_errors_back_off_and_revocation_stops(tmp_path):
    waits = []
    client = FakeClient(token="pfs_t", fail=[MasterError(0, "weg"), MasterError(502, "Bad Gateway"), Unauthorized(401, "gesperrt")])
    sensor = Sensor(settings(tmp_path), client=client, sleep=waits.append)
    with pytest.raises(SystemExit, match="gesperrt"):
        sensor.run(max_iterations=5)
    assert waits == [5, 10]


def test_settings_from_env(tmp_path):
    s = Settings.from_env({"PORTFLOW_URL": "https://pf.example/", "PORTFLOW_STATE_DIR": str(tmp_path), "PORTFLOW_VERIFY_TLS": "0", "PORTFLOW_POLL_WAIT": "5"})
    assert (s.url, s.verify_tls, s.poll_wait) == ("https://pf.example", False, 5)
    with pytest.raises(SystemExit):
        Settings.from_env({})
