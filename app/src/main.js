// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createApp } from 'vue'
import AdminSettings from './AdminSettings.vue'
import '@nextcloud/password-confirmation/style.css'

createApp(AdminSettings).mount('#scandock-admin')
