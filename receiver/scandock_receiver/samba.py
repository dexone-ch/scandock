# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Runs Samba with one share, one user and one folder per inbox."""

import logging
import os
import pwd
import re
import shutil
import signal
import subprocess
from pathlib import Path

log = logging.getLogger("scandock")

NAME = "Scanner"  # share and user, the app shows the same
FOLDER = re.compile(r"[A-Za-z0-9]+(-[A-Za-z0-9]+)*")
CLOSED = {"password": None, "inboxes": [], "mail": []}


def check(config: dict) -> None:
    """Folder names end up in paths, so trust nothing else."""
    folders = [box.get("folder") for box in config["inboxes"]]
    if (not re.fullmatch(r"[a-z0-9]{8,64}", str(config.get("password")))
            or not all(isinstance(box.get("id"), int) for box in config["inboxes"])
            or not all(isinstance(f, str) and len(f) <= 32 and FOLDER.fullmatch(f) for f in folders)
            or len({f.lower() for f in folders}) != len(folders)):
        raise ValueError("Invalid settings from Nextcloud")


def render(inbox_dir: Path, state: Path, owner: str, port: int = 445) -> str:
    return f"""[global]
server role = standalone server
server string = ScanDock
server min protocol = SMB2_02
map to guest = never
restrict anonymous = 2
load printers = no
disable spoolss = yes
disable netbios = yes
smb ports = {port}
passdb backend = tdbsam:{state}/passdb.tdb
private dir = {state}
lock directory = {state}
state directory = {state}
cache directory = {state}
pid directory = {state}
ncalrpc dir = {state}/ncalrpc
log level = 1

[{NAME}]
path = {inbox_dir}
valid users = {NAME.lower()}
force user = {owner}
read only = no
create mask = 0600
directory mask = 0700
follow symlinks = no
nt acl support = no
"""


class Samba:
    def __init__(self, inbox_dir: Path, state: Path, owner: str = "scandock", port: int = 445):
        self.inbox_dir, self.state, self.owner = inbox_dir, state, owner
        self.conf = state / "smb.conf"
        self._password: str | None = None
        self._folders: set[str] | None = None
        self._process: subprocess.Popen | None = None
        # The user is set up again on every start, so no old one can remain
        shutil.rmtree(state, ignore_errors=True)
        state.mkdir(parents=True, mode=0o700)
        self.conf.write_text(render(inbox_dir, state, owner, port))

    def apply(self, config: dict) -> None:
        folders, password = {box["folder"] for box in config["inboxes"]}, config["password"]
        if folders != self._folders:
            self._set_folders(folders)
            self._folders = folders
            log.info("Folders: %s", ", ".join(sorted(folders)) or "none")
        if password != self._password:
            user = NAME.lower()
            if password:
                self._unix_user(user)
                self._tool("pdbedit", f"--configfile={self.conf}", "-a", "-t", "-u", user, text=f"{password}\n{password}\n")
            else:
                self._tool("pdbedit", f"--configfile={self.conf}", "-x", "-u", user)
            self._password = password
            if self.alive():
                # Connections that are already open would go on with the old password
                self._tool("smbcontrol", f"--configfile={self.conf}", "smbd", "close-share", NAME)
        if password and not self.alive():
            # smbd ends its whole process group when it stops, and stops itself when a piped stdin closes
            self._process = subprocess.Popen(
                ["smbd", "--foreground", "--no-process-group", "--debug-stdout", f"--configfile={self.conf}"],
                stdin=subprocess.DEVNULL, start_new_session=True)

    def _set_folders(self, wanted: set[str]) -> None:
        """Only the folders of the inboxes are writable. Anywhere else a scan would be lost without an error."""
        account = pwd.getpwnam(self.owner)
        self.inbox_dir.chmod(0o755)
        for folder in self.inbox_dir.iterdir():
            if folder.name not in wanted and folder.is_dir() and not folder.is_symlink():
                try:
                    folder.rmdir()
                except OSError:
                    folder.chmod(0)  # keeps what is still inside
                    if os.geteuid() == 0:
                        os.chown(folder, 0, 0)
        for name in wanted:
            folder = self.inbox_dir / name
            folder.mkdir(exist_ok=True)
            if os.geteuid() == 0:
                os.chown(folder, account.pw_uid, account.pw_gid)
            folder.chmod(0o700)
        self.inbox_dir.chmod(0o555)

    def alive(self) -> bool:
        return self._process is not None and self._process.poll() is None

    def stop(self) -> None:
        if self.alive():
            self._process.terminate()
            try:
                self._process.wait(10)
            except subprocess.TimeoutExpired:
                pass
            try:
                # Also what is left of open connections, or the port would stay in use
                os.killpg(self._process.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            self._process.wait()

    @staticmethod
    def _unix_user(name: str) -> None:
        try:
            pwd.getpwnam(name)
        except KeyError:
            Samba._tool("useradd", "--system", "--no-create-home", "--shell", "/usr/sbin/nologin", name)

    @staticmethod
    def _tool(*cmd: str, text: str | None = None) -> None:
        result = subprocess.run(cmd, input=text, capture_output=True, text=True, timeout=30)
        if result.returncode:
            raise OSError(f"{cmd[0]} failed: {(result.stderr or result.stdout).strip()[-300:]}")
