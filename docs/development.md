# Development

- `app/` Nextcloud app (PHP, Vue)
- `receiver/` receiver (Python without dependencies, Samba)
- `dev/` tests and tools

## Build

    cd app && npm ci && npm run build
    python3 dev/l10n.py        # after changing texts, builds l10n/*.js
    dev/package.sh             # build/scandock.tar.gz
    dev/sign.sh /path/to/nextcloud/occ   # signs that package for the App Store

## Tests

    (cd app && composer install && composer test)
    (cd receiver && python3 -m unittest discover -s tests -t .)
    python3 dev/e2e.py http://127.0.0.1:8088 php /path/to/nextcloud/occ
    node dev/ui.mjs http://localhost:8088 <file with admin password> <picture folder>

`e2e.py` and `ui.mjs` need a throwaway Nextcloud. The Samba tests run if `smbd` and `smbclient` are installed, as root or with nss_wrapper. The mailbox tests need `pip install pymap`.

## Receiver API, version 1

The receiver authenticates with `X-ScanDock-Token`.

| Request | Purpose |
|---|---|
| `POST /api/v1/pair` | exchanges a pairing code for a token |
| `GET /api/v1/config` | password of the network folder and the inboxes with their folders, mailboxes with their sign-in (`api` is 2 since 0.2.0) |
| `POST /api/v1/mail/{inbox}` | tells whether a mailbox could be read (`error`: empty, connect, tls, login, folder, server, signin, client) |
| `POST /api/v1/mail/{inbox}/token` | access token for a mailbox at Microsoft |
| `PUT /api/v1/scans/{uuid}` | stores a scan, may be repeated with the same ID |

Errors contain `retry`. Only with `retry: false` does the receiver stop trying, and even then it keeps the file.

## National clouds of Microsoft

    occ config:app:set scandock microsoft_authority --value https://login.microsoftonline.us
    occ config:app:set scandock microsoft_imap --value outlook.office365.us:993
