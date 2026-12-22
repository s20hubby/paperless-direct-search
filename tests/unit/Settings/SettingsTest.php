<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Settings;

use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Settings\AdminSettings;
use OCA\PaperlessDirectSearch\Settings\PersonalSettings;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IUserSession;
use OCP\Settings\ISettings;

/**
 * Spec section 12 (S4: the UI only learns booleans). The constructors of the
 * settings classes are not specified, so dependencies are auto-wired by type:
 * ConfigService is the real one (backed by the in-memory fakes), everything
 * else is a mock; IUserSession yields user "alice"; string params named
 * userId/uid yield "alice".
 */
final class SettingsTest extends BaseTestCase {
	/** null: a plain mock (both false). @var array{0: bool, 1: bool}|null */
	private ?array $cacheAvailability = null;

	private function wire(string $class): object {
		$ctor = (new \ReflectionClass($class))->getConstructor();
		$args = [];
		foreach ($ctor?->getParameters() ?? [] as $p) {
			$t = $p->getType();
			$name = $t instanceof \ReflectionNamedType ? $t->getName() : '';
			if ($name === ConfigService::class) {
				$args[] = $this->config();
			} elseif ($name === IUserSession::class) {
				$s = $this->createMock(IUserSession::class);
				$s->method('getUser')->willReturn($this->user('alice'));
				$s->method('isLoggedIn')->willReturn(true);
				$args[] = $s;
			} elseif ($name === \OCP\ICacheFactory::class && $this->cacheAvailability !== null) {
				$f = $this->createMock(\OCP\ICacheFactory::class);
				$f->method('isAvailable')->willReturn($this->cacheAvailability[0]);
				$f->method('isLocalCacheAvailable')->willReturn($this->cacheAvailability[1]);
				$args[] = $f;
			} elseif ($name === \OCP\IGroupManager::class) {
				$args[] = $this->groupManager();
			} elseif ($name === 'string') {
				$args[] = in_array($p->getName(), ['userId', 'uid', 'userID', 'user'], true) ? 'alice' : self::APP;
			} elseif ($name === 'bool') {
				$args[] = false;
			} elseif ($name === 'int') {
				$args[] = 0;
			} elseif ($name === 'array') {
				$args[] = [];
			} elseif ($name !== '' && (interface_exists($name) || class_exists($name))) {
				$args[] = $this->createMock($name);
			} elseif ($p->isDefaultValueAvailable()) {
				$args[] = $p->getDefaultValue();
			} else {
				$this->markTestSkipped('cannot auto-wire parameter ' . $p->getName());
			}
		}
		return new $class(...$args);
	}

	private function form(object $settings): TemplateResponse {
		$form = $settings->getForm();
		$this->assertInstanceOf(TemplateResponse::class, $form);
		return $form;
	}

	public function testBothImplementISettingsWithSectionAndPriority(): void {
		foreach ([AdminSettings::class, PersonalSettings::class] as $class) {
			$s = $this->wire($class);
			$this->assertInstanceOf(ISettings::class, $s);
			$this->assertSame('additional', $s->getSection(), $class);
			$this->assertSame(50, $s->getPriority(), $class);
		}
	}

	public function testAdminForm(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, true, ['family', 'admins']);
		$form = $this->form($this->wire(AdminSettings::class));
		$this->assertSame('admin', $form->getTemplateName());
		$p = $form->getParams();
		$this->assertSame(self::INTERNAL, $p['internalUrl']);
		$this->assertSame(self::PUBLIC_URL, $p['publicUrl']);
		$this->assertSame(true, $p['allowLocal']);
		$this->assertSame(['family', 'admins'], $p['groups']);
	}

	public function testAdminFormDefaults(): void {
		$p = $this->form($this->wire(AdminSettings::class))->getParams();
		$this->assertSame('', $p['internalUrl']);
		$this->assertSame('', $p['publicUrl']);
		$this->assertSame(false, $p['allowLocal']);
		$this->assertSame([], $p['groups']);
	}

	public function testAdminFormNeverContainsAnyUserToken(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('alice');
		$all = (string)json_encode($this->form($this->wire(AdminSettings::class))->getParams());
		$this->assertStringNotContainsString('LEAKTOKEN', $all);
		$this->assertStringNotContainsString('abcdefghij', $all);
	}

	public function testPersonalFormWithBoundToken(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('alice');
		$form = $this->form($this->wire(PersonalSettings::class));
		$this->assertSame('personal', $form->getTemplateName());
		$p = $form->getParams();
		$this->assertSame(true, $p['configured']);
		$this->assertSame(true, $p['hasToken']);
		$this->assertSame(false, $p['needsRenewal']);
		$this->assertSame(self::PUBLIC_URL, $p['linkBase']);
	}

	public function testPersonalFormNeedsRenewalAfterAdminUrlChange(): void {
		$this->configure('http://other.example:8000');
		$this->seedToken('alice', self::TOKEN, self::INTERNAL);
		$p = $this->form($this->wire(PersonalSettings::class))->getParams();
		$this->assertSame(true, $p['configured']);
		$this->assertSame(true, $p['hasToken']);
		$this->assertSame(true, $p['needsRenewal']);
	}

	public function testPersonalFormNotConfigured(): void {
		$p = $this->form($this->wire(PersonalSettings::class))->getParams();
		$this->assertSame(false, $p['configured']);
		$this->assertSame(false, $p['hasToken']);
		$this->assertSame(false, $p['needsRenewal']);
		$this->assertSame('', $p['linkBase']);
	}

	public function testPersonalFormFallsBackToInternalUrlForLinkBase(): void {
		$this->configure(self::INTERNAL, '');
		$p = $this->form($this->wire(PersonalSettings::class))->getParams();
		$this->assertSame(self::INTERNAL, $p['linkBase']);
	}

	public function testPersonalFormNeverContainsTheToken(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('alice');
		$form = $this->form($this->wire(PersonalSettings::class));
		$all = (string)json_encode($form->getParams());
		$this->assertStringNotContainsString('LEAKTOKEN', $all);
		$this->assertStringNotContainsString('abcdefghij', $all);
		foreach ($form->getParams() as $k => $v) {
			$this->assertNotSame(self::TOKEN, $v, $k);
			$this->assertNotSame('token', strtolower((string)$k));
		}
		$this->assertSame(['allowed', 'autoSearch', 'configured', 'hasToken', 'insecureTransport', 'linkBase', 'needsRenewal', 'targetUrl'], (function (array $k) { sort($k); return $k; })(array_keys($form->getParams())), 'only booleans, the link base and the target address');
	}

	// ------------------------------------------------------- A3 / A7

	public function testAdminFormInsecureTransportFlag(): void {
		foreach ([['http://192.0.2.10:8000', true], ['https://paperless.example.org', false], ['http://localhost:8000', false], ['http://127.0.0.1:8000', false], ['http://[::1]:8000', false]] as [$url, $flag]) {
			$this->configure($url);
			$p = $this->form($this->wire(AdminSettings::class))->getParams();
			$this->assertSame($flag, $p['insecureTransport'], $url);
		}
	}

	public function testAdminFormInsecureTransportFalseWhenUnconfigured(): void {
		$p = $this->form($this->wire(AdminSettings::class))->getParams();
		$this->assertSame(false, $p['insecureTransport']);
	}

	public function testPersonalFormAllowedWithoutGroupRestriction(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$p = $this->form($this->wire(PersonalSettings::class))->getParams();
		$this->assertSame(true, $p['allowed']);
	}

	public function testPersonalFormAllowedFollowsGroupMembership(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family']);
		$this->userGroups['alice'] = ['other'];
		$this->assertSame(false, $this->form($this->wire(PersonalSettings::class))->getParams()['allowed']);
		$this->userGroups['alice'] = ['family'];
		$this->assertSame(true, $this->form($this->wire(PersonalSettings::class))->getParams()['allowed']);
	}

	public function testPersonalFormNotAllowedStillNeverContainsToken(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family']);
		$this->seedToken('alice');
		$all = (string)json_encode($this->form($this->wire(PersonalSettings::class))->getParams());
		$this->assertStringNotContainsString('LEAKTOKEN', $all);
	}

	public function testOtherUsersTokenIsNotShownAsOwn(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('bob');
		$p = $this->form($this->wire(PersonalSettings::class))->getParams();
		$this->assertSame(false, $p['hasToken']);
	}

	// ------------------------------------------------------- 0.2.1 (A21, A26)

	private function stylesAfter(object $settings): array {
		\OC_Util::$styles = [];
		$this->form($settings);
		return \OC_Util::$styles;
	}

	public function testBothFormsRequestTheSettingsStylesheet(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->assertSame([['paperless_direct_search', 'settings', false]], $this->stylesAfter($this->wire(AdminSettings::class)));
		$this->assertSame([['paperless_direct_search', 'settings', false]], $this->stylesAfter($this->wire(PersonalSettings::class)));
	}

	public function testPersonalFormRequestsTheStylesheetOnEveryBranch(): void {
		// not configured
		$this->assertSame([['paperless_direct_search', 'settings', false]], $this->stylesAfter($this->wire(PersonalSettings::class)));
		// not allowed
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family']);
		$this->userGroups['alice'] = ['other'];
		$this->assertSame([['paperless_direct_search', 'settings', false]], $this->stylesAfter($this->wire(PersonalSettings::class)));
		// allowed, with token, needing renewal
		$this->userGroups['alice'] = ['family'];
		$this->seedToken('alice', self::TOKEN, 'http://old.example:8000');
		$this->assertSame([['paperless_direct_search', 'settings', false]], $this->stylesAfter($this->wire(PersonalSettings::class)));
	}

	public function testAdminFormParamKeysAreUnchanged(): void {
		$keys = array_keys($this->form($this->wire(AdminSettings::class))->getParams());
		sort($keys);
		$this->assertSame(['allowHttp', 'allowLocal', 'cacheMissing', 'groups', 'insecureTransport', 'internalUrl', 'publicUrl'], $keys);
		foreach ($keys as $k) {
			$this->assertStringNotContainsStringIgnoringCase('token', $k);
		}
	}

	// ------------------------------------------------------- 0.3.0 (A33, A34, A35, A37)

	private function personalParams(): array {
		return $this->form($this->wire(PersonalSettings::class))->getParams();
	}

	public function testPersonalFormShowsTheInternalUrlAsTarget(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$p = $this->personalParams();
		$this->assertSame(self::INTERNAL, $p['targetUrl'] ?? null, 'the address the token goes to, not the public one');
		$this->assertSame(true, $p['insecureTransport'] ?? null);
		$this->configure('https://paperless.example.org');
		$p = $this->personalParams();
		$this->assertSame('https://paperless.example.org', $p['targetUrl'] ?? null);
		$this->assertSame(false, $p['insecureTransport'] ?? null);
	}

	public function testPersonalFormHidesTheTargetWhenNotAllowedOrNotConfigured(): void {
		$p = $this->personalParams();
		$this->assertSame('', $p['targetUrl'] ?? null, 'not configured');
		$this->assertSame(false, $p['insecureTransport'] ?? null);
		$this->configure(self::INTERNAL, self::PUBLIC_URL, false, ['family']);
		$this->userGroups['alice'] = ['other'];
		$p = $this->personalParams();
		$this->assertSame('', $p['targetUrl'] ?? null, 'not allowed');
		$this->assertSame(false, $p['insecureTransport'] ?? null);
		$this->assertStringNotContainsString('192.0.2.10', (string)json_encode([$p['targetUrl'] ?? '']));
	}

	public function testPersonalFormShowsNoTargetForAnInvalidStoredAddress(): void {
		foreach (['ftp://paperless.example.org', 'https://user:pw@paperless.example.org', 'https://paperless.example.org/?x=1', 'javascript:alert(1)'] as $url) {
			$this->configure($url);
			$p = $this->personalParams();
			$this->assertSame('', $p['targetUrl'] ?? null, $url);
			$this->assertTrue($p['configured'] ?? null, $url);
		}
	}

	public function testPersonalFormAutoSearchFollowsTheStoredValue(): void {
		$this->configure();
		$this->assertSame(true, $this->personalParams()['autoSearch'] ?? null, 'default on');
		$this->userValues['alice'][self::APP]['auto_search'] = '0';
		$this->assertSame(false, $this->personalParams()['autoSearch'] ?? null);
		$this->userValues['alice'][self::APP]['auto_search'] = '1';
		$this->assertSame(true, $this->personalParams()['autoSearch'] ?? null);
	}

	public function testPersonalFormAutoSearchIsTrueWithoutAUser(): void {
		$this->configure();
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$p = $this->form(new PersonalSettings($this->config(), $session, $this->groupManager()))->getParams();
		$this->assertSame(true, $p['autoSearch'] ?? null);
		$this->assertSame(false, $p['allowed']);
	}

	public function testAdminFormAllowHttpFlag(): void {
		$this->configure();
		$this->assertSame(false, $this->form($this->wire(AdminSettings::class))->getParams()['allowHttp'] ?? null);
		$this->appValues[self::APP]['allow_http'] = true;
		$this->assertSame(true, $this->form($this->wire(AdminSettings::class))->getParams()['allowHttp'] ?? null);
	}

	public function testAdminSettingsConstructor(): void {
		$params = (new \ReflectionClass(AdminSettings::class))->getConstructor()->getParameters();
		$this->assertSame(
			[['config', ConfigService::class], ['cacheFactory', \OCP\ICacheFactory::class]],
			array_map(static fn (\ReflectionParameter $p) => [$p->getName(), (string)$p->getType()], $params),
		);
	}

	public function testAdminFormCacheMissingTruthTable(): void {
		foreach ([[false, false, true], [true, false, false], [false, true, false], [true, true, false]] as [$distributed, $local, $missing]) {
			$this->cacheAvailability = [$distributed, $local];
			$p = $this->form($this->wire(AdminSettings::class))->getParams();
			$this->assertSame($missing, $p['cacheMissing'] ?? null, 'isAvailable=' . var_export($distributed, true) . ' isLocalCacheAvailable=' . var_export($local, true));
		}
	}
}
