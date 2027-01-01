<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Mail;

/** One part of a mail while it is read. Only PDFs and pictures are written to a file. */
class Part {
	private const HEAD = 8;
	private const MAX_HTML = 4 * 1024 * 1024;

	public string $head = '';
	public string $html = '';
	public int $size = 0;
	public string $sha256 = '';
	/** @var ?resource */
	public $body = null;
	private bool $decided = false;
	private string $waiting = '';
	private \HashContext $hash;

	/** @param \Closure(string): ?resource $open file for a part that starts like this, null if it is not wanted */
	public function __construct(
		private string $encoding,
		private bool $isHtml,
		public readonly string $name,
		public readonly string $cid,
		private \Closure $open,
	) {
		$this->hash = hash_init('sha256');
	}

	public function add(string $line): void {
		if ($this->decided && $this->body === null && !$this->isHtml) {
			return;
		}
		if ($this->encoding === 'base64') {
			$this->waiting .= (string)preg_replace('~[^A-Za-z0-9+/]+~', '', $line);
			$full = intdiv(strlen($this->waiting), 4) * 4;
			$this->write((string)base64_decode(substr($this->waiting, 0, $full)));
			$this->waiting = substr($this->waiting, $full);
			return;
		}
		// The line break before a boundary belongs to the boundary
		$this->write($this->waiting);
		$text = rtrim($line, "\r\n");
		$this->waiting = substr($line, strlen($text));
		if ($this->encoding === 'quoted-printable') {
			$text = $this->waiting === '' ? $text : rtrim($text, " \t");
			if (str_ends_with($text, '=')) {
				$text = substr($text, 0, -1);
				$this->waiting = '';
			}
			$text = quoted_printable_decode($text);
		}
		$this->write($text);
	}

	public function end(): void {
		if ($this->encoding === 'base64') {
			$this->write((string)base64_decode($this->waiting));
		}
		if (!$this->decided) {
			$this->decide();
		}
		$this->sha256 = hash_final($this->hash);
	}

	private function write(string $bytes): void {
		if ($bytes === '') {
			return;
		}
		if ($this->isHtml && strlen($this->html) < self::MAX_HTML) {
			$this->html .= $bytes;
		}
		if (!$this->decided) {
			$this->head .= $bytes;
			if (strlen($this->head) >= self::HEAD) {
				$this->decide();
			}
			return;
		}
		$this->store($bytes);
	}

	private function decide(): void {
		$this->decided = true;
		$this->body = ($this->open)($this->head);
		$this->store($this->head);
		$this->head = substr($this->head, 0, self::HEAD);
	}

	private function store(string $bytes): void {
		if ($this->body === null) {
			return;
		}
		if (fwrite($this->body, $bytes) !== strlen($bytes)) {
			throw new \RuntimeException('No temporary space');
		}
		hash_update($this->hash, $bytes);
		$this->size += strlen($bytes);
	}
}
