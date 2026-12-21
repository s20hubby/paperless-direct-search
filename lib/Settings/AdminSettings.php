<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Settings;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;
use OCP\Util;

final class AdminSettings implements ISettings {
	public function __construct(private ConfigService $config) {
	}

	public function getForm(): TemplateResponse {
		Util::addStyle(Application::APP_ID, 'settings');
		Util::addScript(Application::APP_ID, 'admin');
		return new TemplateResponse(Application::APP_ID, 'admin', [
			'internalUrl' => $this->config->getInternalUrl(),
			'publicUrl' => $this->config->getPublicUrl(),
			'allowLocal' => $this->config->allowLocal(),
			'insecureTransport' => $this->config->isInsecureTransport(),
			'groups' => $this->config->getAllowedGroups(),
		], '');
	}

	public function getSection(): string {
		return 'additional';
	}

	public function getPriority(): int {
		return 50;
	}
}
