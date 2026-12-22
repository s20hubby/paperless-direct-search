<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec section 7, S2, S3, S4, S6. */
final class ConfigServiceTest extends BaseTestCase {
	private const HASH_KEY = 'token_url_hash';

	public function testConstants(): void {
		$this->assertSame('internal_url', ConfigService::KEY_INTERNAL_URL);
		$this->assertSame('public_url', ConfigService::KEY_PUBLIC_URL);
		$this->assertSame('allow_local', ConfigService::KEY_ALLOW_LOCAL);
		$this->assertSame('allowed_groups', ConfigService::KEY_GROUPS);
		$this->assertSame('token_url_hash', ConfigService::USER_KEY_URL_HASH);
		$this->assertSame('paperless_direct_search.token', ConfigService::CREDENTIAL_ID);
		$this->assertTrue((new \ReflectionClass(ConfigService::class))->isFinal());
	}

	// ------------------------------------------------------------ defaults

	public function testDefaults(): void {
		$c = $this->config();
		$this->assertSame('', $c->getInternalUrl());
		$this->assertSame('', $c->getPublicUrl());
		$this->assertSame('', $c->getLinkBaseUrl());
		$this->assertFalse($c->allowLocal());
		$this->assertSame([], $c->getAllowedGroups());
		$this->assertFalse($c->isConfigured());
	}

	public function testLinkBasePrefersPublicUrl(): void {
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$c = $this->config();
		$this->assertTrue($c->isConfigured());
		$this->assertSame(self::PUBLIC_URL, $c->getLinkBaseUrl());
		$this->assertSame(self::INTERNAL, $c->getInternalUrl());
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function badStoredLinkBases(): array {
		return [
			'javascript public' => [self::INTERNAL, 'javascript:alert(document.domain)//'],
			'data public' => [self::INTERNAL, 'data:text/html,<script>alert(1)</script>'],
			'javascript internal, no public' => ['javascript:alert(1)//', ''],
			'whitespace inside' => [self::INTERNAL, "https://paperless.example.org/\x0bx"],
			'no host' => [self::INTERNAL, 'https:///path'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('badStoredLinkBases')]
	public function testLinkBaseIsRevalidatedOnRead(string $internal, string $public): void {
		$this->configure($internal, $public);
		$this->assertSame('', $this->config()->getLinkBaseUrl(), 'a stored value that UrlValidator rejects never becomes a link');
	}

	public function testLinkBaseFallsBackToInternal(): void {
		$this->configure(self::INTERNAL, '');
		$this->assertSame(self::INTERNAL, $this->config()->getLinkBaseUrl());
	}

	public function testPublicUrlWithoutInternalIsNotConfigured(): void {
		$this->configure('', self::PUBLIC_URL);
		$this->assertFalse($this->config()->isConfigured());
	}

	public function testAllowLocalAndGroupsRead(): void {
		$this->configure(self::INTERNAL, '', true, ['family', 'admin']);
		$this->assertTrue($this->config()->allowLocal());
		$this->assertSame(['family', 'admin'], $this->config()->getAllowedGroups());
	}

	// ----------------------------------------------------------- saveAdmin

	public function testSaveAdminWritesNormalizedValuesUnderTheAppId(): void {
		$this->config()->saveAdmin(' HTTP://192.0.2.10:8000/ ', 'https://Paperless.Example.org/', true, ['family', 'admin'], true);
		$this->assertSame('http://192.0.2.10:8000', $this->appValues[self::APP]['internal_url']);
		$this->assertSame('https://paperless.example.org', $this->appValues[self::APP]['public_url']);
		$this->assertTrue($this->appValues[self::APP]['allow_local']);
		$this->assertSame(['family', 'admin'], $this->appValues[self::APP]['allowed_groups']);
		$methods = array_column($this->appWrites, 0, 2);
		$this->assertSame('setValueString', $methods['internal_url']);
		$this->assertSame('setValueString', $methods['public_url']);
		$this->assertSame('setValueBool', $methods['allow_local']);
		$this->assertSame('setValueArray', $methods['allowed_groups']);
		foreach ($this->appWrites as $w) {
			$this->assertSame(self::APP, $w[1], 'every write uses the app id');
		}
	}

	public function testSaveAdminEmptyPublicUrlAllowed(): void {
		$this->config()->saveAdmin(self::INTERNAL, '', false, [], true);
		$this->assertSame('', $this->appValues[self::APP]['public_url']);
		$this->assertFalse($this->appValues[self::APP]['allow_local']);
		$this->assertSame([], $this->appValues[self::APP]['allowed_groups']);
	}

	public static function badInternal(): array {
		return [
			'empty' => [''],
			'blank' => ['  '],
			'ftp' => ['ftp://x'],
			'userinfo' => ['http://u:p@x'],
			'query' => ['http://x/?a=1'],
			'javascript' => ['javascript:alert(1)'],
			'space' => ['http://x/a b'],
		];
	}

	#[DataProvider('badInternal')]
	public function testSaveAdminRejectsBadInternalUrl(string $url): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->config()->saveAdmin($url, '', false, [], true);
	}

	#[DataProvider('badInternal')]
	public function testSaveAdminRejectsBadPublicUrl(string $url): void {
		if (trim($url) === '') {
			$this->markTestSkipped('empty public URL is allowed');
		}
		$this->expectException(\InvalidArgumentException::class);
		$this->config()->saveAdmin(self::INTERNAL, $url, false, [], true);
	}

	public function testSaveAdminKeepsGroupOrderAndRemovesDuplicates(): void {
		$this->config()->saveAdmin(self::INTERNAL, '', false, ['b', 'a', 'b', 'c', 'a'], true);
		$this->assertSame(['b', 'a', 'c'], $this->appValues[self::APP]['allowed_groups']);
	}

	public function testSaveAdminAcceptsTwentyAndUnicodeAnd64CharGroups(): void {
		$groups = [];
		for ($i = 0; $i < 20; $i++) {
			$groups[] = 'g' . $i;
		}
		$this->config()->saveAdmin(self::INTERNAL, '', false, $groups, true);
		$this->assertSame($groups, $this->appValues[self::APP]['allowed_groups']);

		$special = ['Familie \u00E4\u00F6\u00FC', str_repeat('x', 64), 'a b', 'a/b'];
		$special[0] = "Familie \u{00E4}\u{00F6}\u{00FC}";
		$this->config()->saveAdmin(self::INTERNAL, '', false, $special, true);
		$this->assertSame($special, $this->appValues[self::APP]['allowed_groups']);
	}

	public function testSaveAdminRejectsTwentyOneGroups(): void {
		$groups = [];
		for ($i = 0; $i < 21; $i++) {
			$groups[] = 'g' . $i;
		}
		$this->expectException(\InvalidArgumentException::class);
		$this->config()->saveAdmin(self::INTERNAL, '', false, $groups, true);
	}

	public static function badGroup(): array {
		return [
			'empty' => [''],
			'65 chars' => [str_repeat('x', 65)],
			'newline' => ["a\nb"],
			'nul' => ["a\0b"],
			'tab' => ["a\tb"],
			'del' => ["a\x7Fb"],
			'cr' => ["a\rb"],
			'invalid utf8' => ["a\xFFb"],
		];
	}

	#[DataProvider('badGroup')]
	public function testSaveAdminRejectsBadGroup(string $g): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->config()->saveAdmin(self::INTERNAL, '', false, ['ok', $g], true);
	}

	public function testSaveAdminNeverTouchesSystemConfig(): void {
		// iConfigMock throws LogicException on any system/app-config access
		$this->config()->saveAdmin(self::INTERNAL, '', true, [], true);
		$this->config()->allowLocal();
		$this->addToAssertionCount(1);
		foreach ($this->appWrites as $w) {
			$this->assertNotSame('allow_local_remote_servers', $w[2]);
		}
	}

	// ----------------------------------------------------------- saveToken

	public function testSaveTokenStoresCredentialAndUrlHash(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(self::TOKEN, $this->creds['alice'][self::CRED_ID]);
		$this->assertSame(hash('sha256', self::INTERNAL), $this->userValues['alice'][self::APP][self::HASH_KEY]);
		$this->assertContains(['store', 'alice', self::CRED_ID], $this->credCalls);
	}

	public function testSaveTokenRequiresConfiguration(): void {
		try {
			$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
			$this->fail('expected exception');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('not_configured', $e->getMessage());
		}
		$this->assertSame([], $this->creds);
		$this->assertSame([], $this->userValues);
	}

	public static function badTokens(): array {
		return [
			'short' => ['short'],
			'empty' => [''],
			'newline' => [str_repeat('a', 40) . "\n"],
			'header injection' => [str_repeat('a', 40) . "\r\nX-Evil: 1"],
			'space' => [str_repeat('a', 20) . ' ' . str_repeat('a', 20)],
			'129' => [str_repeat('a', 129)],
		];
	}

	#[DataProvider('badTokens')]
	public function testSaveTokenRejectsInvalidFormat(string $t): void {
		$this->configure();
		try {
			$this->config()->saveToken('alice', $t, $this->config()->getInternalUrl());
			$this->fail('expected exception');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('invalid_token', $e->getMessage());
		}
		$this->assertSame([], $this->creds);
		$this->assertSame([], $this->userValues);
	}

	// ------------------------------------------------------------ getToken

	public function testGetTokenReturnsBoundToken(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$c = $this->config();
		$this->assertSame(self::TOKEN, $c->getToken('alice'));
		$this->assertTrue($c->hasToken('alice'));
		$this->assertFalse($c->tokenNeedsRenewal('alice'));
	}

	public function testGetTokenNullWhenNotConfigured(): void {
		$this->seedToken();
		$this->assertNull($this->config()->getToken('alice'));
	}

	public function testGetTokenNullWhenNoCredential(): void {
		$this->configure();
		$c = $this->config();
		$this->assertNull($c->getToken('alice'));
		$this->assertFalse($c->hasToken('alice'));
		$this->assertFalse($c->tokenNeedsRenewal('alice'));
	}

	public static function weirdStored(): array {
		return [
			'array' => [['x']],
			'int' => [12345],
			'bool true' => [true],
			'empty string' => [''],
			'too short' => ['short'],
			'newline' => [str_repeat('a', 40) . "\n"],
			'injection' => [str_repeat('a', 40) . "\r\nX: y"],
			'null' => [null],
		];
	}

	#[DataProvider('weirdStored')]
	public function testGetTokenNullWhenStoredValueIsNotAValidToken(mixed $stored): void {
		$this->configure();
		$this->seedToken('alice', 'x');
		$this->creds['alice'][self::CRED_ID] = $stored;
		$this->assertNull($this->config()->getToken('alice'));
	}

	public function testGetTokenNullWhenHashMissing(): void {
		$this->configure();
		$this->seedToken('alice', self::TOKEN, null);
		$c = $this->config();
		$this->assertNull($c->getToken('alice'));
		$this->assertTrue($c->hasToken('alice'));
		$this->assertTrue($c->tokenNeedsRenewal('alice'));
	}

	public function testGetTokenNullWhenHashDiffers(): void {
		$this->configure();
		$this->seedToken('alice', self::TOKEN, 'http://attacker.example');
		$c = $this->config();
		$this->assertNull($c->getToken('alice'));
		$this->assertTrue($c->tokenNeedsRenewal('alice'));
	}

	public function testHashMustMatchExactlyNotByPrefixOrCase(): void {
		$this->configure();
		$h = hash('sha256', self::INTERNAL);
		foreach ([substr($h, 0, 32), strtoupper($h), $h . 'x', ' ' . $h, ''] as $bad) {
			$this->seedToken();
			$this->userValues['alice'][self::APP][self::HASH_KEY] = $bad;
			$this->assertNull($this->config()->getToken('alice'), 'hash variant: ' . $bad);
		}
	}

	public function testAdminUrlChangeUnbindsAllTokens(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->saveToken('bob', self::OTHER_TOKEN, $this->config()->getInternalUrl());

		$this->config()->saveAdmin('http://attacker.example:8000', '', false, [], true);

		$c = $this->config();
		$this->assertNull($c->getToken('alice'));
		$this->assertNull($c->getToken('bob'));
		$this->assertTrue($c->hasToken('alice'));
		$this->assertTrue($c->tokenNeedsRenewal('alice'));
		$this->assertTrue($c->tokenNeedsRenewal('bob'));
		// still stored, not wiped
		$this->assertSame(self::TOKEN, $this->creds['alice'][self::CRED_ID]);

		// changing the URL back re-binds (hash matches again)
		$this->config()->saveAdmin(self::INTERNAL, '', false, [], true);
		$this->assertSame(self::TOKEN, $this->config()->getToken('alice'));
		$this->assertFalse($this->config()->tokenNeedsRenewal('alice'));
	}

	public function testReSavingTokenRebindsToNewUrl(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->saveAdmin('http://other.example:8000', '', false, [], true);
		$this->assertNull($this->config()->getToken('alice'));
		$this->config()->saveToken('alice', self::OTHER_TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(self::OTHER_TOKEN, $this->config()->getToken('alice'));
		$this->assertSame(hash('sha256', 'http://other.example:8000'), $this->userValues['alice'][self::APP][self::HASH_KEY]);
	}

	public function testPublicUrlChangeDoesNotUnbind(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->saveAdmin(self::INTERNAL, 'https://elsewhere.example', false, [], true);
		$this->assertSame(self::TOKEN, $this->config()->getToken('alice'));
	}

	public function testHashIsOfNormalizedInternalUrl(): void {
		$this->config()->saveAdmin('HTTP://192.0.2.10:8000/', '', false, [], true);
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->assertSame(hash('sha256', 'http://192.0.2.10:8000'), $this->userValues['alice'][self::APP][self::HASH_KEY]);
	}

	public function testTokensAreIsolatedPerUser(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$c = $this->config();
		$this->assertNull($c->getToken('bob'));
		$this->assertFalse($c->hasToken('bob'));
		$this->assertSame(self::TOKEN, $c->getToken('alice'));
	}

	public function testCredentialManagerThrowingYieldsNullNotException(): void {
		$this->configure();
		$this->seedToken();
		$this->retrieveThrows = new \RuntimeException('boom ' . self::TOKEN);
		$c = $this->config();
		$this->assertNull($c->getToken('alice'));
		$this->assertStringNotContainsString(self::TOKEN, $this->logger->dump());
		$this->assertStringNotContainsString('boom', $this->logger->dump(), 'exception messages must not be logged');
	}

	public function testCredentialManagerThrowingErrorYieldsNull(): void {
		$this->configure();
		$this->seedToken();
		$this->retrieveThrows = new \TypeError('decrypt failed');
		$this->assertNull($this->config()->getToken('alice'));
	}

	// ----------------------------------------------------------- deleteToken

	public function testDeleteTokenRemovesCredentialAndHash(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->deleteToken('alice');
		$this->assertContains(['delete', 'alice', self::CRED_ID], $this->credCalls);
		$this->assertArrayNotHasKey(self::CRED_ID, $this->creds['alice'] ?? []);
		$this->assertArrayNotHasKey(self::HASH_KEY, $this->userValues['alice'][self::APP] ?? []);
		$c = $this->config();
		$this->assertFalse($c->hasToken('alice'));
		$this->assertNull($c->getToken('alice'));
		$this->assertFalse($c->tokenNeedsRenewal('alice'));
	}

	public function testDeleteTokenDoesNotAffectOthers(): void {
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->saveToken('bob', self::OTHER_TOKEN, $this->config()->getInternalUrl());
		$this->config()->deleteToken('alice');
		$this->assertSame(self::OTHER_TOKEN, $this->config()->getToken('bob'));
	}

	public function testDeleteTokenWorksWhenNotConfigured(): void {
		$this->seedToken();
		$this->config()->deleteToken('alice');
		$this->assertFalse($this->config()->hasToken('alice'));
	}

	public function testHasTokenIgnoresEmptyOrNonStringValues(): void {
		$this->configure();
		foreach (['', null, 0, []] as $v) {
			$this->creds['alice'][self::CRED_ID] = $v;
			$this->assertFalse($this->config()->hasToken('alice'), var_export($v, true));
		}
	}
	public function testTheTokenIsBoundToTheGivenAddressNotTheCurrentSetting(): void {
		$this->configure('https://paperless.example.org');
		$this->config()->saveToken('alice', self::TOKEN, 'https://checked.example.org');
		$this->assertNull($this->config()->getToken('alice'));
		$this->configure('https://checked.example.org');
		$this->assertSame(self::TOKEN, $this->config()->getToken('alice'));
	}

}
