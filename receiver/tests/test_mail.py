# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
import email
import email.policy
import json
import os
import tempfile
import unittest
from pathlib import Path

from scandock_receiver.mail import Mail, MailError, allowed, attachments, check, folder_name
from scandock_receiver.spool import Spool

from . import imap as server
from .imap import JPG, PDF, message

PNG = b"\x89PNG\r\n\x1a\n" + b"x" * 500


class AttachmentTest(unittest.TestCase):
    def names(self, m):
        return [n for _, n, _ in attachments(email.message_from_bytes(m.as_bytes(), policy=email.policy.default))]

    def test_kinds(self):
        self.assertEqual(["Rechnung März.pdf", "Foto.jpg", "scan.pdf", "falsch.pdf"], self.names(message("a@b.ch",
            ("Rechnung März.pdf", "application/pdf", PDF), ("Foto.JPEG", "image/jpeg", JPG), ("scan.pdf", "application/octet-stream", PDF),
            ("falsch.png", "image/png", PDF), ("virus.pdf", "application/pdf", b"MZ"), ("brief.docx", "application/zip", b"PK\x03\x04"))))

    def test_logo_in_the_text_is_no_attachment(self):
        html = '<p>Hallo <img src="cid:logo@x"></p>'
        self.assertEqual(["r.pdf"], self.names(message("a@b.ch", ("r.pdf", "application/pdf", PDF), html=(html, PNG))))
        self.assertEqual(["logo.png"], self.names(message("a@b.ch", html=(html, PNG + b"x" * 200_000))), "a photo in the text")
        self.assertEqual(["klein.png"], self.names(message("a@b.ch", ("klein.png", "image/png", PNG))))

    def test_forwarded_and_unnamed(self):
        outer = message("a@b.ch")
        outer.add_attachment(message("c@d.ch", ("innen.pdf", "application/pdf", PDF)))
        outer.add_attachment(PDF, "application", "pdf")
        outer.add_attachment(PDF, "application", "pdf", filename="../../etc/x.pdf")
        self.assertEqual(["innen.pdf", "Mail.pdf", ".._.._etc_x.pdf"], self.names(outer))

    def test_senders(self):
        self.assertTrue(allowed("Rechnung@Firma.ch", ["rechnung@firma.ch"]))
        self.assertTrue(allowed("x@firma.ch", ["@firma.ch"]))
        self.assertTrue(allowed("x@y.ch", ["*"]))
        for bad in ("x@boesefirma.ch", "x@firma.ch.evil.com", "x@sub.firma.ch", ""):
            self.assertFalse(allowed(bad, ["@firma.ch", "rechnung@firma.ch"]), bad)

    def test_folder_names(self):
        self.assertEqual('"INBOX"', folder_name("INBOX"))
        self.assertEqual('"B&APw-ro &- \\"x\\""', folder_name('Büro & "x"'))

    def test_bad_settings_are_refused(self):
        box = {"id": 1, "host": "h", "port": 993, "user": "u", "password": "p", "folder": "INBOX", "senders": ["*"]}
        check([box])
        for change in ({"host": "h\r\nx"}, {"port": "993"}, {"senders": "x"}, {"password": ""}, {"folder": None}):
            with self.assertRaises(ValueError):
                check([{**box, **change}])


@unittest.skipUnless(server.available(), "pymap is not installed")
class MailboxTest(unittest.TestCase):
    def setUp(self):
        self.server = server.Server()
        self.addCleanup(self.server.stop)
        os.environ["SSL_CERT_FILE"] = str(self.server.cert)
        self.addCleanup(os.environ.pop, "SSL_CERT_FILE")
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.data = Path(tmp.name)
        self.spool = Spool(self.data)
        self.box = {"id": 5, "host": "localhost", "port": self.server.port, "user": server.USER, "password": server.PASSWORD,
                    "folder": "INBOX", "senders": ["@firma.ch"]}
        self.restart()

    def restart(self):
        self.mail = Mail(self.spool, self.data / "mail.json")

    def waiting(self):
        return sorted(json.loads(p.read_text())["name"] for p in (self.data / "spool").glob("*.json"))

    def error(self, **change):
        with self.assertRaises(MailError) as e:
            self.mail.poll({**self.box, **change})
        return e.exception.code

    def test_only_new_mails_from_allowed_senders(self):
        self.server.deliver(message("x@firma.ch", ("alt.pdf", "application/pdf", PDF)))
        self.assertEqual(0, self.mail.poll(self.box), "mails from before are left alone")
        before = self.server.flags()
        self.assertEqual(0, self.mail.poll(self.box))
        self.server.deliver(message("x@firma.ch", ("neu.pdf", "application/pdf", PDF), ("foto.jpg", "image/jpeg", JPG)))
        self.server.deliver(message("x@andere.ch", ("fremd.pdf", "application/pdf", PDF)))
        self.server.deliver(message("x@firma.ch"))
        self.assertEqual(2, self.mail.poll(self.box))
        self.assertEqual(["foto.jpg", "neu.pdf"], self.waiting())
        self.assertEqual(sorted([PDF, JPG]), sorted(p.read_bytes() for p in (self.data / "spool").glob("*.data")))
        self.restart()
        self.assertEqual(0, self.mail.poll(self.box), "remembered after a restart")
        self.assertEqual(before, self.server.flags()[:len(before)])
        self.assertFalse(any(b"\\Seen" in f for f in self.server.flags()[len(before):]), "mails stay unread")

    def test_same_attachment_keeps_its_id(self):
        self.mail.poll(self.box)
        state = (self.data / "mail.json").read_bytes()
        self.server.deliver(message("x@firma.ch", ("a.pdf", "application/pdf", PDF)))
        self.mail.poll(self.box)
        # Stopped before it was remembered
        (self.data / "mail.json").write_bytes(state)
        self.restart()
        self.assertEqual(1, self.mail.poll(self.box))
        self.assertEqual(1, len(list((self.data / "spool").glob("*.data"))))

    def test_broken_mail_does_not_block(self):
        self.mail.poll(self.box)
        self.server.deliver(b"From: x@firma.ch\r\nContent-Type: multipart/mixed; boundary=\r\nContent-Disposition: ;;=?\r\n\r\n\xff\xfe\x00")
        self.server.deliver(message("x@firma.ch", ("danach.pdf", "application/pdf", PDF)))
        self.mail.poll(self.box)
        self.assertEqual(["danach.pdf"], self.waiting())

    def test_errors(self):
        self.assertEqual("login", self.error(password="falsch"))
        self.assertEqual("folder", self.error(folder="Gibt es nicht"))
        self.assertEqual("connect", self.error(port=1))
        os.environ["SSL_CERT_FILE"] = "/dev/null"
        self.assertEqual("tls", self.error(), "unknown certificate")

    def test_microsoft_sign_in(self):
        self.server.token = "abc.def"
        self.box = {**self.box, "auth": "microsoft", "user": "scan@firma.ch", "password": ""}
        check([self.box])
        self.assertEqual(0, self.mail.poll(self.box, "abc.def"))
        self.server.deliver(message("x@firma.ch", ("a.pdf", "application/pdf", PDF)))
        self.assertEqual(1, self.mail.poll(self.box, "abc.def"))
        with self.assertRaises(MailError) as e:
            self.mail.poll(self.box, "abgelaufen")
        self.assertEqual("login", e.exception.code)
        self.assertNotIn("abgelaufen", str(e.exception))
        self.assertEqual("login", self.error(user="demouser", password="demopass"), "no passwords")

    def test_removed_mailbox_is_forgotten(self):
        self.mail.poll(self.box)
        self.mail.keep([])
        self.assertEqual({}, json.loads((self.data / "mail.json").read_text()))


if __name__ == "__main__":
    unittest.main()
