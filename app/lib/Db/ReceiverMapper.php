<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @extends QBMapper<Receiver> */
class ReceiverMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'scandock_receivers', Receiver::class);
	}

	/** @throws DoesNotExistException */
	public function find(int $id): Receiver {
		return $this->findBy('id', $id);
	}

	/** @throws DoesNotExistException */
	public function findByTokenHash(string $hash): Receiver {
		return $this->findBy('token_hash', $hash);
	}

	/** @throws DoesNotExistException */
	public function findByPairingHash(string $hash): Receiver {
		return $this->findBy('pairing_hash', $hash);
	}

	/** @return Receiver[] */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		return $this->findEntities($qb->select('*')->from($this->getTableName())->orderBy('id'));
	}

	/**
	 * Redeems a pairing code. Only one of several parallel requests can win.
	 */
	public function redeem(int $id, string $pairingHash, string $tokenHash): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('token_hash', $qb->createNamedParameter($tokenHash))
			->set('pairing_hash', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('pairing_hash', $qb->createNamedParameter($pairingHash)));
		return $qb->executeStatement() === 1;
	}

	private function findBy(string $column, int|string $value): Receiver {
		$qb = $this->db->getQueryBuilder();
		return $this->findEntity($qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value))));
	}
}
