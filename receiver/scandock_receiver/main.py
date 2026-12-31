# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Command line and main loop."""

import argparse
import hashlib
import json
import logging
import os
import signal
import sys
import threading
import time
from pathlib import Path

from . import __version__, mail
from .api import Api, ApiError
from .samba import CLOSED, Samba, check
from .spool import Spool, write_json
from .update import LAUNCH, Programs, restart, update

log = logging.getLogger("scandock")

CONFIG_EVERY = 60
MAIL_EVERY = 120
MAIL_LOGIN_EVERY = 900  # after a wrong password, so that the provider does not lock the account
POLL_EVERY = 2
PROVE_WITHIN = 600  # a new version has to reach Nextcloud in this time
WAIT_FOR_SCANS = 3600  # an update waits for a running scan, but not forever


def pair(data: Path, url: str, code: str) -> None:
    token = Api(url).pair(code)
    data.mkdir(parents=True, exist_ok=True)
    write_json(data / "receiver.json", {"url": url, "token": token, "code": fingerprint(code)})


def fingerprint(code: str) -> str:
    return hashlib.sha256(code.encode()).hexdigest()


def pair_from_env(data: Path, stop: threading.Event) -> None:
    """Uses SCANDOCK_URL and SCANDOCK_CODE once, a new code connects again."""
    url, code = os.environ.get("SCANDOCK_URL", ""), os.environ.get("SCANDOCK_CODE", "")
    file = data / "receiver.json"
    if not url or not code or (file.exists() and json.loads(file.read_text()).get("code") == fingerprint(code)):
        return
    while not stop.is_set():
        try:
            pair(data, url, code)
            log.info("Connected to %s", url)
            return
        except ApiError as e:
            log.error("Could not connect: %s", e)
            if file.exists():
                return  # keep the connection we have
            # Do not hammer Nextcloud with a wrong code
            stop.wait(300 if e.reason == "denied" else 15)


def run(data: Path, samba: Samba | None, stop: threading.Event, programs: Programs) -> bool:
    """True if the program has to start again."""
    settings = json.loads((data / "receiver.json").read_text())
    api = Api(settings["url"], settings["token"])
    spool = Spool(data)

    def deliver() -> None:
        while not stop.wait(POLL_EVERY):
            try:
                spool.deliver(api)
            except Exception:
                log.exception("Unexpected problem while uploading")

    # Separate, so that a slow upload does not hold up new scans
    threading.Thread(target=deliver, daemon=True).start()

    cache = data / "inboxes.json"
    # With the last known settings, scans are accepted even while Nextcloud is down
    config = json.loads(cache.read_text()) if cache.exists() else CLOSED
    if "password" not in config:  # written by version 0.1
        config = CLOSED
    config.setdefault("mail", [])  # written by version 0.2

    def fetch_mail() -> None:
        box = mail.Mail(spool, data / "mail.json")
        known: dict[int, tuple[dict, float]] = {}
        while not stop.wait(POLL_EVERY):
            try:
                boxes = config["mail"]
                box.keep(boxes)
                known = {b["id"]: known[b["id"]] for b in boxes if b["id"] in known}
                for b in boxes:
                    old, due = known.get(b["id"], (None, 0.0))
                    if old == b and time.monotonic() < due:
                        continue
                    error = poll_mail(box, b, api)
                    known[b["id"]] = (b, time.monotonic() + (MAIL_LOGIN_EVERY if error == "login" else MAIL_EVERY))
                    try:
                        api.mail_status(b["id"], error)
                    except ApiError as e:
                        log.warning("Mailbox state could not be reported: %s", e)
            except Exception:
                log.exception("Unexpected problem with a mailbox")

    threading.Thread(target=fetch_mail, daemon=True).start()
    next_config = 0.0
    started, proved, ready_since = time.monotonic(), LAUNCH not in os.environ, None
    try:
        while not stop.is_set():
            try:
                if time.monotonic() >= next_config:
                    next_config = time.monotonic() + CONFIG_EVERY
                    fresh = load(api, config)
                    if fresh != config or not cache.exists():
                        config = fresh
                        write_json(cache, config)
                        log.info("Settings updated, %d inboxes", len(config["inboxes"]))
                    if ready_since is None and update(programs, api):
                        ready_since = time.monotonic()
                if samba:
                    samba.apply(config)
                else:
                    for box in config["inboxes"]:
                        (spool.inbox / box["folder"]).mkdir(exist_ok=True)
                spool.collect(config["inboxes"])
                (data / "alive").touch()
                if not proved and api.answered:
                    programs.confirm()
                    proved = True
                if ready_since is not None and (spool.idle(config["inboxes"]) or time.monotonic() > ready_since + WAIT_FOR_SCANS):
                    log.info("Starting the new version")
                    return True
            except Exception:
                log.exception("Unexpected problem, trying again")
            if not proved and time.monotonic() > started + PROVE_WITHIN:
                log.error("This version does not work here")
                return True
            stop.wait(POLL_EVERY)
    finally:
        if samba:
            samba.stop()
    return False


def poll_mail(boxes: mail.Mail, box: dict, api: Api) -> str:
    try:
        token = ""
        if box.get("auth") == "microsoft":
            try:
                token = api.mail_token(box["id"])
            except ApiError as e:
                raise mail.MailError(e.reason if e.reason in ("signin", "client") else "connect", e) from e
        boxes.poll(box, token)
        return ""
    except mail.MailError as e:
        log.warning("Mailbox %d: %s", box["id"], e)
        return e.code
    except Exception:
        log.exception("Mailbox %d", box["id"])
        return "server"


def load(api: Api, current: dict) -> dict:
    try:
        fresh = api.config()
        check(fresh)
        boxes = fresh.get("mail", [])
        mail.check(boxes)
        return {"password": fresh["password"], "inboxes": fresh["inboxes"], "mail": boxes}
    except ApiError as e:
        if e.reason == "denied":
            # Better an error on the scanner than scans that never arrive
            api.answered = True
            log.error("Nextcloud does not know this receiver any more, the network folder is closed")
            return CLOSED
        log.warning("Settings could not be loaded: %s", e)
    except ValueError as e:
        log.warning("Settings could not be used: %s", e)
    return current


def main() -> int:
    parser = argparse.ArgumentParser(prog="scandock-receiver")
    parser.add_argument("--version", action="version", version=__version__)
    parser.add_argument("--data", type=Path, default=Path("/var/lib/scandock"))
    sub = parser.add_subparsers(dest="command", required=True)
    pair_cmd = sub.add_parser("pair", help="connect to Nextcloud")
    pair_cmd.add_argument("url")
    pair_cmd.add_argument("code")
    run_cmd = sub.add_parser("run", help="receive and upload scans")
    run_cmd.add_argument("--samba", action="store_true", help="offer the inboxes as a network folder")
    run_cmd.add_argument("--samba-state", type=Path, default=Path("/run/scandock-samba"))
    run_cmd.add_argument("--samba-owner", default="scandock", help="system user who owns the files")
    run_cmd.add_argument("--samba-port", type=int, default=445)
    sub.add_parser("health", help="check whether the receiver is running")
    args = parser.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    if args.command == "pair":
        try:
            pair(args.data, args.url, args.code)
        except (ApiError, ValueError) as e:
            print(e, file=sys.stderr)
            return 1
        print("Connected")
        return 0

    if args.command == "health":
        try:
            return int(time.time() - (args.data / "alive").stat().st_mtime > 120)
        except OSError:
            return 1

    programs = Programs(args.data)
    if LAUNCH not in os.environ:
        programs.launch()
    log.info("ScanDock receiver %s", __version__)
    stop = threading.Event()
    for sig in (signal.SIGTERM, signal.SIGINT):
        signal.signal(sig, lambda *_: stop.set())
    pair_from_env(args.data, stop)
    if stop.is_set():
        return 0
    if not (args.data / "receiver.json").exists():
        print("Not connected yet, set SCANDOCK_URL and SCANDOCK_CODE", file=sys.stderr)
        return 1
    samba = Samba(args.data / "inbox", args.samba_state, args.samba_owner, args.samba_port) if args.samba else None
    if run(args.data, samba, stop, programs):
        restart()
    return 0


if __name__ == "__main__":
    sys.exit(main())
