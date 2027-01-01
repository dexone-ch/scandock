<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\BackgroundJob;

use OCA\ScanDock\Service\MailFetcher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Takes attachments out of the mailboxes that need no receiver. */
class FetchMail extends TimedJob {
	public function __construct(ITimeFactory $time, private MailFetcher $fetcher) {
		parent::__construct($time);
		// Less than the usual five minutes between two runs, so that none is left out
		$this->setInterval(120);
		$this->setAllowParallelRuns(false);
	}

	protected function run($argument): void {
		$this->fetcher->fetchAll();
	}
}
