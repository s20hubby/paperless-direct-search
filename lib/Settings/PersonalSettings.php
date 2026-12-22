<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Settings;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Service\UrlValidator;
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
		$configured = $this->config->isConfigured();
		$showTarget = $allowed && $configured;
		return new TemplateResponse(Application::APP_ID, 'personal', [
			'allowed' => $allowed,
			'configured' => $configured,
			'hasToken' => $uid !== null && $this->config->hasToken($uid),
			'needsRenewal' => $uid !== null && $this->config->tokenNeedsRenewal($uid),
			'linkBase' => $this->config->getLinkBaseUrl(),
			'targetUrl' => $showTarget ? $this->targetUrl() : '',
			'insecureTransport' => $showTarget && $this->config->isInsecureTransport(),
			'autoSearch' => $uid === null || $this->config->isAutoSearch($uid),
		], '');
	}

	/**
	 * The stored address, or '' if it is not one that may be shown (written around saveAdmin()).
	 */
	private function targetUrl(): string {
		$url = $this->config->getInternalUrl();
		try {
			UrlValidator::normalize($url);
		} catch (\InvalidArgumentException) {
			return '';
		}
		return $url;
	}

	public function getSection(): string {
		return 'additional';
	}

	public function getPriority(): int {
		return 50;
	}
}
