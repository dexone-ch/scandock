// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { translate as t } from '@nextcloud/l10n'

/** State of a mailbox as text and kind */
export function mailStatus(mail) {
	const microsoft = mail.auth === 'microsoft'
	if (mail.error === 'signin' || (microsoft && !mail.signedIn)) {
		return { type: 'warning', text: t('scandock', 'Sign-in at Microsoft is required') }
	}
	if (mail.error) {
		return {
			type: 'error',
			text: {
				connect: t('scandock', 'Mail server cannot be reached'),
				tls: t('scandock', 'The certificate of the mail server is not valid'),
				login: microsoft
					? t('scandock', 'Microsoft refuses access. Is the address correct and IMAP allowed for this mailbox?')
					: t('scandock', 'Sign-in refused. Many providers require an app password.'),
				client: t('scandock', 'Microsoft does not accept the app registration. Has the client secret expired?'),
				folder: t('scandock', 'This mail folder does not exist'),
			}[mail.error] ?? t('scandock', 'Mails could not be fetched'),
		}
	}
	return mail.checked
		? { type: 'success', text: t('scandock', 'Connected') }
		: { type: 'warning', text: t('scandock', 'Is being checked, this takes about a minute') }
}
