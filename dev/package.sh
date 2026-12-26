#!/bin/bash
# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Packs the built app for installation
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f app/js/scandock-admin.mjs ] || { echo "Run 'npm run build' in app first"; exit 1; }
mkdir -p build
tar -czf build/scandock.tar.gz --owner=0 --group=0 --transform 's,^app,scandock,' --exclude='*.map' \
	app/{appinfo,css,img,js,l10n,lib,templates,CHANGELOG.md,LICENSE}
ls -lh build/scandock.tar.gz
