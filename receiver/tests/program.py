# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Builds signed programs with any version for the tests."""
import io
import re
import subprocess
import zipfile
from pathlib import Path

SOURCE = Path(__file__).resolve().parent.parent / "scandock_receiver"


class Signer:
    def __init__(self, folder: Path):
        self.private, self.public = folder / "test.key", folder / "test.pem"
        run("openssl", "genpkey", "-algorithm", "RSA", "-pkeyopt", "rsa_keygen_bits:2048", "-out", self.private)
        run("openssl", "pkey", "-in", self.private, "-pubout", "-out", self.public)

    def sign(self, content: bytes) -> bytes:
        return run("openssl", "dgst", "-sha512", "-sign", self.private, text=content)


def run(*cmd, text: bytes | None = None) -> bytes:
    return subprocess.run([str(c) for c in cmd], input=text, capture_output=True, check=True).stdout


def build(version: str, base: int = 1, extra: str = "") -> bytes:
    """The real program with another version. extra is added to its start."""
    out = io.BytesIO()
    with zipfile.ZipFile(out, "w") as z:
        z.writestr("__main__.py", extra + "\nimport sys\nfrom scandock_receiver.main import main\nsys.exit(main())\n")
        for f in SOURCE.glob("*.py"):
            text = f.read_text()
            if f.name == "__init__.py":
                text = re.sub(r'__version__ = ".*"', f'__version__ = "{version}"', text)
                text = re.sub(r"__base__ = \d+", f"__base__ = {base}", text)
            z.writestr("scandock_receiver/" + f.name, text)
    return out.getvalue()
