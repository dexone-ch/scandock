# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Against a real Samba. Skipped if smbd or smbclient is missing.

Without root, the system users must exist, for example through nss_wrapper.
"""
import getpass
import os
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from pathlib import Path

from scandock_receiver.samba import CLOSED, Samba

PASSWORD = "abcdefgh2345"
A, B = {"id": 1, "folder": "Allgemein"}, {"id": 2, "folder": "Buero-1"}


@unittest.skipUnless(shutil.which("smbd") and shutil.which("smbclient"), "Samba is not installed")
class SambaTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory(prefix="sd")
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)
        # smbd leaves root for the owner of the folders, as in the container
        owner = "nobody" if os.geteuid() == 0 else getpass.getuser()
        self.dir.chmod(0o755)
        (self.dir / "inbox").mkdir()
        (self.dir / "scan.pdf").write_bytes(b"%PDF-1.4\nx\n%%EOF\n")
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0))
            self.port = s.getsockname()[1]
        self.samba = Samba(self.dir / "inbox", self.dir / "state", owner, self.port)
        self.addCleanup(self.samba.stop)
        self.apply(A, B)
        for _ in range(50):
            try:
                socket.create_connection(("127.0.0.1", self.port), 1).close()
                break
            except OSError:
                time.sleep(0.1)

    def apply(self, *boxes, password=PASSWORD):
        self.samba.apply({"password": password, "inboxes": list(boxes)})

    def client(self, user, password, command, *options):
        r = subprocess.run(["smbclient", "--configfile=/dev/null", "//127.0.0.1/Scanner", "-p", str(self.port), "-U", f"{user}%{password}", *options, "-c", command],
                           capture_output=True, text=True, timeout=20)
        return r.returncode == 0 and "NT_STATUS" not in r.stdout + r.stderr

    def put(self, target, *options, user="Scanner", password=PASSWORD):
        return self.client(user, password, f'put {self.dir}/scan.pdf "{target}"', *options)

    def test_access(self):
        self.assertTrue(self.put("Allgemein/Büro 1.pdf"))
        self.assertEqual((self.dir / "scan.pdf").read_bytes(), (self.dir / "inbox/Allgemein/Büro 1.pdf").read_bytes())
        self.assertTrue(self.put("Buero-1/a.pdf"))
        self.assertTrue(self.put("allgemein/klein.pdf", user="scanner"), "upper and lower case do not matter")
        self.assertFalse(self.put("Allgemein/x.pdf", password="falsch12345"), "wrong password")
        self.assertFalse(self.put("Allgemein/x.pdf", user="", password=""), "anonymous")
        self.assertFalse(self.put("Allgemein/x.pdf", "-m", "NT1", "--option=client min protocol=NT1"), "SMB 1")
        self.assertTrue(self.put("Allgemein/smb2.pdf", "-m", "SMB2_02"), "oldest allowed version")

    def test_nothing_is_accepted_outside_the_inboxes(self):
        self.assertFalse(self.put("x.pdf"), "next to the folders")
        self.assertFalse(self.client("Scanner", PASSWORD, "mkdir Neu"), "new folder")
        self.assertFalse(self.client("Scanner", PASSWORD, "rename Allgemein Anders"), "renamed folder")
        self.assertFalse(self.client("Scanner", PASSWORD, "rmdir Allgemein"), "removed folder")

    def test_folders_at_runtime(self):
        self.assertTrue(self.put("Buero-1/wartet.pdf"))
        self.apply(A)
        self.assertFalse(self.put("Buero-1/x.pdf"), "removed inbox that still holds a scan")
        self.assertTrue(self.put("Allgemein/x.pdf"))
        self.apply(A, B)
        self.assertTrue(self.put("Buero-1/x.pdf"))
        self.assertTrue((self.dir / "inbox/Buero-1/wartet.pdf").exists())
        self.apply(B)
        self.assertFalse(self.put("Allgemein/y.pdf"))

    def test_password_at_runtime(self):
        self.apply(A, password="neuneu234567")
        time.sleep(1)
        self.assertFalse(self.put("Allgemein/x.pdf"), "old password")
        self.assertTrue(self.put("Allgemein/x.pdf", password="neuneu234567"))
        self.samba.apply(CLOSED)
        time.sleep(1)
        self.assertFalse(self.put("Allgemein/x.pdf", password="neuneu234567"), "receiver was removed")
        self.apply(A)
        self.assertTrue(self.put("Allgemein/x.pdf"))


if __name__ == "__main__":
    unittest.main()
