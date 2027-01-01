# ScanDock

Scans from network scanners, straight into the right Nextcloud folder.

Most scanners can send mails or save to a network folder. ScanDock takes both and files every scan in Nextcloud. Everything is managed in the Nextcloud settings.

    Scan to mail:    Scanner --> Mailbox <--IMAP-- ScanDock app --> Nextcloud folder
    Network folder:  Scanner --SMB--> Receiver (small Docker container) --HTTPS--> ScanDock app --> Nextcloud folder

Scan to mail needs only the app. The receiver is needed for network folders.

- One folder per target below a single network folder, set up like a NAS
- Mailboxes: PDFs and pictures from new mails of chosen senders (IMAP with password, Microsoft 365 and Outlook.com with sign-in)
- File names from a pattern, for example `2026-12-25_14-03-09_Accounting.pdf`
- Nothing gets lost: the receiver keeps a scan until Nextcloud has confirmed it
- The receiver only makes outgoing connections, no open port towards Nextcloud
- Updates with one click in Nextcloud, the receiver follows by itself
- Administrators are notified about failed scans and silent receivers

**Status: 0.6.0, early version. Tested with a Canon MF657Cdw. Mailboxes have been tested with a test server, the connection also with mailcow. The sign-in at Microsoft has only been tested against a simulated service so far. Feedback is welcome.**

![Admin page](docs/images/uebersicht.png)

Installation: [English](docs/install.md), [Deutsch](docs/anleitung.md) · Security: [SECURITY.md](SECURITY.md) · Development: [docs/development.md](docs/development.md)

Supported: Nextcloud 33 to 35. Scanners need SMB 2 or newer. File types: PDF, JPEG, TIFF, PNG, XPS, DOCX, PPTX, XLSX.

License: AGPL-3.0-or-later
