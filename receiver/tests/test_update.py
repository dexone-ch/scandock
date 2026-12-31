# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The real program changes to other versions that a simulated Nextcloud offers."""
import base64
import getpass
import http.server
import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path

from scandock_receiver import __version__
from tests.program import Signer, build

RECEIVER = Path(__file__).resolve().parent.parent
PDF = b"%PDF-1.4\nscan\n%%EOF\n"


class Nextcloud(http.server.BaseHTTPRequestHandler):
    offer, program, signature = "", b"", b""
    seen, loads, stored = [], 0, []

    def answer(self, data):
        raw = json.dumps(data).encode()
        self.send_response(200)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self):
        cls = type(self)
        if self.path.endswith("/config"):
            cls.seen.append(self.headers["X-ScanDock-Version"])
            self.answer({"api": 2, "password": "abcdefgh2345", "inboxes": [{"id": 1, "folder": "A"}], "mail": [], "program": cls.offer})
        else:
            cls.loads += 1
            self.answer({"program": base64.b64encode(cls.program).decode(), "signature": base64.b64encode(cls.signature).decode()})

    def do_PUT(self):
        self.rfile.read(int(self.headers["Content-Length"]))
        type(self).stored.append(self.headers["X-ScanDock-Name"])
        self.answer({"status": "stored", "sha256": self.headers["X-ScanDock-Sha256"], "name": "x.pdf"})

    def log_message(self, *args):
        pass


class UpdateTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(tmp.cleanup)
        cls.signer = Signer(Path(tmp.name))

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.data = Path(tmp.name)
        self.nc = type("Fake", (Nextcloud,), {"seen": [], "stored": []})
        server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), self.nc)
        self.addCleanup(server.server_close)
        self.addCleanup(server.shutdown)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        (self.data / "receiver.json").write_text(json.dumps({"url": f"http://127.0.0.1:{server.server_port}", "token": "t"}))
        self.log = self.data / "log"
        self.process = None

    def offer(self, version, content=None, signature=None):
        content = content or build(version)
        self.nc.program, self.nc.signature = content, signature or self.signer.sign(content)
        self.nc.offer = version

    def start(self, *options):
        with self.log.open("a") as log:
            self.process = subprocess.Popen(
                [sys.executable, "-B", "-m", "scandock_receiver.main", "--data", str(self.data), "run", *options], stdout=log, stderr=log,
                cwd="/", env={**os.environ, "PYTHONPATH": str(RECEIVER), "SCANDOCK_UPDATE_KEY": str(self.signer.public), "SCANDOCK_BASE": "1"})
        self.addCleanup(self.stop)

    def stop(self):
        if self.process.poll() is None:
            self.process.terminate()
        self.process.wait(10)

    def until(self, condition, seconds=20):
        end = time.time() + seconds
        while time.time() < end:
            if condition():
                return
            time.sleep(0.1)
        self.fail(self.log.read_text())

    def programs(self):
        return sorted(p.name for p in (self.data / "program").glob("*.zip"))

    def test_changes_to_the_new_version_and_keeps_it(self):
        self.offer("9.0.0")
        self.start()
        pid = self.process.pid
        self.until(lambda: "Updated to version 9.0.0" in self.log.read_text())
        self.assertEqual([__version__, "9.0.0"], self.nc.seen)
        self.assertIsNone(self.process.poll())
        self.assertEqual(pid, self.process.pid)
        (self.data / "inbox" / "A" / "danach.pdf").write_bytes(PDF)
        self.until(lambda: self.nc.stored == ["danach.pdf"])
        self.stop()
        self.start()  # like a restart of the container
        self.until(lambda: len(self.nc.seen) == 3)
        self.assertEqual("9.0.0", self.nc.seen[-1])
        self.assertEqual(1, self.nc.loads)
        # The next one replaces it
        self.stop()
        self.offer("9.0.1")
        self.start()
        self.until(lambda: "Updated to version 9.0.1" in self.log.read_text())
        self.assertEqual(["9.0.1.zip"], self.programs())

    def test_waits_for_a_running_scan(self):
        self.offer("9.0.0")
        folder = self.data / "inbox" / "A"
        folder.mkdir(parents=True)
        with (folder / "lang.pdf").open("wb") as f:
            f.write(b"%PDF-1.4\n")
            f.flush()
            self.start()
            self.until(lambda: "is ready" in self.log.read_text())
            time.sleep(5)
            self.assertEqual([__version__], self.nc.seen)
            f.write(b"%%EOF\n")
        self.until(lambda: "9.0.0" in self.nc.seen, 30)
        self.until(lambda: self.nc.stored == ["lang.pdf"])

    @unittest.skipUnless(shutil.which("smbd") and shutil.which("smbclient"), "Samba is not installed")
    def test_network_folder_works_again_after_the_change(self):
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0))
            port = str(s.getsockname()[1])
        self.data.chmod(0o755)
        client = ["smbclient", "--configfile=/dev/null", "//127.0.0.1/Scanner", "-p", port, "-U", "scanner%abcdefgh2345"]
        scan = self.data / "scan.pdf"
        scan.write_bytes(PDF)
        put = lambda name: subprocess.run([*client, "-c", f"cd A; put {scan} {name}"], capture_output=True).returncode == 0
        self.start("--samba", "--samba-state", str(self.data / "state"), "--samba-port", port,
                   "--samba-owner", os.environ.get("SUDO_USER") or getpass.getuser())
        self.until(lambda: put("vorher.pdf"))
        self.until(lambda: self.nc.stored == ["vorher.pdf"])
        self.stop()
        self.offer("9.0.0")
        self.start("--samba", "--samba-state", str(self.data / "state"), "--samba-port", port,
                   "--samba-owner", os.environ.get("SUDO_USER") or getpass.getuser())
        # A scanner that stays connected must not keep the port
        with subprocess.Popen(client, stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) as idle:
            self.until(lambda: "Updated to version 9.0.0" in self.log.read_text())
            self.until(lambda: put("nachher.pdf"))
            idle.kill()
        self.until(lambda: self.nc.stored == ["vorher.pdf", "nachher.pdf"])

    def refused(self, reason):
        self.start()
        self.until(lambda: reason in self.log.read_text())
        time.sleep(3)
        self.assertIsNone(self.process.poll())
        self.assertEqual({__version__}, set(self.nc.seen))
        self.assertEqual([], self.programs())

    def test_refuses_a_wrong_signature(self):
        self.offer("9.0.0", signature=self.signer.sign(b"something else"))
        self.refused("The signature is wrong")

    def test_refuses_another_version_than_offered(self):
        self.offer("9.0.0", build("8.0.0"))
        self.refused("another version")

    def test_refuses_a_program_for_a_newer_container(self):
        self.offer("9.0.0", build("9.0.0", base=2))
        self.refused("newer container")

    def test_never_goes_back_to_an_older_version(self):
        self.offer("0.4.9")
        self.start()
        self.until(lambda: self.nc.seen)
        time.sleep(3)
        self.assertEqual(0, self.nc.loads)

    def test_changed_file_in_the_data_folder_is_not_started(self):
        folder = self.data / "program"
        folder.mkdir()
        (folder / "9.0.0.zip").write_bytes(build("9.0.0"))
        (folder / "9.0.0.sig").write_bytes(self.signer.sign(b"something else"))
        self.refused("The signature is wrong")

    def test_goes_on_with_the_old_version_if_the_new_one_crashes(self):
        self.offer("9.0.0", build("9.0.0", extra="raise SystemExit('kaputt')"))
        self.start()
        for _ in range(3):  # the container starts it again every time
            self.assertEqual(1, self.process.wait(20))
            self.start()
        self.until(lambda: len(self.nc.seen) == 2)
        time.sleep(3)
        self.assertIsNone(self.process.poll())
        self.assertEqual([__version__] * 2, self.nc.seen)
        self.assertIn("going on with the previous one", self.log.read_text())
        self.assertEqual(1, self.nc.loads)  # not again on the same day


if __name__ == "__main__":
    unittest.main()
