<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Exception;

/**
 * A scan could not be stored. $retry tells the receiver whether trying
 * the same file again later can succeed.
 */
class ScanException extends \Exception {
	public function __construct(
		public readonly string $reason,
		string $message,
		public readonly int $httpStatus,
		public readonly bool $retry,
	) {
		parent::__construct($message);
	}
}
