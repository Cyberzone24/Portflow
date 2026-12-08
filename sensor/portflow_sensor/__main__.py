"""portflow-sensor run | once | enroll | rotate | info"""

from __future__ import annotations

import argparse
import json
import logging
import sys

from . import __version__
from .client import describe
from .config import Settings
from .runner import Sensor


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(prog="portflow-sensor", description="Portflow-Sensor (nur ausgehende Verbindungen zum Master)")
    parser.add_argument("command", nargs="?", default="run", choices=["run", "once", "enroll", "rotate", "info"])
    parser.add_argument("--token", help="Enrollment-Token (statt PORTFLOW_ENROLLMENT_TOKEN)")
    parser.add_argument("-v", "--verbose", action="store_true")
    args = parser.parse_args(argv)

    logging.basicConfig(level=logging.DEBUG if args.verbose else logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    if args.command == "info":
        print(json.dumps({"version": __version__, **describe()}, ensure_ascii=False, indent=2))
        return 0

    settings = Settings.from_env()
    if args.token:
        settings.enrollment_token = args.token
    sensor = Sensor(settings)

    if args.command == "enroll":
        sensor.client.token = None
        sensor.ensure_enrolled()
        return 0
    if args.command == "rotate":
        sensor.ensure_enrolled()
        settings.save_token(sensor.client.rotate())
        print("Token erneuert.")
        return 0

    sensor.ensure_enrolled()
    if args.command == "once":
        sensor.heartbeat(force=True)
        sensor.once()
        return 0
    try:
        sensor.run()
    except KeyboardInterrupt:
        return 130
    return 0


if __name__ == "__main__":
    sys.exit(main())
