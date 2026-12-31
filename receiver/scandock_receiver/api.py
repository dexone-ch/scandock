# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Client for the ScanDock app in Nextcloud."""

import base64
import http.client
import json
import ssl
from pathlib import Path
from urllib.parse import quote, urlsplit

from . import __version__


class ApiError(Exception):
    def __init__(self, message: str, retry: bool = True, status: int = 0, reason: str = ""):
        super().__init__(message)
        self.retry = retry
        self.status = status
        self.reason = reason


class Api:
    def __init__(self, url: str, token: str = "", timeout: float = 300):
        parts = urlsplit(url.rstrip("/"))
        local = parts.hostname in ("localhost", "127.0.0.1", "::1")
        if not parts.hostname or not (parts.scheme == "https" or (parts.scheme == "http" and local)):
            raise ValueError("The Nextcloud address must start with https://")
        self._parts = parts
        self._base = parts.path + "/index.php/apps/scandock/api/v1"
        self._token = token
        self._timeout = timeout
        self.answered = False  # Nextcloud has understood this version
        self.offer = ""  # version of the receiver that belongs to the app

    def pair(self, code: str) -> str:
        body = json.dumps({"code": code}).encode()
        return self._request("POST", "/pair", body, {"Content-Type": "application/json"})["token"]

    def config(self) -> dict:
        data = self._request("GET", "/config")
        if data.get("api") != 2 or not isinstance(data.get("inboxes"), list):
            raise ApiError("App and receiver versions do not match")
        self.answered = True
        self.offer = str(data.get("program") or "")
        return data

    def program(self) -> tuple[bytes, bytes]:
        """The program of the receiver that belongs to the app, with its signature"""
        data = self._request("GET", "/program")
        try:
            return base64.b64decode(data["program"], validate=True), base64.b64decode(data["signature"], validate=True)
        except (KeyError, TypeError, ValueError) as e:
            raise ApiError("Unexpected answer from Nextcloud") from e

    def mail_status(self, inbox: int, error: str) -> None:
        self._request("POST", f"/mail/{inbox}", json.dumps({"error": error}).encode(), {"Content-Type": "application/json"})

    def mail_token(self, inbox: int) -> str:
        return self._request("POST", f"/mail/{inbox}/token", b"")["token"]

    def upload(self, path: Path, meta: dict, sha256: str) -> dict:
        with path.open("rb") as body:
            return self._request("PUT", "/scans/" + meta["id"], body, {
                "Content-Type": "application/octet-stream",
                "Content-Length": str(path.stat().st_size),
                "X-ScanDock-Inbox": str(meta["inbox"]),
                "X-ScanDock-Name": quote(meta["name"], safe=""),
                "X-ScanDock-Time": str(meta["time"]),
                "X-ScanDock-Sha256": sha256,
            })

    def _request(self, method: str, path: str, body=None, headers: dict | None = None) -> dict:
        host, port = self._parts.hostname, self._parts.port
        if self._parts.scheme == "https":
            conn = http.client.HTTPSConnection(host, port, timeout=self._timeout, context=ssl.create_default_context())
        else:
            conn = http.client.HTTPConnection(host, port, timeout=self._timeout)
        headers = {
            "Accept": "application/json",
            "User-Agent": "ScanDock-Receiver/" + __version__,
            "X-ScanDock-Version": __version__,
            **({"X-ScanDock-Token": self._token} if self._token else {}),
            **(headers or {}),
        }
        try:
            conn.request(method, self._base + path, body, headers)
            response = conn.getresponse()
            raw = response.read(4 * 1024 * 1024)
        except (OSError, http.client.HTTPException) as e:
            raise ApiError(f"Nextcloud cannot be reached: {e or type(e).__name__}") from e
        finally:
            conn.close()
        try:
            data = json.loads(raw)
        except ValueError:
            data = None
        if not isinstance(data, dict):
            # Maintenance page, proxy error or similar, never a reason to give up on a scan
            raise ApiError(f"Unexpected answer from Nextcloud (HTTP {response.status})", True, response.status)
        if response.status != 200:
            # Give up only if the app says so explicitly
            retry = data.get("retry") is not False
            raise ApiError(str(data.get("message") or f"HTTP {response.status}"), retry, response.status, str(data.get("error")))
        return data
