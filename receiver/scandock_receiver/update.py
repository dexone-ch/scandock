# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Takes newer versions of this program from the app in Nextcloud.

The container brings a program that always stays. A newer one is kept in the data directory as a signed
zip file and is started by the one from the container. If it does not work, the previous one goes on.
"""

import json
import logging
import os
import re
import subprocess
import sys
import time
import zipfile
from pathlib import Path

from . import __version__
from .api import Api, ApiError
from .spool import write_json

log = logging.getLogger("scandock")

LAUNCH = "SCANDOCK_LAUNCH"  # how the program of the container was started, set while a newer one runs
TRIES = 3
TRY_AGAIN = 24 * 3600


class UpdateError(Exception):
    pass


def number(version: str) -> tuple[int, ...]:
    if not re.fullmatch(r"\d{1,5}(\.\d{1,5}){2}", version):
        raise UpdateError(f"Invalid version {version[:30]!r}")
    return tuple(int(n) for n in version.split("."))


class Programs:
    def __init__(self, data: Path, key: Path | None = None, base: int | None = None, clock=time.time):
        self._dir = data / "program"
        self._key = key or Path(os.environ.get("SCANDOCK_UPDATE_KEY", "/opt/scandock/update.pem"))
        # Counts up when a program needs something new from the container, for example a package
        self._base = int(os.environ.get("SCANDOCK_BASE", "0")) if base is None else base
        self._clock = clock

    @property
    def enabled(self) -> bool:
        return self._key.is_file()

    def fetch(self, api: Api, offered: str) -> bool:
        """Gets the offered version. True if it is ready to start."""
        if not self.enabled or number(offered) <= number(__version__) or self._refused(offered):
            return False
        self._dir.mkdir(mode=0o700, exist_ok=True)
        path = self._dir / f"{offered}.zip"
        new, sig = path.with_suffix(".new"), path.with_suffix(".sig")
        program, signature = api.program()
        try:
            new.write_bytes(program)
            sig.write_bytes(signature)
            if self._check(new, sig) != offered:
                raise UpdateError("It contains another version")
            with new.open("rb") as f:
                os.fsync(f.fileno())
            os.replace(new, path)
        except UpdateError as e:
            log.error("Version %s cannot be used: %s", offered, e)
            self._refuse(offered)
            return False
        log.info("Version %s is ready", offered)
        return True

    def launch(self) -> None:
        """Replaces this process by the newest usable program. Returns if there is none."""
        if not self.enabled or not self._dir.is_dir():
            return
        for path in sorted(self._dir.glob("*.zip"), key=self._order, reverse=True):
            version = path.stem
            try:
                if number(version) <= number(__version__):
                    raise UpdateError("The container is not older")
                if self._check(path, path.with_suffix(".sig")) != version:
                    raise UpdateError("It contains another version")
                state = self._state()
                tries = state["tries"].get(version, 0)
                if tries >= TRIES:
                    log.error("Version %s did not work, going on with the previous one", version)
                    self._refuse(version)
                    continue
                if state["good"] != version:
                    state["tries"][version] = tries + 1
                    self._save(state)
            except UpdateError as e:
                log.info("Version %s is not used: %s", version, e)
                self._remove(version)
                continue
            os.environ[LAUNCH] = json.dumps(sys.orig_argv)
            os.execv(sys.executable, [sys.executable, str(path), *sys.argv[1:]])

    def confirm(self) -> None:
        """This version works, so older ones are not needed any more."""
        if LAUNCH not in os.environ or not self._dir.is_dir():
            return
        state = self._state()
        if state["good"] != __version__:
            self._save({"good": __version__, "tries": {}, "refused": state["refused"]})
            log.info("Updated to version %s", __version__)
        for path in self._dir.glob("*.zip"):
            if self._order(path) < number(__version__):
                self._remove(path.stem)

    def _check(self, path: Path, sig: Path) -> str:
        """Version inside a program, only if it was signed by the ScanDock project and runs in this container."""
        result = subprocess.run(["openssl", "dgst", "-sha512", "-verify", str(self._key), "-signature", str(sig), str(path)],
                                capture_output=True, timeout=30)
        if result.returncode:
            raise UpdateError("The signature is wrong")
        try:
            with zipfile.ZipFile(path) as z:
                text = z.read("scandock_receiver/__init__.py").decode()
        except (OSError, KeyError, ValueError, zipfile.BadZipFile) as e:
            raise UpdateError("The file is damaged") from e
        version, base = re.search(r'^__version__ = "(.+)"$', text, re.M), re.search(r"^__base__ = (\d+)$", text, re.M)
        if not version or not base:
            raise UpdateError("The file is damaged")
        if int(base[1]) > self._base:
            raise UpdateError("It needs a newer container")
        return version[1]

    @staticmethod
    def _order(path: Path) -> tuple[int, ...]:
        try:
            return number(path.stem)
        except UpdateError:
            return ()

    def _state(self) -> dict:
        empty = {"good": "", "tries": {}, "refused": {}}
        try:
            return {**empty, **json.loads((self._dir / "state.json").read_text())}
        except (OSError, ValueError):
            return empty

    def _save(self, state: dict) -> None:
        write_json(self._dir / "state.json", state)

    def _refused(self, version: str) -> bool:
        return 0 <= self._clock() - self._state()["refused"].get(version, float("-inf")) < TRY_AGAIN

    def _refuse(self, version: str) -> None:
        """Not again before tomorrow"""
        state = self._state()
        state["tries"].pop(version, None)
        state["refused"] = {version: self._clock()}
        self._save(state)
        self._remove(version)

    def _remove(self, version: str) -> None:
        for suffix in (".zip", ".sig", ".new"):
            (self._dir / (version + suffix)).unlink(missing_ok=True)


def restart() -> None:
    """Starts again with the program of the container, which then picks the newest version."""
    argv = json.loads(os.environ.pop(LAUNCH, "null")) or sys.orig_argv
    os.execv(sys.executable, [sys.executable, *argv[1:]])


def update(programs: Programs, api: Api) -> bool:
    try:
        return bool(api.offer) and programs.fetch(api, api.offer)
    except (ApiError, UpdateError, OSError, subprocess.SubprocessError) as e:
        log.warning("Update could not be loaded: %s", e)
        return False
