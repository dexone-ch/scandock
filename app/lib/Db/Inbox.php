<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getReceiverId()
 * @method void setReceiverId(int $v)
 * @method string getName()
 * @method void setName(string $v)
 * @method string getShare()
 * @method void setShare(string $v)
 * @method string getOwner()
 * @method void setOwner(string $v)
 * @method int getFolderId()
 * @method void setFolderId(int $v)
 * @method string getPattern()
 * @method void setPattern(string $v)
 * @method ?string getMailSettings()
 * @method void setMailSettings(?string $v)
 * @method ?string getMailToken()
 * @method void setMailToken(?string $v)
 * @method int getMailChecked()
 * @method void setMailChecked(int $v)
 * @method int getMailOk()
 * @method void setMailOk(int $v)
 * @method ?string getMailError()
 * @method void setMailError(?string $v)
 * @method int getMailNotified()
 * @method void setMailNotified(int $v)
 * @method ?string getMailState()
 * @method void setMailState(?string $v)
 */
class Inbox extends Entity {
	/** Instead of a receiver, for mailboxes that Nextcloud reads itself */
	public const NO_RECEIVER = 0;

	/** Null at first, otherwise setting NO_RECEIVER would not count as a change */
	protected ?int $receiverId = null;
	protected string $name = '';
	/** Folder below the network folder "Scanner" */
	protected string $share = '';
	protected string $owner = '';
	protected int $folderId = 0;
	protected string $pattern = '';
	/** Encrypted, null for a scanner inbox */
	protected ?string $mailSettings = null;
	/** Encrypted tokens from Microsoft */
	protected ?string $mailToken = null;
	protected int $mailChecked = 0;
	protected int $mailOk = 0;
	protected ?string $mailError = null;
	protected int $mailNotified = 0;
	/** Which mails are done, only for NO_RECEIVER */
	protected ?string $mailState = null;

	public function __construct() {
		$this->addType('receiverId', 'integer');
		$this->addType('folderId', 'integer');
		$this->addType('mailChecked', 'integer');
		$this->addType('mailOk', 'integer');
		$this->addType('mailNotified', 'integer');
	}
}
