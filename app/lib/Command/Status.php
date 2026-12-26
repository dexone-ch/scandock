<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Command;

use OCA\ScanDock\Db\ReceiverMapper;
use OCA\ScanDock\Db\ScanMapper;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Status extends Command {
	public function __construct(private ReceiverMapper $receivers, private ScanMapper $scans) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('scandock:status')->setDescription('Show receivers and the latest scans');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$table = new Table($output);
		$table->setHeaders(['Receiver', 'Name', 'Last seen', 'Version']);
		foreach ($this->receivers->findAll() as $r) {
			$table->addRow([$r->getId(), $r->getName(), $r->getLastSeen() ? date('c', $r->getLastSeen()) : 'never', $r->getVersion()]);
		}
		$table->render();
		$table = new Table($output);
		$table->setHeaders(['Time', 'Inbox', 'Stored as', 'Status', 'Message']);
		foreach ($this->scans->latest(20) as $s) {
			$table->addRow([date('c', $s->getCreatedAt()), $s->getInboxId(), $s->getStoredName(), $s->getStatus(), $s->getMessage()]);
		}
		$table->render();
		return 0;
	}
}
