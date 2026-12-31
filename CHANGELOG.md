# Changelog

## 0.5.0

- The receiver updates itself: after an update of the app in Nextcloud, it takes over the new version, checks its signature and goes on with the previous one if the new one does not work. Existing receivers have to be renewed by hand once, see the instructions
- New receivers start from a file that Nextcloud fills in for download, for example in the container app of a NAS
- Settings show receivers that are not up to date

## 0.4.2

- Signed package for the Nextcloud App Store, nothing else has changed

## 0.4.1

- Clearer settings: folders and mailboxes come first, the receiver is explained and its rare actions are in a menu
- A warning at the top if a receiver is not responding

## 0.4.0

- Mailboxes at Microsoft 365 and Outlook.com with sign-in at Microsoft

## 0.3.0

- Mailboxes: PDFs and pictures from new mails of allowed senders are stored like scans

## 0.2.0

- One network folder `Scanner` with a folder per inbox and one user, like on a NAS. App and receiver must be updated together, and scanners need the new access
- Access for the scanner can be shown again at any time

## 0.1.0

- First version: network folders for scanners, upload to Nextcloud, admin page, log and notifications
