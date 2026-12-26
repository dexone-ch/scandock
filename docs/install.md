# Set up ScanDock

You need Nextcloud 33 to 35 with HTTPS and a computer with Docker that the scanners can reach (1 CPU core, 1 GB RAM). This can be the Nextcloud server itself. Port 445 has to be free there, so no other Samba may run.

1. **App:** Install ScanDock in Nextcloud and open **Administration settings → ScanDock**.
2. **Receiver:** Scanners cannot store directly in Nextcloud, so a small program accepts their scans. Enter a name, select **Add receiver** and note the address and the code (valid for 15 minutes).
3. **Start it:** Put [compose.yaml](../receiver/compose.yaml) into an empty folder, next to it a file `.env`:

       SCANDOCK_URL=https://cloud.example.org
       SCANDOCK_CODE=ABCD-EFGH-JKMN

   Then run `docker compose up -d`. After about a minute, Nextcloud shows **Connected**.
4. **Inbox:** Select **Add inbox** and choose the target folder. Share this folder in Files with the people who need the scans.
5. **Scanner:** Enter the values from **Show access** in the address book of the scanner, protocol Windows (SMB). The host name is the IP address of the computer with the receiver. It should not change.

Mail attachments: **Add mailbox** takes PDFs and pictures from new mails of the senders you allow. Gmail, iCloud and others need an app password. For Microsoft 365 and Outlook.com, register a web app in the Microsoft Entra admin center with the redirect URI shown by ScanDock and the delegated permission `IMAP.AccessAsUser.All`, then enter its client ID and secret in ScanDock.

Update: change the version in `compose.yaml`, then run `docker compose up -d`.
