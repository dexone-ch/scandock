<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 ScanDock contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\ScanDock\Controller;

use OCA\ScanDock\AppInfo\Application;
use OCA\ScanDock\Db\Inbox;
use OCA\ScanDock\Db\Receiver;
use OCA\ScanDock\Db\ReceiverMapper;
use OCA\ScanDock\Db\Scan;
use OCA\ScanDock\Db\ScanMapper;
use OCA\ScanDock\Exception\MailSettingsException;
use OCA\ScanDock\Service\InboxService;
use OCA\ScanDock\Service\MailFetcher;
use OCA\ScanDock\Service\MicrosoftService;
use OCA\ScanDock\Service\ProgramService;
use OCA\ScanDock\Service\ReceiverService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\NotFoundException;
use OCP\IRequest;
use OCP\IUserSession;

/** Admin page. Without further attributes, Nextcloud admits administrators only. */
class AdminController extends Controller {
	public function __construct(
		IRequest $request,
		private ReceiverService $receivers,
		private ReceiverMapper $receiverMapper,
		private InboxService $inboxes,
		private ScanMapper $scans,
		private IUserSession $session,
		private MicrosoftService $microsoft,
		private ProgramService $program,
		private MailFetcher $fetcher,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	public function state(): JSONResponse {
		return new JSONResponse([
			'receivers' => array_map(static fn (Receiver $r): array => [
				'id' => $r->getId(),
				'name' => $r->getName(),
				'paired' => $r->getTokenHash() !== null,
				'lastSeen' => $r->getLastSeen(),
				'version' => $r->getVersion(),
			], $this->receiverMapper->findAll()),
			'program' => ['version' => $this->program->version(), 'available' => $this->program->available()],
			'inboxes' => $this->inboxes->describeAll(),
			'microsoft' => $this->microsoft->describe(),
			'scans' => array_map(static fn (Scan $s): array => [
				'id' => $s->getId(),
				'inboxId' => $s->getInboxId(),
				'original' => $s->getOriginalName(),
				'stored' => $s->getStoredName(),
				'fileId' => $s->getFileId(),
				'size' => $s->getSize(),
				'status' => $s->getStatus(),
				'message' => $s->getMessage(),
				'time' => $s->getCreatedAt(),
			], $this->scans->latest(50)),
		]);
	}

	#[PasswordConfirmationRequired]
	public function createReceiver(string $name): JSONResponse {
		return $this->answer(fn (): array => ['code' => $this->receivers->create($name)[1]]);
	}

	#[PasswordConfirmationRequired]
	public function renewPairing(int $id): JSONResponse {
		return $this->answer(fn (): array => ['code' => $this->receivers->renewPairing($id)]);
	}

	#[PasswordConfirmationRequired]
	public function renewPassword(int $id): JSONResponse {
		return $this->answer(function () use ($id): array {
			$this->receivers->renewSmbPassword($this->receiverMapper->find($id));
			return [];
		});
	}

	#[PasswordConfirmationRequired]
	public function deleteReceiver(int $id): JSONResponse {
		return $this->answer(function () use ($id): array {
			$this->receivers->delete($id);
			return [];
		});
	}

	#[PasswordConfirmationRequired]
	public function createInbox(string $name, string $path, int $receiverId = Inbox::NO_RECEIVER, string $pattern = '', ?array $mail = null): JSONResponse {
		return $this->answer(function () use ($receiverId, $name, $path, $pattern, $mail): array {
			$inbox = $this->inboxes->create($receiverId, $name, $this->uid(), $path, $pattern, $mail);
			return $mail === null ? $this->inboxes->access($inbox->getId()) : ['id' => $inbox->getId()];
		});
	}

	#[PasswordConfirmationRequired]
	public function updateInbox(int $id, string $name, string $pattern = '', ?string $path = null, ?array $mail = null): JSONResponse {
		return $this->answer(function () use ($id, $name, $pattern, $path, $mail): array {
			$this->inboxes->update($id, $name, $pattern, $path === null ? null : $this->uid(), $path, $mail);
			return [];
		});
	}

	#[PasswordConfirmationRequired]
	public function inboxAccess(int $id): JSONResponse {
		return $this->answer(fn (): array => $this->inboxes->access($id));
	}

	/** Reads a mailbox now instead of with the next background job */
	public function fetchMail(int $id): JSONResponse {
		return $this->answer(function () use ($id): array {
			$this->fetcher->fetch($id);
			return [];
		});
	}

	#[PasswordConfirmationRequired]
	public function deleteInbox(int $id): JSONResponse {
		return $this->answer(function () use ($id): array {
			$this->inboxes->delete($id);
			return [];
		});
	}

	private function uid(): string {
		return $this->session->getUser()?->getUID() ?? throw new \LogicException('No user');
	}

	/** @param callable(): array $action */
	private function answer(callable $action): JSONResponse {
		try {
			return new JSONResponse($action());
		} catch (DoesNotExistException|NotFoundException) {
			return new JSONResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
		} catch (MailSettingsException) {
			return new JSONResponse(['error' => 'mail'], Http::STATUS_BAD_REQUEST);
		} catch (\InvalidArgumentException) {
			return new JSONResponse(['error' => 'invalid'], Http::STATUS_BAD_REQUEST);
		}
	}
}
