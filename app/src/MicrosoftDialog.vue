<!--
 - SPDX-FileCopyrightText: 2026 ScanDock contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="t('scandock', 'Set up Microsoft sign-in')" is-form size="normal" @submit="save" @closing="$emit('close')">
		<div class="fields">
			<p>
				{{ t('scandock', 'Microsoft 365 and Outlook.com require an own app registration, once for this Nextcloud. Create it in the Microsoft Entra admin center as a web application with this redirect URI:') }}
			</p>
			<code class="uri">{{ microsoft.redirectUri }}</code>
			<NcTextField v-model="clientId" :label="t('scandock', 'Application (client) ID')" required maxlength="64" autocomplete="off" />
			<NcPasswordField
				v-model="secret"
				:label="t('scandock', 'Client secret (value)')"
				:helper-text="microsoft.ready ? t('scandock', 'Leave empty to keep the current one') : ''"
				autocomplete="new-password"
				:required="!microsoft.ready" />
			<NcTextField
				v-model="tenant"
				:label="t('scandock', 'Tenant')"
				:helper-text="t('scandock', 'Tenant ID of your organization, or common for all accounts')"
				maxlength="100" />
			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
		</div>
		<template #actions>
			<NcButton type="submit" variant="primary" :disabled="busy || !clientId.trim() || (!microsoft.ready && !secret)">
				{{ t('scandock', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup>
import { translate as t } from '@nextcloud/l10n'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import api from './api.js'

const props = defineProps({
	microsoft: { type: Object, required: true },
})
const emit = defineEmits(['close', 'saved'])

const clientId = ref(props.microsoft.clientId)
const secret = ref('')
const tenant = ref(props.microsoft.tenant)
const busy = ref(false)
const error = ref('')

async function save() {
	busy.value = true
	error.value = ''
	try {
		await api.configureMicrosoft({ clientId: clientId.value, secret: secret.value, tenant: tenant.value })
		emit('saved')
	} catch (e) {
		error.value = e.response?.status === 400
			? t('scandock', 'Please check the values. A new client ID also needs its secret.')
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
.uri {
	overflow-wrap: anywhere;
	user-select: all;
}
</style>
