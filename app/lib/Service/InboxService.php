<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\Db\Inbox;
use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Db\ReceiverMapper;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

class InboxService {
	public const DEFAULT_PATTERN = '{date}_{time}_{inbox}';
	/** Network folder and user name, the receiver uses the same */
	public const SMB_NAME = 'Scanner';

	public function __construct(
		private InboxMapper $mapper,
		private ReceiverMapper $receivers,
		private IRootFolder $root,
		private ReceiverService $receiverService,
		private MailboxService $mailboxes,
		private AdminNotifier $notifier,
	) {
	}

	public function create(int $receiverId, string $name, string $owner, string $path, string $pattern = self::DEFAULT_PATTERN, ?array $mail = null): Inbox {
		if ($receiverId !== Inbox::NO_RECEIVER) {
			$this->receivers->find($receiverId);
		} elseif ($mail === null) {
			throw new \InvalidArgumentException('A network folder needs a receiver');
		}
		$inbox = new Inbox();
		$this->describe($inbox, $name, $pattern);
		$this->target($inbox, $owner, $path);
		$inbox->setReceiverId($receiverId);
		if ($mail === null) {
			$inbox->setShare($this->uniqueFolder($receiverId, $inbox->getName()));
		} else {
			$this->mailboxes->apply($inbox, $mail);
			// Never a folder of the scanner, only unique
			$inbox->setShare('mail:' . bin2hex(random_bytes(8)));
		}
		return $this->mapper->insert($inbox);
	}

	/** The network folder stays the same, so the scanner needs no change. */
	public function update(int $id, string $name, string $pattern, ?string $owner = null, ?string $path = null, ?array $mail = null): Inbox {
		$inbox = $this->mapper->find($id);
		$this->describe($inbox, $name, $pattern);
		if ($owner !== null && $path !== null) {
			$this->target($inbox, $owner, $path);
		}
		if ($mail !== null && $inbox->getMailSettings() !== null) {
			$this->mailboxes->apply($inbox, $mail);
		}
		return $this->mapper->update($inbox);
	}

	public function delete(int $id): void {
		$this->mapper->delete($this->mapper->find($id));
		$this->notifier->mailboxBack($id);
	}

	/** Settings without the password, with the current path of the target */
	public function describeAll(): array {
		return array_map(function (Inbox $i): array {
			$path = null;
			try {
				$home = $this->root->getUserFolder($i->getOwner());
				$folder = $home->getFirstNodeById($i->getFolderId());
				if ($folder instanceof Folder && $folder->isCreatable()) {
					$path = $home->getRelativePath($folder->getPath());
				}
			} catch (\Exception) {
				// Owner or folder is gone, shown as a missing target
			}
			return [
				'id' => $i->getId(),
				'receiverId' => $i->getReceiverId(),
				'name' => $i->getName(),
				'folder' => $i->getMailSettings() === null ? self::SMB_NAME . '\\' . $i->getShare() : null,
				'mail' => $this->mailboxes->describe($i),
				'owner' => $i->getOwner(),
				'path' => $path,
				'pattern' => $i->getPattern(),
			];
		}, $this->mapper->findAll());
	}

	private function describe(Inbox $inbox, string $name, string $pattern): void {
		$name = mb_substr(trim($name), 0, 100);
		if ($name === '') {
			throw new \InvalidArgumentException('Name must not be empty');
		}
		$inbox->setName($name);
		$inbox->setPattern(mb_substr(trim($pattern), 0, 200) ?: self::DEFAULT_PATTERN);
	}

	private function target(Inbox $inbox, string $owner, string $path): void {
		$folder = $this->root->getUserFolder($owner)->get($path);
		if (!$folder instanceof Folder || !$folder->isCreatable()) {
			throw new \InvalidArgumentException('Target is not a writable folder');
		}
		$inbox->setOwner($owner);
		$inbox->setFolderId($folder->getId());
	}

	/** What has to be entered on the scanner */
	public function access(int $id): array {
		$inbox = $this->mapper->find($id);
		if ($inbox->getMailSettings() !== null) {
			throw new \InvalidArgumentException('A mailbox has no access for scanners');
		}
		return [
			'path' => self::SMB_NAME . '\\' . $inbox->getShare(),
			'user' => self::SMB_NAME,
			'password' => $this->receiverService->smbPassword($this->receivers->find($inbox->getReceiverId())),
		];
	}

	/** Settings as the receiver needs them */
	public function export(int $receiverId): array {
		$scanners = array_filter($this->mapper->findAllForReceiver($receiverId), static fn (Inbox $i): bool => $i->getMailSettings() === null);
		return array_map(static fn (Inbox $i): array => [
			'id' => $i->getId(),
			'folder' => $i->getShare(),
		], array_values($scanners));
	}

	private function uniqueFolder(int $receiverId, string $name): string {
		$used = array_map(static fn (Inbox $i): string => strtolower($i->getShare()), $this->mapper->findAllForReceiver($receiverId));
		$base = FileName::folder($name);
		$folder = $base;
		for ($n = 2; in_array(strtolower($folder), $used, true); $n++) {
			$folder = $base . '-' . $n;
		}
		return $folder;
	}
}
