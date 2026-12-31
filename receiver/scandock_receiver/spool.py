# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Picks up finished scans and keeps them until Nextcloud has confirmed them.

Layout below the data directory:
  inbox/<folder>/  the scanner writes here
  spool/<id>.json  name, inbox and time of a scan
  spool/<id>.data  the scan itself
  failed/          scans Nextcloud refused for good, with the reason

collect() and deliver() may run in different threads.
"""

import hashlib
import json
import logging
import os
import time
import uuid
from pathlib import Path

from .api import Api, ApiError

log = logging.getLogger("scandock")

SETTLE = 4  # seconds without any change
INCOMPLETE = 600  # after this, take a PDF even without an end marker
BACKOFF = (5, 15, 60, 300)


def write_json(path: Path, data: dict) -> None:
    """Replaces the file in one step, readable only by the owner."""
    tmp = path.with_name(path.name + ".tmp")
    tmp.unlink(missing_ok=True)
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, "w") as f:
        json.dump(data, f)
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, path)
    sync_dir(path.parent)


def sync_dir(path: Path) -> None:
    fd = os.open(path, os.O_RDONLY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def open_files() -> set[tuple[int, int]]:
    """Files other processes have open, as far as we may see them."""
    found = set()
    for proc in Path("/proc").iterdir():
        if not proc.name.isdigit() or int(proc.name) == os.getpid():
            continue
        try:
            for fd in (proc / "fd").iterdir():
                try:
                    st = fd.stat()
                    found.add((st.st_dev, st.st_ino))
                except OSError:
                    pass
        except OSError:
            pass
    return found


def pdf_complete(path: Path) -> bool:
    with path.open("rb") as f:
        if f.read(5) != b"%PDF-":
            return True  # not a PDF, there is nothing to check
        f.seek(max(0, path.stat().st_size - 2048))
        return b"%%EOF" in f.read()


class Spool:
    def __init__(self, data: Path, clock=time.time):
        self.inbox, self.spool, self.failed = data / "inbox", data / "spool", data / "failed"
        for d in (self.inbox, self.spool, self.failed):
            d.mkdir(parents=True, exist_ok=True)
        self._clock = clock
        self._seen: dict[Path, tuple[tuple, float]] = {}
        self._retry: dict[str, tuple[int, float]] = {}
        self._recover()

    def _recover(self) -> None:
        """Cleans up after a stop between writing the details and moving the scan."""
        for tmp in self.spool.glob("*.tmp"):
            tmp.unlink()
        for meta in self.spool.glob("*.json"):
            if not meta.with_suffix(".data").exists():
                meta.unlink()

    def collect(self, inboxes: list[dict]) -> int:
        """Moves finished scans to the spool."""
        ready, present = [], set()
        for box in inboxes:
            folder = self.inbox / box["folder"]
            if not folder.is_dir():
                continue
            for path in folder.iterdir():
                if path.name.startswith(".") or path.is_symlink() or not path.is_file():
                    continue
                present.add(path)
                if self._settled(path):
                    ready.append((path, box))
        self._seen = {p: v for p, v in self._seen.items() if p in present}
        if not ready:
            return 0
        busy, count = open_files(), 0
        for path, box in ready:
            try:
                st = path.stat()
                if (st.st_dev, st.st_ino) in busy:
                    continue
                self._claim(path, box, st)
                count += 1
            except FileNotFoundError:
                continue
        return count

    def idle(self, inboxes: list[dict]) -> bool:
        """No scanner is writing and nothing waits to be picked up."""
        return not any(p.is_file() for box in inboxes for p in (self.inbox / box["folder"]).glob("*"))

    def _settled(self, path: Path) -> bool:
        try:
            st = path.stat()
            state = (st.st_ino, st.st_size, st.st_mtime_ns)
            now = self._clock()
            old = self._seen.get(path)
            if old is None or old[0] != state:
                self._seen[path] = (state, now)
                return False
            quiet = now - old[1]
            if st.st_size == 0 or quiet < SETTLE:
                return False
            return quiet >= INCOMPLETE or pdf_complete(path)
        except FileNotFoundError:
            return False

    def _claim(self, path: Path, box: dict, st: os.stat_result) -> None:
        scan = str(uuid.uuid4())
        name = path.name.encode("utf-8", "replace").decode()
        write_json(self.spool / f"{scan}.json", {
            "id": scan, "inbox": box["id"], "name": name, "time": int(st.st_mtime),
        })
        os.rename(path, self.spool / f"{scan}.data")
        sync_dir(self.spool)
        log.info("New scan in %s: %s", box["folder"], name)

    def add(self, scan: str, inbox: int, name: str, when: int, content: bytes) -> None:
        """Takes a scan that did not come through a folder."""
        tmp = self.spool / f"{scan}.data.tmp"
        with tmp.open("wb") as f:
            f.write(content)
            f.flush()
            os.fsync(f.fileno())
        write_json(self.spool / f"{scan}.json", {
            "id": scan, "inbox": inbox, "name": name.encode("utf-8", "replace").decode(), "time": when,
        })
        os.rename(tmp, self.spool / f"{scan}.data")
        sync_dir(self.spool)

    def deliver(self, api: Api) -> int:
        """Uploads everything that is due, oldest first."""
        done = 0
        for meta_path in sorted(self.spool.glob("*.json"), key=lambda p: p.stat().st_mtime):
            scan = meta_path.stem
            tries, due = self._retry.get(scan, (0, 0.0))
            # After a clock change to the past, do not wait longer than the longest delay
            if 0 < due - self._clock() <= BACKOFF[-1]:
                continue
            data = meta_path.with_suffix(".data")
            if not data.exists():
                continue  # just being picked up
            try:
                meta = json.loads(meta_path.read_text())
                before = data.stat()
                with data.open("rb") as f:
                    sha256 = hashlib.file_digest(f, "sha256").hexdigest()
                answer = api.upload(data, meta, sha256)
                if answer.get("status") != "stored" or answer.get("sha256") != sha256:
                    raise ApiError("Nextcloud did not confirm the scan")
                after = data.stat()
                if (before.st_size, before.st_mtime_ns) != (after.st_size, after.st_mtime_ns):
                    self._fail(meta_path, "File changed during the upload")
                    continue
            except ApiError as e:
                if not e.retry:
                    self._fail(meta_path, str(e))
                    continue
                delay = BACKOFF[min(tries, len(BACKOFF) - 1)]
                self._retry[scan] = (tries + 1, self._clock() + delay)
                log.warning("Upload of %s failed, next try in %d s: %s", scan, delay, e)
                continue
            except (OSError, ValueError, KeyError) as e:
                self._retry[scan] = (tries + 1, self._clock() + BACKOFF[-1])
                log.error("Cannot read scan %s: %s", scan, e)
                continue
            # The scan first: details without a scan are cleaned up on start
            data.unlink()
            meta_path.unlink()
            self._retry.pop(scan, None)
            done += 1
            log.info("Stored in Nextcloud as %s", answer.get("name"))
        return done

    def _fail(self, meta_path: Path, reason: str) -> None:
        meta = json.loads(meta_path.read_text())
        meta["error"] = reason
        write_json(self.failed / meta_path.name, meta)
        os.rename(meta_path.with_suffix(".data"), self.failed / f"{meta_path.stem}.data")
        meta_path.unlink()
        self._retry.pop(meta_path.stem, None)
        log.error("Nextcloud refused %s, kept in failed/: %s", meta["name"], reason)
