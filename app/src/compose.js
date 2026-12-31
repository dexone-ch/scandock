// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/** Like receiver/compose.yaml, with the values filled in. JSON strings are valid YAML. */
export const composeFile = (url, code) => `name: scandock
services:
  scandock:
    image: ghcr.io/dexone-ch/scandock-receiver:latest
    restart: unless-stopped
    environment:
      SCANDOCK_URL: ${JSON.stringify(url)}
      SCANDOCK_CODE: ${JSON.stringify(code)}
    ports:
      # Reachable from the local network. Never open this port to the internet.
      - "445:445"
    volumes:
      # Scans wait here until Nextcloud has confirmed them
      - scandock:/var/lib/scandock
volumes:
  scandock:
`
