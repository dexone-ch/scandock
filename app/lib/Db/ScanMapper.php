<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @extends QBMapper<Scan> */
class ScanMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'scandock_scans', Scan::class);
	}

	public function findUpload(int $receiverId, string $uploadId): ?Scan {
		$qb = $this->db->getQueryBuilder();
		try {
			return $this->findEntity($qb->select('*')->from($this->getTableName())
				->where($qb->expr()->eq('receiver_id', $qb->createNamedParameter($receiverId)))
				->andWhere($qb->expr()->eq('upload_id', $qb->createNamedParameter($uploadId))));
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function deleteOlderThan(int $time): int {
		$qb = $this->db->getQueryBuilder();
		return $qb->delete($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($time)))
			->executeStatement();
	}

	/** @return Scan[] */
	public function latest(int $limit): array {
		$qb = $this->db->getQueryBuilder();
		return $this->findEntities($qb->select('*')->from($this->getTableName())
			->orderBy('id', 'DESC')->setMaxResults($limit));
	}
}
