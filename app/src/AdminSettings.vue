<!--
 - SPDX-FileCopyrightText: 2026 ScanDock contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="scandock">
		<NcNoteCard v-if="loadError" type="error">
			{{ t('scandock', 'Current state could not be loaded') }}
		</NcNoteCard>
		<NcLoadingIcon v-if="!state && !loadError" />
		<NcNoteCard v-for="r in silent" :key="r.id" type="error">
			{{ t('scandock', 'The receiver "{name}" is not responding. New scans and mail attachments do not arrive at the moment.', { name: r.name }, undefined, { escape: false }) }}
		</NcNoteCard>

		<NcSettingsSection
			v-if="state"
			:name="t('scandock', 'Inboxes')"
			:description="t('scandock', 'Every inbox is a folder for the scanner or a mailbox and has its own target folder in Nextcloud.')">
			<p v-if="!state.receivers.length && !state.inboxes.length" class="hint">
				{{ t('scandock', 'Does your scanner send mails? Then select "Add mailbox", nothing else is needed. Scanners that store in a network folder need the receiver further down.') }}
			</p>
			<ul class="cards">
				<li v-for="i in state.inboxes" :key="i.id" class="card">
					<div>
						<strong>{{ i.name }}</strong>
						<div v-if="i.path">
							{{ i.owner }}: {{ i.path }}
						</div>
						<div v-else class="sd-state error">
							{{ i.receiverId ? t('scandock', 'Target folder is missing. Scans wait on the receiver until you choose a new one.') : t('scandock', 'Target folder is missing. Scans wait in the mailbox until you choose a new one.') }}
						</div>
						<div v-if="i.mail" class="sd-state" :class="mailStatus(i).type">
							{{ mailStatus(i).text }}
						</div>
						<div class="muted">
							<template v-if="i.mail">
								{{ t('scandock', 'Mailbox: {user}', { user: i.mail.user }, undefined, { escape: false }) }} · {{ t('scandock', 'From: {senders}', { senders: senders(i.mail) }, undefined, { escape: false }) }}
							</template>
							<template v-else>
								{{ t('scandock', 'Folder path: {path}', { path: i.folder }, undefined, { escape: false }) }}
							</template>
							<template v-if="state.receivers.length > 1 && i.receiverId">
								· {{ receiverName(i.receiverId) }}
							</template>
						</div>
					</div>
					<div class="buttons">
						<NcButton
							v-if="i.mail?.auth === 'microsoft' && (!i.mail.signedIn || i.mail.error)"
							variant="primary"
							@click="signIn(i.id)">
							{{ t('scandock', 'Sign in at Microsoft') }}
						</NcButton>
						<NcButton v-if="i.mail && !i.receiverId && (i.mail.signedIn || i.mail.auth !== 'microsoft')" :disabled="fetching.has(i.id)" @click="fetchMail(i.id)">
							{{ t('scandock', 'Fetch now') }}
						</NcButton>
						<NcButton @click="editing = i">
							{{ t('scandock', 'Edit') }}
						</NcButton>
						<NcButton v-if="!i.mail" @click="openAccess(i)">
							{{ t('scandock', 'Show access') }}
						</NcButton>
						<NcButton variant="error" @click="removeInbox(i)">
							{{ t('scandock', 'Remove') }}
						</NcButton>
					</div>
				</li>
			</ul>
			<div class="buttons">
				<NcButton v-if="state.receivers.length" :variant="state.inboxes.length ? 'secondary' : 'primary'" @click="adding = 'scanner'">
					{{ t('scandock', 'Add inbox') }}
				</NcButton>
				<NcButton :variant="state.receivers.length || state.inboxes.length ? 'secondary' : 'primary'" @click="adding = 'mail'">
					{{ t('scandock', 'Add mailbox') }}
				</NcButton>
				<NcButton v-if="state.microsoft.ready" variant="tertiary" @click="settingUp = true">
					{{ t('scandock', 'Microsoft sign-in') }}
				</NcButton>
			</div>
		</NcSettingsSection>

		<NcSettingsSection v-if="state && (state.receivers.length || state.inboxes.length)" :name="t('scandock', 'Latest scans')">
			<p v-if="!state.scans.length" class="muted">
				{{ t('scandock', 'No scans yet') }}
			</p>
			<div v-else class="scroll">
				<table>
					<thead>
						<tr>
							<th>{{ t('scandock', 'Time') }}</th>
							<th>{{ t('scandock', 'Inbox') }}</th>
							<th>{{ t('scandock', 'File') }}</th>
							<th>{{ t('scandock', 'Status') }}</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="s in state.scans" :key="s.id">
							<td>{{ new Date(s.time * 1000).toLocaleString(locale) }}</td>
							<td>{{ inboxName(s.inboxId) }}</td>
							<td class="file">
								{{ s.status === 'stored' ? s.stored : s.original }}
							</td>
							<td>
								<span class="sd-state" :class="scanStatus(s).type">{{ scanStatus(s).text }}</span>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</NcSettingsSection>

		<NcSettingsSection
			v-if="state"
			:name="t('scandock', 'Receiver (helper program)')"
			:description="t('scandock', 'Only needed for scanners that store in a network folder. This small program accepts their scans and passes them on to Nextcloud. Mailboxes work without it.')">
			<p v-if="!state.receivers.length" class="hint">
				{{ t('scandock', 'Enter a name and select "Add receiver". You then get a file that starts the program on a device that is always on, for example a NAS or the Nextcloud server itself.') }}
			</p>
			<p v-else class="hint">
				{{ t('scandock', 'One receiver is enough for all scanners that can reach it. As long as it is connected, there is nothing to do here.') }}
			</p>
			<ul class="cards">
				<li v-for="r in state.receivers" :key="r.id" class="card receiver">
					<div>
						<strong>{{ r.name }}</strong>
						<div class="sd-state" :class="receiverStatus(r).type">
							{{ receiverStatus(r).text }}
						</div>
						<div v-if="outdated(r)" class="muted">
							{{ outdated(r) }}
							<a :href="GUIDE" target="_blank" rel="noreferrer noopener">{{ t('scandock', 'Instructions') }}</a>
						</div>
					</div>
					<NcActions force-menu :aria-label="t('scandock', 'Actions for {name}', { name: r.name }, undefined, { escape: false })">
						<NcActionButton close-after-click @click="renewPassword(r)">
							{{ t('scandock', 'Change password for the scanners') }}
						</NcActionButton>
						<NcActionButton close-after-click @click="renewPairing(r)">
							{{ t('scandock', 'Connect again with a new code') }}
						</NcActionButton>
						<NcActionButton close-after-click @click="removeReceiver(r)">
							{{ t('scandock', 'Remove receiver') }}
						</NcActionButton>
					</NcActions>
				</li>
			</ul>
			<NcButton v-if="state.receivers.length && !addingReceiver" variant="tertiary" @click="addingReceiver = true">
				{{ t('scandock', 'Add another receiver') }}
			</NcButton>
			<template v-else>
				<p v-if="state.receivers.length" class="hint">
					{{ t('scandock', 'Only needed for a location whose scanners cannot reach the existing receiver, for example without a VPN.') }}
				</p>
				<form class="add" @submit.prevent="addReceiver">
					<NcTextField v-model="newReceiver" :label="t('scandock', 'Name or location')" maxlength="100" />
					<NcButton type="submit" :variant="state.receivers.length ? 'secondary' : 'primary'" :disabled="!newReceiver.trim()">
						{{ t('scandock', 'Add receiver') }}
					</NcButton>
				</form>
			</template>
		</NcSettingsSection>

		<InboxDialog v-if="adding || editing" :inbox="editing" :mail="adding === 'mail' || !!editing?.mail" :receivers="state.receivers" :microsoft-ready="state.microsoft.ready" @close="closeInbox" @saved="inboxSaved" @setup="settingUp = true" />
		<MicrosoftDialog v-if="settingUp" :microsoft="state.microsoft" @close="settingUp = false" @saved="settingUp = false; load()" />
		<SecretDialog v-if="secret" v-bind="secret" @close="secret = null" />
	</div>
</template>

<script setup>
import { getDialogBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { formatRelativeTime, getCanonicalLocale, translate as t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import InboxDialog from './InboxDialog.vue'
import MicrosoftDialog from './MicrosoftDialog.vue'
import SecretDialog from './SecretDialog.vue'
import api from './api.js'
import { composeFile } from './compose.js'
import { mailStatus } from './mail.js'

const REFRESH = 10000
const OFFLINE_AFTER = 300
const GUIDE = 'https://github.com/dexone-ch/scandock/blob/main/docs/install.md#update'

const locale = getCanonicalLocale()
const state = ref(null)
const loadError = ref(false)
const newReceiver = ref('')
const addingReceiver = ref(false)
const adding = ref(false)
const editing = ref(null)
const secret = ref(null)
const settingUp = ref(false)
const fetching = reactive(new Set())
let timer

async function load() {
	try {
		state.value = await api.state()
		loadError.value = false
	} catch {
		loadError.value = true
		return
	}
	// Try new settings and a new sign-in at once instead of with the next background job
	state.value.inboxes
		.filter((i) => i.mail && !i.receiverId && !i.mail.checked && (i.mail.signedIn || i.mail.auth !== 'microsoft'))
		.forEach((i) => fetchMail(i.id))
}

async function fetchMail(id) {
	if (fetching.has(id)) {
		return
	}
	fetching.add(id)
	try {
		await api.fetchMail(id)
		state.value = await api.state()
	} catch {
		// The next background job tries again, and the state shows the reason
	} finally {
		fetching.delete(id)
	}
}

onMounted(() => {
	load()
	showSignInResult()
	timer = setInterval(() => document.hidden || load(), REFRESH)
})
onBeforeUnmount(() => clearInterval(timer))

const receiverName = (id) => state.value.receivers.find((r) => r.id === id)?.name ?? ''
const senders = (mail) => mail.senders.map((s) => s === '*' ? t('scandock', 'everyone') : s).join(', ')
const inboxName = (id) => state.value.inboxes.find((i) => i.id === id)?.name ?? t('scandock', 'Removed')

const silent = computed(() => state.value?.receivers.filter((r) => r.paired && receiverStatus(r).type === 'error') ?? [])

function receiverStatus(r) {
	if (!r.paired) {
		return { type: 'warning', text: t('scandock', 'Not connected yet') }
	}
	if (r.lastSeen > Date.now() / 1000 - OFFLINE_AFTER) {
		return { type: 'success', text: t('scandock', 'Connected') }
	}
	return {
		type: 'error',
		text: r.lastSeen
			? t('scandock', 'Not responding, last contact {time}', { time: formatRelativeTime(r.lastSeen * 1000) })
			: t('scandock', 'Not responding'),
	}
}

/** Receivers update themselves since version 0.5.0 */
function outdated(r) {
	const older = (a, b) => a.localeCompare(b, 'en', { numeric: true }) < 0
	const { version, available } = state.value.program
	if (!r.version || !older(r.version, version)) {
		return ''
	}
	return available && !older(r.version, '0.5.0')
		? t('scandock', 'Version {old}. The receiver changes to version {new} by itself within a few minutes. If it does not, renew it by hand.', { old: r.version, new: version })
		: t('scandock', 'Version {old}. Please renew this receiver by hand once. After that it stays up to date by itself.', { old: r.version })
}

function scanStatus(s) {
	if (s.status === 'stored') {
		return { type: 'success', text: t('scandock', 'Stored') }
	}
	return s.status === 'failed'
		? { type: 'error', text: t('scandock', s.message ?? 'Failed') }
		: { type: 'warning', text: t('scandock', 'In progress') }
}

/** Runs a change and reloads. Returns undefined if it failed or was cancelled. */
async function run(action) {
	try {
		const result = await action()
		await load()
		return result
	} catch (e) {
		if (e.response) {
			showError(t('scandock', 'Could not be saved'))
		}
	}
}

function confirm(title, text, action, label = t('scandock', 'Remove')) {
	return getDialogBuilder(title)
		.setText(text)
		.setSeverity('warning')
		.setButtons([
			{ label: t('scandock', 'Cancel'), variant: 'tertiary', callback: () => {} },
			{ label, variant: 'error', callback: () => { run(action) } },
		])
		.build().show().catch(() => {})
}

function showCode(result, isNew = false) {
	if (result) {
		const address = window.location.origin + (window.OC?.webroot ?? '')
		secret.value = {
			once: true,
			title: t('scandock', 'Connect receiver'),
			hint: isNew
				? t('scandock', 'Download the file and open it in the container app of your NAS or server, for example as a new project. Or put it into an empty folder and start it there with "docker compose up -d". The code in it is valid for 15 minutes.')
				: t('scandock', 'Enter both values in the .env or compose.yaml file of the receiver and start it again. The code is valid for 15 minutes.'),
			file: isNew ? { name: 'compose.yaml', content: composeFile(address, result.code) } : null,
			rows: [
				{ label: 'SCANDOCK_URL', value: address },
				{ label: 'SCANDOCK_CODE', value: result.code },
			],
		}
	}
}

function showAccess({ path, user, password }) {
	secret.value = {
		title: t('scandock', 'Access for the scanner'),
		hint: t('scandock', 'Enter these values in the address book of the scanner. The receiver needs up to one minute to apply them.'),
		rows: [
			{ label: t('scandock', 'Host name'), value: t('scandock', 'IP address of the computer with the receiver') },
			{ label: t('scandock', 'Folder path'), value: path },
			{ label: t('scandock', 'User name'), value: user },
			{ label: t('scandock', 'Password'), value: password },
		],
	}
}

async function addReceiver() {
	const result = await run(() => api.createReceiver(newReceiver.value))
	if (result) {
		newReceiver.value = ''
		addingReceiver.value = false
	}
	showCode(result, true)
}

const renewPairing = async (r) => showCode(await run(() => api.renewPairing(r.id)))

const removeReceiver = (r) => confirm(
	t('scandock', 'Remove receiver "{name}"?', { name: r.name }, undefined, { escape: false }),
	t('scandock', 'It loses access at once and its inboxes are removed. Scans already stored in Nextcloud stay.'),
	() => api.deleteReceiver(r.id),
)

const removeInbox = (i) => confirm(
	t('scandock', 'Remove inbox "{name}"?', { name: i.name }, undefined, { escape: false }),
	i.mail
		? t('scandock', 'No more attachments are fetched. The mailbox and files already stored in Nextcloud stay.')
		: t('scandock', 'The scanner can no longer use this folder. Scans already stored in Nextcloud stay.'),
	() => api.deleteInbox(i.id),
)

const renewPassword = (r) => confirm(
	t('scandock', 'New password for "{name}"?', { name: r.name }, undefined, { escape: false }),
	t('scandock', 'The old password stops working within a minute. Enter the new one for every inbox on the scanner.'),
	() => api.renewPassword(r.id),
	t('scandock', 'Change password'),
)

async function openAccess(i) {
	const result = await run(() => api.inboxAccess(i.id))
	if (result) {
		showAccess(result)
	}
}

async function signIn(id) {
	const url = await run(() => api.startSignIn(id))
	if (url) {
		window.location.assign(url)
	}
}

/** Microsoft sends the browser back here with the result in the address */
function showSignInResult() {
	const address = new URL(window.location)
	const result = address.searchParams.get('signin')
	if (!result) {
		return
	}
	address.searchParams.delete('signin')
	window.history.replaceState(null, '', address)
	if (result === 'ok') {
		showSuccess(t('scandock', 'Signed in at Microsoft. The mailbox is checked in a moment.'))
	} else if (result === 'client') {
		showError(t('scandock', 'Microsoft does not accept the app registration. Has the client secret expired?'))
	} else {
		showError(t('scandock', 'Sign-in at Microsoft did not work. Please try again.'))
	}
}

function closeInbox() {
	adding.value = false
	editing.value = null
}

function inboxSaved(result) {
	closeInbox()
	load()
	if (result.password) {
		showAccess(result)
	} else if (result.signIn) {
		signIn(result.id)
	}
}
</script>

<style scoped>
.cards {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-block-end: 12px;
}
.card {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px 16px;
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	overflow-wrap: anywhere;
}
.card.receiver {
	flex-wrap: nowrap;
}
.buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}
.add {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 8px;
	max-width: 500px;
}
.add > :first-child {
	flex: 1 1 200px;
}
.hint {
	margin-block-end: 12px;
	max-width: 900px;
}
.muted {
	color: var(--color-text-maxcontrast);
}
.sd-state.success {
	color: var(--color-element-success, var(--color-success-text));
}
.sd-state.warning {
	color: var(--color-element-warning, var(--color-warning-text));
}
.sd-state.error {
	color: var(--color-element-error, var(--color-error-text));
}
.scroll {
	overflow-x: auto;
}
table {
	width: 100%;
}
th, td {
	padding: 6px 12px 6px 0;
	text-align: start;
	vertical-align: top;
	white-space: normal;
}
th {
	color: var(--color-text-maxcontrast);
}
.file {
	overflow-wrap: anywhere;
}
</style>
