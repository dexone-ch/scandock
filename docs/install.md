# Set up ScanDock

You need Nextcloud 33 to 35 with HTTPS. Install ScanDock under **Apps** and open **Administration settings → ScanDock**. Then choose one way, or use both.

## Scan to mail, without any command

1. Select **Add mailbox** and enter mail server (IMAP), user, password, allowed senders and target folder. ScanDock checks the access at once.
2. Let the scanner send its scans to this mailbox. Share the target folder in Files with the people who need the scans.

ScanDock takes PDFs and pictures from mails that arrive from now on, with every run of the Nextcloud background jobs, usually every 5 minutes. The background jobs should be set to Cron, otherwise it only looks while somebody uses Nextcloud. Ports 993 (TLS) and 143 (STARTTLS) are possible, the Nextcloud server has to reach the mail server. The mailbox itself is only read.

Gmail, iCloud and others need an app password. For Microsoft 365 and Outlook.com, register a web app in the Microsoft Entra admin center with the redirect URI shown by ScanDock and the delegated permission `IMAP.AccessAsUser.All`, then enter its client ID and secret in ScanDock.

## Scan to a network folder

This needs a computer with Docker that the scanners can reach (1 CPU core, 1 GB RAM). This can be the Nextcloud server itself. Port 445 has to be free there, so no other Samba may run.

1. **Receiver:** Scanners cannot store directly in Nextcloud, so a small program accepts their scans. Enter a name, select **Add receiver** and download the file `compose.yaml`. It contains the address and the code (valid for 15 minutes).
2. **Start it:** After about a minute, Nextcloud shows **Connected**.
   - NAS or server with a container app that can open Compose files: create a new project there from the downloaded file. No command is needed.
   - Otherwise put the file into an empty folder on the computer and run `docker compose up -d` there.
3. **Inbox:** Select **Add inbox** and choose the target folder. Share this folder in Files with the people who need the scans.
4. **Scanner:** Enter the values from **Show access** in the address book of the scanner, protocol Windows (SMB). The host name is the IP address of the computer with the receiver. It should not change.

## Update

Update the app in Nextcloud. Since version 0.5.0 the receiver follows by itself within a few minutes: it takes the new program from the app, checks its signature and starts it as soon as no scan is running. If the new program does not work, the previous one goes on.

**By hand** is only needed for receivers older than 0.5.0, or if the settings keep showing an old version. Then the container itself needs renewal. Pull the image again in the container app and create the project again, or in the folder of the receiver:

1. In `compose.yaml`, set the image to `ghcr.io/dexone-ch/scandock-receiver:latest` and remove the line `build: .` if there is one.
2. Run `docker compose pull && docker compose up -d`.

Connection, settings and waiting scans stay, as long as the volume is not deleted. Renewing the container from time to time also brings security updates for Samba and the system in it.
