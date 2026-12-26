<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Exception;

/** The code is one of MailboxService::ERRORS. */
class SignInException extends \RuntimeException {
	public function __construct(public readonly string $reason, string $message = '', ?\Throwable $previous = null) {
		parent::__construct($message ?: $reason, 0, $previous);
	}
}
