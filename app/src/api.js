// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import axios from '@nextcloud/axios'
import { addPasswordConfirmationInterceptors, PwdConfirmationMode } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'

addPasswordConfirmationInterceptors(axios)

const url = (path) => generateUrl('/apps/scandock/admin/' + path)
const change = async (method, path, data) => (await axios.request({
	method,
	url: url(path),
	data,
	confirmPassword: PwdConfirmationMode.Lax,
})).data

export default {
	state: async () => (await axios.get(url('state'))).data,
	createReceiver: (name) => change('post', 'receivers', { name }),
	renewPairing: (id) => change('post', 'receivers/' + id + '/pairing'),
	renewPassword: (id) => change('post', 'receivers/' + id + '/password'),
	deleteReceiver: (id) => change('delete', 'receivers/' + id),
	createInbox: (inbox) => change('post', 'inboxes', inbox),
	updateInbox: (id, inbox) => change('put', 'inboxes/' + id, inbox),
	inboxAccess: (id) => change('post', 'inboxes/' + id + '/access'),
	fetchMail: (id) => axios.post(url('inboxes/' + id + '/mail')),
	configureMicrosoft: (settings) => change('put', 'microsoft', settings),
	startSignIn: async (id) => (await change('post', 'inboxes/' + id + '/signin')).url,
	deleteInbox: (id) => change('delete', 'inboxes/' + id),
}
