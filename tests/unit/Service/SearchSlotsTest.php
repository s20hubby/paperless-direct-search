<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\SearchSlots;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCA\PaperlessDirectSearch\Tests\Support\FakeNullMemcache;
use OCA\PaperlessDirectSearch\Tests\Support\FakePlainCache;
use OCA\PaperlessDirectSearch\Tests\Support\FakeThrowingMemcache;
use OCA\PaperlessDirectSearch\Tests\Support\FakeUnavailableMemcache;
use OCA\PaperlessDirectSearch\Tests\Support\FakeUnavailablePlainCache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 0.3.0 A37: the limit on searches running at the same time, all users together. */
final class SearchSlotsTest extends BaseTestCase {
	private const PREFIX = 'paperless_direct_search_slots';
	private const HANDLE = '/^[0-5]:[0-2]:[0-9a-f]{64}:[0-9a-f]{16}$/D';
	private const KEY = '/^(slot[0-5]|u[0-9a-f]{64}:[0-2])$/D';

	protected function setUp(): void {
		parent::setUp();
		$this->needs(SearchSlots::class);
	}

	/** @return list<string> */
	private function fill(SearchSlots $s): array {
		$out = [];
		for ($i = 0; $i < 6; $i++) {
			$h = $s->acquire('user' . intdiv($i, 3));
			$this->assertIsString($h, 'slot ' . $i);
			$this->assertMatchesRegularExpression(self::HANDLE, $h);
			$out[] = $h;
		}
		return $out;
	}

	/** @return array<string, mixed> the shared slots only */
	private static function shared(array $store): array {
		return array_filter($store, static fn (string $k) => str_starts_with($k, 'slot'), ARRAY_FILTER_USE_KEY);
	}

	/** @return array<string, mixed> the per-user slots only */
	private static function perUser(array $store): array {
		return array_filter($store, static fn (string $k) => str_starts_with($k, 'u'), ARRAY_FILTER_USE_KEY);
	}

	private static function userKey(string $uid, int $u): string {
		return 'u' . hash('sha256', $uid) . ':' . $u;
	}

	public function testShape(): void {
		$this->assertSame(6, SearchSlots::SLOTS);
		$this->assertSame(15, SearchSlots::TTL);
		$this->assertGreaterThan(8, SearchSlots::TTL, 'longer than the search budget');
		$rc = new \ReflectionClass(SearchSlots::class);
		$this->assertTrue($rc->isFinal());
		$params = $rc->getConstructor()?->getParameters() ?? [];
		$this->assertCount(1, $params);
		$this->assertSame(ICacheFactory::class, (string)$params[0]->getType());
		$this->assertSame('?string', (string)$rc->getMethod('acquire')->getReturnType());
		$this->assertSame(3, SearchSlots::USER_SLOTS);
		$this->assertSame(['userId' => 'string'], array_column(array_map(static fn ($p) => [$p->getName(), (string)$p->getType()], $rc->getMethod('acquire')->getParameters()), 1, 0));
		$this->assertSame('void', (string)$rc->getMethod('release')->getReturnType());
		$this->assertSame(['string'], array_map(static fn ($p) => (string)$p->getType(), $rc->getMethod('release')->getParameters()));
	}

	public function testSixAreAcquiredTheSeventhIsNull(): void {
		$s = $this->slots();
		$handles = $this->fill($s);
		$this->assertNull($s->acquire('other'));
		foreach ($handles as $i => $h) {
			[$n, $u, $hash, $id] = explode(':', $h);
			$uid = 'user' . intdiv($i, 3);
			$this->assertSame((string)$i, $n, 'slots are tried in order 0..5');
			$this->assertSame((string)($i % 3), $u, 'user slots are tried in order 0..2');
			$this->assertSame(hash('sha256', $uid), $hash);
			$this->assertSame($id, $this->slotCache->store['slot' . $i], 'the cache holds the owner id');
			$this->assertSame($id, $this->slotCache->store[self::userKey($uid, $i % 3)]);
		}
		$this->assertSame(['slot0', 'slot1', 'slot2', 'slot3', 'slot4', 'slot5'], array_keys(self::shared($this->slotCache->store)));
		$this->assertCount(12, $this->slotCache->store, 'the refused user keeps no user slot');
	}

	public function testOneUserGetsThreeAndNeverTouchesTheSharedSlotsAfterThat(): void {
		$s = $this->slots();
		for ($i = 0; $i < 3; $i++) {
			$this->assertIsString($s->acquire('alice'));
		}
		$this->slotCache->adds = [];
		$this->assertNull($s->acquire('alice'));
		$this->assertSame(
			[self::userKey('alice', 0), self::userKey('alice', 1), self::userKey('alice', 2)],
			array_column($this->slotCache->adds, 0),
		);
		$this->assertCount(3, self::shared($this->slotCache->store));
		for ($i = 0; $i < 3; $i++) {
			$this->assertIsString($s->acquire('bob'), 'others are not blocked');
		}
	}

	public function testTheUserSlotIsGivenBackWhenAllSharedSlotsAreBusy(): void {
		$s = $this->slots();
		$this->fill($s);
		$before = $this->slotCache->store;
		$this->slotCache->cads = [];
		$this->assertNull($s->acquire('carol'));
		$this->assertSame($before, $this->slotCache->store);
		$this->assertCount(1, $this->slotCache->cads);
		$this->assertSame(self::userKey('carol', 0), $this->slotCache->cads[0][0]);
	}

	public function testReleaseFreesTheUserShare(): void {
		$s = $this->slots();
		$a = (string)$s->acquire('alice');
		$s->acquire('alice');
		$s->acquire('alice');
		$s->release($a);
		$this->assertStringStartsWith('0:0:', (string)$s->acquire('alice'));
	}

	public function testEveryAddCarriesTheTtl(): void {
		$s = $this->slots();
		$this->fill($s);
		$s->acquire('other');
		$this->assertNotEmpty($this->slotCache->adds);
		foreach ($this->slotCache->adds as [$key, , $ttl]) {
			$this->assertMatchesRegularExpression(self::KEY, $key);
			$this->assertSame(15, $ttl, $key);
		}
	}

	public function testTheDistributedCacheWithThePrefixIsUsed(): void {
		$this->slots()->acquire('alice');
		$this->assertContains(['createDistributed', self::PREFIX], $this->slotFactoryCalls);
		foreach ($this->slotFactoryCalls as [, $prefix]) {
			$this->assertSame(self::PREFIX, $prefix);
		}
		$this->assertSame([], $this->slotLocalCache->calls, 'the local cache is only the fallback');
	}

	public function testOwnerIdsAreRandom(): void {
		$s = $this->slots();
		$seen = [];
		for ($i = 0; $i < 20; $i++) {
			$h = (string)$s->acquire('alice');
			$this->assertStringStartsWith('0:0:', $h);
			$seen[] = $h;
			$s->release($h);
		}
		$this->assertCount(20, array_unique($seen));
	}

	public function testSlotsAreSharedBetweenInstances(): void {
		$this->fill($this->slots());
		$this->assertNull($this->slots()->acquire('other'));
	}

	public function testReleaseFreesExactlyThatSlot(): void {
		$s = $this->slots();
		$handles = $this->fill($s);
		$s->release($handles[3]);
		$this->assertArrayNotHasKey('slot3', $this->slotCache->store);
		$this->assertArrayNotHasKey(self::userKey('user1', 0), $this->slotCache->store);
		$this->assertCount(10, $this->slotCache->store);
		$this->assertStringStartsWith('3:', (string)$s->acquire('other'));
		$this->assertNull($s->acquire('third'));
	}

	public function testAForeignHandleFreesNothing(): void {
		$s = $this->slots();
		$handles = $this->fill($s);
		[, , $hash, $id] = explode(':', $handles[2]);
		$wrong = $id === str_repeat('0', 16) ? str_repeat('1', 16) : str_repeat('0', 16);
		$s->release('2:2:' . $hash . ':' . $wrong);
		$s->release('1:0:' . $hash . ':' . $id); // right id, wrong slots
		$this->assertCount(12, $this->slotCache->store);
		$this->assertNull($s->acquire('other'));
	}

	public function testAFormerOwnerCannotFreeSlotsTakenOverAfterTheTtl(): void {
		$s = $this->slots();
		$old = (string)$s->acquire('alice');
		$this->slotCache->store = []; // the TTL expired
		$new = (string)$s->acquire('alice');
		$this->assertStringStartsWith('0:0:', $new);
		$s->release($old);
		$id = explode(':', $new)[3];
		$this->assertEquals(['slot0' => $id, self::userKey('alice', 0) => $id], array_intersect_key($this->slotCache->store, ['slot0' => 1, self::userKey('alice', 0) => 1]));
		$this->assertCount(2, $this->slotCache->store);
		$s->release($new);
		$this->assertSame([], $this->slotCache->store);
	}

	public static function malformedHandles(): array {
		$id = '0123456789abcdef';
		$h = str_repeat('a', 64);
		return [
			'empty' => [''],
			'0.3.0 format' => ['0:' . $id],
			'slot 6' => ['6:0:' . $h . ':' . $id],
			'slot 00' => ['00:0:' . $h . ':' . $id],
			'negative' => ['-1:0:' . $h . ':' . $id],
			'user slot 3' => ['0:3:' . $h . ':' . $id],
			'short hash' => ['0:0:' . substr($h, 1) . ':' . $id],
			'long hash' => ['0:0:a' . $h . ':' . $id],
			'upper case hash' => ['0:0:' . strtoupper($h) . ':' . $id],
			'short id' => ['0:0:' . $h . ':0123456789abcde'],
			'long id' => ['0:0:' . $h . ':' . $id . '0'],
			'upper case id' => ['0:0:' . $h . ':0123456789ABCDEF'],
			'not hex' => ['0:0:' . $h . ':0123456789abcdeg'],
			'trailing newline' => ['0:0:' . $h . ':' . $id . "\n"],
			'leading space' => [' 0:0:' . $h . ':' . $id],
			'key name' => ['slot0'],
		];
	}

	#[DataProvider('malformedHandles')]
	public function testAMalformedHandleNeverReachesTheCache(string $handle): void {
		$s = $this->slots();
		foreach (range(0, 5) as $i) {
			$this->slotCache->store['slot' . $i] = '0123456789abcdef';
		}
		$s->release($handle);
		$this->assertSame([], $this->slotCache->cads);
		$this->assertCount(6, $this->slotCache->store);
	}

	public function testReleaseUsesCompareAndDeleteForBoth(): void {
		$s = $this->slots();
		$h = (string)$s->acquire('alice');
		$s->release($h);
		$id = explode(':', $h)[3];
		$this->assertEqualsCanonicalizing([['slot0', $id], [self::userKey('alice', 0), $id]], $this->slotCache->cads);
		$this->assertNotContains('remove', $this->slotCache->calls, 'never an unconditional delete');
		$this->assertSame([], $this->slotCache->store);
	}

	public function testWithoutAnyMemcacheNothingIsLimited(): void {
		$this->slotCache = new FakePlainCache();
		$this->slotLocalCache = new FakePlainCache();
		$s = $this->slots();
		for ($i = 0; $i < 20; $i++) {
			$this->assertSame('', $s->acquire('alice'));
		}
		$s->release('');
		$s->release('0:0:' . str_repeat('a', 64) . ':0123456789abcdef');
		$this->assertSame([], $this->slotCache->store);
		$this->assertSame([], $this->slotLocalCache->store);
		$this->assertNotContains('remove', $this->slotCache->calls);
		$this->assertNotContains('set', $this->slotCache->calls);
	}

	public function testPlainDistributedCacheFallsBackToTheLocalMemcache(): void {
		$this->slotCache = new FakePlainCache();
		$s = $this->slots();
		$this->fill($s);
		$this->assertNull($s->acquire('other'));
		$this->assertCount(12, $this->slotLocalCache->store);
		$this->assertContains(['createLocal', self::PREFIX], $this->slotFactoryCalls);
		$this->assertSame([], $this->slotCache->store);
	}

	public function testUnavailableDistributedMemcacheFallsBackToTheLocalMemcache(): void {
		$this->slotCache = new FakeUnavailableMemcache();
		$s = $this->slots();
		$h = (string)$s->acquire('alice');
		$this->assertCount(2, $this->slotLocalCache->store);
		$this->assertSame([], $this->slotCache->store);
		$s->release($h);
		$this->assertSame([], $this->slotLocalCache->store);
	}

	public function testUnavailableDistributedAndPlainLocalNeverBlocksEverything(): void {
		// The spec reads as "no usable IMemcache" => ''. Binding here only: the search is not refused outright.
		$this->slotCache = new FakeUnavailableMemcache();
		$this->slotLocalCache = new FakeUnavailablePlainCache();
		$this->assertNotNull($this->slots()->acquire('alice'));
	}

	public function testANullCacheNeverBlocks(): void {
		$this->slotCache = new FakeNullMemcache();
		$s = $this->slots();
		for ($i = 0; $i < 30; $i++) {
			$h = $s->acquire('alice');
			$this->assertNotNull($h);
			$s->release($h);
		}
		for ($i = 0; $i < 30; $i++) {
			$this->assertNotNull($s->acquire('alice'));
		}
	}

	public function testAThrowingCacheFailsClosedOnAcquire(): void {
		foreach ([new \RuntimeException('redis gone'), new \Error('boom')] as $ex) {
			$c = new FakeThrowingMemcache();
			$c->addThrows = $ex;
			$this->slotCache = $c;
			$this->assertNull($this->slots()->acquire('alice'));
		}
	}

	public function testAThrowingCacheIsSilentOnRelease(): void {
		foreach ([new \RuntimeException('redis gone'), new \Error('boom')] as $ex) {
			$c = new FakeThrowingMemcache();
			$c->cadThrows = $ex;
			$this->slotCache = $c;
			$s = $this->slots();
			$h = (string)$s->acquire('alice');
			$s->release($h);
			$this->assertContains('cad', $c->calls);
		}
		$this->assertSame([], $this->logger->records);
	}

	public function testTheProviderTakesSlotsAndClockInTheSpecifiedOrder(): void {
		$params = (new \ReflectionClass(PaperlessSearchProvider::class))->getConstructor()->getParameters();
		$this->assertSame(
			[
				['config', 'OCA\PaperlessDirectSearch\Service\ConfigService'],
				['client', 'OCA\PaperlessDirectSearch\Service\PaperlessClient'],
				['rateLimiter', 'OCA\PaperlessDirectSearch\Service\RateLimiter'],
				['slots', SearchSlots::class],
				['clock', 'OCA\PaperlessDirectSearch\Service\Clock'],
				['groupManager', 'OCP\IGroupManager'],
				['l10n', 'OCP\IL10N'],
				['urlGenerator', 'OCP\IURLGenerator'],
			],
			array_map(static fn (\ReflectionParameter $p) => [$p->getName(), (string)$p->getType()], $params),
		);
	}
}
