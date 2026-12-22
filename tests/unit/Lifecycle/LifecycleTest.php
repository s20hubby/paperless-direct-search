<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Lifecycle;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Listener\LoadNewTabScript;
use OCA\PaperlessDirectSearch\Listener\UserDeletedListener;
use OCA\PaperlessDirectSearch\Migration\RemoveTokensOnUninstall;
use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\User\Events\UserDeletedEvent;

/** Spec section 13 and section 2 (Application::APP_ID). */
final class LifecycleTest extends BaseTestCase {
	// --------------------------------------------------------- Application

	public function testApplicationShape(): void {
		$this->assertSame('paperless_direct_search', Application::APP_ID);
		$rc = new \ReflectionClass(Application::class);
		$this->assertTrue($rc->isSubclassOf(App::class));
		$this->assertTrue($rc->implementsInterface(IBootstrap::class));
	}

	private function app(): Application {
		// the real constructor needs a running Nextcloud container
		return (new \ReflectionClass(Application::class))->newInstanceWithoutConstructor();
	}

	public function testRegisterRegistersProviderAndListenerOnly(): void {
		$ctx = $this->createMock(IRegistrationContext::class);
		$ctx->expects($this->once())->method('registerSearchProvider')->with(PaperlessSearchProvider::class);
		// spec A15: the user-deleted listener and the new-tab script listener, nothing else
		$registered = [];
		$ctx->expects($this->exactly(2))->method('registerEventListener')->willReturnCallback(function (string $event, string $listener, int $priority = 0) use (&$registered): void {
			$registered[] = [$event, $listener];
		});
		foreach (['registerService', 'registerServiceAlias', 'registerParameter', 'registerMiddleware', 'registerCapability',
			'registerDashboardWidget', 'registerNotifierService', 'registerEventListener2'] as $m) {
			if (method_exists(IRegistrationContext::class, $m)) {
				$ctx->expects($this->never())->method($m);
			}
		}
		$this->app()->register($ctx);
		$this->assertEqualsCanonicalizing([
			[UserDeletedEvent::class, UserDeletedListener::class],
			[BeforeTemplateRenderedEvent::class, LoadNewTabScript::class],
		], $registered);
	}

	public function testBootDoesNothing(): void {
		$ctx = $this->createMock(IBootContext::class);
		foreach (get_class_methods(IBootContext::class) as $m) {
			$ctx->expects($this->never())->method($m);
		}
		$this->app()->boot($ctx);
	}

	// ----------------------------------------------------- UserDeletedListener

	private function listener(): UserDeletedListener {
		$ctor = (new \ReflectionClass(UserDeletedListener::class))->getConstructor();
		$args = [];
		foreach ($ctor?->getParameters() ?? [] as $p) {
			$n = $p->getType() instanceof \ReflectionNamedType ? $p->getType()->getName() : '';
			$args[] = $n === ConfigService::class ? $this->config() : $this->createMock($n);
		}
		return new UserDeletedListener(...$args);
	}

	public function testListenerDeletesTheDeletedUsersToken(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->saveToken('bob', self::OTHER_TOKEN, $this->config()->getInternalUrl());
		$l = $this->listener();
		$this->assertInstanceOf(IEventListener::class, $l);
		$l->handle(new UserDeletedEvent($this->user('alice')));
		$this->assertFalse($this->config()->hasToken('alice'));
		$this->assertArrayNotHasKey('token_url_hash', $this->userValues['alice'][self::APP] ?? []);
		$this->assertTrue($this->config()->hasToken('bob'));
	}

	public function testListenerDeletesEvenAnUnboundToken(): void {
		$this->configure();
		$this->seedToken('alice', self::TOKEN, 'http://old.example');
		$this->listener()->handle(new UserDeletedEvent($this->user('alice')));
		$this->assertFalse($this->config()->hasToken('alice'));
	}

	public function testListenerIgnoresOtherEvents(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->listener()->handle(new Event());
		$this->assertTrue($this->config()->hasToken('alice'));
	}

	// ---------------------------------------------- RemoveTokensOnUninstall

	/** @param list<string> $uids */
	private function step(array $uids, IAppConfigSpy $spy): RemoveTokensOnUninstall {
		$um = $this->createMock(IUserManager::class);
		$um->method('callForSeenUsers')->willReturnCallback(function (\Closure $cb) use ($uids, $spy): void {
			foreach ($uids as $uid) {
				$spy->order[] = 'visit:' . $uid;
				$cb($this->user($uid));
			}
			$spy->order[] = 'callForSeenUsers-done';
		});
		$app = $this->createMock(\OCP\IAppConfig::class);
		$app->expects($this->any())->method('deleteApp')->with('paperless_direct_search')
			->willReturnCallback(function () use ($spy): void {
				$spy->order[] = 'deleteApp';
			});
		$this->onUserWipe = static function () use ($spy): void {
			$spy->order[] = 'deleteAllUserValues';
		};
		return new RemoveTokensOnUninstall($this->config(), $um, $app);
	}

	public function testRepairStepName(): void {
		$s = $this->step([], new IAppConfigSpy());
		$this->assertInstanceOf(IRepairStep::class, $s);
		$this->assertSame('Remove stored Paperless tokens', $s->getName());
	}

	public function testRepairStepRemovesEveryStoredTokenThenTheAppConfig(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->seedToken('carol', self::OTHER_TOKEN, 'http://old.example'); // unbound token must go too
		$spy = new IAppConfigSpy();
		$this->step(['alice', 'bob', 'carol'], $spy)->run($this->createMock(IOutput::class));

		$this->assertSame([], array_filter($this->creds, static fn ($c) => $c !== []), 'no credential survives');
		$deleted = array_values(array_unique(array_map(
			static fn ($c) => $c[1],
			array_filter($this->credCalls, static fn ($c) => $c[0] === 'delete'),
		)));
		sort($deleted);
		$this->assertSame(['alice', 'carol'], $deleted, 'bob has no token: no delete call for him');
		$this->assertSame('deleteApp', end($spy->order), 'app config is removed last');
		$this->assertSame(1, count(array_keys($spy->order, 'deleteApp', true)), 'deleteApp exactly once');
		$this->assertLessThan(array_search('deleteApp', $spy->order, true), array_search('callForSeenUsers-done', $spy->order, true));
	}

	public function testRepairStepWithoutUsersStillDeletesAppConfig(): void {
		$spy = new IAppConfigSpy();
		$this->step([], $spy)->run($this->createMock(IOutput::class));
		$this->assertSame(['callForSeenUsers-done', 'deleteAllUserValues', 'deleteApp'], $spy->order);
	}

	/** 0.3.0 A35: the switch of users without a token goes away too. */
	public function testRepairStepRemovesAllUserValuesAfterTheLoopAndBeforeTheAppConfig(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->userValues['bob'][self::APP]['auto_search'] = '0';
		$this->userValues['unseen'][self::APP]['auto_search'] = '1';
		$spy = new IAppConfigSpy();
		$this->step(['alice', 'bob'], $spy)->run($this->createMock(IOutput::class));
		$this->assertSame([self::APP], $this->userWipes);
		$this->assertSame(['callForSeenUsers-done', 'deleteAllUserValues', 'deleteApp'], array_slice($spy->order, -3));
		foreach ($this->userValues as $uid => $apps) {
			$this->assertSame([], $apps[self::APP] ?? [], $uid);
		}
		$this->assertContains(['delete', 'alice', self::CRED_ID], $this->credCalls, 'tokens are still deleted one by one');
	}
}

/** Tiny recorder shared with closures. */
final class IAppConfigSpy {
	/** @var list<string> */
	public array $order = [];
}
