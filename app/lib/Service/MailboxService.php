<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\Db\Inbox;
use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Exception\MailSettingsException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ICrypto;

/** Settings and state of inboxes that are fed by a mailbox. The mails are fetched by MailFetcher or a receiver. */
class MailboxService {
	public const ERRORS = ['connect', 'tls', 'login', 'folder', 'server', 'signin', 'client'];

	public function __construct(
		private InboxMapper $mapper,
		private ICrypto $crypto,
		private ITimeFactory $time,
		private AdminNotifier $notifier,
		private MicrosoftService $microsoft,
	) {
	}

	/** @throws MailSettingsException */
	public function apply(Inbox $inbox, array $new): void {
		$old = $this->settings($inbox);
		$microsoft = ($new['auth'] ?? '') === 'microsoft';
		if ($microsoft) {
			[$new['host'], $new['port']] = $this->microsoft->server();
			$new['password'] = '';
		}
		$mail = [
			'auth' => $microsoft ? 'microsoft' : 'password',
			'host' => strtolower($this->text($new, 'host')),
			'port' => filter_var($new['port'] ?? 993, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]),
			'user' => $this->text($new, 'user'),
			'password' => (string)($new['password'] ?? ''),
			'folder' => $this->text($new, 'folder') ?: 'INBOX',
			'senders' => $this->senders($new['senders'] ?? []),
		];
		if (!$microsoft && $mail['password'] === '' && $old !== null && $old['host'] === $mail['host'] && $old['port'] === $mail['port'] && $old['user'] === $mail['user']) {
			// Only for the same account, so that nobody can send a stored password to another server
			$mail['password'] = $old['password'];
		}
		if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $mail['host']) || $mail['port'] === false || $mail['user'] === ''
			|| (!$microsoft && $mail['password'] === '') || preg_match('/[\x00-\x1f]/', $mail['password']) || $mail['senders'] === []) {
			throw new MailSettingsException('Mailbox settings are incomplete');
		}
		if ($mail === $old) {
			return;
		}
		if (!$microsoft || $old === null || $old['auth'] !== 'microsoft' || $old['user'] !== $mail['user']) {
			$inbox->setMailToken(null);
		}
		$inbox->setMailSettings($this->crypto->encrypt(json_encode($mail, JSON_THROW_ON_ERROR)));
		$inbox->setMailChecked(0);
		$inbox->setMailError(null);
		// Counts from now on until administrators are told about a mailbox that does not work
		$inbox->setMailOk($this->time->getTime());
	}

	/** Settings as the receiver needs them */
	public function export(int $receiverId): array {
		$all = [];
		foreach ($this->mapper->findAllForReceiver($receiverId) as $inbox) {
			$mail = $this->settings($inbox);
			if ($mail !== null) {
				// A new sign-in changes the settings, so the receiver tries again at once
				$all[] = ['id' => $inbox->getId(), ...$mail, 'since' => $this->microsoft->signedIn($inbox)];
			}
		}
		return $all;
	}

	/** For the admin page, without the password */
	public function describe(Inbox $inbox): ?array {
		$mail = $this->settings($inbox);
		if ($mail === null) {
			return null;
		}
		unset($mail['password']);
		return [...$mail, 'checked' => $inbox->getMailChecked(), 'error' => $inbox->getMailError(), 'signedIn' => $this->microsoft->signedIn($inbox) > 0];
	}

	/** @return string address of the sign-in page */
	public function startSignIn(int $id): string {
		$inbox = $this->mapper->find($id);
		$mail = $this->settings($inbox);
		if (($mail['auth'] ?? '') !== 'microsoft') {
			throw new MailSettingsException('Not a Microsoft mailbox');
		}
		return $this->microsoft->start($inbox, $mail['user']);
	}

	public function report(Inbox $inbox, string $error): void {
		$now = $this->time->getTime();
		$inbox->setMailChecked($now);
		if ($error !== '') {
			$inbox->setMailError(in_array($error, self::ERRORS, true) ? $error : 'server');
		} else {
			$inbox->setMailError(null);
			$inbox->setMailOk($now);
			if ($inbox->getMailNotified() === 1) {
				$inbox->setMailNotified(0);
				$this->notifier->mailboxBack($inbox->getId());
			}
		}
		$this->mapper->update($inbox);
	}

	public function settings(Inbox $inbox): ?array {
		$stored = $inbox->getMailSettings();
		// Mailboxes from version 0.3 have no kind of sign-in yet
		return $stored === null ? null : ['auth' => 'password', ...json_decode($this->crypto->decrypt($stored), true, 8, JSON_THROW_ON_ERROR)];
	}

	private function text(array $from, string $key): string {
		$value = $from[$key] ?? '';
		return is_string($value) ? trim(mb_substr((string)preg_replace('/[\x00-\x1f]/', '', $value), 0, 250)) : '';
	}

	/**
	 * Addresses, whole domains as "@example.org" or "*" for everyone
	 * @return list<string>
	 */
	private function senders(mixed $senders): array {
		$found = [];
		foreach (is_array($senders) ? $senders : [] as $sender) {
			$sender = is_string($sender) ? strtolower(trim($sender)) : '';
			if ($sender === '') {
				continue;
			}
			if ($sender !== '*' && !preg_match('/^[^\s@,;<>]*@[a-z0-9.-]+\.[a-z0-9-]+$/D', $sender)) {
				throw new MailSettingsException('Sender is not an address');
			}
			$found[] = $sender;
		}
		return array_values(array_unique($found));
	}
}
