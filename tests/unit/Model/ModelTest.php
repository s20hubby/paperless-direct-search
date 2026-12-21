<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Model;

use OCA\PaperlessDirectSearch\Model\Hit;
use OCA\PaperlessDirectSearch\Model\SearchPage;
use OCA\PaperlessDirectSearch\Service\PaperlessException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec section 3. */
final class ModelTest extends TestCase {
	public function testHitHoldsValues(): void {
		$h = new Hit(7, 'Titel', '2024-05-17', 'Auszug');
		$this->assertSame(7, $h->id);
		$this->assertSame('Titel', $h->title);
		$this->assertSame('2024-05-17', $h->created);
		$this->assertSame('Auszug', $h->excerpt);
		$this->assertNull((new Hit(1, 't', null, ''))->created);
	}

	public function testHitIsFinalAndReadonly(): void {
		$rc = new \ReflectionClass(Hit::class);
		$this->assertTrue($rc->isFinal());
		foreach (['id', 'title', 'created', 'excerpt'] as $p) {
			$this->assertTrue($rc->getProperty($p)->isReadOnly(), $p);
			$this->assertTrue($rc->getProperty($p)->isPublic(), $p);
		}
		$h = new Hit(1, 't', null, '');
		$this->expectException(\Error::class);
		/** @psalm-suppress InaccessibleProperty */
		$h->title = 'changed';
	}

	public function testSearchPage(): void {
		$hit = new Hit(1, 't', null, '');
		$p = new SearchPage([$hit], true);
		$this->assertSame([$hit], $p->hits);
		$this->assertTrue($p->hasMore);
		$this->assertFalse((new SearchPage([], false))->hasMore);
		$rc = new \ReflectionClass(SearchPage::class);
		$this->assertTrue($rc->isFinal());
		$this->assertTrue($rc->getProperty('hits')->isReadOnly());
		$this->assertTrue($rc->getProperty('hasMore')->isReadOnly());
	}

	public static function codes(): array {
		return array_map(static fn (string $c) => [$c], [
			'not_configured', 'unreachable', 'unauthorized', 'http_error', 'redirect', 'too_large', 'invalid_response',
		]);
	}

	#[DataProvider('codes')]
	public function testExceptionMessageIsExactlyTheCode(string $code): void {
		$e = new PaperlessException($code);
		$this->assertInstanceOf(\RuntimeException::class, $e);
		$this->assertSame($code, $e->getMessage());
		$this->assertSame($code, $e->reason());
	}
}
