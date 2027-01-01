# Security

Please report vulnerabilities privately through "Report a vulnerability" in the Security tab of this repository, not as a public issue.

What to know before using ScanDock:

- The receiver belongs in the local network. Never open port 445 to the internet.
- Scanners usually do not encrypt the way to the receiver. Keep both in the same trusted network.
- SMB 1 is not offered.
- Whoever controls the receiver can read scans that are waiting there and the password of its network folder. Its token can only deliver scans, not read files in Nextcloud. Remove a lost receiver in the settings.
- All inboxes of a receiver share one user and password. Whoever knows them can also read scans of other inboxes during the seconds before they are uploaded.
- Mailboxes are only read, always with TLS. Allowed senders are a filter, not proof of who wrote a mail.
- At Microsoft, ScanDock may read and change all mails of the account that signed in, because Microsoft offers no smaller permission for IMAP. It only reads. The refresh token stays in Nextcloud, the receiver gets access for about an hour at a time.
- The receiver updates itself with the program that comes with the app. It only accepts newer versions signed with the key of the ScanDock project, so a manipulated Nextcloud cannot make it run other code. The key is not in this repository.
- The passwords of network folder and mailboxes are stored encrypted in the Nextcloud database, because they are needed for the sign-in. A receiver keeps a copy of the ones it uses in its data volume. Mailboxes that Nextcloud reads itself are never passed to a receiver.
