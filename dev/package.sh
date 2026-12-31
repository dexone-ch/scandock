#!/bin/bash
# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Packs the built app for installation
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f app/js/scandock-admin.mjs ] || { echo "Run 'npm run build' in app first"; exit 1; }
mkdir -p build app/receiver
# The app also brings the program of the receiver. Receivers only take it if dev/sign.sh has signed it.
rm -f app/receiver/*
python3 - <<'PY'
import zipfile
from pathlib import Path
with zipfile.ZipFile("app/receiver/receiver.zip", "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("__main__.py", "import sys\nfrom scandock_receiver.main import main\nsys.exit(main())\n")
    for f in sorted(Path("receiver/scandock_receiver").glob("*.py")):
        z.write(f, "scandock_receiver/" + f.name)
PY
tar -czf build/scandock.tar.gz --owner=0 --group=0 --transform 's,^app,scandock,' --exclude='*.map' \
	app/{appinfo,css,img,js,l10n,lib,receiver,templates,CHANGELOG.md,LICENSE}
ls -lh build/scandock.tar.gz
