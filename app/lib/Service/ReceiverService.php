<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Db\Receiver;
use OCA\ScanDock\Db\ReceiverMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;

class ReceiverService {
	public const PAIRING_TTL = 900;
	/** No 0/O or 1/I/L, codes are typed by hand */
	private const CODE_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	public function __construct(
		private ReceiverMapper $mapper,
		private ISecureRandom $random,
		private ITimeFactory $time,
		private InboxMapper $inboxes,
		private AdminNotifier $notifier,
		private IDBConnection $db,
		private ICrypto $crypto,
	) {
	}

	/** @return array{0: Receiver, 1: string} receiver and pairing code */
	public function create(string $name): array {
		$name = mb_substr(trim($name), 0, 100);
		if ($name === '') {
			throw new \InvalidArgumentException('Name must not be empty');
		}
		$receiver = new Receiver();
		$receiver->setName($name);
		$code = $this->newCode($receiver);
		return [$this->mapper->insert($receiver), $code];
	}

	/** New code for a replaced device. The old connection works until the code is used. */
	public function renewPairing(int $id): string {
		$receiver = $this->mapper->find($id);
		$code = $this->newCode($receiver);
		$this->mapper->update($receiver);
		return $code;
	}

	/** Password of the network folder, the same for all inboxes of a receiver */
	public function smbPassword(Receiver $receiver): string {
		$stored = $receiver->getSmbPassword();
		return $stored === null ? $this->renewSmbPassword($receiver) : $this->crypto->decrypt($stored);
	}

	public function renewSmbPassword(Receiver $receiver): string {
		// Typed on the scanner's keypad, so no look-alike characters
		$password = $this->random->generate(16, 'abcdefghjkmnpqrstuvwxyz23456789');
		$receiver->setSmbPassword($this->crypto->encrypt($password));
		$this->mapper->update($receiver);
		return $password;
	}

	/** Blocks the receiver and removes its inboxes. Stored files stay. */
	public function delete(int $id): void {
		$receiver = $this->mapper->find($id);
		$this->db->beginTransaction();
		try {
			foreach ($this->inboxes->findAllForReceiver($id) as $inbox) {
				$this->inboxes->delete($inbox);
				$this->notifier->mailboxBack($inbox->getId());
			}
			$this->mapper->delete($receiver);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->notifier->receiverBack($id);
	}

	private function newCode(Receiver $receiver): string {
		$code = $this->random->generate(12, self::CODE_CHARS);
		$receiver->setPairingHash($this->hash($code));
		$receiver->setPairingExpires($this->time->getTime() + self::PAIRING_TTL);
		return implode('-', str_split($code, 4));
	}

	/** @return ?string token, null if the code is wrong, used or expired */
	public function pair(string $code): ?string {
		$hash = $this->hash(strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $code)));
		try {
			$receiver = $this->mapper->findByPairingHash($hash);
		} catch (DoesNotExistException) {
			return null;
		}
		if ($receiver->getPairingExpires() < $this->time->getTime()) {
			return null;
		}
		$token = $this->random->generate(64, ISecureRandom::CHAR_ALPHANUMERIC);
		return $this->mapper->redeem($receiver->getId(), $hash, $this->hash($token)) ? $token : null;
	}

	public function authenticate(string $token): ?Receiver {
		if ($token === '') {
			return null;
		}
		try {
			return $this->mapper->findByTokenHash($this->hash($token));
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function seen(Receiver $receiver, string $version): void {
		$receiver->setLastSeen($this->time->getTime());
		if ($receiver->getOfflineNotified() === 1) {
			$receiver->setOfflineNotified(0);
			$this->notifier->receiverBack($receiver->getId());
		}
		$receiver->setVersion(substr((string)preg_replace('/[^\w.+-]/', '', $version), 0, 32));
		$this->mapper->update($receiver);
	}

	private function hash(string $secret): string {
		return hash('sha256', $secret);
	}
}
