<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Db\Receiver;
use OCA\ScanDock\Db\Scan;
use OCA\ScanDock\Db\ScanMapper;
use OCA\ScanDock\Exception\ScanException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotEnoughSpaceException;
use OCP\IDateTimeZone;
use OCP\ITempManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

class ScanService {
	public const MAX_SIZE = 1024 * 1024 * 1024;

	public function __construct(
		private ScanMapper $scans,
		private InboxMapper $inboxes,
		private IRootFolder $root,
		private ILockingProvider $locking,
		private ITempManager $temp,
		private ITimeFactory $time,
		private IDateTimeZone $timeZone,
		private FileName $fileName,
		private AdminNotifier $notifier,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Stores an upload exactly once, no matter how often it is sent.
	 *
	 * @param resource $body
	 * @throws ScanException
	 */
	public function store(Receiver $receiver, int $inboxId, string $uploadId, string $originalName, string $sha256, int $scannedAt, $body): Scan {
		$known = $this->scans->findUpload($receiver->getId(), $uploadId);
		if ($known?->getStatus() === Scan::STORED) {
			return $this->same($known, $sha256);
		}
		try {
			$inbox = $this->inboxes->findForReceiver($inboxId, $receiver->getId());
		} catch (DoesNotExistException) {
			throw new ScanException('inbox_unknown', 'This inbox does not exist any more', 404, true);
		}

		[$tmp, $size] = $this->receive($body, $sha256);

		$lock = 'scandock/inbox/' . $inbox->getId();
		try {
			$this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new ScanException('busy', 'Another scan is being stored', 423, true);
		}
		$scan = null;
		try {
			// Look again, a parallel request may have finished in the meantime
			$scan = $this->scans->findUpload($receiver->getId(), $uploadId);
			if ($scan?->getStatus() === Scan::STORED) {
				return $this->same($scan, $sha256);
			}
			if ($scan === null) {
				$scan = new Scan();
				$scan->setReceiverId($receiver->getId());
				$scan->setInboxId($inbox->getId());
				$scan->setUploadId($uploadId);
				$scan->setOriginalName(mb_substr(mb_scrub($originalName, 'UTF-8'), 0, 255));
				$scan->setCreatedAt($this->time->getTime());
				$scan->setSha256($sha256);
				$scan->setSize($size);
				$scan->setStatus(Scan::STORING);
				$scan = $this->scans->insert($scan);
			} elseif ($scan->getSha256() !== $sha256) {
				throw new ScanException('id_reused', 'Upload ID was already used for another file', 409, false);
			}

			$ext = $this->fileName->detectExtension($originalName, (string)file_get_contents($tmp, false, null, 0, 16));
			if ($ext === null) {
				throw new ScanException('type', 'File type is not supported', 422, false);
			}
			$folder = $this->root->getUserFolder($inbox->getOwner())->getFirstNodeById($inbox->getFolderId());
			if (!$folder instanceof Folder || !$folder->isCreatable()) {
				throw new ScanException('folder', 'Target folder is missing or not writable', 409, true);
			}

			$file = $this->recover($scan, $folder);
			if ($file === null) {
				// Remember the name before writing. After a crash, recover() finds the file by it.
				$when = $this->time->getDateTime('@' . $scannedAt)->setTimezone($this->timeZone->getTimeZone($scannedAt, $inbox->getOwner()));
				$name = $folder->getNonExistingName($this->fileName->build($inbox->getPattern(), $inbox->getName(), $originalName, $when, $ext));
				$scan->setStoredName($name);
				$scan->setStatus(Scan::STORING);
				$this->scans->update($scan);

				$in = fopen($tmp, 'rb');
				$file = $folder->newFile($name, $in);
				if (is_resource($in)) {
					fclose($in);
				}
				if ((int)$file->getSize() !== $size) {
					$file->delete();
					throw new ScanException('write', 'File was not written completely', 500, true);
				}
			}
			$scan->setFileId($file->getId());
			$scan->setStatus(Scan::STORED);
			$hadFailed = $scan->getMessage() !== null;
			$scan->setMessage(null);
			$scan = $this->scans->update($scan);
			if ($hadFailed) {
				$this->notifier->scanDone($scan);
			}
			return $scan;
		} catch (ScanException $e) {
			$this->fail($scan, $e->getMessage());
			throw $e;
		} catch (NotEnoughSpaceException) {
			$this->fail($scan, 'Not enough space');
			throw new ScanException('space', 'Not enough space', 507, true);
		} catch (\Throwable $e) {
			$this->logger->error('Could not store scan', ['app' => 'scandock', 'exception' => $e]);
			$this->fail($scan, 'Internal error, see Nextcloud log');
			throw new ScanException('internal', 'Internal error', 500, true);
		} finally {
			$this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** File left behind by an attempt that stopped after writing */
	private function recover(Scan $scan, Folder $folder): ?File {
		$name = $scan->getStoredName();
		if ($name === null || !$folder->nodeExists($name)) {
			return null;
		}
		$node = $folder->get($name);
		if ($node instanceof File && (int)$node->getSize() === $scan->getSize() && $node->hash('sha256') === $scan->getSha256()) {
			return $node;
		}
		return null;
	}

	private function same(Scan $scan, string $sha256): Scan {
		if ($scan->getSha256() !== $sha256) {
			throw new ScanException('id_reused', 'Upload ID was already used for another file', 409, false);
		}
		return $scan;
	}

	/**
	 * @param resource $body
	 * @return array{0: string, 1: int} temporary file and size
	 */
	private function receive($body, string $sha256): array {
		$tmp = $this->temp->getTemporaryFile('.scan');
		$out = $tmp === false ? false : fopen($tmp, 'wb');
		if ($tmp === false || $out === false) {
			throw new ScanException('temp', 'No temporary space', 507, true);
		}
		$hash = hash_init('sha256');
		$size = 0;
		while (!feof($body)) {
			$chunk = fread($body, 1024 * 1024);
			if ($chunk === false) {
				break;
			}
			$size += strlen($chunk);
			if ($size > self::MAX_SIZE) {
				fclose($out);
				throw new ScanException('size', 'File is too large', 413, false);
			}
			hash_update($hash, $chunk);
			if (fwrite($out, $chunk) !== strlen($chunk)) {
				fclose($out);
				throw new ScanException('temp', 'No temporary space', 507, true);
			}
		}
		fclose($out);
		if ($size === 0 || !hash_equals($sha256, hash_final($hash))) {
			throw new ScanException('checksum', 'Upload is incomplete', 400, true);
		}
		return [$tmp, $size];
	}

	private function fail(?Scan $scan, string $message): void {
		if ($scan?->getId() === null || $scan->getStatus() === Scan::STORED) {
			return;
		}
		try {
			// The receiver tries again and again, notify only about news
			$news = $scan->getMessage() !== $message;
			$scan->setStatus(Scan::FAILED);
			$scan->setMessage($message);
			$this->scans->update($scan);
			if ($news) {
				$this->notifier->scanFailed($scan);
			}
		} catch (\Throwable $e) {
			$this->logger->error('Could not record failed scan', ['app' => 'scandock', 'exception' => $e]);
		}
	}
}
