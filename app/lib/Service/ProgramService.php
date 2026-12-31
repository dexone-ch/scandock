<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\AppInfo\Application;
use OCP\App\IAppManager;

/** Program of the receiver that comes with the app. Receivers check its signature and update themselves. */
class ProgramService {
	public function __construct(
		private IAppManager $apps,
	) {
	}

	/** App and receiver always have the same version */
	public function version(): string {
		return $this->apps->getAppVersion(Application::APP_ID);
	}

	/** Only signed packages have a program that receivers accept */
	public function available(): bool {
		return is_file($this->path('zip')) && is_file($this->path('sig'));
	}

	/** @return ?array{program: string, signature: string} */
	public function export(): ?array {
		if (!$this->available()) {
			return null;
		}
		$program = file_get_contents($this->path('zip'));
		$signature = file_get_contents($this->path('sig'));
		return $program === false || $signature === false ? null : [
			'program' => base64_encode($program),
			'signature' => base64_encode($signature),
		];
	}

	private function path(string $type): string {
		return dirname(__DIR__, 2) . '/receiver/receiver.' . $type;
	}
}
