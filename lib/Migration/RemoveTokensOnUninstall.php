<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Migration;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

final class RemoveTokensOnUninstall implements IRepairStep {
	public function __construct(
		private ConfigService $config,
		private IUserManager $userManager,
		private IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Remove stored Paperless tokens';
	}

	public function run(IOutput $output): void {
		$this->userManager->callForSeenUsers(function (IUser $user): void {
			$uid = $user->getUID();
			if ($this->config->hasToken($uid)) {
				$this->config->deleteToken($uid);
			}
		});
		$this->config->deleteAllUserValues();
		$this->appConfig->deleteApp(Application::APP_ID);
	}
}
