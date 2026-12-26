<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20261225000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('scandock_receivers')) {
			$t = $schema->createTable('scandock_receivers');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('name', Types::STRING, ['length' => 100, 'notnull' => true]);
			$t->addColumn('token_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('pairing_hash', Types::STRING, ['length' => 64, 'notnull' => false]);
			$t->addColumn('pairing_expires', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('last_seen', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('offline_notified', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('version', Types::STRING, ['length' => 32, 'notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['token_hash'], 'scandock_rcv_token');
			$t->addUniqueIndex(['pairing_hash'], 'scandock_rcv_pair');
		}

		if (!$schema->hasTable('scandock_inboxes')) {
			$t = $schema->createTable('scandock_inboxes');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('receiver_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('name', Types::STRING, ['length' => 100, 'notnull' => true]);
			$t->addColumn('share', Types::STRING, ['length' => 24, 'notnull' => true]);
			$t->addColumn('owner', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('folder_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('pattern', Types::STRING, ['length' => 200, 'notnull' => true]);
			$t->addColumn('smb_password', Types::TEXT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['receiver_id', 'share'], 'scandock_inb_share');
		}

		if (!$schema->hasTable('scandock_scans')) {
			$t = $schema->createTable('scandock_scans');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('receiver_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('inbox_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('upload_id', Types::STRING, ['length' => 36, 'notnull' => true]);
			$t->addColumn('sha256', Types::STRING, ['length' => 64, 'notnull' => true]);
			$t->addColumn('size', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('original_name', Types::STRING, ['length' => 255, 'notnull' => true]);
			$t->addColumn('stored_name', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('status', Types::STRING, ['length' => 16, 'notnull' => true]);
			$t->addColumn('message', Types::STRING, ['length' => 255, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['receiver_id', 'upload_id'], 'scandock_scan_upl');
			$t->addIndex(['created_at'], 'scandock_scan_time');
		}
		return $schema;
	}
}
