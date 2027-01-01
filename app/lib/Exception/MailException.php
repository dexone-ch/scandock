<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Exception;

/** A mailbox could not be read. The code is one of MailboxService::ERRORS. */
class MailException extends \RuntimeException {
	public function __construct(public readonly string $reason, string $detail = '') {
		parent::__construct($reason . ': ' . $detail);
	}
}
