<!--
 - SPDX-FileCopyrightText: 2026 ScanDock contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog
		:name="title"
		is-form
		size="normal"
		@submit="save"
		@closing="$emit('close')">
		<div class="fields">
			<NcTextField v-model="name" :label="t('scandock', 'Name')" :placeholder="t('scandock', 'For example: Accounting')" required maxlength="100" />
			<NcSelect
				v-if="!inbox && choices.length > 1"
				v-model="receiver"
				:input-label="mail ? t('scandock', 'Fetched by') : t('scandock', 'Receiver')"
				:options="choices"
				label="name"
				:clearable="false" />
			<template v-if="mail">
				<NcSelect
					v-model="kind"
					:input-label="t('scandock', 'Kind of account')"
					:options="kinds"
					:clearable="false" />
				<NcNoteCard v-if="microsoft && !microsoftReady" type="info">
					<p>{{ t('scandock', 'Microsoft sign-in has to be set up once first.') }}</p>
					<NcButton @click="$emit('setup')">
						{{ t('scandock', 'Set up Microsoft sign-in') }}
					</NcButton>
				</NcNoteCard>
				<div v-if="!microsoft" class="server">
					<NcTextField v-model="host" :label="t('scandock', 'Mail server (IMAP)')" placeholder="imap.example.org" required maxlength="250" />
					<NcTextField v-model="port" :label="t('scandock', 'Port')" type="number" min="1" max="65535" required />
				</div>
				<NcTextField v-model="user" :label="microsoft ? t('scandock', 'Mail address') : t('scandock', 'User name, usually the mail address')" autocomplete="off" required maxlength="250" />
				<NcPasswordField
					v-if="!microsoft"
					v-model="password"
					:label="t('scandock', 'Password of the mailbox')"
					:helper-text="inbox ? t('scandock', 'Leave empty to keep the current one') : ''"
					autocomplete="new-password"
					:required="!inbox" />
				<NcTextArea
					v-model="senders"
					:label="t('scandock', 'Accept attachments from')"
					:helper-text="t('scandock', 'One address per line. @example.org stands for a whole domain, * for everyone.')"
					rows="3"
					resize="vertical" />
				<NcTextField v-model="folder" :label="t('scandock', 'Mail folder')" maxlength="250" />
				<p class="help">
					{{ t('scandock', 'PDFs and pictures from new mails are stored. The mails stay unchanged in the mailbox.') }}
				</p>
			</template>
			<div>
				<span class="label">{{ t('scandock', 'Target folder') }}</span>
				<div class="folder">
					<code>{{ path ?? inbox?.path ?? t('scandock', 'None selected') }}</code>
					<NcButton @click="pick">
						{{ t('scandock', 'Choose folder') }}
					</NcButton>
				</div>
				<p class="help">
					{{ t('scandock', 'Share this folder in Files with the people who should see the scans.') }}
				</p>
			</div>
			<div>
				<NcTextField v-model="pattern" :label="t('scandock', 'File name')" maxlength="200" />
				<p class="help">
					{{ t('scandock', 'Placeholders: {list}', { list: '{date} {time} {inbox} {name}' }) }}
				</p>
			</div>
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
		</div>
		<template #actions>
			<NcButton type="submit" variant="primary" :disabled="busy || !name.trim() || (!inbox && !path) || (mail && (!user.trim() || !senders.trim() || (microsoft ? !microsoftReady : (!host.trim() || (!inbox && !password)))))">
				{{ t('scandock', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup>
import { FilePickerClosed, getFilePickerBuilder } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import api from './api.js'

const props = defineProps({
	inbox: { type: Object, default: null },
	mail: { type: Boolean, default: false },
	receivers: { type: Array, required: true },
	microsoftReady: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'saved', 'setup'])

const name = ref(props.inbox?.name ?? '')
const pattern = ref(props.inbox?.pattern ?? (props.mail ? '{date}_{time}_{name}' : '{date}_{time}_{inbox}'))
const kinds = [
	{ id: 'password', label: t('scandock', 'Mail server with password (IMAP)') },
	{ id: 'microsoft', label: t('scandock', 'Microsoft 365 or Outlook.com') },
]
const kind = ref(kinds.find((k) => k.id === props.inbox?.mail?.auth) ?? kinds[0])
const microsoft = computed(() => props.mail && kind.value.id === 'microsoft')
const host = ref(props.inbox?.mail?.host ?? '')
const port = ref(props.inbox?.mail?.port ?? 993)
const user = ref(props.inbox?.mail?.user ?? '')
const password = ref('')
const folder = ref(props.inbox?.mail?.folder ?? 'INBOX')
const senders = ref(props.inbox?.mail?.senders.join('\n') ?? '')
const title = computed(() => {
	if (props.mail) {
		return props.inbox ? t('scandock', 'Edit mailbox') : t('scandock', 'Add mailbox')
	}
	return props.inbox ? t('scandock', 'Edit inbox') : t('scandock', 'Add inbox')
})
// Nextcloud reads mailboxes itself, a receiver only helps if Nextcloud cannot reach the mail server
const choices = props.mail ? [{ id: 0, name: 'Nextcloud' }, ...props.receivers] : props.receivers
const receiver = ref(choices[0])
const path = ref(null)
const busy = ref(false)
const error = ref('')

async function pick() {
	try {
		const picker = getFilePickerBuilder(t('scandock', 'Target folder'))
			.allowDirectories(true)
			.setMimeTypeFilter(['httpd/unix-directory'])
			.setMultiSelect(false)
			.setButtonFactory((nodes, current) => [{
				label: t('scandock', 'Choose'),
				variant: 'primary',
				disabled: !nodes.length && current === '/',
				callback: () => {},
			}])
			.build()
		path.value = (await picker.pickNodes())[0]?.path ?? path.value
	} catch (e) {
		if (!(e instanceof FilePickerClosed)) {
			throw e
		}
	}
}

async function save() {
	busy.value = true
	error.value = ''
	const data = { name: name.value, pattern: pattern.value, path: path.value }
	if (props.mail) {
		data.mail = {
			auth: kind.value.id,
			host: host.value,
			port: Number(port.value),
			user: user.value,
			password: password.value,
			folder: folder.value,
			senders: senders.value.split(/[\s,;]+/).filter(Boolean),
		}
	}
	try {
		const result = props.inbox
			? await api.updateInbox(props.inbox.id, data)
			: await api.createInbox({ ...data, receiverId: receiver.value.id })
		// A new mailbox at Microsoft continues with the sign-in
		emit('saved', { ...result, signIn: microsoft.value && !props.inbox })
	} catch (e) {
		if (e.response?.data?.error === 'mail') {
			error.value = t('scandock', 'Please check mail server, user name, password and senders. After changing the server or user, enter the password again.')
			return
		}
		error.value = e.response?.status === 400 || e.response?.status === 404
			? t('scandock', 'This folder cannot be used. Please choose another one.')
			: t('scandock', 'Could not be saved')
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.fields {
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding-block: 8px;
}
.server {
	display: grid;
	grid-template-columns: 1fr 110px;
	gap: 8px;
}
.folder {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
}
.folder code {
	overflow-wrap: anywhere;
}
.help {
	color: var(--color-text-maxcontrast);
}
</style>
