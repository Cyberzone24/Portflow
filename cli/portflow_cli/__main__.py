"""Kommandozeile: pfcli …"""

from __future__ import annotations

import argparse
import sys
from typing import Any

from rich import box
from rich.console import Console
from rich.prompt import Confirm, Prompt
from rich.table import Table

from . import __version__, api, config, lldp, payload as pl, queue

console = Console()


def _interactive() -> bool:
    return sys.stdin.isatty()


def _pick_select(message: str, choices: list[tuple[str, str]], default: str | None = None) -> str | None:
    try:
        import questionary
        from questionary import Choice

        return questionary.select(message, choices=[Choice(title=t, value=v) for v, t in choices], default=default).ask()
    except Exception:
        console.print(f"[bold]{message}:[/]")
        for index, (value, title) in enumerate(choices, 1):
            marker = " *" if default is not None and value == default else "  "
            console.print(f" {marker}{index:>2}. {title}")
        answer = Prompt.ask("Auswahl", default=default or "")
        if answer.isdigit() and 1 <= int(answer) <= len(choices):
            return choices[int(answer) - 1][0]
        return answer or default


def _pick_device_type(default: str = "notebook") -> str:
    choices = [(value, f"{label} ({value})") for value, label in pl.DEVICE_TYPES]
    return _pick_select("Gerätetyp", choices, default=pl.device_type(default, "notebook")) or default


def _choose_recorded_port(outlet_ports: list[str], default: str | None = None) -> str:
    if len(outlet_ports) <= 1:
        return outlet_ports[0] if outlet_ports else ""
    picked = _pick_select("Welcher Port der Dose wurde gerade aufgenommen?", [(p, p) for p in outlet_ports], default=default or outlet_ports[0])
    return picked or default or outlet_ports[0]


def _print_neighbour(neighbour: lldp.LldpNeighbour) -> None:
    table = Table(title="LLDP-Nachbar", box=box.SIMPLE_HEAVY, show_header=False)
    for key, value in (
        ("System-Name", neighbour.sys_name),
        ("System-Beschreibung", neighbour.sys_desc),
        ("Management-Adresse", neighbour.mgmt_address),
        ("Chassis-ID", neighbour.chassis_id),
        ("Port-ID", neighbour.port_id),
        ("Port-Beschreibung", neighbour.port_desc),
        ("PVID", str(neighbour.pvid) if neighbour.pvid is not None else ""),
    ):
        table.add_row(f"[bold]{key}[/]", value or "—")
    console.print(table)


def _record_summary(record: queue.Record) -> dict[str, str]:
    p = pl.upgrade(record.payload or {})
    lldp_data = p.get("lldp") or {}
    expected = p.get("expected_device") or {}
    return {
        "id": str(record.id),
        "captured_at": record.captured_at,
        "customer": str(p.get("customer") or ""),
        "room": str(p.get("room") or ""),
        "outlet": str(p.get("outlet_caption") or ", ".join(p.get("outlet_ports") or [])),
        "recorded_port": str(p.get("recorded_port") or ""),
        "switch": str(lldp_data.get("sys_name") or lldp_data.get("mgmt_address") or lldp_data.get("chassis_id") or ""),
        "switch_port": str(lldp_data.get("port_id") or lldp_data.get("port_desc") or ""),
        "device": " ".join(x for x in (str(expected.get("name") or ""), f"[{expected['mac']}]" if expected.get("mac") else "") if x),
        "status": record.status,
        "note": str(record.last_error or record.server_link or ""),
    }


def _print_record(record: queue.Record) -> None:
    s = _record_summary(record)
    p = pl.upgrade(record.payload or {})
    table = Table(title=f"Datensatz #{record.id}", box=box.SIMPLE_HEAVY, show_header=False)
    for key, value in (
        ("Status", s["status"]),
        ("Erfasst am", s["captured_at"]),
        ("Kunde", s["customer"] or "(Standardkunde)"),
        ("Raum", s["room"]),
        ("Dose", s["outlet"]),
        ("Aufgenommener Port", s["recorded_port"]),
        ("Weitere Dosen-Ports", ", ".join(x for x in p.get("outlet_ports") or [] if x != s["recorded_port"])),
        ("Switch", s["switch"]),
        ("Switch-Port", s["switch_port"]),
        ("Endgerät", s["device"]),
        ("Ersetzen erlaubt (force)", "ja" if p.get("force") else "nein"),
        ("Hinweis", s["note"]),
    ):
        table.add_row(f"[bold]{key}[/]", value or "—")
    console.print(table)


def _pick_interface(preferred_iface: str | None) -> str | None:
    if preferred_iface:
        return preferred_iface
    interfaces = lldp.list_interfaces()
    if not interfaces:
        console.print("[red]Keine Netzwerkschnittstelle gefunden.[/]")
        return None
    return _pick_select("Schnittstelle für den Mitschnitt", [(i, i) for i in interfaces], default=interfaces[0])


def _collect_expected_device(args: argparse.Namespace, *, existing: dict[str, Any] | None = None, interactive: bool = True) -> dict[str, Any] | None:
    requested = any(getattr(args, k, None) not in (None, "") for k in ("expected_device", "expected_type", "expected_mac"))
    if interactive and not requested:
        if not Confirm.ask("Endgerät an dieser Dose erfassen?", default=existing is not None):
            return None
    elif not requested and existing is None:
        return None
    existing = existing or {}

    dtype = args.expected_type or (_pick_device_type(existing.get("type") or "notebook") if interactive else existing.get("type") or "other")
    dtype = pl.device_type(dtype)
    name_default = str(args.expected_device or existing.get("name") or pl.device_label(dtype))
    name = args.expected_device or (Prompt.ask("Gerätename", default=name_default) if interactive else name_default)
    name = str(name or "").strip()
    if name == "":
        return None

    mac_input = args.expected_mac
    if mac_input is None and interactive:
        mac_input = Prompt.ask("MAC-Adresse (optional)", default=str(existing.get("mac") or ""))
    mac_input = str(mac_input if mac_input is not None else existing.get("mac") or "").strip()
    mac = pl.normalize_mac(mac_input) if mac_input else None
    if mac_input and mac is None:
        raise SystemExit(f"Ungültige MAC-Adresse: {mac_input}")

    device = {"name": name, "type": dtype}
    if mac:
        device["mac"] = mac
    return device


def _outlet_from_input(outlet_input: str, recorded_port: str | None, interactive: bool) -> tuple[str, list[str], str]:
    caption, ports, recorded = pl.normalize_outlet(outlet_input, preferred_recorded_port=recorded_port)
    # Doppeldose direkt eingegeben („G.15-16“): nachfragen, welcher Port aufgenommen wurde
    if len(ports) > 1 and not recorded_port and outlet_input.replace(" ", "") == caption and interactive:
        recorded = _choose_recorded_port(ports, recorded)
    return caption, ports, recorded


# ---------------------------------------------------------------------- Befehle


def cmd_login(args: argparse.Namespace) -> int:
    cfg = config.Config.load()
    if args.url:
        cfg.base_url = args.url.rstrip("/")
    if not cfg.base_url:
        cfg.base_url = Prompt.ask("Portflow-URL (z. B. https://portflow.example)").rstrip("/")
    cfg.verify_tls = not args.insecure
    console.print("[dim]Token in Portflow erstellen: Profil → API-Tokens → „Lesen und schreiben“.[/]")
    cfg.token = (args.token or Prompt.ask("API-Token", password=True)).strip()

    try:
        with api.ApiClient(cfg) as client:
            user = client.me()
    except api.ApiError as exc:
        console.print(f"[red]✗ Anmeldung fehlgeschlagen:[/] {exc.message}")
        console.print("[dim]Nichts gespeichert.[/]")
        return 2
    cfg.user = str(user.get("username") or user.get("name") or "")
    cfg.save()
    console.print(f"[green]✓[/] Angemeldet als {user.get('name') or cfg.user} @ {cfg.base_url}")
    if not cfg.customer_id:
        console.print("[dim]Standardkunde festlegen:  pfcli customer[/]")
    return 0


def cmd_logout(_: argparse.Namespace) -> int:
    config.Config.load().forget()
    console.print("[green]✓[/] Abgemeldet, Token und Einstellungen entfernt.")
    return 0


def cmd_customer(args: argparse.Namespace) -> int:
    cfg = config.Config.load()
    config.require_configured(cfg)
    with api.ApiClient(cfg) as client:
        try:
            if args.ref:
                customer = client.resolve_customer(args.ref)
            else:
                search = Prompt.ask("Suche (Name oder Nummer, leer = alle)", default="") if _interactive() else ""
                found = client.customers(search or None)
                if not found:
                    console.print("Keine Kunden gefunden.")
                    return 1
                choices = [(c["id"], f"{c.get('customer_number') or '–'}  {c['name']}") for c in found]
                picked = _pick_select("Standardkunde", choices, default=cfg.customer_id or None)
                customer = next((c for c in found if c["id"] == picked), None)
                if customer is None:
                    return 1
        except api.ApiError as exc:
            console.print(f"[red]✗[/] {exc.message}")
            return 1
    cfg.customer_id = customer["id"]
    cfg.customer_name = customer.get("name") or ""
    cfg.save()
    console.print(f"[green]✓[/] Standardkunde: {cfg.customer_name}")
    return 0


def cmd_record(args: argparse.Namespace) -> int:
    interactive = _interactive()
    room = str(args.room or (Prompt.ask("Raum", default="") if interactive else "")).strip()
    if room == "":
        console.print("[red]Raum fehlt (--room).[/]")
        return 1
    outlet_input = str(args.outlet or (Prompt.ask("Dose / Netzwerkport", default="") if interactive else "")).strip()
    if outlet_input == "":
        console.print("[red]Dose fehlt (--outlet).[/]")
        return 1
    caption, ports, recorded = _outlet_from_input(outlet_input, args.recorded_port, interactive)
    if not recorded:
        console.print("[red]Kein aufgenommener Port gewählt.[/]")
        return 1

    expected_device = _collect_expected_device(args, interactive=interactive)
    if args.no_lldp:
        wants_lldp = False
    elif args.iface or not interactive:
        wants_lldp = True
    else:
        wants_lldp = Confirm.ask("LLDP-Mitschnitt für diesen Port starten?", default=True)

    neighbour: lldp.LldpNeighbour | None = None
    if wants_lldp:
        iface = _pick_interface(args.iface)
        if not iface:
            return 2
        console.print(f"[cyan]Warte auf LLDP an {iface} (höchstens {args.timeout}s) …[/]")
        try:
            neighbour = lldp.capture(iface, timeout=args.timeout)
        except PermissionError as exc:
            console.print(
                f"[red]Keine Berechtigung für den Mitschnitt: {exc}[/]\n"
                "Linux: sudo setcap cap_net_raw,cap_net_admin=eip \"$(readlink -f \"$(which python3)\")\"\n"
                "Windows: Eingabeaufforderung als Administrator starten."
            )
            return 2
        except lldp.CaptureUnavailable as exc:
            console.print(f"[red]{exc}[/]\n[dim]Ohne Mitschnitt erfassen: --no-lldp[/]")
            return 2
        except TimeoutError as exc:
            console.print(f"[yellow]{exc}[/]")
            return 1
        _print_neighbour(neighbour)
    else:
        console.print("[dim]Ohne LLDP-Mitschnitt (nur Dose ↔ Patchpanel).[/]")

    record_payload = pl.build(
        room=room, outlet_caption=caption, recorded_port=recorded, outlet_ports=ports,
        neighbour=neighbour, expected_device=expected_device, force=args.force, customer=args.customer,
    )
    record_id = queue.enqueue(record_payload)
    console.print(f"[green]✓[/] Gespeichert als Datensatz #{record_id}.")

    if args.sync:
        return cmd_sync(argparse.Namespace(only=record_id, dry_run=False, force=False, yes=False, customer=None))
    cfg = config.Config.load()
    if not (cfg.base_url and cfg.token):
        console.print("[yellow]Nicht angemeldet – Datensatz bleibt lokal. Später `pfcli sync` ausführen.[/]")
    return 0


def _print_plan(result: dict) -> None:
    console.print(f"    {result.get('summary') or ''}")
    for conflict in result.get("conflicts") or []:
        between = " ↔ ".join(conflict.get("between") or []) or conflict.get("connection_id", "?")
        console.print(f"    [yellow]ersetzt ({conflict.get('kind')}):[/] {between}")


def cmd_sync(args: argparse.Namespace) -> int:
    """Erst Vorschau (dry_run) je Datensatz, bei Konflikten Rückfrage, dann schreiben."""
    cfg = config.Config.load()
    config.require_configured(cfg)
    items = queue.pending()
    if args.only:
        items = [r for r in items if r.id == args.only]
    if not items:
        console.print("Nichts zu übertragen.")
        return 0

    ok = fail = skipped = 0
    interactive = _interactive() and not args.yes
    with api.ApiClient(cfg) as client:
        try:
            client.me()
        except api.ApiError as exc:
            console.print(f"[red]✗ Anmeldung fehlgeschlagen:[/] {exc.message}")
            return 1

        customers: dict[str, dict] = {}
        for record in items:
            ref = args.customer or record.payload.get("customer") or cfg.customer_id
            label = _record_summary(record)
            title = f"#{record.id} {label['room']} · {label['recorded_port']}"
            if not ref:
                queue.mark_failed(record.id, "Kein Kunde: --customer angeben oder `pfcli customer` ausführen.")
                console.print(f"[red]✗[/] {title}: kein Kunde (pfcli customer)")
                fail += 1
                continue
            try:
                if ref not in customers:
                    customers[ref] = client.resolve_customer(ref)
                customer_id = customers[ref]["id"]

                plan = client.record_link(customer_id, pl.to_api(record.payload, dry_run=True))
                if args.dry_run:
                    console.print(f"[cyan]Vorschau[/] {title} ({customers[ref].get('name')})")
                    _print_plan(plan)
                    continue

                force = bool(record.payload.get("force")) or args.force
                if plan.get("conflicts") and not force:
                    console.print(f"[yellow]![/] {title}: bestehende Verbindungen würden ersetzt")
                    _print_plan(plan)
                    if interactive and Confirm.ask("    Ersetzen?", default=False):
                        force = True
                    else:
                        queue.mark_failed(record.id, "Konflikt: bestehende Verbindungen würden ersetzt (mit --force bzw. `pfcli edit --force` bestätigen).")
                        skipped += 1
                        continue

                result = client.record_link(customer_id, pl.to_api(record.payload, force=force))
                summary = str(result.get("summary") or "ok")
                queue.mark_synced(record.id, summary)
                console.print(f"[green]✓[/] {title}: {summary}")
                ok += 1
            except api.ApiError as exc:
                if not args.dry_run:
                    queue.mark_failed(record.id, exc.message)
                console.print(f"[red]✗[/] {title}: {exc.message}")
                fail += 1
                if exc.status in (0, 401):
                    break

    if not args.dry_run:
        console.print(f"[bold]Fertig.[/] übertragen={ok} offen (Konflikt)={skipped} fehlgeschlagen={fail}")
    return 0 if fail == 0 and skipped == 0 else 1


def cmd_status(_: argparse.Namespace) -> int:
    stats = queue.stats()
    cfg = config.Config.load()
    table = Table(box=box.SIMPLE_HEAVY, show_header=False)
    for key, value in (
        ("Server", cfg.base_url),
        ("Benutzer", cfg.user),
        ("Token", "gespeichert" if cfg.token else "—"),
        ("Standardkunde", cfg.customer_name),
        ("Offen", str(stats.get("pending", 0))),
        ("Fehlgeschlagen", str(stats.get("failed", 0))),
        ("Übertragen", str(stats.get("synced", 0))),
        ("Warteschlange", queue.db_path()),
    ):
        table.add_row(f"[bold]{key}[/]", value or "—")
    console.print(table)
    return 0


def cmd_list(args: argparse.Namespace) -> int:
    rows = queue.list_records(args.status)
    if not rows:
        console.print("Keine Datensätze.")
        return 0
    table = Table(box=box.SIMPLE_HEAVY)
    for column in ("ID", "Erfasst", "Raum", "Dose", "Port", "Switch", "Switch-Port", "Status", "Endgerät"):
        table.add_column(column)
    for record in rows:
        s = _record_summary(record)
        table.add_row(s["id"], s["captured_at"], s["room"] or "—", s["outlet"] or "—", s["recorded_port"] or "—",
                      s["switch"] or "—", s["switch_port"] or "—", s["status"], s["device"] or "—")
    console.print(table)
    return 0


def cmd_show(args: argparse.Namespace) -> int:
    record = queue.get_record(args.record_id)
    if record is None:
        console.print(f"[red]Datensatz #{args.record_id} nicht gefunden.[/]")
        return 1
    _print_record(record)
    return 0


def cmd_edit(args: argparse.Namespace) -> int:
    """Alles außer dem LLDP-Mitschnitt lokal ändern; setzt den Datensatz auf „offen“."""
    record = queue.get_record(args.record_id)
    if record is None:
        console.print(f"[red]Datensatz #{args.record_id} nicht gefunden.[/]")
        return 1
    interactive = _interactive()
    p = pl.upgrade(record.payload)

    ask = lambda label, value, default: str(value if value is not None else (Prompt.ask(label, default=default) if interactive else default)).strip()  # noqa: E731
    room = ask("Raum", args.room, str(p.get("room") or ""))
    outlet_input = ask("Dose / Netzwerkport", args.outlet, str(p.get("recorded_port") or p.get("outlet_caption") or ""))
    if room == "" or outlet_input == "":
        raise SystemExit("Raum und Dose dürfen nicht leer sein.")
    caption, ports, recorded = _outlet_from_input(outlet_input, args.recorded_port or p.get("recorded_port"), interactive)
    expected = _collect_expected_device(args, existing=p.get("expected_device"), interactive=interactive)

    if args.force is not None:
        force = args.force
    elif interactive:
        force = Confirm.ask("Bestehende Verbindungen beim Übertragen ersetzen (force)?", default=bool(p.get("force")))
    else:
        force = bool(p.get("force"))

    p.update({"room": room, "outlet_caption": caption, "outlet_ports": ports, "recorded_port": recorded})
    if args.customer is not None:
        p["customer"] = args.customer or None
    p = {k: v for k, v in p.items() if v is not None}
    if expected is None:
        p.pop("expected_device", None)
    else:
        p["expected_device"] = expected
    if force:
        p["force"] = True
    else:
        p.pop("force", None)
    queue.update_payload(record.id, p, status="pending")
    console.print(f"[green]✓[/] Datensatz #{record.id} geändert und wieder offen.")
    return 0


def cmd_delete(args: argparse.Namespace) -> int:
    record = queue.get_record(args.record_id)
    if record is None:
        console.print(f"[red]Datensatz #{args.record_id} nicht gefunden.[/]")
        return 1
    if not args.yes:
        _print_record(record)
        if not Confirm.ask(f"Datensatz #{record.id} wirklich löschen?", default=False):
            console.print("Abgebrochen.")
            return 1
    if not queue.delete_record(record.id):
        console.print(f"[red]Datensatz #{record.id} konnte nicht gelöscht werden.[/]")
        return 1
    console.print(f"[green]✓[/] Datensatz #{record.id} gelöscht.")
    return 0


def cmd_purge(_: argparse.Namespace) -> int:
    console.print(f"{queue.purge_synced()} übertragene Datensätze entfernt.")
    return 0


def _expected_args(parser: argparse.ArgumentParser) -> None:
    parser.add_argument("--expected-device", help="Name des Endgeräts an der Dose, z. B. „Drucker EG“")
    parser.add_argument("--expected-type", help="Gerätetyp: " + ", ".join(v for v, _ in pl.DEVICE_TYPES))
    parser.add_argument("--expected-mac", help="MAC-Adresse des Endgeräts (beliebige Schreibweise)")


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="pfcli", description="Portflow vor Ort: Dosen per LLDP erfassen und übertragen")
    parser.add_argument("--version", action="version", version=f"pfcli {__version__}")
    sub = parser.add_subparsers(dest="cmd", required=True)

    p = sub.add_parser("login", help="Server und API-Token einrichten")
    p.add_argument("--url", help="Adresse von Portflow, z. B. https://portflow.example")
    p.add_argument("--token", help="API-Token (sonst verdeckte Abfrage; nicht in Skripten im Klartext ablegen)")
    p.add_argument("--insecure", action="store_true", help="TLS-Zertifikat nicht prüfen")
    p.set_defaults(func=cmd_login)

    p = sub.add_parser("logout", help="Token und Einstellungen entfernen")
    p.set_defaults(func=cmd_logout)

    p = sub.add_parser("customer", help="Standardkunde wählen")
    p.add_argument("ref", nargs="?", help="Kunden-ID, -Nummer oder Name (ohne Angabe: Auswahl)")
    p.set_defaults(func=cmd_customer)

    p = sub.add_parser("record", help="Dose erfassen (LLDP-Mitschnitt) und lokal speichern")
    p.add_argument("--iface", help="Netzwerkschnittstelle für den Mitschnitt")
    p.add_argument("--timeout", type=int, default=120, help="Wartezeit auf LLDP in Sekunden (Standard 120)")
    p.add_argument("--no-lldp", action="store_true", help="Ohne Mitschnitt erfassen (nur Dose ↔ Patchpanel)")
    p.add_argument("--room", help="Raum, z. B. 1.04")
    p.add_argument("--outlet", help="Dose bzw. Port, z. B. 1.4/G.15 oder 1.4/G.15-16")
    p.add_argument("--recorded-port", help="Welcher Port der Dose aufgenommen wurde")
    p.add_argument("--customer", help="Kunde (ID, Nummer oder Name); Standard: pfcli customer")
    _expected_args(p)
    p.add_argument("--force", action="store_true", help="Bestehende Verbindungen beim Übertragen ohne Rückfrage ersetzen")
    p.add_argument("--sync", action="store_true", help="Direkt übertragen")
    p.set_defaults(func=cmd_record)

    p = sub.add_parser("sync", help="Offene Datensätze übertragen (mit Vorschau und Rückfrage bei Konflikten)")
    p.add_argument("--only", type=int, help="Nur diesen Datensatz")
    p.add_argument("--dry-run", action="store_true", help="Nur Vorschau vom Server, nichts schreiben")
    p.add_argument("--force", action="store_true", help="Konflikte ohne Rückfrage ersetzen")
    p.add_argument("--yes", action="store_true", help="Keine Rückfragen; Konflikte ohne --force bleiben offen")
    p.add_argument("--customer", help="Kunde für alle Datensätze dieses Laufs")
    p.set_defaults(func=cmd_sync)

    p = sub.add_parser("status", help="Einstellungen und Warteschlange")
    p.set_defaults(func=cmd_status)

    p = sub.add_parser("list", help="Datensätze auflisten")
    p.add_argument("--status", choices=["pending", "failed", "synced"])
    p.set_defaults(func=cmd_list)

    p = sub.add_parser("show", help="Datensatz anzeigen")
    p.add_argument("record_id", type=int)
    p.set_defaults(func=cmd_show)

    p = sub.add_parser("edit", help="Datensatz lokal ändern")
    p.add_argument("record_id", type=int)
    p.add_argument("--room")
    p.add_argument("--outlet")
    p.add_argument("--recorded-port")
    p.add_argument("--customer", help="Kunde (leer = Standardkunde)")
    _expected_args(p)
    force = p.add_mutually_exclusive_group()
    force.add_argument("--force", dest="force", action="store_true", default=None, help="Konflikte beim Übertragen ersetzen")
    force.add_argument("--no-force", dest="force", action="store_false", help="Konflikte nicht ersetzen")
    p.set_defaults(func=cmd_edit)

    p = sub.add_parser("delete", help="Datensatz lokal löschen")
    p.add_argument("record_id", type=int)
    p.add_argument("--yes", action="store_true", help="Ohne Rückfrage")
    p.set_defaults(func=cmd_delete)

    p = sub.add_parser("purge", help="Übertragene Datensätze entfernen")
    p.set_defaults(func=cmd_purge)

    return parser


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    try:
        return int(args.func(args) or 0)
    except KeyboardInterrupt:
        console.print("\nAbgebrochen.")
        return 130


if __name__ == "__main__":
    sys.exit(main())
