<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Tests;

use OCA\ScanDock\Mail\Attachments;
use OCA\ScanDock\Mail\Imap;
use OCA\ScanDock\Service\MailFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MailTest extends TestCase {
	private const PDF = "%PDF-1.4\r\n\0mail\xff\n%%EOF\n";
	private const PNG = "\x89PNG\r\n\x1a\nxxxx";

	/** @return array<string, string> name and content */
	private static function read(string $mail): array {
		$in = fopen('php://memory', 'w+b');
		fwrite($in, $mail);
		rewind($in);
		$files = [];
		foreach (Attachments::read($in, static fn () => tmpfile()) as $f) {
			$content = stream_get_contents($f['body']);
			self::assertSame([strlen($content), hash('sha256', $content)], [$f['size'], $f['sha256']]);
			$files[$f['name']] = $content;
		}
		return $files;
	}

	private static function part(string $headers, string $content, string $encoding = 'base64'): string {
		$content = match ($encoding) {
			'base64' => chunk_split(base64_encode($content)),
			'quoted-printable' => quoted_printable_encode($content) . "\r\n",
			default => $content . "\r\n",
		};
		return "--b1\r\n$headers\r\nContent-Transfer-Encoding: $encoding\r\n\r\n$content";
	}

	private static function mail(string ...$parts): string {
		return "From: a@b.ch\r\nContent-Type: multipart/mixed;\r\n boundary=\"b1\"\r\n\r\npreamble\r\n" . implode('', $parts) . "--b1--\r\nepilogue %PDF-\r\n";
	}

	public function testEncodings(): void {
		foreach (['base64', 'quoted-printable', 'binary'] as $encoding) {
			$mail = self::mail(self::part('Content-Type: text/plain', 'Hallo', '7bit'), self::part('Content-Type: application/pdf; name=a.pdf', self::PDF, $encoding));
			self::assertSame(['a.pdf' => self::PDF], self::read($mail), $encoding);
			self::assertSame(['a.pdf' => self::PDF], self::read(substr($mail, 0, -strlen("--b1--\r\nepilogue %PDF-\r\n") - 2) . "\r\n--b1--"), $encoding);
		}
		$large = '%PDF-' . random_bytes(300_000);
		self::assertSame(['a.pdf' => $large], self::read(self::mail(self::part('Content-Type: x/y; name=a.pdf', $large, 'binary'))));
		// Everything in one line
		self::assertSame(['a.pdf' => $large], self::read("Content-Type: a/b; name=a.pdf\nContent-Transfer-Encoding: BASE64\n\n" . base64_encode($large)));
	}

	public static function names(): array {
		return [
			['filename="Rechnung.pdf"', 'Rechnung.pdf'],
			['filename=Rechnung.PDF', 'Rechnung.pdf'],
			['filename="a;b \"c\".pdf"', 'a;b "c".pdf'],
			["filename*=utf-8''Rechnung%20M%C3%A4rz.pdf", 'Rechnung März.pdf'],
			["filename=\"x.pdf\"; filename*=iso-8859-1'de'M%E4rz.pdf", 'März.pdf'],
			["filename*0*=utf-8''M%C3%A4;\r\n filename*1=\"rz 2027\";\r\n filename*2*=%20x.pdf", 'März 2027 x.pdf'],
			['filename="=?utf-8?Q?Rechnung_M=C3=A4rz=2Epdf?="', 'Rechnung März.pdf'],
			["filename=\"=?utf-8?B?TcM=?=\r\n =?utf-8?B?pHJ6LnBkZg==?=\"", 'März.pdf'],
			["filename=\"=?windows-1252?Q?M=E4rz?= =?utf-8?Q?=C3=A4.pdf?=\"", 'Märzä.pdf'],
			["filename=\"M\xe4rz.pdf\"", 'März.pdf'],
			["filename*=quatsch''x.pdf", 'x.pdf'],
			['filename="../../etc/x.pdf"', '.._.._etc_x.pdf'],
			['filename="falsch.png"', 'falsch.pdf'],
			['filename=""', 'Mail.pdf'],
			['', 'Mail.pdf'],
		];
	}

	#[DataProvider('names')]
	public function testNames(string $disposition, string $name): void {
		self::assertSame([$name], array_keys(self::read(self::mail(self::part("Content-Type: application/octet-stream\r\nContent-Disposition: attachment; $disposition", self::PDF)))));
	}

	public function testOnlyDocuments(): void {
		self::assertSame(['foto.jpg', 's.tif'], array_keys(self::read(self::mail(
			self::part('Content-Type: image/jpeg; name=foto.JPEG', "\xff\xd8\xff\xe0abc"),
			self::part('Content-Type: image/tiff; name=s.tiff', "II*\0"),
			self::part('Content-Type: application/pdf; name=virus.pdf', 'MZ'),
			self::part('Content-Type: application/zip; name=brief.docx', "PK\x03\x04"),
			self::part('Content-Type: application/pdf; name=leer.pdf', ''),
		))));
	}

	public function testLogoInTheTextIsNoAttachment(): void {
		$html = self::part('Content-Type: text/html', '<img src="cid:logo@x">', 'quoted-printable');
		$logo = static fn (string $content): string => self::part("Content-Type: image/png; name=logo.png\r\nContent-ID: <logo@x>", $content);
		self::assertSame([], self::read(self::mail($html, $logo(self::PNG))));
		self::assertSame([], self::read(self::mail($logo(self::PNG), $html)));
		self::assertCount(1, self::read(self::mail($html, $logo(self::PNG . str_repeat('x', 200_000)))), 'a photo in the text');
		self::assertCount(1, self::read(self::mail($logo(self::PNG))));
	}

	public function testForwarded(): void {
		$inner = str_replace('b1', 'b2', self::mail(self::part('Content-Type: application/pdf; name=innen.pdf', self::PDF)));
		self::assertSame(['innen.pdf', 'danach.pdf'], array_keys(self::read(self::mail(
			"--b1\r\nContent-Type: message/rfc822\r\n\r\n$inner",
			self::part('Content-Type: application/pdf; name=danach.pdf', self::PDF),
		))));
		$unclosed = str_replace('--b2--', '', $inner);
		self::assertCount(2, self::read(self::mail("--b1\r\nContent-Type: message/rfc822\r\n\r\n$unclosed", self::part('Content-Type: application/pdf; name=danach.pdf', self::PDF))));
	}

	public function testBrokenMails(): void {
		foreach (['', "\n", "\xff\xfe\0", "Content-Type: multipart/mixed; boundary=\r\nContent-Disposition: ;;=?\r\n\r\n\xff", "Content-Type: message/rfc822\r\n\r\nx",
			"Content-Type: multipart/mixed; boundary=a\n\n--a\n--a\n--a--\n--a\n", str_repeat("Content-Type: multipart/mixed; boundary=a\n\n--a\n", 2000)] as $mail) {
			self::assertSame([], self::read($mail));
		}
	}

	public static function from(): array {
		return [
			["From: Firma <Rechnung@Firma.ch>\r\n", 'Rechnung@Firma.ch'],
			["from:a@firma.ch\r\n", 'a@firma.ch'],
			["From: \"x@firma.ch\" <boese@evil.com>\r\n", 'boese@evil.com'],
			["From: \"<x@firma.ch>\" <boese@evil.com>\r\n", 'boese@evil.com'],
			["From: (<x@firma.ch>) boese@evil.com\r\n", 'boese@evil.com'],
			["From: =?utf-8?Q?B=C3=BCro?=\r\n <a@firma.ch>\r\n", 'a@firma.ch'],
			["From: a@firma.ch (Firma)\r\n", 'a@firma.ch'],
			["From: a@firma.ch, b@firma.ch\r\n", 'a@firma.ch'],
			["From: Firma\r\n", ''],
			["X: a@firma.ch\r\n", ''],
		];
	}

	#[DataProvider('from')]
	public function testSender(string $header, string $sender): void {
		self::assertSame($sender, Attachments::sender($header . "\r\n"));
	}

	public function testAllowed(): void {
		self::assertTrue(MailFetcher::allowed('Rechnung@Firma.ch', ['rechnung@firma.ch']));
		self::assertTrue(MailFetcher::allowed('x@firma.ch', ['@firma.ch']));
		self::assertTrue(MailFetcher::allowed('', ['*']));
		foreach (['x@boesefirma.ch', 'x@firma.ch.evil.com', 'x@sub.firma.ch', ''] as $bad) {
			self::assertFalse(MailFetcher::allowed($bad, ['@firma.ch', 'rechnung@firma.ch']), $bad);
		}
	}

	public function testFolder(): void {
		self::assertSame('"INBOX"', Imap::folder('INBOX'));
		self::assertSame('"B&APw-ro &- \\"x\\""', Imap::folder('Büro & "x"'));
	}
}
