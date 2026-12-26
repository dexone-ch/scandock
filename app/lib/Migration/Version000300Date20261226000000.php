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

/** Mailboxes as a second kind of inbox */
class Version000300Date20261226000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('scandock_inboxes');
		if (!$t->hasColumn('mail_settings')) {
			$t->addColumn('mail_settings', Types::TEXT, ['notnull' => false]);
			$t->addColumn('mail_checked', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('mail_ok', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('mail_error', Types::STRING, ['length' => 16, 'notnull' => false]);
			$t->addColumn('mail_notified', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		}
		return $schema;
	}
}
