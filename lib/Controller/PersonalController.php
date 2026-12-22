<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Controller;

use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Service\PaperlessException;
use OCA\PaperlessDirectSearch\Service\TokenValidator;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

final class PersonalController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private ConfigService $config,
		private PaperlessClient $client,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
	) {
		parent::__construct($appName, $request);
	}

	#[FrontpageRoute(verb: 'POST', url: '/personal/token')]
	#[NoAdminRequired]
	#[PasswordConfirmationRequired(strict: false)]
	#[UserRateLimit(limit: 5, period: 60)]
	public function saveToken(#[\SensitiveParameter] string $token, string $target = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->fail('not_logged_in', Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->config->isConfigured()) {
			return $this->fail('not_configured', Http::STATUS_BAD_REQUEST);
		}
		if (!$this->isAllowed($user->getUID())) {
			return $this->fail('not_allowed', Http::STATUS_FORBIDDEN);
		}
		// The token only ever goes to the address the person saw.
		if ($target !== $this->config->getInternalUrl()) {
			return $this->fail('address_changed', Http::STATUS_CONFLICT);
		}
		if (!TokenValidator::isValid($token)) {
			return $this->fail('invalid_token', Http::STATUS_BAD_REQUEST);
		}
		try {
			if (!$this->client->testToken($token)) {
				return $this->fail('invalid_token', Http::STATUS_BAD_REQUEST);
			}
			$this->config->saveToken($user->getUID(), $token, $target);
		} catch (PaperlessException) {
			return $this->fail('unreachable', Http::STATUS_BAD_GATEWAY);
		} catch (\InvalidArgumentException) {
			return $this->fail('invalid_token', Http::STATUS_BAD_REQUEST);
		} catch (\Throwable) {
			return $this->fail('internal_error', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		return new JSONResponse(['status' => 'ok', 'configured' => true]);
	}

	#[FrontpageRoute(verb: 'DELETE', url: '/personal/token')]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function deleteToken(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->fail('not_logged_in', Http::STATUS_UNAUTHORIZED);
		}
		$this->config->deleteToken($user->getUID());
		return new JSONResponse(['status' => 'ok', 'configured' => false]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/personal/preferences')]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function savePreferences(mixed $autoSearch = null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->fail('not_logged_in', Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->isAllowed($user->getUID())) {
			return $this->fail('not_allowed', Http::STATUS_FORBIDDEN);
		}
		// No casting: "false" must never switch the search on.
		if (!is_bool($autoSearch)) {
			return $this->fail('invalid_settings', Http::STATUS_BAD_REQUEST);
		}
		$this->config->setAutoSearch($user->getUID(), $autoSearch);
		return new JSONResponse(['status' => 'ok', 'autoSearch' => $autoSearch]);
	}

	private function isAllowed(string $uid): bool {
		$groups = $this->config->getAllowedGroups();
		if ($groups === []) {
			return true;
		}
		foreach ($groups as $gid) {
			if ($this->groupManager->isInGroup($uid, $gid)) {
				return true;
			}
		}
		return false;
	}

	private function fail(string $code, int $status): JSONResponse {
		return new JSONResponse(['status' => 'error', 'code' => $code], $status);
	}
}
