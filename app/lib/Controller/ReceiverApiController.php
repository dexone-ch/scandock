<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Controller;

use OCA\ScanDock\AppInfo\Application;
use OCA\ScanDock\Db\InboxMapper;
use OCA\ScanDock\Exception\ScanException;
use OCA\ScanDock\Exception\SignInException;
use OCA\ScanDock\Service\InboxService;
use OCA\ScanDock\Service\MailboxService;
use OCA\ScanDock\Service\MicrosoftService;
use OCA\ScanDock\Service\ProgramService;
use OCA\ScanDock\Service\ReceiverService;
use OCA\ScanDock\Service\ScanService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** API for the receiver. It has no user session, only its own token. */
class ReceiverApiController extends Controller {
	public function __construct(
		IRequest $request,
		private ReceiverService $receivers,
		private InboxService $inboxes,
		private ScanService $scans,
		private InboxMapper $inboxMapper,
		private MailboxService $mailboxes,
		private MicrosoftService $microsoft,
		private ProgramService $program,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'scandockPair')]
	public function pair(string $code = ''): JSONResponse {
		$token = $this->receivers->pair($code);
		if ($token === null) {
			return $this->denied('Pairing code is wrong or has expired');
		}
		return new JSONResponse(['token' => $token]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'scandockToken')]
	public function config(): JSONResponse {
		$receiver = $this->receivers->authenticate($this->request->getHeader('X-ScanDock-Token'));
		if ($receiver === null) {
			return $this->denied('Unknown receiver');
		}
		$this->receivers->seen($receiver, $this->request->getHeader('X-ScanDock-Version'));
		return new JSONResponse([
			'api' => 2,
			'password' => $this->receivers->smbPassword($receiver),
			'inboxes' => $this->inboxes->export($receiver->getId()),
			'mail' => $this->mailboxes->export($receiver->getId()),
			'program' => $this->program->available() ? $this->program->version() : '',
		]);
	}

	/** Newer program for the receiver itself */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'scandockToken')]
	public function program(): JSONResponse {
		if ($this->receivers->authenticate($this->request->getHeader('X-ScanDock-Token')) === null) {
			return $this->denied('Unknown receiver');
		}
		$program = $this->program->export();
		return $program === null
			? new JSONResponse(['error' => 'program', 'message' => 'No signed program', 'retry' => true], Http::STATUS_NOT_FOUND)
			: new JSONResponse($program);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'scandockToken')]
	public function upload(string $uploadId): JSONResponse {
		$receiver = $this->receivers->authenticate($this->request->getHeader('X-ScanDock-Token'));
		if ($receiver === null) {
			return $this->denied('Unknown receiver');
		}
		$sha256 = $this->request->getHeader('X-ScanDock-Sha256');
		$name = rawurldecode($this->request->getHeader('X-ScanDock-Name'));
		if (!preg_match('/^[0-9a-f-]{36}$/D', $uploadId) || !preg_match('/^[0-9a-f]{64}$/D', $sha256) || $name === '') {
			return $this->error(new ScanException('request', 'Invalid request', 400, false));
		}
		$body = fopen('php://input', 'rb');
		if ($body === false) {
			return $this->error(new ScanException('request', 'No content', 400, true));
		}
		try {
			$scan = $this->scans->store(
				$receiver->getId(),
				(int)$this->request->getHeader('X-ScanDock-Inbox'),
				$uploadId,
				$name,
				$sha256,
				(int)$this->request->getHeader('X-ScanDock-Time'),
				$body,
			);
		} catch (ScanException $e) {
			return $this->error($e);
		} finally {
			fclose($body);
		}
		return new JSONResponse(['status' => $scan->getStatus(), 'sha256' => $scan->getSha256(), 'name' => $scan->getStoredName()]);
	}

	/** Tells whether the receiver could read a mailbox */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'scandockToken')]
	public function mail(int $inboxId, string $error = ''): JSONResponse {
		$receiver = $this->receivers->authenticate($this->request->getHeader('X-ScanDock-Token'));
		if ($receiver === null) {
			return $this->denied('Unknown receiver');
		}
		try {
			$inbox = $this->inboxMapper->findForReceiver($inboxId, $receiver->getId());
		} catch (DoesNotExistException) {
			return $this->error(new ScanException('inbox_unknown', 'This inbox does not exist any more', 404, false));
		}
		if ($inbox->getMailSettings() !== null) {
			$this->mailboxes->report($inbox, $error);
		}
		return new JSONResponse(['status' => 'ok']);
	}

	/** Short-lived access to a mailbox at Microsoft */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'scandockToken')]
	public function mailToken(int $inboxId): JSONResponse {
		$receiver = $this->receivers->authenticate($this->request->getHeader('X-ScanDock-Token'));
		if ($receiver === null) {
			return $this->denied('Unknown receiver');
		}
		try {
			return new JSONResponse(['token' => $this->microsoft->accessToken($this->inboxMapper->findForReceiver($inboxId, $receiver->getId()))]);
		} catch (DoesNotExistException) {
			return $this->error(new ScanException('inbox_unknown', 'This inbox does not exist any more', 404, false));
		} catch (SignInException $e) {
			return $this->error(new ScanException($e->reason, 'No access to the mailbox', 409, true));
		}
	}

	private function denied(string $message): JSONResponse {
		$response = new JSONResponse(['error' => 'denied', 'message' => $message, 'retry' => true], Http::STATUS_UNAUTHORIZED);
		$response->throttle();
		return $response;
	}

	private function error(ScanException $e): JSONResponse {
		return new JSONResponse(['error' => $e->reason, 'message' => $e->getMessage(), 'retry' => $e->retry], $e->httpStatus);
	}
}
