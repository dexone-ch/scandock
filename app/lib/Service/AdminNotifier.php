<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\AppInfo\Application;
use OCA\ScanDock\Db\Inbox;
use OCA\ScanDock\Db\Receiver;
use OCA\ScanDock\Db\Scan;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

/** Tells all administrators about problems. */
class AdminNotifier {
	public const OFFLINE = 'receiver_offline';
	public const FAILED = 'scan_failed';
	public const MAILBOX = 'mailbox_error';

	public function __construct(
		private IManager $notifications,
		private IGroupManager $groups,
		private ITimeFactory $time,
	) {
	}

	public function receiverOffline(Receiver $receiver): void {
		$this->send(self::OFFLINE, $receiver->getId(), ['name' => $receiver->getName()]);
	}

	public function receiverBack(int $id): void {
		$this->notifications->markProcessed($this->build(self::OFFLINE, $id));
	}

	public function mailboxError(Inbox $inbox): void {
		$this->send(self::MAILBOX, $inbox->getId(), ['name' => $inbox->getName()]);
	}

	public function mailboxBack(int $id): void {
		$this->notifications->markProcessed($this->build(self::MAILBOX, $id));
	}

	public function scanFailed(Scan $scan): void {
		$this->send(self::FAILED, $scan->getId(), ['file' => $scan->getOriginalName(), 'reason' => $scan->getMessage()]);
	}

	public function scanDone(Scan $scan): void {
		$this->notifications->markProcessed($this->build(self::FAILED, $scan->getId()));
	}

	private function send(string $subject, int $id, array $params): void {
		$old = $this->build($subject, $id);
		$this->notifications->markProcessed($old);
		foreach ($this->groups->get('admin')?->getUsers() ?? [] as $admin) {
			$this->notifications->notify($this->build($subject, $id)
				->setSubject($subject, $params)
				->setUser($admin->getUID())
				->setDateTime($this->time->getDateTime()));
		}
	}

	private function build(string $type, int $id): INotification {
		return $this->notifications->createNotification()->setApp(Application::APP_ID)->setObject($type, (string)$id);
	}
}
