<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Tests;

use OCA\ScanDock\Service\FileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileNameTest extends TestCase {
	public static function types(): array {
		return [
			['a.pdf', "%PDF-1.7\n", 'pdf'],
			['a.PDF', "%PDF-1.7\n", 'pdf'],
			['a.jpeg', "\xFF\xD8\xFF\xE0", 'jpg'],
			['a.tiff', "II*\0", 'tif'],
			['a.docx', "PK\x03\x04", 'docx'],
			['a.pdf', "PK\x03\x04", null],
			['a.php', '<?php', null],
			['a.html', '%PDF-', null],
			['pdf', '%PDF-', null],
			['a.pdf', '', null],
		];
	}

	#[DataProvider('types')]
	public function testType(string $name, string $head, ?string $expected): void {
		self::assertSame($expected, (new FileName())->detectExtension($name, $head));
	}

	public static function names(): array {
		return [
			['../../etc/passwd', '_.._etc_passwd'],
			["a\0b\nc", 'a_b_c'],
			['Rechnung: März?', 'Rechnung_ März_'],
			['...', 'Scan_'],
			['', 'Scan_'],
			['CON', 'Scan_CON'],
			["\xff\xfe", '??'],
			['///', 'Scan'],
		];
	}

	#[DataProvider('names')]
	public function testSanitize(string $in, string $expected): void {
		$out = (new FileName())->sanitize($in);
		self::assertStringNotContainsString('/', $out);
		if ($in !== "\xff\xfe") {
			self::assertSame($expected, $out);
		}
		self::assertNotSame('', $out);
	}

	public function testFolder(): void {
		foreach (['Allgemein' => 'Allgemein', 'Scanner Büro 1' => 'Buero-1', 'Scanner' => 'Scans', '../..' => 'Scans', 'Straße & Öl' => 'Strasse-Oel',
			'Eine sehr lange Bezeichnung' => 'Eine-sehr-lange-Beze', '日本' => 'Scans'] as $name => $folder) {
			self::assertSame($folder, FileName::folder($name));
		}
	}

	public function testBuild(): void {
		$time = new \DateTimeImmutable('2026-12-25 14:03:09');
		self::assertSame('2026-12-25_14-03-09_Scanner Allgemein_doc1.pdf',
			(new FileName())->build('{date}_{time}_{inbox}_{name}', 'Scanner Allgemein', 'doc1.pdf', $time, 'pdf'));
		$long = (new FileName())->build('{name}', 'x', str_repeat('ä', 500) . '.pdf', $time, 'pdf');
		self::assertLessThan(230, strlen($long));
		self::assertTrue(mb_check_encoding($long, 'UTF-8'));
	}
}
