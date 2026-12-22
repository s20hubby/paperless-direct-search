<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec amendment A3: ConfigService::isInsecureTransport(). */
final class ConfigTransportTest extends BaseTestCase {
	public static function urls(): array {
		return [
			'plain http lan ip' => ['http://192.0.2.10:8000', true],
			'plain http hostname' => ['http://paperless.example.org', true],
			'http hostname with subpath' => ['http://paperless.example.org/sub', true],
			'https' => ['https://paperless.example.org', false],
			'https lan ip' => ['https://192.0.2.10:8443', false],
			'http localhost' => ['http://localhost:8000', false],
			'http localhost upper' => ['http://LOCALHOST:8000', false],
			'http loopback v4' => ['http://127.0.0.1:8000', false],
			'http loopback v4 no port' => ['http://127.0.0.1', false],
			'http loopback v6' => ['http://[::1]:8000', false],
			'other loopback address' => ['http://127.0.0.2:8000', true],
			'localhost as subdomain' => ['http://localhost.example.org', true],
			'loopback as subdomain' => ['http://127.0.0.1.example.org', true],
			'localhost prefix host' => ['http://mylocalhost', true],
			'unconfigured' => ['', false],
		];
	}

	#[DataProvider('urls')]
	public function testIsInsecureTransport(string $internal, bool $expected): void {
		$this->configure($internal);
		$this->assertSame($expected, $this->config()->isInsecureTransport(), $internal);
	}

	public function testPublicUrlDoesNotInfluenceTheVerdict(): void {
		$this->configure('https://paperless.example.org', 'http://public.example.org');
		$this->assertFalse($this->config()->isInsecureTransport());
		$this->configure('http://192.0.2.10:8000', 'https://public.example.org');
		$this->assertTrue($this->config()->isInsecureTransport());
	}

	public function testSavedUrlIsEvaluatedAfterNormalization(): void {
		$this->config()->saveAdmin(' HTTP://LocalHost:8000/ ', '', false, [], true);
		$this->assertFalse($this->config()->isInsecureTransport());
		$this->config()->saveAdmin('HTTP://Paperless.Example.ORG/', '', false, [], true);
		$this->assertTrue($this->config()->isInsecureTransport());
	}
}
