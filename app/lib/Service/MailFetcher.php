<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\AppInfo\Application;
use OCA\ScanDock\Db\Inbox;
use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Exception\MailException;
use OCA\ScanDock\Exception\ScanException;
use OCA\ScanDock\Exception\SignInException;
use OCA\ScanDock\Mail\Attachments;
use OCA\ScanDock\Mail\Imap;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICertificateManager;
use OCP\ITempManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Takes PDFs and pictures out of new mails, for mailboxes without a receiver.
 * The mailbox itself is only read, never changed.
 */
class MailFetcher {
	private const MAX_MAIL = 100 * 1024 * 1024;
	/** After a wrong password, so that the provider does not lock the account */
	private const LOGIN_PAUSE = 900;
	/** The rest follows with the next run */
	private const MAX_DURATION = 600;
	/** Mails whose attachments cannot be stored are tried again for this time */
	private const KEEP_TRYING = 7 * 86400;
	/** Reasons that affect every other mail as well */
	private const STOP = ['folder', 'space', 'temp', 'inbox_unknown'];

	public function __construct(
		private InboxMapper $mapper,
		private MailboxService $mailboxes,
		private MicrosoftService $microsoft,
		private ScanService $scans,
		private ICertificateManager $certificates,
		private ITempManager $temp,
		private ILockingProvider $locking,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	public function fetchAll(): void {
		foreach ($this->mapper->findAllForReceiver(Inbox::NO_RECEIVER) as $inbox) {
			if ($inbox->getMailError() !== 'login' || $inbox->getMailChecked() < $this->time->getTime() - self::LOGIN_PAUSE) {
				$this->fetch($inbox->getId());
			}
		}
	}

	/** Reads one mailbox and remembers whether it worked */
	public function fetch(int $id): void {
		$lock = 'scandock/mail/' . $id;
		try {
			$this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return;
		}
		try {
			$inbox = $this->mapper->findForReceiver($id, Inbox::NO_RECEIVER);
			$settings = $inbox->getMailSettings();
			$error = $this->read($inbox);
			// Read again, the settings may have been changed in the meantime
			$inbox = $this->mapper->find($id);
			if ($inbox->getMailSettings() === $settings) {
				$this->mailboxes->report($inbox, $error);
			}
		} catch (DoesNotExistException) {
			// Removed in the meantime
		} finally {
			$this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @return string one of MailboxService::ERRORS, empty if it worked */
	private function read(Inbox $inbox): string {
		$imap = null;
		try {
			$mail = $this->mailboxes->settings($inbox) ?? throw new \LogicException('Not a mailbox');
			$token = $mail['auth'] === 'microsoft' ? $this->microsoft->accessToken($inbox) : null;
			$imap = new Imap($mail['host'], $mail['port'], $this->certificates->getAbsoluteBundlePath());
			if ($token === null) {
				$imap->login($mail['user'], $mail['password']);
			} else {
				$imap->loginWithToken($mail['user'], $token);
			}
			$this->newMails($inbox, $mail, $imap);
			return '';
		} catch (MailException|SignInException $e) {
			$this->logger->warning('Mailbox ' . $inbox->getId() . ': ' . $e->getMessage(), ['app' => Application::APP_ID]);
			return $e->reason;
		} catch (\Throwable $e) {
			$this->logger->error('Mailbox ' . $inbox->getId() . ' could not be read', ['app' => Application::APP_ID, 'exception' => $e]);
			return 'server';
		} finally {
			$imap?->close();
		}
	}

	private function newMails(Inbox $inbox, #[\SensitiveParameter] array $mail, Imap $imap): void {
		$folder = $imap->open($mail['folder']);
		$account = substr(hash('sha256', json_encode([$mail['host'], $mail['user'], $mail['folder']], JSON_THROW_ON_ERROR)), 0, 16);
		// "uid" is the last mail that was looked at, so it does not depend on read or unread
		$state = json_decode($inbox->getMailState() ?? '', true);
		if (!is_array($state) || $state['account'] !== $account || $state['validity'] !== $folder['validity']) {
			// Start with the next mail, nobody wants years of old ones in the folder
			$last = $folder['next'] > 0 ? $folder['next'] - 1 : max([0, ...$imap->search('ALL')]);
			$this->mapper->saveMailState($inbox->getId(), ['account' => $account, 'validity' => $folder['validity'], 'uid' => $last, 'open' => []]);
			return;
		}
		$now = $this->time->getTime();
		$until = $now + self::MAX_DURATION;
		// n:* always contains the newest mail, even if it is older than n
		$new = array_filter($imap->search('UID ' . ($state['uid'] + 1) . ':*'), static fn (int $uid): bool => $uid > $state['uid']);
		foreach ([...array_keys($state['open']), ...$new] as $uid) {
			if ($this->time->getTime() > $until) {
				return;
			}
			$since = $state['open'][$uid] ?? $now;
			try {
				$result = $this->take($inbox, $mail, $imap, $uid, "$account/{$folder['validity']}/$uid");
			} catch (MailException $e) {
				throw $e;
			} catch (\Throwable $e) {
				// One broken mail must not hold up all others
				$this->logger->error("Mail $uid in mailbox {$inbox->getId()} could not be read", ['app' => Application::APP_ID, 'exception' => $e]);
				$result = 'again';
			}
			if ($result === 'stop') {
				return;
			}
			unset($state['open'][$uid]);
			if ($result === 'again' && $since > $now - self::KEEP_TRYING) {
				$state['open'][$uid] = $since;
			}
			$state['uid'] = max($state['uid'], $uid);
			$this->mapper->saveMailState($inbox->getId(), $state);
		}
	}

	/** @return string "done", "again" for this mail later, or "stop" if no other mail would work either */
	private function take(Inbox $inbox, #[\SensitiveParameter] array $mail, Imap $imap, int $uid, string $key): string {
		$about = 'Mail ' . $uid . ' in mailbox ' . $inbox->getId();
		$head = $imap->head($uid);
		if ($head === null) {
			return 'done';
		}
		if (!self::allowed(Attachments::sender($head['from']), $mail['senders'])) {
			$this->logger->info($about . ' skipped, sender is not allowed', ['app' => Application::APP_ID]);
			return 'done';
		}
		if ($head['size'] > self::MAX_MAIL) {
			$this->logger->warning($about . ' skipped, it is too large', ['app' => Application::APP_ID]);
			return 'done';
		}
		$file = $this->file();
		if (!$imap->fetch($uid, $file, self::MAX_MAIL * 2)) {
			return 'done';
		}
		rewind($file);
		$result = 'done';
		foreach (Attachments::read($file, $this->file(...)) as $found) {
			try {
				// Always the same ID for the same attachment, so it is stored only once
				$this->scans->store(Inbox::NO_RECEIVER, $inbox->getId(), self::uploadId($inbox->getId() . "/$key/" . $found['index']),
					$found['name'], $found['sha256'], $head['time'] ?? $this->time->getTime(), $found['body']);
			} catch (ScanException $e) {
				if (in_array($e->reason, self::STOP, true)) {
					return 'stop';
				}
				$result = $e->retry ? 'again' : $result;
			} finally {
				fclose($found['body']);
			}
		}
		return $result;
	}

	/** @param list<string> $senders addresses, "@example.org" or "*" */
	public static function allowed(string $sender, array $senders): bool {
		$sender = strtolower($sender);
		foreach ($senders as $s) {
			if ($s === '*' || ($sender !== '' && ($s === $sender || (str_starts_with($s, '@') && str_ends_with($sender, $s))))) {
				return true;
			}
		}
		return false;
	}

	/** Looks like a UUID and depends only on the text */
	private static function uploadId(string $text): string {
		return implode('-', sscanf(substr(hash('sha256', 'scandock/' . $text), 0, 32), '%8s%4s%4s%4s%12s'));
	}

	/** @return resource temporary file that disappears by itself */
	private function file() {
		$name = $this->temp->getTemporaryFile('.mail');
		$file = $name === false ? false : fopen($name, 'w+b');
		if ($file === false) {
			throw new \RuntimeException('No temporary space');
		}
		@unlink($name);
		return $file;
	}
}
