<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Listener;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IGroupManager;
use OCP\IUserSession;
use OCP\Util;

/**
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
final class LoadNewTabScript implements IEventListener {
	private bool $done = false;

	public function __construct(
		private ConfigService $config,
		private IInitialState $initialState,
		private IUserSession $userSession,
		private IGroupManager $groupManager,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeTemplateRenderedEvent) {
			return;
		}
		if (!$event->isLoggedIn()) {
			return;
		}
		if (!$this->config->isConfigured()) {
			return;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}
		$uid = $user->getUID();
		$groups = $this->config->getAllowedGroups();
		if ($groups !== []) {
			$member = false;
			foreach ($groups as $gid) {
				if ($this->groupManager->isInGroup($uid, $gid)) {
					$member = true;
					break;
				}
			}
			if (!$member) {
				return;
			}
		}
		if (!$this->config->hasToken($uid)) {
			return;
		}
		$base = $this->config->getLinkBaseUrl();
		if ($base === '') {
			return;
		}
		if ($this->done) {
			return;
		}
		$this->done = true;
		$this->initialState->provideInitialState('link_base', $base);
		Util::addScript(Application::APP_ID, 'newtab');
	}
}
