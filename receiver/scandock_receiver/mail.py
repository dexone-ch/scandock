# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Takes PDFs and pictures out of new mails. The mailbox itself is only read, never changed."""

import base64
import email
import email.policy
import email.utils
import hashlib
import imaplib
import json
import logging
import re
import ssl
import time
import uuid
from email.message import EmailMessage
from pathlib import Path

from .spool import Spool, write_json

log = logging.getLogger("scandock")

TIMEOUT = 30
MAX_MAIL = 100 * 1024 * 1024
LOGO = 100 * 1024  # smaller pictures shown inside the text are logos, not attachments
SIGNATURES = ((b"%PDF-", "pdf"), (b"\xff\xd8\xff", "jpg"), (b"\x89PNG\r\n\x1a\n", "png"), (b"II*\0", "tif"), (b"MM\0*", "tif"))
NAMESPACE = uuid.UUID("5d0c1a52-6a0e-4b0c-9d53-3a3f4d1f7c11")


class MailError(Exception):
    """The code is shown to the administrators."""

    def __init__(self, code: str, detail: object = ""):
        super().__init__(f"{code}: {detail}")
        self.code = code


def check(boxes: list[dict]) -> None:
    for box in boxes:
        texts = [box.get(k) for k in ("host", "user", "folder", *(() if box.get("auth") == "microsoft" else ("password",)))]
        senders = box.get("senders")
        if (not isinstance(box.get("id"), int) or not isinstance(box.get("port"), int)
                or not all(isinstance(t, str) and t and not re.search(r"[\x00-\x1f]", t) for t in texts)
                or not isinstance(senders, list) or not all(isinstance(s, str) and s for s in senders)):
            raise ValueError("Invalid mailbox in the settings from Nextcloud")


def allowed(sender: str, senders: list[str]) -> bool:
    sender = sender.lower()
    return any(s == "*" or s.lower() == sender or (s.startswith("@") and sender.endswith(s.lower())) for s in senders)


def attachments(message: EmailMessage) -> list[tuple[int, str, bytes]]:
    """Position, name and content of PDFs and pictures, also from forwarded mails."""
    parts = [(i, p) for i, p in enumerate(message.walk()) if not p.is_multipart()]
    html = b"".join(p.get_payload(decode=True) or b"" for _, p in parts if p.get_content_type() == "text/html")
    found = []
    for i, part in parts:
        content = part.get_payload(decode=True) or b""
        # By content: the stated type and the name are often wrong
        ext = next((e for magic, e in SIGNATURES if content.startswith(magic)), None)
        if ext is None:
            continue
        cid = str(part.get("Content-ID", "")).strip().strip("<>").encode()
        if ext != "pdf" and cid and b"cid:" + cid in html and len(content) < LOGO:
            continue
        name = re.sub(r"[\x00-\x1f/\\]+", "_", part.get_filename() or "")
        stem = re.sub(r"\.(pdf|jpe?g|png|tiff?)$", "", name, flags=re.I).strip() or "Mail"
        found.append((i, f"{stem[:150]}.{ext}", content))
    return found


def folder_name(name: str) -> str:
    """Quoted, with other characters than ASCII in the special form of IMAP"""
    def encode(m: re.Match) -> str:
        return "&" + base64.b64encode(m[0].encode("utf-16-be")).decode().rstrip("=").replace("/", ",") + "-"
    name = re.sub(r"[^\x20-\x7e]+", encode, name.replace("&", "&-"))
    return '"' + name.replace("\\", "\\\\").replace('"', '\\"') + '"'


def connect(box: dict, token: str = "") -> imaplib.IMAP4:
    context = ssl.create_default_context()
    try:
        if box["port"] == 143:
            imap = imaplib.IMAP4(box["host"], 143, timeout=TIMEOUT)
            imap.starttls(context)  # fails if the server does not offer it, never without encryption
        else:
            imap = imaplib.IMAP4_SSL(box["host"], box["port"], ssl_context=context, timeout=TIMEOUT)
    except ssl.SSLError as e:
        raise MailError("tls", e) from e
    except (OSError, imaplib.IMAP4.error) as e:
        raise MailError("connect", e) from e
    try:
        if token:
            # After a refusal the server sends the reason and expects an empty line
            answers = iter([f"user={box['user']}\x01auth=Bearer {token}\x01\x01".encode()])
            imap.authenticate("XOAUTH2", lambda _: next(answers, b""))
        elif "AUTH=PLAIN" in imap.capabilities:
            imap.authenticate("PLAIN", lambda _: f"\0{box['user']}\0{box['password']}".encode())
        else:
            imap.login(box["user"], box["password"])
    except (imaplib.IMAP4.abort, OSError) as e:
        close(imap)
        raise MailError("connect", e) from e
    except (imaplib.IMAP4.error, UnicodeError) as e:
        close(imap)
        # Some servers repeat what was sent, so no details in the log
        raise MailError("login", "refused by the server") from e
    return imap


def close(imap: imaplib.IMAP4) -> None:
    try:
        imap.logout()
    except (OSError, imaplib.IMAP4.error):
        pass


class Mail:
    """Remembers per mailbox which mails are done, so it does not depend on read or unread."""

    def __init__(self, spool: Spool, file: Path, connect=connect):
        self._spool, self._file, self._connect = spool, file, connect
        self._state: dict[str, dict] = json.loads(file.read_text()) if file.exists() else {}

    def keep(self, boxes: list[dict]) -> None:
        """Forgets removed mailboxes."""
        ids = {str(b["id"]) for b in boxes}
        if self._state.keys() - ids:
            self._state = {k: v for k, v in self._state.items() if k in ids}
            write_json(self._file, self._state)

    def poll(self, box: dict, token: str = "") -> int:
        """Puts new attachments into the spool and returns how many."""
        imap = self._connect(box, token)
        try:
            return self._poll(imap, box)
        except (imaplib.IMAP4.abort, ssl.SSLError, ConnectionError, TimeoutError) as e:
            raise MailError("connect", e) from e
        except imaplib.IMAP4.error as e:
            raise MailError("server", e) from e
        finally:
            close(imap)

    def _poll(self, imap: imaplib.IMAP4, box: dict) -> int:
        status, _ = imap.select(folder_name(box["folder"]), readonly=True)
        if status != "OK":
            raise MailError("folder", box["folder"])
        validity = self._number(imap, "UIDVALIDITY") or 0
        account = hashlib.sha256(json.dumps([box["host"].lower(), box["user"], box["folder"]]).encode()).hexdigest()[:16]
        done = self._state.get(str(box["id"]))
        if done is None or done["account"] != account or done["validity"] != validity:
            # Start with the next mail, nobody wants years of old ones in the folder
            following = self._number(imap, "UIDNEXT")
            last = following - 1 if following else max(self._search(imap, "ALL"), default=0)
            self._save(box, account, validity, last)
            log.info("Mailbox %d connected, waiting for new mails", box["id"])
            return 0
        count = 0
        # n:* always contains the newest mail, even if it is older than n
        for uid in sorted(u for u in self._search(imap, f"UID {done['uid'] + 1}:*") if u > done["uid"]):
            count += self._take(imap, box, f"{box['id']}/{account}/{validity}/{uid}", uid)
            self._save(box, account, validity, uid)
        return count

    def _take(self, imap: imaplib.IMAP4, box: dict, key: str, uid: int) -> int:
        head, info = self._fetch(imap, uid, "(RFC822.SIZE INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM)])")
        if head is None:
            return 0  # deleted in the meantime
        size = re.search(rb"RFC822\.SIZE (\d+)", info)
        date = imaplib.Internaldate2tuple(info)
        sender = email.utils.parseaddr(str(email.message_from_bytes(head).get("From", "")))[1]
        if not allowed(sender, box["senders"]):
            log.info("Mail %d in mailbox %d skipped, sender is not allowed", uid, box["id"])
            return 0
        if size and int(size[1]) > MAX_MAIL:
            log.warning("Mail %d in mailbox %d skipped, it is too large", uid, box["id"])
            return 0
        raw, _ = self._fetch(imap, uid, "(BODY.PEEK[])")
        if raw is None:
            return 0
        try:
            found = attachments(email.message_from_bytes(raw, policy=email.policy.default))
        except Exception:
            # One broken mail must not hold up all others
            log.exception("Mail %d in mailbox %d cannot be read, skipped", uid, box["id"])
            return 0
        when = int(time.mktime(date) if date else time.time())
        for i, name, content in found:
            # Always the same ID for the same attachment, so Nextcloud stores it only once
            self._spool.add(str(uuid.uuid5(NAMESPACE, f"{key}/{i}")), box["id"], name, when, content)
        log.info("Mail %d in mailbox %d: %d attachments", uid, box["id"], len(found))
        return len(found)

    def _save(self, box: dict, account: str, validity: int, uid: int) -> None:
        self._state = {**self._state, str(box["id"]): {"account": account, "validity": validity, "uid": uid}}
        write_json(self._file, self._state)

    @staticmethod
    def _number(imap: imaplib.IMAP4, name: str) -> int | None:
        value = imap.response(name)[1]
        return int(value[0]) if value and value[0] else None

    @staticmethod
    def _search(imap: imaplib.IMAP4, *criteria: str) -> list[int]:
        status, data = imap.uid("SEARCH", *criteria)
        if status != "OK":
            raise MailError("server", "search failed")
        return [int(u) for block in data if block for u in block.split()]

    @staticmethod
    def _fetch(imap: imaplib.IMAP4, uid: int, what: str) -> tuple[bytes | None, bytes]:
        status, data = imap.uid("FETCH", str(uid), what)
        if status != "OK":
            raise MailError("server", "fetch failed")
        content = next((p[1] for p in data if isinstance(p, tuple)), None)
        return content, b" ".join(p[0] if isinstance(p, tuple) else p for p in data if p)
