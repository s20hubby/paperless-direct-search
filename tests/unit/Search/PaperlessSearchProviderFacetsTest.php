<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Search;

use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\TextSanitizer;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 0.2.0: A14 (facet and all-results entries), S5 (links), and the provider part of A18. */
final class PaperlessSearchProviderFacetsTest extends BaseTestCase {
	private const BASE = 'https://paperless.example.org';
	private const ICON = 'IMG:paperless_direct_search:app.svg';

	protected function setUp(): void {
		parent::setUp();
		$this->configure(self::INTERNAL, self::BASE);
		$this->seedToken('alice');
	}

	// ----------------------------------------------------------------- helpers

	/** @return list<array> */
	private static function hitItems(int $n): array {
		$out = [];
		for ($i = 1; $i <= $n; $i++) {
			$out[] = ['id' => $i, 'title' => 'Doc ' . $i, 'created' => '2024-05-17', '__search_hit__' => ['highlights' => 'Hit ' . $i]];
		}
		return $out;
	}

	/** @return list<array> facet items: [id, name, count|null] */
	private static function facetItems(array $rows): array {
		$out = [];
		foreach ($rows as [$id, $name, $count]) {
			$item = ['id' => $id, 'name' => $name];
			if ($count !== null) {
				$item['document_count'] = $count;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * @param int|list<array> $hits number of hits or raw document items
	 * @param array<string, array|\Throwable|callable> $extra routes overriding the defaults
	 */
	private function route(int|array $hits = 1, array $tags = [], array $corr = [], array $types = [], bool $next = false, array $extra = []): void {
		$items = is_int($hits) ? self::hitItems($hits) : $hits;
		$this->respondByPath($extra + [
			'/api/documents/' => [200, ['count' => count($items), 'next' => $next ? 'http://evil.example/api/documents/?page=2' : null, 'results' => $items]],
			'/api/tags/' => [200, ['results' => self::facetItems($tags)]],
			'/api/correspondents/' => [200, ['results' => self::facetItems($corr)]],
			'/api/document_types/' => [200, ['results' => self::facetItems($types)]],
		]);
	}

	private function doSearch(string $term = 'rechnung', mixed $cursor = null, int $limit = 5, string $uid = 'alice'): array {
		return $this->json($this->provider()->search($this->user($uid), $this->query($term, $cursor, $limit)));
	}

	/** @return list<string> */
	private function paths(): array {
		return array_map(static fn (array $r) => (string)substr($r['uri'], strlen('http://192.0.2.10:8000')), $this->requests);
	}

	/** @return list<string> */
	private static function titles(array $r): array {
		return array_column($r['entries'], 'title');
	}

	/** l10n calls without the provider-name lookup. @return list<array{0: string, 1: list<mixed>}> */
	private function l10nCallsWithoutName(): array {
		return array_values(array_filter($this->l10nCalls, static fn (array $c) => !($c[0] === 't' && $c[1][0] === 'Paperless')));
	}

	private function assertEmptyResult(array $json, string $why = ''): void {
		$this->assertSame('Paperless', $json['name'], $why);
		$this->assertSame([], $json['entries'], $why);
		$this->assertFalse($json['isPaginated'], $why);
		$this->assertNull($json['cursor'], $why);
	}

	// ---------------------------------------------------------------- constants

	public function testConstants(): void {
		$this->assertSame(100, PaperlessSearchProvider::NAME_MAX);
		$this->assertSame(5, PaperlessSearchProvider::MAX_FACETS);
		$this->assertSame(60, PaperlessSearchProvider::TERM_DISPLAY_MAX);
		// unchanged from 0.1.0
		$this->assertSame(200, PaperlessSearchProvider::TITLE_MAX);
		$this->assertSame(240, PaperlessSearchProvider::EXCERPT_MAX);
		$this->assertSame(3, PaperlessSearchProvider::MIN_TERM_LENGTH);
		$this->assertSame(200, PaperlessSearchProvider::MAX_TERM_LENGTH);
		$this->assertSame(50, PaperlessSearchProvider::MAX_PAGE);
	}

	// ------------------------------------------------------ page 1: order, fields

	public static function hitsAroundTheFacets(): array {
		return [
			'no hit: facets only' => [0, [], []],
			'one hit' => [1, ['Doc 1'], []],
			'two hits' => [2, ['Doc 1', 'Doc 2'], []],
			'three hits' => [3, ['Doc 1', 'Doc 2'], ['Doc 3']],
			'five hits' => [5, ['Doc 1', 'Doc 2'], ['Doc 3', 'Doc 4', 'Doc 5']],
		];
	}

	/** Spec A46: two hits, the facets, the other hits, the all-results entry. */
	#[DataProvider('hitsAroundTheFacets')]
	public function testPageOneOrderPutsTwoHitsBeforeTheFacets(int $hits, array $before, array $after): void {
		$this->route($hits, [[11, 'Haus', 4], [12, 'Auto', 2]], [[21, 'Stadtwerke', 9]], [[31, 'Rechnung', 1]]);
		$r = $this->doSearch();
		$facets = ['Tag: Haus', 'Tag: Auto', 'Correspondent: Stadtwerke', 'Document type: Rechnung'];
		$all = $hits > 0 ? ['All results for “rechnung” in Paperless'] : [];
		$this->assertSame([...$before, ...$facets, ...$after, ...$all], self::titles($r));
		$this->assertTrue(array_is_list($r['entries']));
	}

	public function testRequestsAreDocumentsThenTagsCorrespondentsDocumentTypes(): void {
		$this->route(1, [[1, 'A', 1]]);
		$this->doSearch();
		$this->assertSame(['/api/documents/', '/api/tags/', '/api/correspondents/', '/api/document_types/'], $this->paths());
		$this->assertSame(self::TOKEN, substr($this->requests[1]['options']['headers']['Authorization'], 6));
		foreach ($this->requests as $req) {
			$this->assertSame('Token ' . self::TOKEN, $req['options']['headers']['Authorization']);
			$this->assertSame(false, $req['options']['allow_redirects']);
		}
		foreach ([1, 2, 3] as $i) {
			$this->assertSame(['name__icontains' => 'rechnung', 'ordering' => '-document_count', 'page_size' => 3], $this->requests[$i]['options']['query']);
		}
		$this->assertSame(1, $this->requests[0]['options']['query']['page']);
	}

	public function testFacetEntryFieldsAreExactForEveryType(): void {
		$this->route(0, [[12, 'Haus', 7]], [[21, 'Stadtwerke', 1]], [[31, 'Rechnung', null]]);
		$e = $this->doSearch()['entries'];
		$this->assertCount(3, $e, 'no hits: facets only, no all-results entry');
		$expected = [
			['Tag: Haus', '7 documents in Paperless', self::BASE . '/documents?tags__id__all=12'],
			['Correspondent: Stadtwerke', '1 document in Paperless', self::BASE . '/documents?correspondent__id__in=21'],
			['Document type: Rechnung', 'Open in Paperless', self::BASE . '/documents?document_type__id__in=31'],
		];
		foreach ($expected as $i => [$title, $subline, $url]) {
			$this->assertSame('', $e[$i]['thumbnailUrl'], $title);
			$this->assertSame($title, $e[$i]['title']);
			$this->assertSame($subline, $e[$i]['subline'], $title);
			$this->assertSame($url, $e[$i]['resourceUrl'], $title);
			$this->assertSame(self::ICON, $e[$i]['icon'], $title);
			$this->assertFalse($e[$i]['rounded'], $title);
			$this->assertSame([], $e[$i]['attributes'], $title);
		}
	}

	public function testAllResultsEntryFieldsAreExact(): void {
		$this->route(1);
		$e = $this->doSearch('Stromrechnung 2024')['entries'];
		$this->assertCount(2, $e);
		$all = $e[1];
		$this->assertSame('', $all['thumbnailUrl']);
		$this->assertSame('All results for “Stromrechnung 2024” in Paperless', $all['title']);
		$this->assertSame('Open the full result list in Paperless', $all['subline']);
		$this->assertSame(self::BASE . '/documents?query=Stromrechnung%202024', $all['resourceUrl']);
		$this->assertSame(self::ICON, $all['icon']);
		$this->assertFalse($all['rounded']);
		$this->assertSame([], $all['attributes']);
	}

	public function testHitEntriesAreUnchanged(): void {
		$this->route(1, [[1, 'T', 1]]);
		$e = $this->doSearch()['entries'][0];
		$this->assertSame('Doc 1', $e['title']);
		$this->assertSame("2024-05-17 \u{00B7} Hit 1", $e['subline']);
		$this->assertSame(self::BASE . '/documents/1/details', $e['resourceUrl']);
		$this->assertSame(self::ICON, $e['icon']);
		$this->assertFalse($e['rounded']);
	}

	public function testPluralSublineUsesTheCountOnlyThroughN(): void {
		$this->route(0, [[1, 'A', 1], [2, 'B', 2], [3, 'C', 1000]]);
		$sub = array_column($this->doSearch()['entries'], 'subline');
		$this->assertSame(['1 document in Paperless', '2 documents in Paperless', '1000 documents in Paperless'], $sub);
	}

	// ------------------------------------------------------------------ the cap

	public function testFacetCapIsFiveAcrossTypesInTypeOrder(): void {
		$this->route(0,
			[[1, 'T1', 1], [2, 'T2', 1], [3, 'T3', 1]],
			[[4, 'C1', 1], [5, 'C2', 1], [6, 'C3', 1]],
			[[7, 'D1', 1], [8, 'D2', 1], [9, 'D3', 1]],
		);
		$r = $this->doSearch();
		$this->assertSame(['Tag: T1', 'Tag: T2', 'Tag: T3', 'Correspondent: C1', 'Correspondent: C2'], self::titles($r));
		$this->assertSame(['/api/documents/', '/api/tags/', '/api/correspondents/', '/api/document_types/'], $this->paths(), 'every type is still asked, the cap applies to the concatenation');
	}

	public function testCapWhenFirstTypesAreEmpty(): void {
		$this->route(0, [], [[4, 'C1', 1], [5, 'C2', 1], [6, 'C3', 1]], [[7, 'D1', 1], [8, 'D2', 1], [9, 'D3', 1]]);
		$this->assertSame(['Correspondent: C1', 'Correspondent: C2', 'Correspondent: C3', 'Document type: D1', 'Document type: D2'], self::titles($this->doSearch()));
	}

	public function testCapDoesNotTouchHitsOrTheAllResultsEntry(): void {
		$this->route(4,
			[[1, 'T1', 1], [2, 'T2', 1], [3, 'T3', 1]],
			[[4, 'C1', 1], [5, 'C2', 1], [6, 'C3', 1]],
			[[7, 'D1', 1]],
		);
		$t = self::titles($this->doSearch('rechnung', null, 4));
		$this->assertCount(5 + 4 + 1, $t);
		$this->assertSame('Doc 4', $t[8]);
		$this->assertSame('All results for “rechnung” in Paperless', $t[9]);
	}

	public function testFewerThanTheCapAreAllShown(): void {
		$this->route(0, [[1, 'T1', 1]], [], [[7, 'D1', 1], [8, 'D2', 1]]);
		$this->assertSame(['Tag: T1', 'Document type: D1', 'Document type: D2'], self::titles($this->doSearch()));
	}

	// ------------------------------------------------------------- partial failure

	public static function failureKinds(): array {
		return [
			'http 500' => [[500, 'oops'], 'http_error'],
			'unauthorized' => [[401, ''], 'unauthorized'],
			'forbidden' => [[403, ''], 'unauthorized'],
			'redirect' => [[302, ''], 'redirect'],
			'bad json' => [[200, '{"results":'], 'invalid_response'],
			'results not a list' => [[200, '{"results":{"a":1}}'], 'invalid_response'],
			'too large' => [[200, str_repeat(' ', 2_000_001)], 'too_large'],
			'unreachable' => [new \RuntimeException('boom ' . self::TOKEN), 'unreachable'],
			'error' => [new \Error('boom'), 'unreachable'],
		];
	}

	public static function failureMatrix(): array {
		$out = [];
		foreach (self::failureKinds() as $kind => [$route, $reason]) {
			foreach (['tag', 'correspondent', 'document_type'] as $type) {
				$out[$type . ' / ' . $kind] = [$type, $route, $reason];
			}
		}
		return $out;
	}

	#[DataProvider('failureMatrix')]
	public function testOneFailingTypeOnlyDropsThatType(string $failing, array|\Throwable $route, string $reason): void {
		$paths = ['tag' => '/api/tags/', 'correspondent' => '/api/correspondents/', 'document_type' => '/api/document_types/'];
		$this->route(1, [[1, 'T1', 1]], [[2, 'C1', 1]], [[3, 'D1', 1]], false, [$paths[$failing] => $route]);
		$r = $this->doSearch();
		$expected = ['tag' => 'Tag: T1', 'correspondent' => 'Correspondent: C1', 'document_type' => 'Document type: D1'];
		$order = array_keys($expected);
		unset($expected[$failing]);
		$queried = 4;
		if ($reason === 'unreachable') {
			// A19.2: a dead or slow Paperless costs at most one facet timeout: later types are not queried
			$after = array_slice($order, array_search($failing, $order, true) + 1);
			$expected = array_diff_key($expected, array_flip($after));
			$queried = 1 + array_search($failing, $order, true) + 1;
		}
		$this->assertSame(['Doc 1', ...array_values($expected), 'All results for “rechnung” in Paperless'], self::titles($r));
		$this->assertCount($queried, $this->requests, 'a failure is not retried' . ($reason === 'unreachable' ? ', and unreachable ends the facet queries' : ''));
		$this->assertCount(1, $this->logger->records, 'only the client logs, once');
		$this->assertSame('Paperless request failed: ' . $reason, $this->logger->records[0]['message']);
		$this->assertStringNotContainsString(self::TOKEN, $this->logger->dump() . json_encode($r));
	}

	public function testAllFacetTypesFailingStillYieldsHitsAndAllResults(): void {
		$this->route(1, [], [], [], false, [
			'/api/tags/' => [500, ''],
			'/api/correspondents/' => [429, ''],
			'/api/document_types/' => [200, 'not json'],
		]);
		$this->assertSame(['Doc 1', 'All results for “rechnung” in Paperless'], self::titles($this->doSearch()));
		$this->assertCount(3, $this->logger->records);
	}

	public static function unreachablePositions(): array {
		return [
			'tags unreachable: no other type is asked' => ['/api/tags/', ['/api/documents/', '/api/tags/'], []],
			'correspondents unreachable: tags shown, document types not asked' => ['/api/correspondents/', ['/api/documents/', '/api/tags/', '/api/correspondents/'], ['Tag: T1']],
			'document types unreachable: the first two shown' => ['/api/document_types/', ['/api/documents/', '/api/tags/', '/api/correspondents/', '/api/document_types/'], ['Tag: T1', 'Correspondent: C1']],
		];
	}

	#[DataProvider('unreachablePositions')]
	public function testUnreachableStopsFurtherFacetQueries(string $failingPath, array $expectedPaths, array $expectedFacetTitles): void {
		$this->route(1, [[1, 'T1', 1]], [[2, 'C1', 1]], [[3, 'D1', 1]], false, [$failingPath => new \RuntimeException('connect timeout ' . self::TOKEN)]);
		$r = $this->doSearch();
		$this->assertSame(['Doc 1', ...$expectedFacetTitles, 'All results for “rechnung” in Paperless'], self::titles($r));
		$this->assertSame($expectedPaths, $this->paths());
		$this->assertCount(1, $this->logger->records);
		$this->assertSame('Paperless request failed: unreachable', $this->logger->records[0]['message']);
	}

	public function testTooLargeAndOtherReasonsDoNotStopTheFacetQueries(): void {
		foreach ([[500, 'x'], [401, ''], [403, ''], [302, ''], [429, ''], [200, '{"results":'], [200, str_repeat(' ', 2_000_001)]] as $i => $route) {
			$this->requests = [];
			$this->logger->records = [];
			$this->route(1, [], [[2, 'C1', 1]], [[3, 'D1', 1]], false, ['/api/tags/' => $route]);
			$this->assertSame(
				['Doc 1', 'Correspondent: C1', 'Document type: D1', 'All results for “rechnung” in Paperless'],
				self::titles($this->doSearch()),
				'case ' . $i,
			);
			$this->assertCount(4, $this->requests, 'case ' . $i . ': all three facet types were asked');
		}
	}

	public function testANonPaperlessThrowableOutOfFindFacetsOnlyDropsThatType(): void {
		$raw = function (): \OCP\Http\Client\IResponse {
			$r = $this->createMock(\OCP\Http\Client\IResponse::class);
			$r->method('getStatusCode')->willThrowException(new \RuntimeException('not a PaperlessException'));
			return $r;
		};
		$this->route(1, [[1, 'T1', 1]], [[2, 'C1', 1]], [[3, 'D1', 1]], false, ['/api/tags/' => fn () => $raw()]);
		$this->assertSame(
			['Doc 1', 'Correspondent: C1', 'Document type: D1', 'All results for “rechnung” in Paperless'],
			self::titles($this->doSearch()),
		);
		$this->assertCount(4, $this->requests, 'the other types are still queried');
	}

	public function testAFailingTypeDoesNotShiftTheCapOntoOtherTypes(): void {
		$this->route(0, [], [[4, 'C1', 1], [5, 'C2', 1], [6, 'C3', 1]], [[7, 'D1', 1], [8, 'D2', 1], [9, 'D3', 1]], false, ['/api/tags/' => [500, '']]);
		$this->assertSame(['Correspondent: C1', 'Correspondent: C2', 'Correspondent: C3', 'Document type: D1', 'Document type: D2'], self::titles($this->doSearch()));
	}

	#[DataProvider('failureKinds')]
	public function testFailingSearchIsEmptyAndMakesNoFacetRequest(array|\Throwable $route, string $reason): void {
		$this->route(1, [[1, 'T1', 1]], [[2, 'C1', 1]], [[3, 'D1', 1]], false, ['/api/documents/' => $route]);
		$this->assertEmptyResult($this->doSearch(), $reason);
		$this->assertSame(['/api/documents/'], $this->paths(), 'search() threw: no findFacets call at all');
		$this->assertCount(1, $this->logger->records);
		$this->assertSame('Paperless request failed: ' . $reason, $this->logger->records[0]['message']);
	}

	// ----------------------------------------------------- no hits / pages >= 2

	public function testNoHitsStillShowsFacetsButNoAllResultsEntry(): void {
		$this->route(0, [[1, 'Haus', 3]], [], []);
		$r = $this->doSearch();
		$this->assertSame(['Tag: Haus'], self::titles($r));
		$this->assertFalse($r['isPaginated']);
		$this->assertNull($r['cursor']);
		$this->assertSame('Paperless', $r['name']);
	}

	public function testNoHitsNoFacetsIsTheEmptyResult(): void {
		$this->route(0);
		$this->assertEmptyResult($this->doSearch());
		$this->assertCount(4, $this->requests);
	}

	public function testHitsThatAllGetSkippedCountAsNoHits(): void {
		$this->route([['id' => 0, 'title' => 'bad'], ['id' => '5', 'title' => 'string id'], 'junk'], [[1, 'T1', 1]]);
		$this->assertSame(['Tag: T1'], self::titles($this->doSearch()));
	}

	public static function laterPages(): array {
		return [[2], ['2'], ['03'], [7], [50], ['50']];
	}

	#[DataProvider('laterPages')]
	public function testPagesFromTwoOnHaveOnlyHitsAndNoFacetRequests(mixed $cursor): void {
		$this->route(2, [[1, 'T1', 1]], [[2, 'C1', 1]], [[3, 'D1', 1]], true);
		$r = $this->doSearch('rechnung', $cursor);
		$this->assertSame(['Doc 1', 'Doc 2'], self::titles($r));
		$this->assertSame(['/api/documents/'], $this->paths());
		$this->assertSame(1, count($this->docRequests()));
		foreach ($r['entries'] as $e) {
			$this->assertStringNotContainsString('/documents?', $e['resourceUrl']);
		}
	}

	public static function firstPageCursors(): array {
		return [[null], [1], ['1'], ['001']];
	}

	#[DataProvider('firstPageCursors')]
	public function testEveryFormOfCursorOneIsPageOne(mixed $cursor): void {
		$this->route(1, [[1, 'T1', 1]]);
		$this->assertSame(['Doc 1', 'Tag: T1', 'All results for “rechnung” in Paperless'], self::titles($this->doSearch('rechnung', $cursor)));
	}

	public function testPaginationOfHitsIsUnaffectedByTheExtraEntries(): void {
		$this->route(2, [[1, 'T1', 1]], [], [], true);
		$r = $this->doSearch();
		$this->assertTrue($r['isPaginated']);
		$this->assertSame(2, $r['cursor']);
		$this->assertCount(1 + 2 + 1, $r['entries']);
		$this->assertCount(4, $this->requests, 'next is never followed');

		$this->requests = [];
		$r = $this->doSearch('rechnung', 49);
		$this->assertSame(50, $r['cursor']);
		$this->assertSame(['Doc 1', 'Doc 2'], self::titles($r));

		$this->route(2, [[1, 'T1', 1]], [], [], true);
		$r = $this->doSearch('rechnung', 50);
		$this->assertFalse($r['isPaginated']);
		$this->assertNull($r['cursor']);
	}

	public function testNavigationEntriesAreIndependentOfTheLimit(): void {
		$this->route(1, [[1, 'T1', 1]], [[2, 'C1', 1]], [[3, 'D1', 1]]);
		$r = $this->doSearch('rechnung', null, 1);
		$this->assertCount(3 + 1 + 1, $r['entries'], 'Nextcloud then hides its own "load more"; the all-results entry is the way on');
		$this->assertSame(1, $this->requests[0]['options']['query']['page_size']);
		$this->assertSame(3, $this->requests[1]['options']['query']['page_size']);
	}

	// ----------------------------------------------------------- empty branches

	public function testEmptyBranchesMakeNoFacetRequestEither(): void {
		$this->route(1, [[1, 'T1', 1]]);
		$this->configure('');
		$this->assertEmptyResult($this->doSearch());
		$this->configure(self::INTERNAL, self::BASE, false, ['family']);
		$this->userGroups['alice'] = ['other'];
		$this->assertEmptyResult($this->doSearch());
		$this->configure(self::INTERNAL, self::BASE);
		$this->assertEmptyResult($this->doSearch('rechnung', null, 5, 'nobody'));
		$this->assertEmptyResult($this->doSearch('ab'));
		$this->assertEmptyResult($this->doSearch('rechnung', 'abc'));
		$this->assertEmptyResult($this->doSearch('rechnung', 51));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->cacheSets);
	}

	public function testExhaustedRateLimitMakesNoRequestAtAll(): void {
		$this->route(1, [[1, 'T1', 1]]);
		$this->cacheStore['alice:' . intdiv($this->now, 60)] = 30;
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
	}

	// -------------------------------------------------------------- rate limiter

	public function testRateLimiterIsCalledExactlyOncePerSearchNotPerRequest(): void {
		$this->route(1, [[1, 'T1', 1]], [[2, 'C1', 1]], [[3, 'D1', 1]]);
		$this->doSearch();
		$this->assertCount(4, $this->requests);
		$this->assertCount(1, $this->cacheSets, 'one budget unit for one search, however many requests it makes');
		$this->assertSame(1, $this->cacheStore['alice:' . intdiv($this->now, 60)]);
	}

	public function testThirtySearchesWithFacetsAreAllowedThe31stIsNot(): void {
		$this->route(1, [[1, 'T1', 1]]);
		$p = $this->provider();
		$u = $this->user();
		for ($i = 1; $i <= 30; $i++) {
			$r = $this->json($p->search($u, $this->query('rechnung')));
			$this->assertCount(3, $r['entries'], 'search ' . $i);
		}
		$this->assertCount(30 * 4, $this->requests);
		$before = count($this->requests);
		$this->assertEmptyResult($this->json($p->search($u, $this->query('rechnung'))));
		$this->assertCount($before, $this->requests);
	}

	public function testPageTwoConsumesOneBudgetUnitToo(): void {
		$this->route(1, [[1, 'T1', 1]]);
		$this->doSearch('rechnung', 2);
		$this->assertCount(1, $this->cacheSets);
	}

	// ---------------------------------------------------------------- user scope

	public function testFacetRequestsUseTheSearchingUsersToken(): void {
		$this->seedToken('bob', self::OTHER_TOKEN);
		$this->route(1, [[1, 'T1', 1]]);
		$this->doSearch('rechnung', null, 5, 'bob');
		$this->assertCount(4, $this->requests);
		foreach ($this->requests as $r) {
			$this->assertSame('Token ' . self::OTHER_TOKEN, $r['options']['headers']['Authorization']);
		}
	}

	// ------------------------------------------------------------------- the term

	public function testFacetRequestsCarryTheCleanedTermJustLikeSearch(): void {
		$this->route(1, [[1, 'T1', 1]]);
		$r = $this->doSearch("  foo\r\nbar\t ");
		foreach ($this->requests as $i => $req) {
			$q = $req['options']['query'];
			$this->assertSame('foo  bar', $i === 0 ? $q['query'] : $q['name__icontains'], 'request ' . $i);
		}
		$this->assertSame(self::BASE . '/documents?query=foo%20%20bar', $r['entries'][2]['resourceUrl']);
	}

	public static function urlTerms(): array {
		return [
			'plain' => ['rechnung', 'rechnung'],
			'space' => ['strom rechnung', 'strom%20rechnung'],
			'ampersand' => ['a&b=c', 'a%26b%3Dc'],
			'hash' => ['a#frag', 'a%23frag'],
			'question mark' => ['was?', 'was%3F'],
			'umlaut' => ['über', '%C3%BCber'],
			'curly quotes' => ["\u{201C}x\u{201D}", '%E2%80%9Cx%E2%80%9D'],
			'german quotes' => ["\u{201E}x\u{201C}", '%E2%80%9Ex%E2%80%9C'],
			'plus is not a space' => ['a+b', 'a%2Bb'],
			'percent is escaped' => ['100%25 sicher', '100%2525%20sicher'],
			'slash' => ['a/b', 'a%2Fb'],
			'tilde stays' => ['a~b', 'a~b'],
			'dash dot underscore stay' => ['a-b.c_d', 'a-b.c_d'],
			'quotes and angle brackets' => ['x\'y"z<>', 'x%27y%22z%3C%3E'],
			'tab becomes space' => ["foo\tbar", 'foo%20bar'],
			'padding trimmed' => ['  haus  ', 'haus'],
			'scheme lookalike' => ['javascript:alert(1)', 'javascript%3Aalert%281%29'],
			'emoji' => ["haus \u{1F3E0}", 'haus%20%F0%9F%8F%A0'],
		];
	}

	#[DataProvider('urlTerms')]
	public function testAllResultsUrlIsTheRawurlencodedTerm(string $term, string $encoded): void {
		$this->route(1);
		$e = $this->doSearch($term)['entries'];
		$this->assertCount(2, $e);
		$this->assertSame(self::BASE . '/documents?query=' . $encoded, $e[1]['resourceUrl']);
		$this->assertSame(1, substr_count($e[1]['resourceUrl'], '?'));
		$this->assertSame(0, substr_count($e[1]['resourceUrl'], '#'));
		$this->assertSame(1, substr_count($e[1]['resourceUrl'], '='));
	}

	public function testAllResultsUrlUsesTheWholeTermNotTheDisplayCut(): void {
		$term = str_repeat('ab', 50);
		$this->route(1);
		$e = $this->doSearch($term)['entries'];
		$this->assertSame(self::BASE . '/documents?query=' . $term, $e[1]['resourceUrl']);
	}

	public static function displayTerms(): array {
		return [
			'plain' => ['rechnung'],
			'exactly 60' => [str_repeat('a', 60)],
			'61 is cut' => [str_repeat('a', 61)],
			'100 is cut' => [str_repeat('a', 100)],
			'200 is cut' => [str_repeat('b', 200)],
			'multibyte cut by characters' => [str_repeat("\u{00E4}", 90)],
			'markup' => ['<b>bold</b> rechnung'],
			'script' => ['<script>alert(1)</script> rechnung'],
			'entity encoded markup' => ['&lt;img src=x onerror=alert(1)&gt; rechnung'],
			'bidi override' => ["ab\u{202E}cd rechnung"],
			'zero width' => ["re\u{200B}ch\u{200B}nung"],
			'angle brackets lone' => ['a < b > c'],
			'curly quotes inside' => ["\u{201C}rechnung\u{201D}"],
		];
	}

	#[DataProvider('displayTerms')]
	public function testAllResultsTitleUsesTheSanitizedTermCutTo60(string $term): void {
		$this->route(1);
		$e = $this->doSearch($term)['entries'];
		$shown = TextSanitizer::toPlain($term, 60);
		$this->assertSame('All results for “' . $shown . '” in Paperless', $e[1]['title']);
		$this->assertLessThanOrEqual(60, mb_strlen($shown));
		$this->assertStringNotContainsString('<', $e[1]['title']);
		$this->assertStringNotContainsString('>', $e[1]['title']);
		$this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $e[1]['title']);
		// the sanitized value is what goes through IL10N::t as the parameter
		$this->assertContains(['t', ['All results for “%s” in Paperless', [$shown]]], $this->l10nCalls);
	}

	public function testCutTermHasTheEllipsisAndExactLength(): void {
		$this->route(1);
		$e = $this->doSearch(str_repeat('a', 100))['entries'];
		$this->assertSame('All results for “' . str_repeat('a', 59) . "\u{2026}" . '” in Paperless', $e[1]['title']);
	}

	// ------------------------------------------------------------------ l10n

	public function testTitlesAndSublinesGoThroughTheTranslatorWithTheExactSourceStrings(): void {
		$this->route(1, [[12, 'Haus', 3]], [[21, 'Stadtwerke', null]], [[31, 'Rechnung', 1]]);
		$this->doSearch('stromrechnung');
		$expected = [
			['t', ['Tag: %s', ['Haus']]],
			['n', ['%n document in Paperless', '%n documents in Paperless', 3, []]],
			['t', ['Correspondent: %s', ['Stadtwerke']]],
			['t', ['Open in Paperless', []]],
			['t', ['Document type: %s', ['Rechnung']]],
			['n', ['%n document in Paperless', '%n documents in Paperless', 1, []]],
			['t', ['All results for “%s” in Paperless', ['stromrechnung']]],
			['t', ['Open the full result list in Paperless', []]],
		];
		$this->assertEqualsCanonicalizing($expected, $this->l10nCallsWithoutName());
	}

	public function testNamesAreParametersNeverPartOfTheSourceString(): void {
		$this->route(0, [[1, 'A %s B %n C', 2]], [[2, '%1$s', 2]], [[3, '{foo}', 2]]);
		$e = $this->doSearch()['entries'];
		$this->assertSame(['Tag: A %s B %n C', 'Correspondent: %1$s', 'Document type: {foo}'], array_column($e, 'title'));
		foreach ($this->l10nCallsWithoutName() as [$kind, $args]) {
			if ($kind === 't') {
				$this->assertContains($args[0], ['Tag: %s', 'Correspondent: %s', 'Document type: %s'], 'source string must be the constant, not a built one');
			}
		}
	}

	public function testNoFacetOrAllResultsTranslationOnLaterPagesOrWithoutHits(): void {
		$this->route(1, [[1, 'T1', 1]]);
		$this->doSearch('rechnung', 2);
		$this->assertSame([], $this->l10nCallsWithoutName());

		$this->l10nCalls = [];
		$this->route(0);
		$this->doSearch();
		$this->assertSame([], $this->l10nCallsWithoutName());
	}

	public function testGetNameStillTranslatesPaperless(): void {
		$this->assertSame('Paperless', $this->provider()->getName());
		$this->assertSame([['t', ['Paperless', []]]], $this->l10nCalls);
	}

	// ----------------------------------------------------------------- links

	public function testLinkBaseSubpathAndInternalFallback(): void {
		$this->configure(self::INTERNAL, 'https://example.org/paperless');
		$this->route(1, [[5, 'T', 1]], [[6, 'C', 1]], [[7, 'D', 1]]);
		$urls = array_column($this->doSearch('haus')['entries'], 'resourceUrl');
		$this->assertSame([
			'https://example.org/paperless/documents/1/details',
			'https://example.org/paperless/documents?tags__id__all=5',
			'https://example.org/paperless/documents?correspondent__id__in=6',
			'https://example.org/paperless/documents?document_type__id__in=7',
			'https://example.org/paperless/documents?query=haus',
		], $urls);

		$this->requests = [];
		$this->configure(self::INTERNAL, '');
		$this->route(1, [[5, 'T', 1]]);
		$urls = array_column($this->doSearch('haus')['entries'], 'resourceUrl');
		$this->assertSame('http://192.0.2.10:8000/documents?tags__id__all=5', $urls[1]);
		$this->assertSame('http://192.0.2.10:8000/documents?query=haus', $urls[array_key_last($urls)]);
	}

	public function testLinksAreBuiltOnlyFromBaseAndIntegerIds(): void {
		$this->respondByPath([
			'/api/documents/' => [200, ['results' => self::hitItems(1)]],
			'/api/tags/' => [200, ['results' => [['id' => 5, 'name' => 'T', 'document_count' => 1, 'url' => 'http://evil.example/', 'slug' => '../../x', 'self' => 'javascript:alert(1)']]]],
			'/api/correspondents/' => [200, ['results' => [['id' => '6', 'name' => 'string id', 'document_count' => 1], ['id' => 7.0, 'name' => 'float id', 'document_count' => 1], ['id' => 8, 'name' => 'ok', 'document_count' => 1]]]],
			'/api/document_types/' => [200, ['results' => [['id' => 0, 'name' => 'zero'], ['id' => -4, 'name' => 'neg'], ['id' => 9, 'name' => 'ok2']]]],
		]);
		$r = $this->doSearch();
		$all = (string)json_encode($r);
		$this->assertStringNotContainsString('evil', $all);
		$this->assertStringNotContainsString('javascript', $all);
		$this->assertStringNotContainsString('../', $all);
		$this->assertSame(
			[
				self::BASE . '/documents/1/details',
				self::BASE . '/documents?tags__id__all=5',
				self::BASE . '/documents?correspondent__id__in=8',
				self::BASE . '/documents?document_type__id__in=9',
				self::BASE . '/documents?query=rechnung',
			],
			array_column($r['entries'], 'resourceUrl'),
		);
	}

	public function testEveryResourceUrlStartsWithTheLinkBaseAndHasExactlyOneKnownShape(): void {
		$this->route(3, [[1, 'T', 1], [2, 'T2', 1]], [[3, 'C', 1]], [[4, 'D', 1], [5, 'D2', 1]]);
		$r = $this->doSearch('a b&c');
		foreach (array_column($r['entries'], 'resourceUrl') as $url) {
			$this->assertMatchesRegularExpression(
				'#^' . preg_quote(self::BASE, '#') . '/documents(/[1-9][0-9]*/details|\?(tags__id__all|correspondent__id__in|document_type__id__in)=[1-9][0-9]*|\?query=[A-Za-z0-9._~%-]+)$#D',
				$url,
			);
		}
	}

	// ---------------------------------------------------------------- hostile data

	public function testHostileFacetNamesNeverReachTheEntriesAsMarkup(): void {
		$this->route(0, [[1, '<img src=x onerror=alert(1)>Tag', 2]], [[2, '&lt;script&gt;alert(2)&lt;/script&gt;Corr', 2]], [[3, "Typ\u{202E}\u{200B}", 2]]);
		$r = $this->doSearch();
		foreach ($r['entries'] as $e) {
			foreach (['title', 'subline'] as $f) {
				$this->assertStringNotContainsString('<', $e[$f]);
				$this->assertStringNotContainsString('>', $e[$f]);
				$this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $e[$f]);
			}
		}
		$this->assertSame(['Tag: Tag', 'Correspondent: alert(2)Corr', 'Document type: Typ'], self::titles($r));
	}

	public function testLongFacetNamesAreCutToNameMax(): void {
		$this->route(0, [[1, str_repeat('n', 150), 2]]);
		$t = self::titles($this->doSearch())[0];
		$this->assertSame('Tag: ' . str_repeat('n', 99) . "\u{2026}", $t);
	}

	public function testResultNeverContainsTokenOrInternalUrl(): void {
		$this->route(2, [[1, 'T', 1]], [[2, 'C', 1]], [[3, 'D', 1]], true);
		$all = (string)json_encode($this->doSearch());
		$this->assertStringNotContainsString(self::TOKEN, $all);
		$this->assertStringNotContainsString('192.0.2.10', $all);
		$this->assertStringNotContainsString('/api/', $all);
	}

	public function testRandomFacetFailuresNeverThrowOutOfTheProvider(): void {
		foreach ([new \Error('e'), new \TypeError('t'), new \ValueError('v'), new \RuntimeException('r'), new \LogicException('l')] as $ex) {
			$this->requests = [];
			$this->route(1, [[1, 'T', 1]], [], [], false, ['/api/tags/' => $ex, '/api/correspondents/' => $ex, '/api/document_types/' => $ex]);
			$this->assertSame(['Doc 1', 'All results for “rechnung” in Paperless'], self::titles($this->doSearch()));
		}
	}
}
