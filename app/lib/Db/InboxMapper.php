<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @extends QBMapper<Inbox> */
class InboxMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'scandock_inboxes', Inbox::class);
	}

	/** @throws DoesNotExistException */
	public function findForReceiver(int $id, int $receiverId): Inbox {
		$qb = $this->db->getQueryBuilder();
		return $this->findEntity($qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('receiver_id', $qb->createNamedParameter($receiverId))));
	}

	/** @throws DoesNotExistException */
	public function find(int $id): Inbox {
		$qb = $this->db->getQueryBuilder();
		return $this->findEntity($qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id))));
	}

	/** Only this column, the settings may be changed at the same time */
	public function saveMailState(int $id, array $state): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('mail_state', $qb->createNamedParameter(json_encode($state, JSON_THROW_ON_ERROR)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->executeStatement();
	}

	/** @return Inbox[] */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		return $this->findEntities($qb->select('*')->from($this->getTableName())->orderBy('id'));
	}

	/** @return Inbox[] */
	public function findAllForReceiver(int $receiverId): array {
		$qb = $this->db->getQueryBuilder();
		return $this->findEntities($qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('receiver_id', $qb->createNamedParameter($receiverId)))
			->orderBy('id'));
	}
}
