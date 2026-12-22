<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Search;

use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\Clock;
use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Service\SearchSlots;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCA\PaperlessDirectSearch\Tests\Support\FakeNullMemcache;
use OCA\PaperlessDirectSearch\Tests\Support\FakePlainCache;
use OCA\PaperlessDirectSearch\Tests\Support\FakeThrowingMemcache;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 0.3.0 A36 (one time budget per search) and A37 (slots), seen from the provider. */
final class PaperlessSearchProviderLimitsTest extends BaseTestCase {
	private const ALL = ['documents', 'tags', 'correspondents', 'document_types'];

	protected function setUp(): void {
		parent::setUp();
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('alice');
	}

	private function doSearch(string $term = 'rechnung', mixed $cursor = null, string $uid = 'alice'): array {
		return $this->json($this->provider()->search($this->user($uid), $this->query($term, $cursor)));
	}

	/** @return list<string> */
	private function asked(): array {
		return array_map(static fn (array $r) => basename($r['uri']), $this->requests);
	}

	/**
	 * Every endpoint answers; each request lets $seconds[endpoint] pass on the fake clock and records
	 * how many slots are held at that moment.
	 *
	 * @param array<string, float> $seconds
	 * @param list<int> $held
	 */
	private function timedRoutes(array $seconds, array &$held = [], bool $next = false): void {
		$clock = $this->clock();
		$routes = [];
		foreach (self::ALL as $i => $name) {
			$body = $name === 'documents'
				? ['results' => [['id' => 1, 'title' => 'Doc 1']], 'next' => $next ? 'x' : null]
				: ['results' => [['id' => $i, 'name' => 'F' . $i, 'document_count' => 2]]];
			$routes['/api/' . $name . '/'] = function () use ($clock, $seconds, $name, $body, &$held): IResponse {
				$held[] = count($this->slotCache->store);
				$clock->t += $seconds[$name] ?? 0.0;
				return $this->response(200, json_encode($body));
			};
		}
		$this->respondByPath($routes);
	}

	// ----------------------------------------------------------- the clock

	public function testClockIsAMonotonicSecondsClockThatCanBeReplaced(): void {
		$this->needs(Clock::class);
		$this->assertFalse((new \ReflectionClass(Clock::class))->isFinal(), 'tests replace it');
		$this->assertSame('float', (string)(new \ReflectionMethod(Clock::class, 'now'))->getReturnType());
		$c = new Clock();
		$a = $c->now();
		usleep(50000);
		$b = $c->now();
		$this->assertGreaterThanOrEqual(0.03, $b - $a, 'unit is seconds');
		$this->assertLessThan(5.0, $b - $a, 'unit is seconds, not milli- or nanoseconds');
		$this->assertLessThan(abs($a - microtime(true)), 1_000.0, 'monotonic (hrtime), not the wall clock');
	}

	public function testBudgetConstant(): void {
		$this->assertTrue(defined(PaperlessSearchProvider::class . '::SEARCH_BUDGET'), 'SEARCH_BUDGET');
		$this->assertSame(8, constant(PaperlessSearchProvider::class . '::SEARCH_BUDGET'));
		$this->assertSame(PaperlessClient::TIMEOUT, constant(PaperlessSearchProvider::class . '::SEARCH_BUDGET'));
	}

	// ----------------------------------------------------------- budget

	/** @return array<string, array{0: array<string, float>, 1: list<string>}> */
	public static function budgets(): array {
		return [
			'no time passes' => [[], self::ALL],
			'exactly 6 s used: still queried' => [['documents' => 6.0], self::ALL],
			'just above 6 s: none' => [['documents' => 6.001], ['documents']],
			'document request used everything' => [['documents' => 8.0], ['documents']],
			'first type uses the rest' => [['documents' => 5.0, 'tags' => 1.5], ['documents', 'tags']],
			'second type uses the rest' => [['tags' => 3.5, 'correspondents' => 3.5], ['documents', 'tags', 'correspondents']],
			'exactly 6 s before the last type' => [['documents' => 4.0, 'tags' => 1.0, 'correspondents' => 1.0], self::ALL],
			'sum just above 6 s before the last type' => [['documents' => 4.0, 'tags' => 1.0, 'correspondents' => 1.25], ['documents', 'tags', 'correspondents']],
		];
	}

	#[DataProvider('budgets')]
	public function testFacetTypesAreOnlyStartedWhileTheyFitTheBudget(array $seconds, array $expected): void {
		$this->timedRoutes($seconds);
		$r = $this->doSearch();
		$this->assertSame($expected, $this->asked());
		$titles = array_column($r['entries'], 'title');
		$this->assertContains('Doc 1', $titles, 'hits are always shown');
		$this->assertSame('All results for “rechnung” in Paperless', end($titles));
		$this->assertCount(count($expected) - 1 + 2, $titles, 'the facets already fetched are shown');
		$this->assertSame([], $this->logger->records);
	}

	public function testTheBudgetStartsAnewForEverySearch(): void {
		$this->timedRoutes([]);
		$p = $this->provider();
		$p->search($this->user(), $this->query('rechnung'));
		$this->clock()->t += 1000.0;
		$p->search($this->user(), $this->query('rechnung'));
		$this->assertCount(8, $this->requests);
	}

	public function testTimeSpentBeforeTheDocumentRequestIsNotCounted(): void {
		$this->timedRoutes([]);
		$clock = $this->clock();
		$this->slotCache->onAdd = static function () use ($clock): void {
			$clock->t += 100.0; // a slow cache: before client->search()
		};
		$this->doSearch();
		$this->assertSame(self::ALL, $this->asked(), '$start is taken immediately before client->search()');
	}

	public function testTheClientTimeoutsAreUnchanged(): void {
		$this->timedRoutes([]);
		$this->doSearch();
		$this->assertSame([8, 2, 2, 2], array_map(static fn (array $r) => $r['options']['timeout'], $this->requests));
		$this->assertSame([3, 1, 1, 1], array_map(static fn (array $r) => $r['options']['connect_timeout'], $this->requests));
	}

	// ----------------------------------------------------------- slots

	public function testOneSlotIsHeldDuringEveryRequestAndReleasedAfterwards(): void {
		$held = [];
		$this->timedRoutes([], $held);
		$this->doSearch();
		$this->assertSame([2, 2, 2, 2], $held, 'user and shared slot held while the documents and the facets are fetched');
		$this->assertCount(2, $this->slotCache->adds);
		$this->assertCount(2, $this->slotCache->cads);
		$this->assertSame([], $this->slotCache->store);
	}

	public function testLaterPagesTakeASlotToo(): void {
		$held = [];
		$this->timedRoutes([], $held);
		$this->doSearch('rechnung', 2);
		$this->assertSame([2], $held);
		$this->assertSame([], $this->slotCache->store);
	}

	/** @return array<string, array{0: string, 1: mixed}> */
	public static function failingRequests(): array {
		$out = [];
		foreach (['documents', 'tags', 'correspondents', 'document_types'] as $path) {
			$out[$path . ' http 500'] = [$path, [500, 'x']];
			$out[$path . ' exception'] = [$path, new \RuntimeException('x')];
			$out[$path . ' error'] = [$path, new \Error('x')];
			$out[$path . ' bad json'] = [$path, [200, '{']];
		}
		return $out;
	}

	#[DataProvider('failingRequests')]
	public function testTheSlotIsReleasedWhenARequestFails(string $path, mixed $failure): void {
		$routes = [];
		foreach (self::ALL as $name) {
			$routes['/api/' . $name . '/'] = [200, ['results' => []]];
		}
		$routes['/api/' . $path . '/'] = $failure;
		$this->respondByPath($routes);
		$this->doSearch();
		$this->assertCount(2, $this->slotCache->adds, 'a user and a shared slot were taken');
		$this->assertCount(2, $this->slotCache->cads, 'and released');
		$this->assertSame([], $this->slotCache->store);
	}

	public function testTheSlotIsReleasedWhenAResponseObjectThrows(): void {
		$bad = function (): IResponse {
			$r = $this->createMock(IResponse::class);
			$r->method('getStatusCode')->willThrowException(new \Error('not a PaperlessException'));
			return $r;
		};
		foreach (['documents', 'tags'] as $path) {
			$routes = [];
			foreach (self::ALL as $name) {
				$routes['/api/' . $name . '/'] = [200, ['results' => []]];
			}
			$routes['/api/' . $path . '/'] = fn () => $bad();
			$this->respondByPath($routes);
			$this->doSearch();
			$this->assertSame([], $this->slotCache->store, $path);
		}
		$this->assertCount(4, $this->slotCache->cads);
	}

	public function testThirtySearchesDoNotLeakSlots(): void {
		$this->respondHits(1);
		$p = $this->provider();
		for ($i = 0; $i < 30; $i++) {
			$this->assertNotSame([], $this->json($p->search($this->user(), $this->query('rechnung')))['entries'], 'search ' . $i);
		}
		$this->assertCount(60, $this->slotCache->cads);
		$this->assertSame([], $this->slotCache->store);
	}

	public function testAllSlotsBusyMeansEmptyWithoutRequestAndForeignSlotsStay(): void {
		$this->respondHits(1);
		for ($i = 0; $i < 6; $i++) {
			$this->slotCache->store['slot' . $i] = 'other' . $i;
		}
		$r = $this->doSearch();
		$this->assertSame([], $r['entries']);
		$this->assertFalse($r['isPaginated']);
		$this->assertSame([], $this->requests);
		$this->assertSame(0, $this->newClientCalls);
		$this->assertSame(['u' . hash('sha256', 'alice') . ':0'], array_column($this->slotCache->cads, 0), 'only the own user slot is given back');
		$this->assertCount(6, $this->slotCache->store);
		$this->assertCount(1, $this->cacheSets, 'the rate limiter comes first');
	}

	public function testSlotsAreCountedAcrossUsers(): void {
		$this->respondHits(1);
		$this->seedToken('bob', self::OTHER_TOKEN);
		$s = $this->slots();
		for ($i = 0; $i < 5; $i++) {
			$s->acquire('other' . $i); // other people's running searches
		}
		$this->assertNotSame([], $this->doSearch('rechnung', null, 'bob')['entries'], 'the sixth slot is free');
		$s->acquire('other5');
		$before = count($this->requests);
		$this->assertSame([], $this->doSearch('rechnung', null, 'alice')['entries']);
		$this->assertCount($before, $this->requests);
	}

	public function testThreeRunningSearchesOfOneUserBlockOnlyThatUser(): void {
		$this->respondHits(1);
		$this->seedToken('bob', self::OTHER_TOKEN);
		$s = $this->slots();
		for ($i = 0; $i < 3; $i++) {
			$this->assertIsString($s->acquire('alice'));
		}
		$this->assertSame([], $this->doSearch()['entries']);
		$this->assertSame([], $this->requests);
		$this->assertNotSame([], $this->doSearch('rechnung', null, 'bob')['entries']);
	}

	public function testARateLimitedSearchTakesNoSlot(): void {
		$this->needs(SearchSlots::class);
		$this->respondHits(1);
		$this->cacheStore['alice:' . intdiv($this->now, 60)] = 30;
		$this->doSearch();
		$this->assertSame([], $this->slotCache->calls);
		$this->assertSame([], $this->requests);
	}

	public function testSearchesThatEndBeforeTheRateLimiterTakeNoSlot(): void {
		$this->needs(SearchSlots::class);
		$this->respondHits(1);
		$this->doSearch('ab');
		$this->doSearch('rechnung', 'abc');
		$this->doSearch('rechnung', 51);
		$this->doSearch('rechnung', null, 'nobody');
		$this->configure(self::INTERNAL, '', false, ['family']);
		$this->doSearch();
		$this->configure('');
		$this->doSearch();
		$this->assertSame([], $this->slotCache->calls);
		$this->assertSame([], $this->requests);
	}

	public function testWithoutAMemcacheTheSearchStillWorks(): void {
		$this->needs(SearchSlots::class);
		$this->slotCache = new FakePlainCache();
		$this->slotLocalCache = new FakePlainCache();
		$this->respondHits(1);
		$this->assertNotSame([], $this->doSearch()['entries']);
	}

	public function testWithANullCacheTheSearchStillWorks(): void {
		$this->needs(SearchSlots::class);
		$this->slotCache = new FakeNullMemcache();
		$this->respondHits(1);
		$p = $this->provider();
		for ($i = 0; $i < 10; $i++) {
			$this->assertNotSame([], $this->json($p->search($this->user(), $this->query('rechnung')))['entries']);
		}
		$this->assertCount(10, $this->docRequests());
	}

	public function testAFailingCacheMeansNoRequest(): void {
		$c = new FakeThrowingMemcache();
		$c->addThrows = new \RuntimeException('redis gone');
		$this->slotCache = $c;
		$this->respondHits(1);
		$this->assertSame([], $this->doSearch()['entries']);
		$this->assertSame([], $this->requests);
	}
}
