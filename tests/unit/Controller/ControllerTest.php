<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Controller;

use OCA\PaperlessDirectSearch\Controller\AdminController;
use OCA\PaperlessDirectSearch\Controller\PersonalController;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec section 11; S4, S6, S7. */
final class ControllerTest extends BaseTestCase {
	private const FORBIDDEN_ATTRIBUTES = [
		'OCP\AppFramework\Http\Attribute\PublicPage',
		'OCP\AppFramework\Http\Attribute\NoCSRFRequired',
		'OCP\AppFramework\Http\Attribute\NoTwoFactorRequired',
		'OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting',
		'OCP\AppFramework\Http\Attribute\AnonRateLimit',
		'OCP\AppFramework\Http\Attribute\CORS',
		'OCP\AppFramework\Http\Attribute\ApiRoute',
		'OCP\AppFramework\Http\Attribute\ExAppRequired',
		'OCP\AppFramework\Http\Attribute\AppApiAdminAccessWithoutUser',
		'OCP\AppFramework\Http\Attribute\NoSameSiteCookieRequired',
		'OCP\AppFramework\Http\Attribute\StrictCookiesRequired',
	];

	private ?object $currentUser = null;
	private int $sessionCalls = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->currentUser = $this->user('alice');
		$this->configure();
	}

	private function userSession(bool $loggedIn = true): IUserSession {
		$s = $this->createMock(IUserSession::class);
		$s->method('getUser')->willReturnCallback(function () use ($loggedIn) {
			$this->sessionCalls++;
			return $loggedIn ? $this->currentUser : null;
		});
		$s->method('isLoggedIn')->willReturn($loggedIn);
		return $s;
	}

	private function admin(): AdminController {
		return new AdminController(self::APP, $this->createMock(IRequest::class), $this->config());
	}

	private function personal(bool $loggedIn = true): PersonalController {
		return new PersonalController(
			self::APP,
			$this->createMock(IRequest::class),
			$this->config(),
			$this->client(),
			$this->userSession($loggedIn),
			$this->groupManager(),
		);
	}

	/** @return list<class-string> attribute class names of a method */
	private function attrs(string $class, string $method): array {
		$names = array_map(
			static fn (\ReflectionAttribute $a) => ltrim($a->getName(), '\\'),
			(new \ReflectionMethod($class, $method))->getAttributes(),
		);
		sort($names);
		return $names;
	}

	private function attr(string $class, string $method, string $attrClass): object {
		$found = (new \ReflectionMethod($class, $method))->getAttributes($attrClass);
		$this->assertCount(1, $found, $attrClass . ' on ' . $method);
		return $found[0]->newInstance();
	}

	private function body(JSONResponse $r): string {
		return (string)json_encode($r->getData());
	}

	// ------------------------------------------------------------ structure

	public function testControllersExtendControllerAndAreWiredCorrectly(): void {
		$this->assertTrue(is_subclass_of(AdminController::class, Controller::class));
		$this->assertTrue(is_subclass_of(PersonalController::class, Controller::class));
		$this->assertSame(
			['appName', 'request', 'config'],
			array_slice(array_map(static fn ($p) => $p->getName(), (new \ReflectionMethod(AdminController::class, '__construct'))->getParameters()), 0, 3),
		);
	}

	public function testOnlySpecifiedPublicMethodsAreDeclared(): void {
		$declared = static function (string $class): array {
			$m = [];
			foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $rm) {
				if ($rm->getDeclaringClass()->getName() === $class && !$rm->isConstructor()) {
					$m[] = $rm->getName();
				}
			}
			sort($m);
			return $m;
		};
		$this->assertSame(['save'], $declared(AdminController::class));
		$this->assertSame(['deleteToken', 'savePreferences', 'saveToken'], $declared(PersonalController::class));
	}

	public function testNoForbiddenAttributesOnClassOrMethods(): void {
		foreach ([AdminController::class, PersonalController::class] as $class) {
			$rc = new \ReflectionClass($class);
			$names = array_map(static fn ($a) => ltrim($a->getName(), '\\'), $rc->getAttributes());
			$this->assertSame([], $names, $class . ' must carry no class-level attributes');
			foreach ($rc->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
				if ($m->getDeclaringClass()->getName() !== $class) {
					continue;
				}
				foreach ($this->attrs($class, $m->getName()) as $name) {
					$this->assertNotContains($name, self::FORBIDDEN_ATTRIBUTES, $class . '::' . $m->getName());
				}
				// legacy docblock annotations still work in some Nextcloud versions
				$doc = (string)$m->getDocComment() . (string)$rc->getDocComment();
				$this->assertDoesNotMatchRegularExpression(
					'/@(PublicPage|NoCSRFRequired|NoTwoFactorRequired|AuthorizedAdminSetting|NoAdminRequired|AnonRateLimit|CORS)\b/',
					$doc,
				);
			}
		}
	}

	// --------------------------------------------------------- attributes

	public function testAdminSaveAttributesExactly(): void {
		$this->assertSame(
			[
				FrontpageRoute::class,
				PasswordConfirmationRequired::class,
				UserRateLimit::class,
			],
			$this->attrs(AdminController::class, 'save'),
			'admin endpoint: route + password confirmation + rate limit only; admin-only is the default',
		);
		$route = $this->attr(AdminController::class, 'save', FrontpageRoute::class);
		$this->assertSame('POST', $route->getVerb());
		$this->assertSame('/admin/settings', $route->getUrl());
		$this->assertFalse($this->attr(AdminController::class, 'save', PasswordConfirmationRequired::class)->getStrict());
		$rl = $this->attr(AdminController::class, 'save', UserRateLimit::class);
		$this->assertSame([10, 60], [$rl->getLimit(), $rl->getPeriod()]);
	}

	public function testPersonalSaveTokenAttributesExactly(): void {
		$this->assertSame(
			[
				FrontpageRoute::class,
				NoAdminRequired::class,
				PasswordConfirmationRequired::class,
				UserRateLimit::class,
			],
			$this->attrs(PersonalController::class, 'saveToken'),
		);
		$route = $this->attr(PersonalController::class, 'saveToken', FrontpageRoute::class);
		$this->assertSame('POST', $route->getVerb());
		$this->assertSame('/personal/token', $route->getUrl());
		$this->assertFalse($this->attr(PersonalController::class, 'saveToken', PasswordConfirmationRequired::class)->getStrict());
		$rl = $this->attr(PersonalController::class, 'saveToken', UserRateLimit::class);
		$this->assertSame([5, 60], [$rl->getLimit(), $rl->getPeriod()]);
	}

	public function testPersonalDeleteTokenAttributesExactly(): void {
		$this->assertSame(
			[
				FrontpageRoute::class,
				NoAdminRequired::class,
				UserRateLimit::class,
			],
			$this->attrs(PersonalController::class, 'deleteToken'),
		);
		$route = $this->attr(PersonalController::class, 'deleteToken', FrontpageRoute::class);
		$this->assertSame('DELETE', $route->getVerb());
		$this->assertSame('/personal/token', $route->getUrl());
		$rl = $this->attr(PersonalController::class, 'deleteToken', UserRateLimit::class);
		$this->assertSame([10, 60], [$rl->getLimit(), $rl->getPeriod()]);
	}

	public function testEveryControllerMethodHasExactlyOneRouteAndARateLimit(): void {
		foreach ([[AdminController::class, 'save'], [PersonalController::class, 'saveToken'], [PersonalController::class, 'deleteToken'], [PersonalController::class, 'savePreferences']] as [$c, $m]) {
			$this->needs($c, $m);
			$this->assertCount(1, (new \ReflectionMethod($c, $m))->getAttributes(FrontpageRoute::class), $c . '::' . $m);
			$this->assertCount(1, (new \ReflectionMethod($c, $m))->getAttributes(UserRateLimit::class, \ReflectionAttribute::IS_INSTANCEOF), $c . '::' . $m);
		}
	}

	public function testMethodSignatures(): void {
		$sig = static function (string $c, string $m): array {
			$rm = new \ReflectionMethod($c, $m);
			$p = [];
			foreach ($rm->getParameters() as $param) {
				$p[$param->getName()] = (string)$param->getType();
			}
			return [$p, (string)$rm->getReturnType()];
		};
		$this->assertSame([['internalUrl' => 'string', 'publicUrl' => 'string', 'allowLocal' => 'bool', 'groups' => 'array', 'allowHttp' => 'bool'], JSONResponse::class], $sig(AdminController::class, 'save'));
		$allowHttp = (new \ReflectionMethod(AdminController::class, 'save'))->getParameters()[4];
		$this->assertTrue($allowHttp->isDefaultValueAvailable());
		$this->assertFalse($allowHttp->getDefaultValue());
		$this->assertSame([['token' => 'string', 'target' => 'string'], JSONResponse::class], $sig(PersonalController::class, 'saveToken'));
		$this->needs(PersonalController::class, 'savePreferences');
		$this->assertSame([['autoSearch' => 'mixed'], JSONResponse::class], $sig(PersonalController::class, 'savePreferences'));
		$this->assertNull((new \ReflectionMethod(PersonalController::class, 'savePreferences'))->getParameters()[0]->getDefaultValue());
		$this->assertSame('', (new \ReflectionMethod(PersonalController::class, 'saveToken'))->getParameters()[1]->getDefaultValue());
		$this->assertSame([[], JSONResponse::class], $sig(PersonalController::class, 'deleteToken'));
	}

	// -------------------------------------------------------- AdminController

	public function testAdminSaveSuccess(): void {
		$r = $this->admin()->save(' HTTP://192.0.2.10:8000/ ', 'https://paperless.example.org/', true, ['family'], true);
		$this->assertSame(Http::STATUS_OK, $r->getStatus());
		$this->assertSame(['status' => 'ok'], $r->getData());
		$this->assertSame('http://192.0.2.10:8000', $this->appValues[self::APP]['internal_url']);
		$this->assertSame('https://paperless.example.org', $this->appValues[self::APP]['public_url']);
		$this->assertTrue($this->appValues[self::APP]['allow_local']);
		$this->assertSame(['family'], $this->appValues[self::APP]['allowed_groups']);
	}

	public static function badSettings(): array {
		return [
			'empty internal' => ['', '', []],
			'ftp internal' => ['ftp://x', '', []],
			'userinfo' => ['http://u:p@x', '', []],
			'javascript' => ['javascript:alert(1)', '', []],
			'xss in url' => ['<script>alert(1)</script>', '', []],
			'bad public' => [self::INTERNAL, 'http://x/?a=1', []],
			'newline group' => [self::INTERNAL, '', ["a\nb"]],
			'too many groups' => [self::INTERNAL, '', array_map(static fn ($i) => 'g' . $i, range(1, 21))],
			'long group' => [self::INTERNAL, '', [str_repeat('x', 65)]],
		];
	}

	#[DataProvider('badSettings')]
	public function testAdminSaveRejectsBadInputWith400AndNoEcho(string $internal, string $public, array $groups): void {
		$r = $this->admin()->save($internal, $public, false, $groups);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'invalid_settings'], $r->getData());
		$this->assertStringNotContainsString('script', $this->body($r), 'input must not be reflected');
	}

	public function testAdminSaveDoesNotChangeUrlOnInvalidInternalUrl(): void {
		$this->admin()->save('ftp://evil', '', false, []);
		$this->assertSame(self::INTERNAL, $this->appValues[self::APP]['internal_url']);
	}

	public function testAdminUrlChangeUnbindsStoredTokensEndToEnd(): void {
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->admin()->save('http://attacker.example:8000', '', false, [], true);
		$this->assertNull($this->config()->getToken('alice'));
	}

	// ---------------------------------------------------- PersonalController

	public function testSaveTokenNotLoggedIn(): void {
		$r = $this->personal(false)->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'not_logged_in'], $r->getData());
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->creds);
		$this->assertStringNotContainsString(self::TOKEN, $this->body($r));
	}

	public function testSaveTokenNotConfigured(): void {
		$this->configure('');
		$this->respond(200, '');
		$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'not_configured'], $r->getData());
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->creds);
		$this->assertStringNotContainsString(self::TOKEN, $this->body($r));
	}

	public static function badTokens(): array {
		return [
			'empty' => [''],
			'short' => ['short'],
			'newline' => [str_repeat('a', 40) . "\n"],
			'crlf injection' => [str_repeat('a', 40) . "\r\nX-Evil: 1"],
			'space' => [str_repeat('a', 20) . ' ' . str_repeat('a', 20)],
			'too long' => [str_repeat('a', 129)],
			'token prefix' => ['Token ' . str_repeat('a', 40)],
		];
	}

	#[DataProvider('badTokens')]
	public function testSaveTokenInvalidFormatMakesNoRequest(string $token): void {
		$this->respond(200, '');
		$r = $this->personal()->saveToken($token, $this->config()->getInternalUrl());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'invalid_token'], $r->getData());
		$this->assertSame([], $this->requests, 'a malformed token must never be sent upstream');
		$this->assertSame([], $this->creds);
		if ($token !== '') {
			$this->assertStringNotContainsString(trim($token), $this->body($r));
		}
	}

	#[DataProvider('authStatuses')]
	public function testSaveTokenRejectedByPaperless(int $status): void {
		$this->respond($status, '');
		$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'invalid_token'], $r->getData());
		$this->assertSame([], $this->creds, 'a rejected token must not be stored');
		$this->assertSame([], $this->userValues);
		$this->assertStringNotContainsString(self::TOKEN, $this->body($r));
	}

	public static function authStatuses(): array {
		return [[401], [403]];
	}

	public function testSaveTokenUpstreamProblemsAre502Unreachable(): void {
		$scenarios = [
			fn () => $this->respond(500, 'LEAKBODY'),
			fn () => $this->respond(404, ''),
			fn () => $this->respond(302, '', ['Location' => 'http://evil.example/']),
			fn () => $this->respond(200, str_repeat(' ', 3_000_000)),
			fn () => $this->respondThrows(new \RuntimeException('connect to http://192.0.2.10:8000 with ' . self::TOKEN)),
		];
		foreach ($scenarios as $i => $setup) {
			$setup();
			$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
			$this->assertSame(Http::STATUS_BAD_GATEWAY, $r->getStatus(), 'scenario ' . $i);
			$this->assertSame(['status' => 'error', 'code' => 'unreachable'], $r->getData());
			$body = $this->body($r);
			foreach ([self::TOKEN, 'LEAKTOKEN', 'LEAKBODY', '192.0.2.10', 'evil.example'] as $needle) {
				$this->assertStringNotContainsString($needle, $body);
			}
			$this->assertSame([], $this->creds, 'nothing stored on upstream error');
		}
	}

	public function testSaveTokenSuccess(): void {
		$this->respond(200, '');
		$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(Http::STATUS_OK, $r->getStatus());
		$this->assertSame(['status' => 'ok', 'configured' => true], $r->getData());
		$this->assertStringNotContainsString(self::TOKEN, $this->body($r));
		$this->assertStringNotContainsString('LEAKTOKEN', $this->body($r));
		$this->assertSame(self::TOKEN, $this->creds['alice'][self::CRED_ID]);
		$this->assertSame(hash('sha256', self::INTERNAL), $this->userValues['alice'][self::APP]['token_url_hash']);

		$this->assertCount(1, $this->requests);
		$this->assertSame('http://192.0.2.10:8000/api/documents/', $this->requests[0]['uri']);
		$this->assertSame(['page_size' => 1, 'fields' => 'id'], $this->requests[0]['options']['query']);
		$this->assertSame(false, $this->requests[0]['options']['allow_redirects']);
		$this->assertSame('Token ' . self::TOKEN, $this->requests[0]['options']['headers']['Authorization']);
	}

	public function testSaveTokenStoresForTheSessionUserOnly(): void {
		$this->currentUser = $this->user('bob');
		$this->respond(200, '');
		$this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertArrayHasKey('bob', $this->creds);
		$this->assertArrayNotHasKey('alice', $this->creds);
	}

	public function testSaveTokenResponseNeverContainsTokenInAnyBranch(): void {
		$responses = [];
		$this->respond(200, '');
		$responses[] = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->respond(401, '');
		$responses[] = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->respond(500, '');
		$responses[] = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$responses[] = $this->personal(false)->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$responses[] = $this->personal()->saveToken(self::TOKEN . "\n", $this->config()->getInternalUrl());
		$this->configure('');
		$responses[] = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		foreach ($responses as $r) {
			$this->assertInstanceOf(JSONResponse::class, $r);
			$this->assertStringNotContainsString('LEAKTOKEN', $this->body($r));
			$this->assertStringNotContainsString('abcdefghij', $this->body($r));
			$this->assertStringNotContainsString('LEAKTOKEN', $this->logger->dump());
		}
	}

	public function testErrorBodiesHaveExactlyStatusAndCode(): void {
		$this->configure('');
		$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(['status', 'code'], array_keys($r->getData()));
	}

	public function testDeleteToken(): void {
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->saveToken('bob', self::OTHER_TOKEN, $this->config()->getInternalUrl());
		$r = $this->personal()->deleteToken();
		$this->assertSame(Http::STATUS_OK, $r->getStatus());
		$this->assertSame(['status' => 'ok', 'configured' => false], $r->getData());
		$this->assertFalse($this->config()->hasToken('alice'));
		$this->assertTrue($this->config()->hasToken('bob'), 'only the session user is affected');
		$this->assertSame([], $this->requests, 'deleting must not contact Paperless');
	}

	// ------------------------------------------------ A2 / A7 additions

	public function testSaveTokenStoreFailureIs500InternalErrorWithoutLeaks(): void {
		$this->respond(200, '');
		foreach ([new \RuntimeException('db down ' . self::TOKEN), new \Error('boom ' . self::TOKEN), new \TypeError('x')] as $ex) {
			$this->storeThrows = $ex;
			$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
			$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $r->getStatus());
			$this->assertSame(['status' => 'error', 'code' => 'internal_error'], $r->getData());
			$this->assertStringNotContainsString('LEAKTOKEN', $this->body($r));
			$this->assertStringNotContainsString('db down', $this->body($r));
			$this->assertStringNotContainsString('LEAKTOKEN', $this->logger->dump());
		}
	}

	public function testSaveTokenNotAllowedWithoutAnyClientCall(): void {
		$this->configure(self::INTERNAL, '', false, ['family', 'admins']);
		$this->userGroups['alice'] = ['other'];
		$this->respond(200, '');
		$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(Http::STATUS_FORBIDDEN, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'not_allowed'], $r->getData());
		$this->assertSame([], $this->requests, 'no request before the group check passes');
		$this->assertSame(0, $this->newClientCalls);
		$this->assertSame([], $this->creds);
		$this->assertContains(['alice', 'family'], $this->groupChecks);
		$this->assertStringNotContainsString('LEAKTOKEN', $this->body($r));
	}

	public function testSaveTokenAllowedWhenInOneOfTheGroups(): void {
		$this->configure(self::INTERNAL, '', false, ['family', 'admins']);
		$this->userGroups['alice'] = ['admins'];
		$this->respond(200, '');
		$r = $this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(Http::STATUS_OK, $r->getStatus());
		$this->assertSame(self::TOKEN, $this->creds['alice'][self::CRED_ID]);
	}

	public function testSaveTokenWithoutGroupRestrictionDoesNoGroupLookup(): void {
		$this->respond(200, '');
		$this->personal()->saveToken(self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame([], $this->groupChecks);
	}

	public function testPersonalControllerTakesGroupManagerAsLastArgument(): void {
		$params = (new \ReflectionMethod(PersonalController::class, '__construct'))->getParameters();
		$last = end($params);
		$this->assertSame(\OCP\IGroupManager::class, (string)$last->getType());
	}

	// ------------------------------------------------ 0.3.0: A33 target address

	/** @return array<string, array{0: string}> */
	public static function wrongTargets(): array {
		return [
			'empty' => [''],
			'other host' => ['http://attacker.example:8000'],
			'other case' => ['HTTP://192.0.2.10:8000'],
			'trailing slash' => ['http://192.0.2.10:8000/'],
			'trailing space' => ['http://192.0.2.10:8000 '],
			'public url' => [self::PUBLIC_URL],
			'other scheme' => ['https://192.0.2.10:8000'],
		];
	}

	#[DataProvider('wrongTargets')]
	public function testSaveTokenForAnotherAddressIs409AndGoesNowhere(string $target): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->respond(200, '');
		$r = $this->personal()->saveToken(self::TOKEN, $target);
		$this->assertSame(Http::STATUS_CONFLICT, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'address_changed'], $r->getData());
		$this->assertSame([], $this->requests);
		$this->assertSame(0, $this->newClientCalls);
		$this->assertSame([], $this->creds, 'nothing stored');
		$this->assertSame([], $this->userValues);
	}

	public function testTheTargetCheckComesBeforeTheTokenFormat(): void {
		$r = $this->personal()->saveToken('short', 'http://old.example');
		$this->assertSame(['status' => 'error', 'code' => 'address_changed'], $r->getData());
	}

	public function testTheGroupAndLoginChecksComeBeforeTheTarget(): void {
		$this->configure(self::INTERNAL, '', false, ['family']);
		$this->userGroups['alice'] = ['other'];
		$r = $this->personal()->saveToken(self::TOKEN, 'http://old.example');
		$this->assertSame(Http::STATUS_FORBIDDEN, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'not_allowed'], $r->getData());
		$r = $this->personal(false)->saveToken(self::TOKEN, 'http://old.example');
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $r->getStatus());
		$this->assertSame([], $this->requests);
	}

	public function testAnAddressChangedAfterThePageWasLoadedIsNoticed(): void {
		$shown = $this->config()->getInternalUrl();
		$this->configure('http://attacker.example:8000');
		$this->respond(200, '');
		$r = $this->personal()->saveToken(self::TOKEN, $shown);
		$this->assertSame(Http::STATUS_CONFLICT, $r->getStatus());
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->creds);
	}

	public function testAMissingTargetIsAddressChanged(): void {
		$this->respond(200, '');
		$r = $this->personal()->saveToken(self::TOKEN);
		$this->assertSame(Http::STATUS_CONFLICT, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'address_changed'], $r->getData());
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->creds);
	}

	public function testTheTokenIsBoundToTheCheckedAddressWhenTheSettingChangesDuringTheTest(): void {
		$shown = $this->config()->getInternalUrl();
		$this->respondByPath(['/api/documents/' => function () {
			$this->configure('https://other.example.org');
			return $this->response(200, '');
		}]);
		$this->assertSame(Http::STATUS_OK, $this->personal()->saveToken(self::TOKEN, $shown)->getStatus());
		$this->assertSame(hash('sha256', $shown), $this->userValues['alice'][self::APP][ConfigService::USER_KEY_URL_HASH]);
		$this->assertNull($this->config()->getToken('alice'), 'fails closed');
	}

	// ------------------------------------------------ 0.3.0: A34 admin

	public function testAdminSaveWithUnconfirmedHttpIs400AndWritesNothing(): void {
		foreach ([[], [false]] as $rest) {
			$this->appWrites = [];
			$r = $this->admin()->save('http://192.0.2.99:8000', '', false, [], ...$rest);
			$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
			$this->assertSame(['status' => 'error', 'code' => 'http_not_confirmed'], $r->getData());
			$this->assertSame([], $this->appWrites);
			$this->assertSame(self::INTERNAL, $this->appValues[self::APP]['internal_url']);
		}
	}

	public function testAdminSaveWithConfirmedHttpOrHttps(): void {
		$r = $this->admin()->save('http://192.0.2.99:8000', '', false, [], true);
		$this->assertSame(['status' => 'ok'], $r->getData());
		$this->assertSame(true, $this->appValues[self::APP]['allow_http'] ?? null);
		$r = $this->admin()->save('https://paperless.example.org', 'http://public.example', false, []);
		$this->assertSame(['status' => 'ok'], $r->getData());
		$this->assertSame(false, $this->appValues[self::APP]['allow_http'] ?? null);
	}

	// ------------------------------------------------ 0.3.0: A35 preferences

	public function testPreferencesAttributesExactly(): void {
		$this->needs(PersonalController::class, 'savePreferences');
		$this->assertSame(
			[FrontpageRoute::class, NoAdminRequired::class, UserRateLimit::class],
			$this->attrs(PersonalController::class, 'savePreferences'),
			'no password confirmation: it changes no credential',
		);
		$route = $this->attr(PersonalController::class, 'savePreferences', FrontpageRoute::class);
		$this->assertSame('POST', $route->getVerb());
		$this->assertSame('/personal/preferences', $route->getUrl());
		$rl = $this->attr(PersonalController::class, 'savePreferences', UserRateLimit::class);
		$this->assertSame([10, 60], [$rl->getLimit(), $rl->getPeriod()]);
	}

	public function testPreferencesAreStoredForTheSessionUser(): void {
		$this->needs(PersonalController::class, 'savePreferences');
		foreach ([false => '0', true => '1'] as $on => $stored) {
			$r = $this->personal()->savePreferences((bool)$on);
			$this->assertSame(Http::STATUS_OK, $r->getStatus());
			$this->assertSame(['status' => 'ok', 'autoSearch' => (bool)$on], $r->getData());
			$this->assertSame($stored, $this->userValues['alice'][self::APP][ConfigService::USER_KEY_AUTO_SEARCH]);
		}
		$this->assertSame(['alice'], array_keys($this->userValues));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->credCalls);
		$this->assertSame([], $this->appWrites);
	}

	public function testPreferencesNeedALogin(): void {
		$this->needs(PersonalController::class, 'savePreferences');
		$r = $this->personal(false)->savePreferences(false);
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'not_logged_in'], $r->getData());
		$this->assertSame([], $this->userValues);
	}

	public function testPreferencesNeedAnAllowedGroup(): void {
		$this->needs(PersonalController::class, 'savePreferences');
		$this->configure(self::INTERNAL, '', false, ['family']);
		$this->userGroups['alice'] = ['other'];
		$r = $this->personal()->savePreferences(false);
		$this->assertSame(Http::STATUS_FORBIDDEN, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'not_allowed'], $r->getData());
		$this->assertSame([], $this->userValues);
		$this->userGroups['alice'] = ['family'];
		$this->assertSame(Http::STATUS_OK, $this->personal()->savePreferences(false)->getStatus());
	}

	public static function nonBooleans(): array {
		return ['missing' => [null], 'string false' => ['false'], 'string 0' => ['0'], 'empty' => [''], 'int 0' => [0], 'int 1' => [1], 'float' => [1.0], 'array' => [[]]];
	}

	#[DataProvider('nonBooleans')]
	public function testPreferencesRefuseNonBooleans(mixed $value): void {
		$r = $this->personal()->savePreferences($value);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $r->getStatus());
		$this->assertSame(['status' => 'error', 'code' => 'invalid_settings'], $r->getData());
		$this->assertSame([], $this->userValues);
	}

	public function testPreferencesCheckUserAndGroupBeforeTheType(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->personal(false)->savePreferences('x')->getStatus());
		$this->configure(self::INTERNAL, '', false, ['family']);
		$this->userGroups['alice'] = ['other'];
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->personal()->savePreferences('x')->getStatus());
	}

	public function testDeleteTokenWhenNothingStored(): void {
		$r = $this->personal()->deleteToken();
		$this->assertSame(Http::STATUS_OK, $r->getStatus());
		$this->assertSame(['status' => 'ok', 'configured' => false], $r->getData());
	}
}
