<!--
 - SPDX-FileCopyrightText: 2026 ScanDock contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="title" size="normal" close-on-click-outside @closing="$emit('close')">
		<NcNoteCard v-if="once" type="warning">
			{{ t('scandock', 'This is shown only once. Write it down now.') }}
		</NcNoteCard>
		<p v-if="hint">
			{{ hint }}
		</p>
		<dl class="secret">
			<template v-for="row in rows" :key="row.label">
				<dt>{{ row.label }}</dt>
				<dd>
					<code>{{ row.value }}</code>
					<NcButton variant="tertiary" :aria-label="t('scandock', 'Copy {name}', { name: row.label })" @click="copy(row.value)">
						{{ t('scandock', 'Copy') }}
					</NcButton>
				</dd>
			</template>
		</dl>
		<template #actions>
			<NcButton v-if="file" variant="primary" @click="download">
				{{ t('scandock', 'Download {name}', { name: file.name }) }}
			</NcButton>
			<NcButton :variant="file ? 'secondary' : 'primary'" @click="$emit('close')">
				{{ t('scandock', 'Done') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

const props = defineProps({
	title: { type: String, required: true },
	hint: { type: String, default: '' },
	rows: { type: Array, required: true },
	once: { type: Boolean, default: false },
	file: { type: Object, default: null },
})
defineEmits(['close'])

function download() {
	const link = document.createElement('a')
	link.href = URL.createObjectURL(new Blob([props.file.content], { type: 'application/yaml' }))
	link.download = props.file.name
	link.click()
	URL.revokeObjectURL(link.href)
}

async function copy(value) {
	try {
		await navigator.clipboard.writeText(value)
		showSuccess(t('scandock', 'Copied'))
	} catch {
		showError(t('scandock', 'Could not copy, please select the text by hand'))
	}
}
</script>

<style scoped>
.secret dt {
	display: block;
	width: auto;
	margin-block-start: 12px;
	padding: 0;
	text-align: start;
	color: var(--color-text-maxcontrast);
}
.secret dd {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	margin: 0;
	padding: 0;
}
.secret code {
	overflow-wrap: anywhere;
	user-select: all;
}
</style>
