<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\BackgroundJob;

use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Db\ReceiverMapper;
use OCA\ScanDock\Db\ScanMapper;
use OCA\ScanDock\Service\AdminNotifier;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Reports silent receivers and broken mailboxes and shortens the log. */
class Maintenance extends TimedJob {
	private const OFFLINE_AFTER = 3600;
	private const KEEP_LOG = 90 * 86400;

	public function __construct(
		ITimeFactory $time,
		private ReceiverMapper $receivers,
		private ScanMapper $scans,
		private AdminNotifier $notifier,
		private InboxMapper $inboxes,
	) {
		parent::__construct($time);
		$this->setInterval(900);
	}

	protected function run($argument): void {
		$now = $this->time->getTime();
		foreach ($this->receivers->findAll() as $receiver) {
			if ($receiver->getLastSeen() > 0 && $receiver->getOfflineNotified() === 0
				&& $receiver->getLastSeen() < $now - self::OFFLINE_AFTER) {
				$receiver->setOfflineNotified(1);
				$this->receivers->update($receiver);
				$this->notifier->receiverOffline($receiver);
			}
		}
		foreach ($this->inboxes->findAll() as $inbox) {
			if ($inbox->getMailError() !== null && $inbox->getMailNotified() === 0 && $inbox->getMailOk() < $now - self::OFFLINE_AFTER) {
				$inbox->setMailNotified(1);
				$this->inboxes->update($inbox);
				$this->notifier->mailboxError($inbox);
			}
		}
		$this->scans->deleteOlderThan($now - self::KEEP_LOG);
	}
}
