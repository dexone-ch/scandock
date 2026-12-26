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

/** One password per receiver instead of one per inbox */
class Version000200Date20261225230000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$receivers = $schema->getTable('scandock_receivers');
		if (!$receivers->hasColumn('smb_password')) {
			$receivers->addColumn('smb_password', Types::TEXT, ['notnull' => false]);
		}
		$inboxes = $schema->getTable('scandock_inboxes');
		if ($inboxes->hasColumn('smb_password')) {
			$inboxes->dropColumn('smb_password');
		}
		return $schema;
	}
}
