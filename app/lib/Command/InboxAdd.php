<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Command;

use OCA\ScanDock\Service\InboxService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\NotFoundException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class InboxAdd extends Command {
	public function __construct(private InboxService $inboxes) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('scandock:inbox:add')
			->setDescription('Add an inbox and show the access for the scanner')
			->addArgument('receiver', InputArgument::REQUIRED, 'Receiver ID')
			->addArgument('name', InputArgument::REQUIRED, 'Name of the inbox')
			->addArgument('owner', InputArgument::REQUIRED, 'User who owns the target folder')
			->addArgument('path', InputArgument::REQUIRED, 'Target folder, relative to the files of the owner')
			->addOption('pattern', null, InputOption::VALUE_REQUIRED, 'File name: {date} {time} {inbox} {name}', InboxService::DEFAULT_PATTERN);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$inbox = $this->inboxes->create(
				(int)$input->getArgument('receiver'),
				(string)$input->getArgument('name'),
				(string)$input->getArgument('owner'),
				(string)$input->getArgument('path'),
				(string)$input->getOption('pattern'),
			);
		} catch (DoesNotExistException) {
			$output->writeln('<error>Receiver not found</error>');
			return 1;
		} catch (NotFoundException|\InvalidArgumentException $e) {
			$output->writeln('<error>Target folder cannot be used: ' . $e->getMessage() . '</error>');
			return 1;
		}
		$output->writeln('Inbox: ' . $inbox->getId());
		$access = $this->inboxes->access($inbox->getId());
		$output->writeln('Folder path: ' . $access['path']);
		$output->writeln('User: ' . $access['user']);
		$output->writeln('Password: ' . $access['password']);
		return 0;
	}
}
