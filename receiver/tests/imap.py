# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""A throwaway IMAP server (pymap) behind TLS. Also used by dev/e2e.py."""
import base64
import imaplib
import os
import shutil
import socket
import ssl
import subprocess
import sys
import tempfile
import threading
import time
from email.message import EmailMessage
from pathlib import Path

USER, PASSWORD = "demouser", "demopass"  # built into pymap
PDF = b"%PDF-1.4\nmail\n%%EOF\n"
JPG = b"\xff\xd8\xff\xe0" + b"x" * 200_000


def available() -> bool:
    try:
        import pymap  # noqa: F401
        return shutil.which("openssl") is not None
    except ImportError:
        return False


def message(sender="Lieferant <rechnung@firma.ch>", *files, html=None) -> EmailMessage:
    m = EmailMessage()
    m["From"], m["To"], m["Subject"] = sender, "scan@example.org", "Rechnung"
    m.set_content("Guten Tag")
    if html:
        m.add_alternative(html[0], subtype="html")
        m.get_payload()[1].add_related(html[1], "image", "png", cid="<logo@x>", filename="logo.png")
    for name, kind, content in files:
        main, sub = kind.split("/")
        m.add_attachment(content, main, sub, filename=name)
    return m


class Server:
    def __init__(self):
        self.token = None
        self.dir = Path(tempfile.mkdtemp(prefix="sdimap"))
        self.cert = self.dir / "cert.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", self.dir / "key.pem", "-out", self.cert,
                        "-days", "2", "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost"], check=True, capture_output=True)
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0))
            self.plain = s.getsockname()[1]
        self.process = subprocess.Popen([sys.executable, "-c", "import sys; from pymap.main import main; sys.exit(main())",
                                         "--host", "127.0.0.1", "--port", str(self.plain), "--no-tls", "dict", "--demo-data"],
                                        stdout=subprocess.DEVNULL, stderr=(self.dir / "log").open("w"), env=os.environ)
        for _ in range(100):
            try:
                socket.create_connection(("127.0.0.1", self.plain), 1).close()
                break
            except OSError:
                time.sleep(0.1)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(self.cert, self.dir / "key.pem")
        self.listener = socket.create_server(("127.0.0.1", 0))
        self.port = self.listener.getsockname()[1]
        threading.Thread(target=self._accept, args=(context,), daemon=True).start()

    def _accept(self, context):
        while True:
            try:
                raw, _ = self.listener.accept()
            except OSError:
                return
            threading.Thread(target=self._serve, args=(context, raw), daemon=True).start()

    def _serve(self, context, raw):
        try:
            client = context.wrap_socket(raw, server_side=True)
            server = socket.create_connection(("127.0.0.1", self.plain))
        except OSError:
            return
        if not self._microsoft(client, server):
            return
        # One thread per direction is not safe with TLS, so take turns
        client.settimeout(0.02)
        server.settimeout(0.02)
        while True:
            for a, b in ((client, server), (server, client)):
                try:
                    data = a.recv(65536)
                except TimeoutError:
                    continue
                except OSError:
                    data = b""
                if not data:
                    client.close()
                    server.close()
                    return
                b.settimeout(10)
                b.sendall(data)
                b.settimeout(0.02)

    def _microsoft(self, client, server) -> bool:
        """Behaves like Microsoft while `token` is set: no passwords, only XOAUTH2."""
        if self.token is None:
            return True
        lines, upstream = client.makefile("rwb", buffering=0), server.makefile("rwb", buffering=0)
        upstream.readline()
        lines.write(b"* OK ready\r\n")
        while line := lines.readline():
            tag, command = line.split(b" ", 1)
            if command.upper().startswith(b"CAPABILITY"):
                lines.write(b"* CAPABILITY IMAP4rev1 AUTH=PLAIN AUTH=XOAUTH2\r\n" + tag + b" OK done\r\n")
            elif command.upper().startswith(b"AUTHENTICATE XOAUTH2"):
                lines.write(b"+ \r\n")
                if base64.b64decode(lines.readline()) == f"user=scan@firma.ch\x01auth=Bearer {self.token}\x01\x01".encode():
                    upstream.write(tag + f" LOGIN {USER} {PASSWORD}\r\n".encode())
                    while not (answer := upstream.readline()).startswith(tag):
                        pass
                    lines.write(tag + b" OK done\r\n")
                    return True
                lines.write(b"+ eyJzdGF0dXMiOiI0MDEifQ==\r\n")
                assert lines.readline() == b"\r\n"
                lines.write(tag + b" NO AUTHENTICATE failed.\r\n")
            else:
                lines.write(tag + b" NO only XOAUTH2\r\n")
        return False

    def client(self) -> imaplib.IMAP4:
        imap = imaplib.IMAP4("127.0.0.1", self.plain, timeout=10)
        imap.login(USER, PASSWORD)
        return imap

    def deliver(self, m, folder="INBOX") -> None:
        imap = self.client()
        status, info = imap.append(folder, None, None, m if isinstance(m, bytes) else m.as_bytes())
        assert status == "OK", info
        imap.logout()

    def flags(self) -> list[bytes]:
        imap = self.client()
        imap.select("INBOX", readonly=True)
        found = imap.uid("FETCH", "1:*", "(FLAGS)")[1]
        imap.logout()
        return found

    def stop(self) -> None:
        self.listener.close()
        self.process.kill()
        self.process.wait()
        shutil.rmtree(self.dir)
