<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

/** Builds safe file names and checks file types. */
class FileName {
	private const SIGNATURES = [
		'pdf' => ['%PDF-'],
		'jpg' => ["\xFF\xD8\xFF"],
		'png' => ["\x89PNG\r\n\x1A\n"],
		'tif' => ["II*\0", "MM\0*"],
		'docx' => ["PK\x03\x04"],
		'pptx' => ["PK\x03\x04"],
		'xlsx' => ["PK\x03\x04"],
		'xps' => ["PK\x03\x04"],
	];
	private const ALIASES = ['jpeg' => 'jpg', 'tiff' => 'tif'];

	/** @return ?string normalised extension, null if name and content do not match a supported type */
	public function detectExtension(string $originalName, string $head): ?string {
		$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
		$ext = self::ALIASES[$ext] ?? $ext;
		foreach (self::SIGNATURES[$ext] ?? [] as $signature) {
			if (str_starts_with($head, $signature)) {
				return $ext;
			}
		}
		return null;
	}

	public function build(string $pattern, string $inboxName, string $originalName, \DateTimeInterface $time, string $ext): string {
		$name = strtr($pattern, [
			'{date}' => $time->format('Y-m-d'),
			'{time}' => $time->format('H-i-s'),
			'{inbox}' => $inboxName,
			'{name}' => pathinfo($originalName, PATHINFO_FILENAME),
		]);
		return $this->sanitize($name) . '.' . $ext;
	}

	public function sanitize(string $name): string {
		$name = mb_scrub($name, 'UTF-8');
		$name = (string)preg_replace('/[\p{C}\\\\\/:*?"<>|]+/u', '_', $name);
		$name = trim(mb_strcut($name, 0, 200, 'UTF-8'), " .\t");
		if ($name === '' || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $name)) {
			$name = 'Scan_' . $name;
		}
		return rtrim($name, '_') === '' ? 'Scan' : $name;
	}

	/** Folder name that can be typed on every scanner: "Scanner Büro 1" becomes Buero-1 */
	public static function folder(string $name): string {
		$name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'à' => 'a']);
		$name = trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-');
		$name = (string)preg_replace('/^scan(ner)?(-|$)/i', '', $name);
		return rtrim(substr($name, 0, 20), '-') ?: 'Scans';
	}
}
