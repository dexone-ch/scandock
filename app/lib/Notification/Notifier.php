<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Notification;

use OCA\ScanDock\AppInfo\Application;
use OCA\ScanDock\Service\AdminNotifier;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
	public function __construct(private IFactory $l10n, private IURLGenerator $url) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return 'ScanDock';
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10n->get(Application::APP_ID, $languageCode);
		$p = $notification->getSubjectParameters();
		switch ($notification->getSubject()) {
			case AdminNotifier::OFFLINE:
				$notification->setParsedSubject($l->t('Scan receiver "%s" is not responding', [$p['name']]));
				$notification->setParsedMessage($l->t('New scans are kept on the receiver until it is connected again.'));
				break;
			case AdminNotifier::FAILED:
				$notification->setParsedSubject($l->t('Scan "%s" could not be stored', [$p['file']]));
				$notification->setParsedMessage($l->t((string)$p['reason']));
				break;
			case AdminNotifier::MAILBOX:
				$notification->setParsedSubject($l->t('Mailbox for "%s" does not work', [$p['name']]));
				$notification->setParsedMessage($l->t('No attachments are fetched at the moment. The reason is shown in the ScanDock settings.'));
				break;
			default:
				throw new UnknownNotificationException();
		}
		return $notification
			->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')))
			->setLink($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]));
	}
}
