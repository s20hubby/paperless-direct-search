<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 0.3.0 A34 (HTTPS is the default) and the ConfigService part of A35. */
final class ConfigV3Test extends BaseTestCase {
	private function save(string $internal, bool $allowHttp, string $public = '', array $groups = []): void {
		$this->needs(ConfigService::class, 'allowHttp');
		$this->config()->saveAdmin($internal, $public, false, $groups, $allowHttp);
	}

	public function testConstants(): void {
		foreach (['KEY_ALLOW_HTTP' => 'allow_http', 'USER_KEY_AUTO_SEARCH' => 'auto_search'] as $name => $value) {
			$this->assertTrue(defined(ConfigService::class . '::' . $name), $name);
			$this->assertSame($value, constant(ConfigService::class . '::' . $name));
		}
	}

	public function testSignatures(): void {
		$sig = function (string $m): array {
			$this->needs(ConfigService::class, $m);
			$rm = new \ReflectionMethod(ConfigService::class, $m);
			$p = [];
			foreach ($rm->getParameters() as $param) {
				$p[$param->getName()] = (string)$param->getType();
			}
			return [$p, (string)$rm->getReturnType()];
		};
		$this->assertSame([['internalUrl' => 'string', 'publicUrl' => 'string', 'allowLocal' => 'bool', 'groups' => 'array', 'allowHttp' => 'bool'], 'void'], $sig('saveAdmin'));
		$this->assertSame([[], 'bool'], $sig('allowHttp'));
		$this->assertSame([['url' => 'string'], 'bool'], $sig('isInsecureUrl'));
		$this->assertTrue((new \ReflectionMethod(ConfigService::class, 'isInsecureUrl'))->isStatic());
		$this->assertSame([['userId' => 'string'], 'bool'], $sig('isAutoSearch'));
		$this->assertSame([['userId' => 'string', 'on' => 'bool'], 'void'], $sig('setAutoSearch'));
		$this->assertSame([[], 'void'], $sig('deleteAllUserValues'));
	}

	// ----------------------------------------------------------- A34

	public static function urls(): array {
		return [
			['http://192.0.2.10:8000', true],
			['http://paperless.example.org', true],
			['http://paperless', true],
			['http://127.0.0.2', true],
			['http://localhost.example.org', true],
			['http://[2001:db8::1]:8000', true],
			['https://paperless.example.org', false],
			['https://192.0.2.10', false],
			['http://localhost', false],
			['http://localhost:8000/sub', false],
			['http://127.0.0.1:8000', false],
			['http://[::1]:8000', false],
			['', false],
		];
	}

	#[DataProvider('urls')]
	public function testIsInsecureUrlAndTransport(string $url, bool $insecure): void {
		$this->needs(ConfigService::class, 'isInsecureUrl');
		$this->assertSame($insecure, ConfigService::isInsecureUrl($url));
		$this->configure($url);
		$this->assertSame($insecure, $this->config()->isInsecureTransport());
	}

	public function testAllowHttpDefaultsToFalseAndIsRead(): void {
		$this->needs(ConfigService::class, 'allowHttp');
		$this->assertFalse($this->config()->allowHttp());
		$this->appValues[self::APP]['allow_http'] = true;
		$this->assertTrue($this->config()->allowHttp());
	}

	public static function insecureInputs(): array {
		return [['http://192.0.2.10:8000'], [' HTTP://Paperless.Example.ORG/ '], ['http://paperless/sub/']];
	}

	#[DataProvider('insecureInputs')]
	public function testUnconfirmedHttpIsRefusedAndNothingIsWritten(string $url): void {
		$this->configure('https://old.example', 'https://public.example', true, ['g']);
		$before = $this->appValues;
		try {
			$this->save($url, false);
			$this->fail('expected http_not_confirmed');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('http_not_confirmed', $e->getMessage());
		}
		$this->assertSame([], $this->appWrites);
		$this->assertSame($before, $this->appValues);
	}

	public function testConfirmedHttpIsStoredWithTheConfirmation(): void {
		$this->save('http://192.0.2.10:8000', true);
		$this->assertSame('http://192.0.2.10:8000', $this->appValues[self::APP]['internal_url']);
		$this->assertSame(true, $this->appValues[self::APP]['allow_http']);
		$this->assertContains(['setValueBool', self::APP, 'allow_http', true], $this->appWrites);
		$this->assertTrue($this->config()->allowHttp());
	}

	public static function secureInputs(): array {
		return [['https://paperless.example.org'], [' HTTP://LocalHost:8000/ '], ['http://127.0.0.1:8000'], ['http://[::1]:8000']];
	}

	#[DataProvider('secureInputs')]
	public function testHttpsAndLoopbackNeedNoConfirmationAndStoreFalse(string $url): void {
		foreach ([true, false] as $ticked) {
			$this->appValues[self::APP]['allow_http'] = true;
			$this->appWrites = [];
			$this->save($url, $ticked);
			$this->assertContains(['setValueBool', self::APP, 'allow_http', false], $this->appWrites, 'ticked=' . var_export($ticked, true));
			$this->assertFalse($this->config()->allowHttp());
		}
	}

	public function testAConfirmationNeverOutlivesTheHttpAddress(): void {
		$this->save('http://192.0.2.10:8000', true);
		$this->save('https://paperless.example.org', true);
		$this->assertFalse($this->config()->allowHttp());
		$this->expectExceptionMessage('http_not_confirmed');
		$this->config()->saveAdmin('http://192.0.2.10:8000', '', false, [], $this->config()->allowHttp());
	}

	public function testAnExistingHttpConfigurationNeedsTheConfirmationOnTheNextSave(): void {
		$this->configure('http://192.0.2.10:8000');
		$this->expectExceptionMessage('http_not_confirmed');
		$this->save('http://192.0.2.10:8000', false);
	}

	public function testTheHttpPublicUrlNeedsNoConfirmation(): void {
		$this->save('https://paperless.example.org', false, 'http://public.example');
		$this->assertSame('http://public.example', $this->appValues[self::APP]['public_url']);
		$this->assertFalse($this->config()->allowHttp());
	}

	public static function otherwiseInvalid(): array {
		return [
			'bad public url' => ['http://192.0.2.10:8000', 'ftp://x', []],
			'bad group' => ['http://192.0.2.10:8000', '', ["a\nb"]],
			'too many groups' => ['http://192.0.2.10:8000', '', array_map(static fn ($i) => 'g' . $i, range(1, 21))],
			'bad internal url' => ['http://u:p@x', '', []],
		];
	}

	#[DataProvider('otherwiseInvalid')]
	public function testTheHttpCheckComesAfterAllOtherValidation(string $internal, string $public, array $groups): void {
		try {
			$this->save($internal, false, $public, $groups);
			$this->fail('expected an exception');
		} catch (\InvalidArgumentException $e) {
			$this->assertNotSame('http_not_confirmed', $e->getMessage());
		}
		$this->assertSame([], $this->appWrites);
	}

	// ----------------------------------------------------------- A35

	public function testAutoSearchIsOnByDefaultAndOnlyZeroTurnsItOff(): void {
		$this->needs(ConfigService::class, 'isAutoSearch');
		$this->assertTrue($this->config()->isAutoSearch('alice'));
		foreach (['0' => false, '1' => true, '' => true, 'false' => true] as $stored => $expected) {
			$this->userValues['alice'][self::APP]['auto_search'] = (string)$stored;
			$this->assertSame($expected, $this->config()->isAutoSearch('alice'), 'stored "' . $stored . '"');
		}
		$this->assertTrue($this->config()->isAutoSearch('bob'));
	}

	public function testSetAutoSearchStoresOneOrZero(): void {
		$this->needs(ConfigService::class, 'setAutoSearch');
		$this->config()->setAutoSearch('alice', false);
		$this->assertSame('0', $this->userValues['alice'][self::APP]['auto_search']);
		$this->assertFalse($this->config()->isAutoSearch('alice'));
		$this->config()->setAutoSearch('alice', true);
		$this->assertSame('1', $this->userValues['alice'][self::APP]['auto_search']);
		$this->assertArrayNotHasKey('bob', $this->userValues);
	}

	public function testDeleteAllUserValuesRemovesEverythingOfThisApp(): void {
		$this->needs(ConfigService::class, 'deleteAllUserValues');
		$this->userValues['alice'][self::APP]['auto_search'] = '0';
		$this->userValues['bob'][self::APP]['token_url_hash'] = 'x';
		$this->userValues['bob']['files']['quota'] = '1';
		$this->config()->deleteAllUserValues();
		$this->assertSame([self::APP], $this->userWipes);
		$this->assertArrayNotHasKey(self::APP, $this->userValues['alice']);
		$this->assertSame('1', $this->userValues['bob']['files']['quota']);
	}

	public function testDeleteTokenLeavesTheSwitchAlone(): void {
		$this->needs(ConfigService::class, 'setAutoSearch');
		$this->configure();
		$this->config()->saveToken('alice', self::TOKEN, $this->config()->getInternalUrl());
		$this->config()->setAutoSearch('alice', false);
		$this->config()->deleteToken('alice');
		$this->assertFalse($this->config()->isAutoSearch('alice'));
		$this->assertSame([], $this->userWipes);
	}
}
