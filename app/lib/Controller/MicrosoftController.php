<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Controller;

use OCA\ScanDock\AppInfo\Application;
use OCA\ScanDock\Exception\MailSettingsException;
use OCA\ScanDock\Exception\SignInException;
use OCA\ScanDock\Service\MailboxService;
use OCA\ScanDock\Service\MicrosoftService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\IURLGenerator;

/** Sign-in at Microsoft. Without further attributes, Nextcloud admits administrators only. */
class MicrosoftController extends Controller {
	public function __construct(
		IRequest $request,
		private MicrosoftService $microsoft,
		private MailboxService $mailboxes,
		private IURLGenerator $url,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PasswordConfirmationRequired]
	public function configure(string $clientId, string $secret = '', string $tenant = ''): JSONResponse {
		try {
			$this->microsoft->configure($clientId, $secret, $tenant);
			return new JSONResponse([]);
		} catch (MailSettingsException) {
			return new JSONResponse(['error' => 'invalid'], Http::STATUS_BAD_REQUEST);
		}
	}

	#[PasswordConfirmationRequired]
	#[UseSession]
	public function start(int $id): JSONResponse {
		try {
			return new JSONResponse(['url' => $this->mailboxes->startSignIn($id)]);
		} catch (DoesNotExistException) {
			return new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		} catch (MailSettingsException) {
			return new JSONResponse(['error' => 'invalid'], Http::STATUS_BAD_REQUEST);
		}
	}

	/** Microsoft sends the browser back to this page. Protected by the state in the session. */
	#[NoCSRFRequired]
	#[UseSession]
	public function callback(string $code = '', string $state = ''): RedirectResponse {
		try {
			$this->microsoft->finish($code, $state);
			$result = 'ok';
		} catch (SignInException $e) {
			$result = $e->reason;
		} catch (DoesNotExistException) {
			$result = 'signin';
		}
		return new RedirectResponse($this->url->linkToRoute('settings.AdminSettings.index', ['section' => Application::APP_ID, 'signin' => $result]));
	}
}
