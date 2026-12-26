<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getName()
 * @method void setName(string $v)
 * @method ?string getTokenHash()
 * @method void setTokenHash(?string $v)
 * @method ?string getPairingHash()
 * @method void setPairingHash(?string $v)
 * @method int getPairingExpires()
 * @method void setPairingExpires(int $v)
 * @method int getLastSeen()
 * @method void setLastSeen(int $v)
 * @method int getOfflineNotified()
 * @method void setOfflineNotified(int $v)
 * @method ?string getVersion()
 * @method void setVersion(?string $v)
 * @method ?string getSmbPassword()
 * @method void setSmbPassword(?string $v)
 */
class Receiver extends Entity {
	protected string $name = '';
	protected ?string $tokenHash = null;
	protected ?string $pairingHash = null;
	protected int $pairingExpires = 0;
	protected int $lastSeen = 0;
	protected int $offlineNotified = 0;
	protected ?string $version = null;
	protected ?string $smbPassword = null;

	public function __construct() {
		$this->addType('pairingExpires', 'integer');
		$this->addType('lastSeen', 'integer');
		$this->addType('offlineNotified', 'integer');
	}
}
