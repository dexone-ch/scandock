<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getReceiverId()
 * @method void setReceiverId(int $v)
 * @method int getInboxId()
 * @method void setInboxId(int $v)
 * @method string getUploadId()
 * @method void setUploadId(string $v)
 * @method string getSha256()
 * @method void setSha256(string $v)
 * @method int getSize()
 * @method void setSize(int $v)
 * @method string getOriginalName()
 * @method void setOriginalName(string $v)
 * @method ?string getStoredName()
 * @method void setStoredName(?string $v)
 * @method ?int getFileId()
 * @method void setFileId(?int $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?string getMessage()
 * @method void setMessage(?string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 */
class Scan extends Entity {
	/** Name is reserved, file may or may not be written yet */
	public const STORING = 'storing';
	public const STORED = 'stored';
	public const FAILED = 'failed';

	/** Null at first, otherwise setting 0 would not count as a change */
	protected ?int $receiverId = null;
	protected int $inboxId = 0;
	protected string $uploadId = '';
	protected string $sha256 = '';
	protected int $size = 0;
	protected string $originalName = '';
	protected ?string $storedName = null;
	protected ?int $fileId = null;
	// No default: Entity does not insert values that equal the default
	protected string $status = '';
	protected ?string $message = null;
	protected int $createdAt = 0;

	public function __construct() {
		foreach (['receiverId', 'inboxId', 'size', 'fileId', 'createdAt'] as $f) {
			$this->addType($f, 'integer');
		}
	}
}
