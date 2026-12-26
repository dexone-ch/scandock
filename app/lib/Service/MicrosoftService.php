<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Service;

use OCA\ScanDock\AppInfo\Application;
use OCA\ScanDock\Db\Inbox;
use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Exception\MailSettingsException;
use OCA\ScanDock\Exception\SignInException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Sign-in for mailboxes at Microsoft 365 and Outlook.com, which refuse passwords.
 *
 * Authorization code flow with PKCE. The refresh token never leaves Nextcloud, the receiver
 * only gets access tokens that are valid for about an hour.
 */
class MicrosoftService {
	private const SCOPE = 'https://outlook.office.com/IMAP.AccessAsUser.All offline_access';
	private const SESSION = 'scandock_microsoft';
	private const STARTED_TTL = 900;

	public function __construct(
		private IAppConfig $config,
		private ICrypto $crypto,
		private ISecureRandom $random,
		private ISession $session,
		private ITimeFactory $time,
		private IURLGenerator $url,
		private IClientService $http,
		private InboxMapper $mapper,
		private LoggerInterface $logger,
	) {
	}

	/** For the admin page, without the secret */
	public function describe(): array {
		return [
			'clientId' => $this->get('microsoft_client_id'),
			'tenant' => $this->tenant(),
			'ready' => $this->get('microsoft_client_id') !== '' && $this->get('microsoft_client_secret') !== '',
			'redirectUri' => $this->redirectUri(),
		];
	}

	public function configure(string $clientId, string $secret, string $tenant): void {
		$clientId = trim($clientId);
		$tenant = trim($tenant) ?: 'common';
		$secret = trim($secret);
		if (!preg_match('/^[A-Za-z0-9-]{8,64}$/D', $clientId) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,99}$/D', $tenant)
			|| ($secret === '' && ($this->get('microsoft_client_secret') === '' || $clientId !== $this->get('microsoft_client_id')))) {
			throw new MailSettingsException('Microsoft settings are incomplete');
		}
		$this->config->setValueString(Application::APP_ID, 'microsoft_client_id', $clientId);
		$this->config->setValueString(Application::APP_ID, 'microsoft_tenant', $tenant);
		if ($secret !== '') {
			$this->config->setValueString(Application::APP_ID, 'microsoft_client_secret', $this->crypto->encrypt($secret));
		}
	}

	/** Address where the administrator signs in */
	public function start(Inbox $inbox, string $user): string {
		if (!$this->describe()['ready']) {
			throw new MailSettingsException('Microsoft sign-in is not set up');
		}
		$state = $this->random->generate(40, ISecureRandom::CHAR_ALPHANUMERIC);
		$verifier = $this->random->generate(64, ISecureRandom::CHAR_ALPHANUMERIC);
		// The same address has to be sent again later
		$redirect = $this->redirectUri();
		$this->session->set(self::SESSION, json_encode([
			'state' => $state, 'verifier' => $verifier, 'redirect' => $redirect, 'inbox' => $inbox->getId(), 'until' => $this->time->getTime() + self::STARTED_TTL,
		], JSON_THROW_ON_ERROR));
		return $this->endpoint('authorize') . '?' . http_build_query([
			'client_id' => $this->get('microsoft_client_id'),
			'response_type' => 'code',
			'response_mode' => 'query',
			'redirect_uri' => $redirect,
			'scope' => self::SCOPE,
			'state' => $state,
			'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
			'code_challenge_method' => 'S256',
			'login_hint' => $user,
			// Otherwise the account the browser is signed in with would be taken without asking
			'prompt' => 'select_account',
		], '', '&', PHP_QUERY_RFC3986);
	}

	/** @throws SignInException */
	public function finish(string $code, string $state): void {
		$started = json_decode((string)$this->session->get(self::SESSION), true);
		$this->session->remove(self::SESSION);
		if ($code === '' || !is_array($started) || !hash_equals($started['state'], $state) || $started['until'] < $this->time->getTime()) {
			throw new SignInException('signin', 'Sign-in was not started here or took too long');
		}
		$answer = $this->request([
			'grant_type' => 'authorization_code',
			'code' => $code,
			'redirect_uri' => $started['redirect'],
			'code_verifier' => $started['verifier'],
		]);
		if (!isset($answer['refresh_token'])) {
			throw new SignInException('signin', 'Microsoft sent no refresh token');
		}
		$inbox = $this->mapper->find($started['inbox']);
		$this->store($inbox, $answer, $this->time->getTime());
		$inbox->setMailError(null);
		$inbox->setMailChecked(0);
		$this->mapper->update($inbox);
	}

	/** @throws SignInException */
	public function accessToken(Inbox $inbox): string {
		$token = $this->token($inbox);
		if ($token === null) {
			throw new SignInException('signin');
		}
		if ($token['expires'] > $this->time->getTime() + 120) {
			return $token['access'];
		}
		$answer = $this->request(['grant_type' => 'refresh_token', 'refresh_token' => $token['refresh'], 'scope' => self::SCOPE]);
		$this->store($inbox, $answer + ['refresh_token' => $token['refresh']], $token['since']);
		$this->mapper->update($inbox);
		return $answer['access_token'];
	}

	/** Time of the last sign-in, 0 if there was none */
	public function signedIn(Inbox $inbox): int {
		return $this->token($inbox)['since'] ?? 0;
	}

	/** @return array{0: string, 1: int} IMAP server, can be changed for national clouds */
	public function server(): array {
		[$host, $port] = explode(':', $this->config->getValueString(Application::APP_ID, 'microsoft_imap', 'outlook.office365.com:993')) + [1 => '993'];
		return [$host, (int)$port];
	}

	private function store(Inbox $inbox, array $answer, int $since): void {
		$inbox->setMailToken($this->crypto->encrypt(json_encode([
			'refresh' => $answer['refresh_token'],
			'access' => $answer['access_token'],
			'expires' => $this->time->getTime() + (int)($answer['expires_in'] ?? 0),
			'since' => $since,
		], JSON_THROW_ON_ERROR)));
	}

	private function token(Inbox $inbox): ?array {
		$stored = $inbox->getMailToken();
		return $stored === null ? null : json_decode($this->crypto->decrypt($stored), true, 4, JSON_THROW_ON_ERROR);
	}

	/** @throws SignInException */
	private function request(array $params): array {
		$secret = $this->get('microsoft_client_secret');
		if ($secret === '') {
			throw new SignInException('client');
		}
		try {
			$response = $this->http->newClient()->post($this->endpoint('token'), [
				'form_params' => ['client_id' => $this->get('microsoft_client_id'), 'client_secret' => $this->crypto->decrypt($secret)] + $params,
				'http_errors' => false,
				'timeout' => 20,
			]);
			$answer = json_decode((string)$response->getBody(), true);
		} catch (\Exception $e) {
			// Without the exception, it could contain the secret
			$this->logger->warning('Microsoft sign-in cannot be reached: ' . get_class($e), ['app' => Application::APP_ID]);
			throw new SignInException('connect');
		}
		if (is_array($answer) && isset($answer['access_token'])) {
			return $answer;
		}
		$error = is_array($answer) && is_string($answer['error'] ?? null) ? $answer['error'] : '';
		$this->logger->warning('Microsoft refused the sign-in: ' . $error . ' ' . mb_substr((string)($answer['error_description'] ?? ''), 0, 300), ['app' => Application::APP_ID]);
		throw new SignInException(match ($error) {
			'invalid_client', 'unauthorized_client' => 'client',
			'invalid_grant', 'interaction_required', 'consent_required', 'login_required' => 'signin',
			default => 'connect',
		});
	}

	private function endpoint(string $name): string {
		return rtrim($this->config->getValueString(Application::APP_ID, 'microsoft_authority', 'https://login.microsoftonline.com'), '/')
			. '/' . $this->tenant() . '/oauth2/v2.0/' . $name;
	}

	private function redirectUri(): string {
		return $this->url->linkToRouteAbsolute('scandock.microsoft.callback');
	}

	private function tenant(): string {
		return $this->get('microsoft_tenant') ?: 'common';
	}

	private function get(string $key): string {
		return $this->config->getValueString(Application::APP_ID, $key);
	}
}
