<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Mail;

/**
 * PDFs and pictures in a mail. Reads it in one pass, so even large mails need little memory.
 *
 * @psalm-type Found = array{index: int, name: string, ext: string, cid: string, size: int, sha256: string, body: resource}
 */
class Attachments {
	private const SIGNATURES = ['pdf' => ['%PDF-'], 'jpg' => ["\xFF\xD8\xFF"], 'png' => ["\x89PNG\r\n\x1A\n"], 'tif' => ["II*\0", "MM\0*"]];
	/** Smaller pictures shown inside the text are logos, not attachments */
	private const LOGO = 100 * 1024;
	private const MAX_HEADERS = 256 * 1024;
	private const MAX_HTML = 4 * 1024 * 1024;
	private const MAX_DEPTH = 50;
	private const CHUNK = 65536;

	/** @var list<string> boundaries of the surrounding multiparts */
	private array $boundaries = [];
	private string $headers = '';
	private bool $inHeaders = true;
	private ?Part $part = null;
	private string $html = '';
	private int $count = 0;
	/** @var list<Found> */
	private array $found = [];

	/** @param \Closure(): resource $temp opens an empty temporary file */
	private function __construct(private \Closure $temp) {
	}

	/**
	 * @param resource $mail
	 * @param \Closure(): resource $temp
	 * @return list<Found>
	 */
	public static function read($mail, \Closure $temp): array {
		$reader = new self($temp);
		$start = true;
		while (($line = fgets($mail, self::CHUNK)) !== false) {
			$reader->line($line, $start);
			$start = str_ends_with($line, "\n");
		}
		$reader->endPart();
		return array_values(array_filter($reader->found, static fn (array $f): bool => $f['ext'] === 'pdf' || $f['cid'] === ''
			|| $f['size'] >= self::LOGO || !str_contains($reader->html, 'cid:' . $f['cid'])));
	}

	/** Address in a From header, empty if there is none */
	public static function sender(string $headers): string {
		// The displayed name may contain anything, also another address
		$from = (string)preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"/s', '', self::header($headers, 'From'));
		do {
			$from = (string)preg_replace('/\([^()]*\)/', '', $from, -1, $n);
		} while ($n > 0);
		$from = explode(',', $from)[0];
		if (preg_match('/<([^<>]*)>/', $from, $m)) {
			$from = $m[1];
		}
		$from = trim($from);
		return preg_match('/^[^\s@<>]+@[^\s@<>]+$/D', $from) ? $from : '';
	}

	private function line(string $line, bool $start): void {
		if ($start && str_starts_with($line, '--') && $this->boundary(rtrim($line))) {
			return;
		}
		if (!$this->inHeaders) {
			$this->part?->add($line);
			return;
		}
		if ($start && rtrim($line, "\r\n") === '') {
			$this->endHeaders();
		} elseif ($start && !preg_match('/^(?:[ \t]|[!-9;-~]+[ \t]*:|From )/', $line)) {
			// The empty line is missing
			$this->endHeaders();
			$this->line($line, $start);
		} elseif (strlen($this->headers) < self::MAX_HEADERS) {
			$this->headers .= $line;
		}
	}

	private function boundary(string $line): bool {
		for ($i = count($this->boundaries) - 1; $i >= 0; $i--) {
			$end = $line === '--' . $this->boundaries[$i] . '--';
			if ($end || $line === '--' . $this->boundaries[$i]) {
				$this->endPart();
				$this->boundaries = array_slice($this->boundaries, 0, $end ? $i : $i + 1);
				$this->headers = '';
				// What follows the last part is no content
				$this->inHeaders = !$end;
				return true;
			}
		}
		return false;
	}

	private function endHeaders(): void {
		$headers = $this->headers;
		$this->headers = '';
		[$type, $params] = self::value(self::header($headers, 'Content-Type'));
		if ($type === 'message/rfc822' || $type === 'message/global') {
			// A forwarded mail starts with headers again
			return;
		}
		$this->inHeaders = false;
		if (str_starts_with($type, 'multipart/')) {
			$boundary = rtrim($params['boundary'] ?? '');
			if ($boundary !== '' && count($this->boundaries) < self::MAX_DEPTH) {
				$this->boundaries[] = $boundary;
			}
			return;
		}
		$this->part = new Part(
			strtolower(self::header($headers, 'Content-Transfer-Encoding')),
			$type === 'text/html',
			self::value(self::header($headers, 'Content-Disposition'))[1]['filename'] ?? $params['name'] ?? '',
			trim(self::header($headers, 'Content-ID'), " \t<>"),
			fn (string $head) => self::kind($head) === null ? null : ($this->temp)(),
		);
	}

	private function endPart(): void {
		$part = $this->part;
		$this->part = null;
		if ($part === null) {
			return;
		}
		$this->count++;
		$part->end();
		$this->html .= substr($part->html, 0, max(0, self::MAX_HTML - strlen($this->html)));
		if ($part->body === null) {
			return;
		}
		// By content: the stated type and the name are often wrong
		$ext = (string)self::kind($part->head);
		$name = (string)preg_replace('/[\x00-\x1f\/\\\\]+/', '_', $part->name);
		$stem = trim((string)preg_replace('/\.(pdf|jpe?g|png|tiff?)$/iD', '', $name)) ?: 'Mail';
		rewind($part->body);
		$this->found[] = [
			'index' => $this->count,
			'name' => mb_substr($stem, 0, 150) . '.' . $ext,
			'ext' => $ext,
			'cid' => $part->cid,
			'size' => $part->size,
			'sha256' => $part->sha256,
			'body' => $part->body,
		];
	}

	private static function kind(string $head): ?string {
		foreach (self::SIGNATURES as $ext => $signatures) {
			foreach ($signatures as $signature) {
				if (str_starts_with($head, $signature)) {
					return $ext;
				}
			}
		}
		return null;
	}

	private static function header(string $headers, string $name): string {
		return preg_match('/^' . $name . '[ \t]*:(.*(?:\n[ \t].*)*)/mi', $headers, $m) ? trim((string)preg_replace('/\r?\n/', '', $m[1])) : '';
	}

	/** @return array{0: string, 1: array<string, string>} value in lower case and its parameters */
	private static function value(string $header): array {
		preg_match_all('/;\s*([^\s=;"]+)\s*=\s*("(?:[^"\\\\]++|\\\\.)*+"|[^;]*)/', $header, $found, PREG_SET_ORDER);
		$params = $pieces = [];
		foreach ($found as [, $key, $value]) {
			$key = strtolower($key);
			$value = preg_match('/^".*"$/sD', $value) ? (string)preg_replace('/\\\\(.)/s', '$1', substr($value, 1, -1)) : trim($value);
			// Long or foreign names: name*=utf-8''x, name*0=a; name*1=b or both together
			if (preg_match('/^([^*]+)\*(?:(\d{1,3})(\*?))?$/D', $key, $m)) {
				$pieces[$m[1]][(int)($m[2] ?? 0)] = [$value, !isset($m[2]) || $m[3] === '*'];
			} else {
				$params[$key] ??= self::words($value);
			}
		}
		foreach ($pieces as $key => $list) {
			ksort($list);
			$charset = 'UTF-8';
			$text = '';
			foreach ($list as $i => [$value, $encoded]) {
				if ($encoded && $i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/sD", $value, $m)) {
					[, $charset, $value] = $m;
				}
				$text .= $encoded ? rawurldecode($value) : $value;
			}
			$params[$key] = self::utf8($text, $charset);
		}
		return [strtolower(trim(explode(';', $header)[0])), $params];
	}

	/** Decodes =?utf-8?Q?...?= */
	private static function words(string $text): string {
		$text = self::utf8($text, 'UTF-8');
		$text = (string)preg_replace('/(\?=)\s+(?==\?)/', '$1', $text);
		// Words in a row are joined first, because a character may be split between them
		return (string)preg_replace_callback('/(?:=\?[^?\s]+\?[BbQq]\?[^?]*\?=)+/', static function (array $row): string {
			preg_match_all('/=\?([^?\s*]+)[^?\s]*\?([BbQq])\?([^?]*)\?=/', $row[0], $words, PREG_SET_ORDER);
			$out = $bytes = $charset = '';
			foreach ($words as [, $next, $how, $value]) {
				if (strcasecmp($next, $charset) !== 0) {
					$out .= self::utf8($bytes, $charset);
					$bytes = '';
				}
				$charset = $next;
				$bytes .= strtolower($how) === 'b' ? (string)base64_decode($value) : quoted_printable_decode(strtr($value, '_', ' '));
			}
			return $out . self::utf8($bytes, $charset);
		}, $text);
	}

	private static function utf8(string $text, string $charset): string {
		if (!in_array(strtolower($charset), ['', 'utf-8', 'us-ascii'], true)) {
			try {
				return mb_convert_encoding($text, 'UTF-8', $charset);
			} catch (\ValueError) {
				// Unknown character set
			}
		}
		return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
	}
}
