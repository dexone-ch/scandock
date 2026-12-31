#!/bin/bash
# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Signs build/scandock.tar.gz and prints the signature for the App Store
# Usage: dev/sign.sh /path/to/nextcloud/occ   (PHP can name another PHP command)
set -euo pipefail
OCC=$(realpath "${1:?Path to occ}")
KEYS=${KEYS:-$HOME/.nextcloud/certificates}
cd "$(dirname "$0")/.."
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
tar -xzf build/scandock.tar.gz -C "$TMP"
openssl dgst -sha512 -sign "$KEYS/scandock.key" -out "$TMP/scandock/receiver/receiver.sig" "$TMP/scandock/receiver/receiver.zip"
openssl dgst -sha512 -verify receiver/update.pem -signature "$TMP/scandock/receiver/receiver.sig" "$TMP/scandock/receiver/receiver.zip"
${PHP:-php} "$OCC" integrity:sign-app --privateKey="$KEYS/scandock.key" --certificate="$KEYS/scandock.crt" --path="$TMP/scandock"
[ -s "$TMP/scandock/appinfo/signature.json" ]
tar -czf build/scandock.tar.gz --owner=0 --group=0 -C "$TMP" scandock
openssl dgst -sha512 -sign "$KEYS/scandock.key" build/scandock.tar.gz | openssl base64 -A > build/scandock.tar.gz.sig
echo "Package: build/scandock.tar.gz"
echo "Signature for the App Store: build/scandock.tar.gz.sig"
