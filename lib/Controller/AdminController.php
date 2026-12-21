<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Controller;

use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class AdminController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private ConfigService $config,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param list<string> $groups
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/settings')]
	#[PasswordConfirmationRequired(strict: false)]
	#[UserRateLimit(limit: 10, period: 60)]
	public function save(string $internalUrl, string $publicUrl, bool $allowLocal, array $groups): JSONResponse {
		try {
			$this->config->saveAdmin($internalUrl, $publicUrl, $allowLocal, $groups);
		} catch (\InvalidArgumentException) {
			return new JSONResponse(['status' => 'error', 'code' => 'invalid_settings'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['status' => 'ok']);
	}
}
