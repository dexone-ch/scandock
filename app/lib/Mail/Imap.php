<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Mail;

use OCA\ScanDock\Exception\MailException;

/** Reads a mailbox. Small on purpose: always encrypted, and nothing in it can change the mailbox. */
class Imap {
	private const TIMEOUT = 30;
	private const MAX_LINE = 16 * 1024 * 1024;
	/** Everything except the mail itself is short */
	private const MAX_LITERAL = 1024 * 1024;

	/** @var resource */
	private $socket;
	private int $tag = 0;
	/** @var list<string> */
	private array $capabilities = [];

	/** @throws MailException */
	public function __construct(string $host, int $port, string $certificates) {
		$context = stream_context_create(['ssl' => [
			'peer_name' => $host,
			'verify_peer' => true,
			'verify_peer_name' => true,
			'allow_self_signed' => false,
			'SNI_enabled' => true,
			'cafile' => $certificates,
		]]);
		$socket = @stream_socket_client("tcp://$host:$port", $code, $message, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
		if ($socket === false) {
			throw new MailException('connect', $message);
		}
		$this->socket = $socket;
		stream_set_timeout($socket, self::TIMEOUT);
		try {
			if ($port === 143) {
				$this->greeting();
				try {
					$this->command('STARTTLS');
				} catch (MailException $e) {
					// Never without encryption
					throw new MailException($e->reason === 'server' ? 'tls' : $e->reason, 'no STARTTLS');
				}
				if (stream_get_meta_data($socket)['unread_bytes'] > 0) {
					throw new MailException('tls', 'unencrypted answer after STARTTLS');
				}
				$this->encrypt();
			} else {
				$this->encrypt();
				$this->greeting();
			}
			foreach ($this->command('CAPABILITY') as [$line]) {
				if (preg_match('/^\* CAPABILITY (.*)/i', $line, $m)) {
					$this->capabilities = explode(' ', strtoupper(trim($m[1])));
				}
			}
		} catch (MailException $e) {
			$this->close();
			throw $e;
		}
	}

	/** @throws MailException */
	public function login(string $user, #[\SensitiveParameter] string $password): void {
		try {
			if (in_array('AUTH=PLAIN', $this->capabilities, true)) {
				$this->command('AUTHENTICATE PLAIN', [base64_encode("\0$user\0$password")]);
			} elseif (preg_match('/[^\x20-\x7e]/', $user . $password)) {
				throw new MailException('server', 'characters not possible');
			} else {
				$this->command('LOGIN ' . self::quote($user) . ' ' . self::quote($password));
			}
		} catch (MailException $e) {
			throw $this->refused($e);
		}
	}

	/** @throws MailException */
	public function loginWithToken(string $user, #[\SensitiveParameter] string $token): void {
		try {
			// After a refusal the server sends the reason and expects an empty line
			$this->command('AUTHENTICATE XOAUTH2', [base64_encode("user=$user\x01auth=Bearer $token\x01\x01"), '']);
		} catch (MailException $e) {
			throw $this->refused($e);
		}
	}

	/**
	 * Opens a folder for reading only
	 * @return array{validity: int, next: int} 0 if the server does not tell
	 * @throws MailException
	 */
	public function open(string $folder): array {
		try {
			$answers = $this->command('EXAMINE ' . self::folder($folder));
		} catch (MailException $e) {
			throw $e->reason === 'server' ? new MailException('folder', $folder) : $e;
		}
		$found = ['validity' => 0, 'next' => 0];
		foreach ($answers as [$line]) {
			if (preg_match('/^\* OK \[UID(VALIDITY|NEXT) (\d+)\]/i', $line, $m)) {
				$found[strtolower($m[1])] = (int)$m[2];
			}
		}
		return $found;
	}

	/** @return list<int> sorted */
	public function search(string $criteria): array {
		$found = [];
		foreach ($this->command('UID SEARCH ' . $criteria) as [$line]) {
			if (preg_match('/^\* SEARCH\b/i', $line)) {
				array_push($found, ...array_map('intval', array_filter(explode(' ', substr($line, 8)), 'ctype_digit')));
			}
		}
		sort($found);
		return array_values(array_unique($found));
	}

	/** @return ?array{size: int, time: ?int, from: string} null if the mail does not exist any more */
	public function head(int $uid): ?array {
		foreach ($this->command("UID FETCH $uid (RFC822.SIZE INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM)])") as [$line, $literal]) {
			if (!self::isMail($line, $uid) || !preg_match('/RFC822\.SIZE (\d+)/i', $line, $size)) {
				continue;
			}
			$time = preg_match('/INTERNALDATE "([^"]+)"/i', $line, $m) ? \DateTimeImmutable::createFromFormat('!j-M-Y H:i:s O', trim($m[1])) : false;
			if ($literal === '' && preg_match('/\)\] "((?:[^"\\\\]++|\\\\.)*+)"/', $line, $m)) {
				$literal = stripslashes($m[1]);
			}
			return ['size' => (int)$size[1], 'time' => $time === false ? null : $time->getTimestamp(), 'from' => $literal];
		}
		return null;
	}

	/**
	 * Writes the whole mail into a file, it stays unread
	 * @param resource $file
	 * @return bool false if it does not exist any more
	 */
	public function fetch(int $uid, $file, int $max): bool {
		foreach ($this->command("UID FETCH $uid (BODY.PEEK[])", [], $file, $max) as [$line]) {
			if (self::isMail($line, $uid) && preg_match('/BODY\[\] \{/i', $line)) {
				return true;
			}
		}
		return false;
	}

	public function close(): void {
		if (is_resource($this->socket)) {
			@fwrite($this->socket, "Z LOGOUT\r\n");
			fclose($this->socket);
		}
	}

	/** Quoted, with other characters than ASCII in the special form of IMAP */
	public static function folder(string $name): string {
		return self::quote((string)preg_replace_callback('/[^\x20-\x7e]+/u', static fn (array $m): string
			=> '&' . strtr(rtrim(base64_encode(mb_convert_encoding($m[0], 'UTF-16BE', 'UTF-8')), '='), '/', ',') . '-', str_replace('&', '&-', $name)));
	}

	private static function quote(#[\SensitiveParameter] string $text): string {
		return '"' . addcslashes($text, '"\\') . '"';
	}

	/** Servers may also report changes of other mails in between */
	private static function isMail(string $line, int $uid): bool {
		return preg_match('/^\* \d+ FETCH .*\bUID ' . $uid . '\b/i', $line) === 1;
	}

	private function refused(MailException $e): MailException {
		// Some servers repeat what was sent, so no details in the log
		return $e->reason === 'server' ? new MailException('login', 'refused by the server') : $e;
	}

	private function encrypt(): void {
		if (@stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
			throw new MailException('tls', (string)(error_get_last()['message'] ?? ''));
		}
	}

	private function greeting(): void {
		if (!preg_match('/^\* (OK|PREAUTH)\b/i', $this->line())) {
			throw new MailException('connect', 'no greeting');
		}
	}

	/**
	 * @param list<string> $replies sent when the server asks for more
	 * @param ?resource $file takes large content
	 * @return list<array{0: string, 1: string}> answers, with their content apart
	 * @throws MailException
	 */
	private function command(#[\SensitiveParameter] string $command, #[\SensitiveParameter] array $replies = [], $file = null, int $max = self::MAX_LITERAL): array {
		$tag = 'A' . ++$this->tag;
		$this->send("$tag $command");
		$answers = [];
		while (true) {
			$line = $this->line();
			if (str_starts_with($line, '+')) {
				$this->send(array_shift($replies) ?? '*');
				continue;
			}
			$literal = '';
			$text = $line;
			while (preg_match('/\{(\d{1,12})\}$/D', $line, $m)) {
				if ((int)$m[1] > $max) {
					throw new MailException('server', 'answer is too large');
				}
				$literal .= $this->content((int)$m[1], $file);
				$line = $this->line();
				$text .= ' ' . $line;
			}
			if (str_starts_with($text, $tag . ' ')) {
				if (!preg_match('/^\S+ OK\b/i', $text)) {
					throw new MailException('server', mb_scrub(substr($text, strlen($tag) + 1, 200), 'UTF-8'));
				}
				return $answers;
			}
			if (preg_match('/^\* BYE\b/i', $text)) {
				throw new MailException('connect', 'closed by the server');
			}
			$answers[] = [$text, $literal];
		}
	}

	private function send(#[\SensitiveParameter] string $line): void {
		if (@fwrite($this->socket, $line . "\r\n") !== strlen($line) + 2) {
			throw new MailException('connect', 'connection lost');
		}
	}

	private function line(): string {
		$line = @fgets($this->socket, self::MAX_LINE);
		if ($line === false || !str_ends_with($line, "\n")) {
			throw new MailException('connect', 'connection lost');
		}
		return rtrim($line, "\r\n");
	}

	/** @param ?resource $file */
	private function content(int $length, $file): string {
		$text = '';
		while ($length > 0) {
			$bytes = @fread($this->socket, min($length, 65536));
			if ($bytes === false || $bytes === '') {
				throw new MailException('connect', 'connection lost');
			}
			$length -= strlen($bytes);
			if ($file === null) {
				$text .= $bytes;
			} elseif (fwrite($file, $bytes) !== strlen($bytes)) {
				throw new \RuntimeException('No temporary space');
			}
		}
		return $text;
	}
}
