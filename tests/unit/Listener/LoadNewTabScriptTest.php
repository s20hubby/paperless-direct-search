<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Listener;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Listener\LoadNewTabScript;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec A15 / S11: the listener that hands the link base to js/newtab.js. */
final class LoadNewTabScriptTest extends BaseTestCase {
	/** @var list<array{0: string, 1: mixed}> */
	private array $provided = [];
	/** @var list<string> */
	private array $lazy = [];
	/** The user the session reports; null = nobody. */
	private ?IUser $sessionUser = null;

	protected function setUp(): void {
		parent::setUp();
		$this->provided = [];
		$this->lazy = [];
		$this->sessionUser = $this->user('alice');
		$this->resetScripts();
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('alice');
	}

	protected function tearDown(): void {
		$this->resetScripts();
		parent::tearDown();
	}

	/** OCP\Util keeps the scripts in private statics; the stub in tests/stubs/OC.php makes addScript callable. */
	private function resetScripts(): void {
		$rc = new \ReflectionClass(\OCP\Util::class);
		foreach (['scripts', 'scriptDeps'] as $name) {
			$rc->getProperty($name)->setValue(null, []);
		}
	}

	/** @return list<string> every script path added, minus translation files */
	private function scripts(): array {
		$all = (new \ReflectionClass(\OCP\Util::class))->getProperty('scripts')->getValue();
		$out = [];
		foreach ($all as $app => $paths) {
			foreach ($paths as $p) {
				if (!str_contains((string)$p, 'l10n')) {
					$out[] = $p;
				}
			}
		}
		return $out;
	}

	private function initialState(): IInitialState {
		$s = $this->createMock(IInitialState::class);
		$s->method('provideInitialState')->willReturnCallback(function (string $key, $data): void {
			$this->provided[] = [$key, $data];
		});
		$s->method('provideLazyInitialState')->willReturnCallback(function (string $key): void {
			$this->lazy[] = $key;
		});
		return $s;
	}

	private function listener(): LoadNewTabScript {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(fn () => $this->sessionUser);
		return new LoadNewTabScript($this->config(), $this->initialState(), $session, $this->groupManager());
	}

	private function event(bool $loggedIn = true): BeforeTemplateRenderedEvent {
		return new BeforeTemplateRenderedEvent($loggedIn, new TemplateResponse('core', 'layout.user'));
	}

	private function assertNothingHappened(string $why): void {
		$this->assertSame([], $this->provided, $why . ': no initial state');
		$this->assertSame([], $this->lazy, $why . ': no lazy initial state');
		$this->assertSame([], $this->scripts(), $why . ': no script');
	}

	// -------------------------------------------------------------------- shape

	public function testShape(): void {
		$rc = new \ReflectionClass(LoadNewTabScript::class);
		$this->assertTrue($rc->isFinal());
		$this->assertTrue($rc->implementsInterface(IEventListener::class));
		$sig = [];
		foreach ($rc->getConstructor()?->getParameters() ?? [] as $p) {
			$sig[] = (string)$p->getType();
		}
		$this->assertSame([ConfigService::class, IInitialState::class, IUserSession::class, IGroupManager::class], $sig, 'constructor (ConfigService, IInitialState, IUserSession, IGroupManager), spec A19.1');
		$h = $rc->getMethod('handle');
		$this->assertTrue($h->isPublic());
		$this->assertSame('void', (string)$h->getReturnType());
		$this->assertSame(['event'], array_map(static fn (\ReflectionParameter $p) => $p->getName(), $h->getParameters()));
		$this->assertSame(Event::class, (string)$h->getParameters()[0]->getType());
	}

	public function testHasAPrivateBooleanGuardPerInstance(): void {
		$bools = [];
		foreach ((new \ReflectionClass(LoadNewTabScript::class))->getProperties() as $p) {
			if ($p->getType() instanceof \ReflectionNamedType && $p->getType()->getName() === 'bool') {
				$bools[] = $p;
			}
		}
		$this->assertCount(1, $bools, 'one bool guard');
		$this->assertTrue($bools[0]->isPrivate());
		$this->assertFalse($bools[0]->isStatic(), 'per instance (= per request in Nextcloud), not process-wide');
	}

	// ------------------------------------------------------------ early returns

	public static function foreignEvents(): array {
		return [
			'plain Event' => [new Event()],
			'unrelated subclass that quacks like the right one' => [new class extends Event {
				public function isLoggedIn(): bool {
					return true;
				}
			}],
		];
	}

	#[DataProvider('foreignEvents')]
	public function testIgnoresOtherEvents(Event $e): void {
		$this->listener()->handle($e);
		$this->assertNothingHappened('foreign event');
	}

	public function testNotLoggedInDoesNothing(): void {
		$this->listener()->handle($this->event(false));
		$this->assertNothingHappened('not logged in');
	}

	public function testNotConfiguredDoesNothing(): void {
		$this->configure('');
		$this->listener()->handle($this->event());
		$this->assertNothingHappened('not configured');
	}

	public function testNotConfiguredEvenWithAPublicUrlDoesNothing(): void {
		$this->configure('', self::PUBLIC_URL);
		$this->assertFalse($this->config()->isConfigured());
		$this->listener()->handle($this->event());
		$this->assertNothingHappened('public URL without internal URL');
	}

	public function testNothingEverTouchesTheNetworkOrTheTokenOrWritesConfig(): void {
		$l = $this->listener();
		$l->handle($this->event(false));
		$l->handle($this->event());
		$this->assertSame([], $this->requests);
		$this->assertSame(0, $this->newClientCalls);
		$this->assertSame([], array_filter($this->credCalls, static fn (array $c) => $c[0] !== 'retrieve'), 'no credential is written or deleted');
		$this->assertSame([], $this->userValueReads, 'getToken (which reads the URL binding) is never called');
		$this->assertSame([], $this->appWrites);
		$this->assertSame([], $this->logger->records);
		$this->assertSame([], $this->groupChecks, 'no groups configured: no group lookup');
		$this->assertSame([], $this->cacheSets);
	}

	// ---------------------------------------------------------------- A19.1

	private function retrieves(): int {
		return count(array_filter($this->credCalls, static fn (array $c) => $c[0] === 'retrieve'));
	}

	public function testNoUserInTheSessionDoesNothing(): void {
		$this->sessionUser = null;
		$this->listener()->handle($this->event());
		$this->assertNothingHappened('no user');
		$this->assertSame(0, $this->retrieves());
	}

	public function testUserOutsideAllAllowedGroupsGetsNothing(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family', 'admins']);
		$this->userGroups['alice'] = ['other'];
		$this->listener()->handle($this->event());
		$this->assertNothingHappened('not in an allowed group');
		$this->assertSame([['alice', 'family'], ['alice', 'admins']], $this->groupChecks);
		$this->assertSame(0, $this->retrieves(), 'the group check comes before the token check');
	}

	public function testMemberOfAnyAllowedGroupWithTokenGetsTheScript(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family', 'admins']);
		$this->userGroups['alice'] = ['admins'];
		$this->listener()->handle($this->event());
		$this->assertSame([['link_base', self::PUBLIC_URL]], $this->provided);
		$this->assertSame(['paperless_direct_search/js/newtab'], $this->scripts());
		$this->assertSame([['alice', 'family'], ['alice', 'admins']], $this->groupChecks);
	}

	public function testGroupCheckUsesTheSessionUsersUid(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family']);
		$this->sessionUser = $this->user('bob');
		$this->seedToken('bob');
		$this->userGroups['bob'] = ['family'];
		$this->listener()->handle($this->event());
		$this->assertSame([['bob', 'family']], $this->groupChecks);
		$this->assertCount(1, $this->provided);
	}

	public function testUserWithoutATokenGetsNothing(): void {
		$this->sessionUser = $this->user('bob');
		$this->listener()->handle($this->event());
		$this->assertNothingHappened('no token for this user');
		$this->assertSame(1, $this->retrieves(), 'hasToken asked once');
	}

	public function testOtherUsersTokenDoesNotCount(): void {
		$this->sessionUser = $this->user('carol');
		$this->listener()->handle($this->event());
		$this->assertNothingHappened('only bob/alice have tokens');
		$this->assertSame([['retrieve', 'carol', self::CRED_ID]], $this->credCalls);
	}

	public function testNoGroupsAndATokenProvides(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, []);
		$this->listener()->handle($this->event());
		$this->assertCount(1, $this->provided);
		$this->assertSame([], $this->groupChecks);
	}

	public function testCredentialManagerFailureIsNoTokenAndDoesNotThrow(): void {
		$this->retrieveThrows = new \Error('decrypt');
		$this->listener()->handle($this->event());
		$this->assertNothingHappened('credential store broken');
	}

	public function testGetTokenIsNeverCalledNoDecryptionPerPage(): void {
		$this->listener()->handle($this->event());
		$this->assertCount(1, $this->provided);
		$this->assertSame(1, $this->retrieves(), 'hasToken only: exactly one credential lookup, no second one from getToken');
		$this->assertSame([], $this->userValueReads, 'getToken would read the token URL binding');
		$this->assertSame([], $this->requests);
	}

	public function testOrderEarlierChecksShortCircuitLaterOnes(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family']);
		$this->listener()->handle($this->event(false));
		$this->configure('', self::PUBLIC_URL, false, ['family']);
		$this->listener()->handle($this->event());
		$this->assertSame([], $this->groupChecks, 'not logged in / not configured return before any group lookup');
		$this->assertSame([], $this->credCalls);
		$this->sessionUser = null;
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family']);
		$this->listener()->handle($this->event());
		$this->assertSame([], $this->groupChecks, 'no user returns before any group lookup');
	}

	// ---------------------------------------------------------------- happy path

	public function testProvidesTheLinkBaseAndAddsTheScript(): void {
		$this->listener()->handle($this->event());
		$this->assertSame([['link_base', self::PUBLIC_URL]], $this->provided);
		$this->assertSame(['paperless_direct_search/js/newtab'], $this->scripts());
		$this->assertSame([], $this->lazy);
	}

	public function testHandlingTwiceProvidesAndAddsOnlyOnce(): void {
		$l = $this->listener();
		$l->handle($this->event());
		$l->handle($this->event());
		$l->handle($this->event());
		$this->assertSame([['link_base', self::PUBLIC_URL]], $this->provided);
		$this->assertSame(['paperless_direct_search/js/newtab'], $this->scripts());
	}

	public function testEarlyReturnsDoNotConsumeTheGuard(): void {
		$l = $this->listener();
		$l->handle($this->event(false));
		$l->handle(new Event());
		$this->assertNothingHappened('early returns');
		$l->handle($this->event());
		$this->assertSame([['link_base', self::PUBLIC_URL]], $this->provided);
		$this->assertSame(['paperless_direct_search/js/newtab'], $this->scripts());
		$l->handle($this->event(false));
		$l->handle($this->event());
		$this->assertCount(1, $this->provided);
	}

	public function testNotConfiguredFirstThenConfiguredStillWorks(): void {
		$this->configure('');
		$l = $this->listener();
		$l->handle($this->event());
		$this->assertNothingHappened('not configured');
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$l->handle($this->event());
		$this->assertSame([['link_base', self::PUBLIC_URL]], $this->provided);
	}

	public static function bases(): array {
		return [
			'public url' => [self::INTERNAL, 'https://paperless.example.org', 'https://paperless.example.org'],
			'public url with subpath' => [self::INTERNAL, 'https://example.org/paperless', 'https://example.org/paperless'],
			'falls back to the internal url' => ['http://192.0.2.10:8000', '', 'http://192.0.2.10:8000'],
			'internal with subpath' => ['https://paperless.example.org/sub', '', 'https://paperless.example.org/sub'],
		];
	}

	#[DataProvider('bases')]
	public function testProvidesExactlyGetLinkBaseUrl(string $internal, string $public, string $expected): void {
		$this->configure($internal, $public);
		$this->assertSame($expected, $this->config()->getLinkBaseUrl(), 'precondition');
		$this->listener()->handle($this->event());
		$this->assertSame([['link_base', $expected]], $this->provided);
		$this->assertIsString($this->provided[0][1], 'a plain string, not an array or object');
	}

	public function testTheInternalUrlIsNotLeakedWhenAPublicUrlExists(): void {
		$this->listener()->handle($this->event());
		$this->assertStringNotContainsString('192.0.2.10', json_encode($this->provided, JSON_THROW_ON_ERROR));
	}

	public function testNothingTokenOrUserRelatedIsProvided(): void {
		$this->listener()->handle($this->event());
		$this->assertCount(1, $this->provided, 'exactly one key');
		$blob = json_encode($this->provided, JSON_THROW_ON_ERROR);
		foreach ([self::TOKEN, 'LEAKTOKEN', 'alice', 'token', 'uid', Application::APP_ID . '.token'] as $needle) {
			$this->assertStringNotContainsString($needle, $blob, $needle);
		}
		$this->assertSame(1, count(array_filter($this->credCalls, static fn (array $c) => $c[0] === 'retrieve')), 'only the lookup of hasToken');
		$this->assertSame([], $this->userValueReads);
	}

	public function testTheScriptNameIsTheOneTheSpecNames(): void {
		$this->assertFileExists(PDS_APP_ROOT . '/js/newtab.js', 'addScript(APP_ID, "newtab") loads js/newtab.js');
		$this->listener()->handle($this->event());
		$this->assertSame(['paperless_direct_search/js/newtab'], $this->scripts());
	}

	public function testTwoListenerInstancesDoNotShareTheGuard(): void {
		$this->listener()->handle($this->event());
		$this->resetScripts();
		$this->provided = [];
		$this->listener()->handle($this->event());
		$this->assertSame([['link_base', self::PUBLIC_URL]], $this->provided, 'the guard is per instance');
	}
}
