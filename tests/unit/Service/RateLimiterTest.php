<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Service\RateLimiter;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCA\PaperlessDirectSearch\Tests\Support\FakeMemcache;
use OCA\PaperlessDirectSearch\Tests\Support\FakePlainCache;
use OCA\PaperlessDirectSearch\Tests\Support\FakeUnavailableMemcache;
use OCA\PaperlessDirectSearch\Tests\Support\FakeUnavailablePlainCache;

/** Spec section 9 / S8. */
final class RateLimiterTest extends BaseTestCase {
	public function testConstants(): void {
		$this->assertSame(30, RateLimiter::LIMIT);
		$this->assertSame(60, RateLimiter::PERIOD);
		$this->assertTrue((new \ReflectionClass(RateLimiter::class))->isFinal());
	}

	public function testUsesDistributedCacheWithSpecPrefix(): void {
		$this->now = 600;
		$this->limiter()->allow('alice');
		$this->assertSame(['paperless_direct_search_rl'], $this->cacheFactoryPrefixes);
	}

	public function test30AllowedThe31stDenied(): void {
		$this->now = 1_800_000_000;
		$l = $this->limiter();
		for ($i = 1; $i <= 30; $i++) {
			$this->assertTrue($l->allow('alice'), 'call ' . $i);
		}
		$this->assertFalse($l->allow('alice'), '31st');
		$this->assertFalse($l->allow('alice'), '32nd');
	}

	public function testDeniedCallsDoNotIncrementOrExtend(): void {
		$l = $this->limiter();
		for ($i = 0; $i < 30; $i++) {
			$l->allow('alice');
		}
		$before = count($this->cacheSets);
		$l->allow('alice');
		$l->allow('alice');
		$this->assertSame($before, count($this->cacheSets), 'a denied call must not write');
	}

	public function testKeyFormatCounterAndTtl(): void {
		$this->now = 1_800_000_030;
		$l = $this->limiter();
		$l->allow('alice');
		$l->allow('alice');
		$key = 'alice:' . intdiv(1_800_000_030, 60);
		$this->assertSame([$key, 1, 60], $this->cacheSets[0]);
		$this->assertSame([$key, 2, 60], $this->cacheSets[1]);
		$this->assertSame(2, $this->cacheStore[$key]);
		$this->assertIsInt($this->cacheSets[0][1]);
		$this->assertIsInt($this->cacheSets[0][2]);
	}

	public function testNewWindowResets(): void {
		$this->now = 1_799_999_999 - (1_799_999_999 % 60); // start of a window
		$l = $this->limiter();
		for ($i = 0; $i < 30; $i++) {
			$this->assertTrue($l->allow('alice'));
		}
		$this->assertFalse($l->allow('alice'));
		$this->now += 59;
		$this->assertFalse($l->allow('alice'), 'still the same window at +59s');
		$this->now += 1;
		$this->assertTrue($l->allow('alice'), 'window rolled over at +60s');
	}

	public function testUsersAreIndependent(): void {
		$l = $this->limiter();
		for ($i = 0; $i < 30; $i++) {
			$l->allow('alice');
		}
		$this->assertFalse($l->allow('alice'));
		$this->assertTrue($l->allow('bob'));
	}

	public function testMissingCounterIsZero(): void {
		foreach ([null, false] as $missing) {
			$this->cacheStore = [];
			$this->cacheSets = [];
			$l = $this->limiter();
			$this->assertTrue($l->allow('carol'));
			$this->assertSame(1, $this->cacheSets[0][1], var_export($missing, true));
		}
	}

	// ------------------------------------------------------------ A5

	public function testAtomicPathUsesAddThenInc(): void {
		$this->now = 1_800_000_030;
		$cache = new FakeMemcache();
		$l = $this->limiterWith($cache);
		$key = 'alice:' . intdiv($this->now, 60);
		for ($i = 1; $i <= 30; $i++) {
			$this->assertTrue($l->allow('alice'), 'call ' . $i);
		}
		$this->assertFalse($l->allow('alice'), '31st');
		$this->assertFalse($l->allow('alice'), '32nd');
		$this->assertSame([$key, 0, 60], $cache->adds[0], 'add($key, 0, PERIOD) before inc');
		$this->assertSame(array_fill(0, 32, $key), $cache->incs);
		$this->assertNotContains('get', $cache->calls, 'no racy read on the atomic path');
		$this->assertNotContains('set', $cache->calls, 'no racy write on the atomic path');
		$this->assertSame(30 + 2, $cache->store[$key]);
		$this->assertSame('add', $cache->calls[0]);
		$this->assertSame('inc', $cache->calls[1]);
	}

	public function testAtomicPathNewWindowAndPerUserKeys(): void {
		$this->now = 1_800_000_000;
		$cache = new FakeMemcache();
		$l = $this->limiterWith($cache);
		for ($i = 0; $i < 30; $i++) {
			$l->allow('alice');
		}
		$this->assertFalse($l->allow('alice'));
		$this->assertTrue($l->allow('bob'));
		$this->now += 60;
		$this->assertTrue($l->allow('alice'));
		$this->assertArrayHasKey('alice:' . intdiv(1_800_000_060, 60), $cache->store);
	}

	public static function badIncResults(): array {
		return [[false], [null], ['5'], [5.0], [true], [[]]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('badIncResults')]
	public function testAtomicPathAllowsWhenIncIsNotAnInt(mixed $result): void {
		$cache = new FakeMemcache();
		$cache->useOverride = true;
		$cache->incOverride = $result;
		$this->assertTrue($this->limiterWith($cache)->allow('alice'), 'no real counter (NullCache): cannot limit, allow');
	}

	public function testAtomicPathBoundaryOnIncResult(): void {
		$cache = new FakeMemcache();
		$cache->useOverride = true;
		$cache->incOverride = 30;
		$this->assertTrue($this->limiterWith($cache)->allow('alice'));
		$cache->incOverride = 31;
		$this->assertFalse($this->limiterWith($cache)->allow('alice'));
		$cache->incOverride = 1;
		$this->assertTrue($this->limiterWith($cache)->allow('alice'));
	}

	public function testUnavailableDistributedFallsBackToLocalMemcache(): void {
		$dist = new FakeUnavailableMemcache();
		$local = new FakeMemcache();
		$l = $this->limiterWith($dist, $local);
		for ($i = 0; $i < 30; $i++) {
			$this->assertTrue($l->allow('alice'));
		}
		$this->assertFalse($l->allow('alice'));
		$this->assertSame([], $dist->calls, 'unavailable cache is never used');
		$this->assertNotSame([], $local->incs);
		$this->assertSame(['paperless_direct_search_rl'], $this->localPrefixes === [] ? [] : array_values(array_unique($this->localPrefixes)));
	}

	public function testPlainDistributedCacheTriesLocalMemcache(): void {
		$dist = new FakePlainCache();
		$local = new FakeMemcache();
		$l = $this->limiterWith($dist, $local);
		$l->allow('alice');
		$this->assertSame([], $dist->calls);
		$this->assertSame(1, count($local->incs));
	}

	public function testNothingAtomicFallsBackToGetSetOnTheDistributedCache(): void {
		$this->now = 1_800_000_000;
		$dist = new FakePlainCache();
		$local = new FakePlainCache();
		$l = $this->limiterWith($dist, $local);
		for ($i = 0; $i < 30; $i++) {
			$this->assertTrue($l->allow('alice'));
		}
		$this->assertFalse($l->allow('alice'));
		$this->assertSame($dist->store['alice:' . intdiv($this->now, 60)], 30);
		$this->assertSame([], $local->calls, 'the non-atomic fallback uses the distributed cache');
	}

	public function testUnavailableDistributedAndNonAtomicLocalFallsBackToDistributedGetSet(): void {
		$dist = new FakeUnavailablePlainCache();
		$local = new FakePlainCache();
		$l = $this->limiterWith($dist, $local);
		$this->assertTrue($l->allow('alice'));
		$this->assertContains('set', $dist->calls);
		$this->assertSame([], $local->calls);
	}

	public function testExistingCounterAtLimitDenies(): void {
		$this->now = 1_800_000_000;
		$this->cacheStore['alice:' . intdiv($this->now, 60)] = 30;
		$this->assertFalse($this->limiter()->allow('alice'));
		$this->cacheStore['alice:' . intdiv($this->now, 60)] = 29;
		$this->assertTrue($this->limiter()->allow('alice'));
		$this->cacheStore['alice:' . intdiv($this->now, 60)] = 1000;
		$this->assertFalse($this->limiter()->allow('alice'));
	}
}
