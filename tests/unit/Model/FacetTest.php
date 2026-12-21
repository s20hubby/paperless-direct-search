<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Model;

use OCA\PaperlessDirectSearch\Model\Facet;
use PHPUnit\Framework\TestCase;

/** Spec A12. */
final class FacetTest extends TestCase {
	public function testConstantsAndTheirOrder(): void {
		$this->assertSame('tag', Facet::TYPE_TAG);
		$this->assertSame('correspondent', Facet::TYPE_CORRESPONDENT);
		$this->assertSame('document_type', Facet::TYPE_DOCUMENT_TYPE);
		$this->assertSame(['tag', 'correspondent', 'document_type'], Facet::TYPES, 'this order: it is the display order');
	}

	public function testShape(): void {
		$rc = new \ReflectionClass(Facet::class);
		$this->assertTrue($rc->isFinal());
		$this->assertFalse($rc->isInterface() || $rc->isAbstract());
		$ctor = $rc->getConstructor();
		$this->assertNotNull($ctor);
		$sig = [];
		foreach ($ctor->getParameters() as $p) {
			$sig[$p->getName()] = (string)$p->getType();
			$prop = $rc->getProperty($p->getName());
			$this->assertTrue($prop->isPublic(), $p->getName());
			$this->assertTrue($prop->isReadOnly(), $p->getName() . ' is readonly');
			$this->assertTrue($p->isPromoted(), $p->getName());
		}
		$this->assertSame(['type' => 'string', 'id' => 'int', 'name' => 'string', 'count' => '?int'], $sig);
		$this->assertCount(4, $rc->getProperties(), 'no further state');
	}

	public function testValuesAndImmutability(): void {
		$f = new Facet(Facet::TYPE_TAG, 12, 'Haus', 4);
		$this->assertSame(['tag', 12, 'Haus', 4], [$f->type, $f->id, $f->name, $f->count]);
		$n = new Facet(Facet::TYPE_DOCUMENT_TYPE, 1, 'x', null);
		$this->assertNull($n->count);
		$this->expectException(\Error::class);
		/** @psalm-suppress InaccessibleProperty */
		$f->id = 13; // @phpstan-ignore-line
	}
}
