<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\AppInfo;

use OCA\PaperlessDirectSearch\Listener\LoadNewTabScript;
use OCA\PaperlessDirectSearch\Listener\UserDeletedListener;
use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'paperless_direct_search';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerSearchProvider(PaperlessSearchProvider::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, LoadNewTabScript::class);
	}

	public function boot(IBootContext $context): void {
	}
}
