<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Settings;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\Settings\ISettings;
use OCP\Util;

final class PersonalSettings implements ISettings {
	public function __construct(
		private ConfigService $config,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addStyle(Application::APP_ID, 'settings');
		Util::addScript(Application::APP_ID, 'personal');
		$uid = $this->userSession->getUser()?->getUID();
		$allowed = $uid !== null;
		$groups = $this->config->getAllowedGroups();
		if ($allowed && $groups !== []) {
			$allowed = false;
			foreach ($groups as $gid) {
				if ($this->groupManager->isInGroup($uid, $gid)) {
					$allowed = true;
					break;
				}
			}
		}
		return new TemplateResponse(Application::APP_ID, 'personal', [
			'allowed' => $allowed,
			'configured' => $this->config->isConfigured(),
			'hasToken' => $uid !== null && $this->config->hasToken($uid),
			'needsRenewal' => $uid !== null && $this->config->tokenNeedsRenewal($uid),
			'linkBase' => $this->config->getLinkBaseUrl(),
		], '');
	}

	public function getSection(): string {
		return 'additional';
	}

	public function getPriority(): int {
		return 50;
	}
}
