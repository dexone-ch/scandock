<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

return [
	'routes' => [
		['name' => 'receiver_api#pair', 'url' => '/api/v1/pair', 'verb' => 'POST'],
		['name' => 'receiver_api#config', 'url' => '/api/v1/config', 'verb' => 'GET'],
		['name' => 'receiver_api#program', 'url' => '/api/v1/program', 'verb' => 'GET'],
		['name' => 'receiver_api#mail', 'url' => '/api/v1/mail/{inboxId}', 'verb' => 'POST'],
		['name' => 'receiver_api#mailToken', 'url' => '/api/v1/mail/{inboxId}/token', 'verb' => 'POST'],
		['name' => 'receiver_api#upload', 'url' => '/api/v1/scans/{uploadId}', 'verb' => 'PUT'],

		['name' => 'admin#state', 'url' => '/admin/state', 'verb' => 'GET'],
		['name' => 'admin#createReceiver', 'url' => '/admin/receivers', 'verb' => 'POST'],
		['name' => 'admin#renewPairing', 'url' => '/admin/receivers/{id}/pairing', 'verb' => 'POST'],
		['name' => 'admin#renewPassword', 'url' => '/admin/receivers/{id}/password', 'verb' => 'POST'],
		['name' => 'admin#deleteReceiver', 'url' => '/admin/receivers/{id}', 'verb' => 'DELETE'],
		['name' => 'admin#createInbox', 'url' => '/admin/inboxes', 'verb' => 'POST'],
		['name' => 'admin#updateInbox', 'url' => '/admin/inboxes/{id}', 'verb' => 'PUT'],
		['name' => 'admin#inboxAccess', 'url' => '/admin/inboxes/{id}/access', 'verb' => 'POST'],
		['name' => 'admin#fetchMail', 'url' => '/admin/inboxes/{id}/mail', 'verb' => 'POST'],
		['name' => 'microsoft#configure', 'url' => '/admin/microsoft', 'verb' => 'PUT'],
		['name' => 'microsoft#start', 'url' => '/admin/inboxes/{id}/signin', 'verb' => 'POST'],
		['name' => 'microsoft#callback', 'url' => '/oauth/microsoft', 'verb' => 'GET'],
		['name' => 'admin#deleteInbox', 'url' => '/admin/inboxes/{id}', 'verb' => 'DELETE'],
	],
];
