<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Command;

use OCA\ScanDock\Service\ReceiverService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ReceiverAdd extends Command {
	public function __construct(private ReceiverService $receivers) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('scandock:receiver:add')
			->setDescription('Add a receiver and show its pairing code')
			->addArgument('name', InputArgument::REQUIRED, 'Name, for example the location');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		[$receiver, $code] = $this->receivers->create((string)$input->getArgument('name'));
		$output->writeln('Receiver: ' . $receiver->getId());
		$output->writeln('Pairing code: ' . $code);
		$output->writeln('Valid for ' . intdiv(ReceiverService::PAIRING_TTL, 60) . ' minutes');
		return 0;
	}
}
