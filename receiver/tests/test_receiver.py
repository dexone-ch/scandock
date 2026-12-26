# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
import json
import os
import tempfile
import unittest
from pathlib import Path

from scandock_receiver.api import Api, ApiError
from scandock_receiver.main import load
from scandock_receiver.samba import CLOSED, check, render
from scandock_receiver.spool import INCOMPLETE, SETTLE, Spool

PDF = b"%PDF-1.4\nscan\n%%EOF\n"
BOX = {"id": 7, "folder": "Allgemein"}
CONFIG = {"password": "abcd2345", "inboxes": [BOX]}


class FakeApi:
    def __init__(self):
        self.stored, self.error, self.on_upload = [], None, None

    def upload(self, path, meta, sha256):
        if self.on_upload:
            self.on_upload(path)
        if self.error:
            raise self.error
        self.stored.append((meta["name"], meta["inbox"], path.read_bytes()))
        return {"status": "stored", "sha256": sha256, "name": "x.pdf"}


class SpoolTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.data = Path(tmp.name)
        self.now = 1000.0
        self.api = FakeApi()
        self.spool = self.restart()
        self.box = self.data / "inbox" / "Allgemein"
        self.box.mkdir()

    def restart(self):
        return Spool(self.data, clock=lambda: self.now)

    def collect(self, wait=SETTLE):
        self.spool.collect([BOX])
        self.now += wait
        return self.spool.collect([BOX])

    def left(self, folder):
        return sorted(p.suffix for p in (self.data / folder).iterdir())

    def test_finished_scan_is_delivered_and_removed(self):
        (self.box / "Büro 1.pdf").write_bytes(PDF)
        self.assertEqual(1, self.collect())
        self.assertEqual(1, self.spool.deliver(self.api))
        self.assertEqual([("Büro 1.pdf", 7, PDF)], self.api.stored)
        self.assertEqual([], self.left("spool") + self.left("inbox/Allgemein"))

    def test_growing_file_waits(self):
        f = self.box / "a.pdf"
        f.write_bytes(PDF)
        self.spool.collect([BOX])
        self.now += SETTLE
        f.write_bytes(PDF + PDF)
        self.assertEqual(0, self.spool.collect([BOX]))
        self.now += SETTLE
        self.assertEqual(1, self.spool.collect([BOX]))

    def test_unfinished_pdf_waits_but_not_forever(self):
        (self.box / "a.pdf").write_bytes(b"%PDF-1.4\nhalf")
        self.assertEqual(0, self.collect())
        self.now += INCOMPLETE
        self.assertEqual(1, self.spool.collect([BOX]))

    def test_open_file_waits(self):
        f = self.box / "a.pdf"
        f.write_bytes(PDF)
        r, w = os.pipe()
        pid = os.fork()
        if pid == 0:
            os.close(w)
            handle = f.open("rb")
            os.read(r, 1)
            os._exit(0 if handle else 1)
        os.close(r)
        import time
        time.sleep(0.2)
        self.assertEqual(0, self.collect())
        os.close(w)
        os.waitpid(pid, 0)
        self.assertEqual(1, self.spool.collect([BOX]))

    def test_empty_hidden_and_linked_files_are_ignored(self):
        (self.box / "empty.pdf").touch()
        (self.box / ".hidden.pdf").write_bytes(PDF)
        (self.data / "secret").write_bytes(PDF)
        (self.box / "link.pdf").symlink_to(self.data / "secret")
        self.assertEqual(0, self.collect())

    def test_failed_upload_is_kept_and_retried_with_same_id(self):
        (self.box / "a.pdf").write_bytes(PDF)
        self.collect()
        ids = []
        self.api.on_upload = lambda p: ids.append(p.stem)
        self.api.error = ApiError("down")
        self.assertEqual(0, self.spool.deliver(self.api))
        self.assertEqual([".data", ".json"], self.left("spool"))
        self.assertEqual(0, self.spool.deliver(self.api))
        self.assertEqual(1, len(ids), "must wait before the next try")
        self.api.error = None
        self.spool = self.restart()
        self.assertEqual(1, self.spool.deliver(self.api))
        self.assertEqual(1, len(set(ids)))

    def test_refused_scan_is_kept(self):
        (self.box / "a.pdf").write_bytes(PDF)
        self.collect()
        self.api.error = ApiError("no", retry=False)
        self.spool.deliver(self.api)
        self.assertEqual([".data", ".json"], self.left("failed"))
        self.assertEqual("no", json.loads(next((self.data / "failed").glob("*.json")).read_text())["error"])

    def test_wrong_confirmation_does_not_delete(self):
        (self.box / "a.pdf").write_bytes(PDF)
        self.collect()
        self.api.upload = lambda *a: {"status": "stored", "sha256": "0" * 64}
        self.assertEqual(0, self.spool.deliver(self.api))
        self.assertEqual([".data", ".json"], self.left("spool"))

    def test_file_changed_during_upload_is_kept(self):
        (self.box / "a.pdf").write_bytes(PDF)
        self.collect()
        self.api.on_upload = lambda p: p.write_bytes(PDF * 2)
        self.spool.deliver(self.api)
        self.assertEqual([".data", ".json"], self.left("failed"))

    def test_stop_before_move_loses_nothing(self):
        (self.box / "a.pdf").write_bytes(PDF)
        (self.data / "spool" / "abc.json").write_text('{"id":"abc"}')
        self.spool = self.restart()
        self.assertEqual([], self.left("spool"))
        self.assertEqual(1, self.collect())


class SettingsTest(unittest.TestCase):
    def test_only_https(self):
        for url in ("http://cloud.example.org", "cloud.example.org", "ftp://localhost"):
            with self.assertRaises(ValueError):
                Api(url)
        Api("https://cloud.example.org/nextcloud/")
        Api("http://127.0.0.1:8088")

    def test_samba(self):
        conf = render(Path("/data/inbox"), Path("/run/s"), "scandock")
        self.assertIn("[Scanner]\npath = /data/inbox\nvalid users = scanner\n", conf)

    def test_bad_settings_are_refused(self):
        check(CONFIG)
        for folder in ("../etc", "a/b", "a\npath = /", ".", "", "-a", "x" * 33, None):
            with self.assertRaises(ValueError):
                check({**CONFIG, "inboxes": [{**BOX, "folder": folder}]})
        with self.assertRaises(ValueError):
            check({**CONFIG, "inboxes": [BOX, {"id": 8, "folder": "ALLGEMEIN"}]})
        for password in ("", None, "abcd\n2345"):
            with self.assertRaises(ValueError):
                check({**CONFIG, "password": password})


class LoadTest(unittest.TestCase):
    def load(self, error):
        api = FakeApi()

        def config():
            raise error
        api.config = config
        return load(api, CONFIG)

    def test_outage_keeps_settings_but_removal_closes_the_folder(self):
        self.assertEqual(CONFIG, self.load(ApiError("down")))
        self.assertEqual(CONFIG, self.load(ApiError("page", status=401)))
        self.assertEqual(CLOSED, self.load(ApiError("no", status=401, reason="denied")))


if __name__ == "__main__":
    unittest.main()
