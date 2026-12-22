<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Search;

use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCP\Search\IProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec section 10; S1, S5, S6, S7, S8, S9. */
final class PaperlessSearchProviderTest extends BaseTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('alice');
		$this->respondHits(1);
	}

	private function assertEmptyResult(array $json, string $why = ''): void {
		$this->assertSame('Paperless', $json['name'], $why);
		$this->assertSame([], $json['entries'], $why);
		$this->assertFalse($json['isPaginated'], $why);
		$this->assertNull($json['cursor'], $why);
	}

	/**
	 * Hit-centred view (0.2.0): the trailing "all results" navigation entry of page 1 is removed here,
	 * it and the facet entries are covered by PaperlessSearchProviderFacetsTest. Facet endpoints answer empty.
	 */
	private function doSearch(string $term = 'rechnung', mixed $cursor = null, int $limit = 5, string $uid = 'alice'): array {
		$r = $this->json($this->provider()->search($this->user($uid), $this->query($term, $cursor, $limit)));
		$r['entries'] = array_values(array_filter(
			$r['entries'],
			static fn (array $e) => !str_contains($e['resourceUrl'], '/documents?query='),
		));
		return $r;
	}

	// ------------------------------------------------------------ identity

	public function testIdentity(): void {
		$p = $this->provider();
		$this->assertInstanceOf(IProvider::class, $p);
		$this->assertSame('paperless_direct_search', $p->getId());
		$this->assertSame('paperless_direct_search', PaperlessSearchProvider::PROVIDER_ID);
		$this->assertSame('Paperless', $p->getName());
		foreach ([['files.View.index', []], ['', []], ['settings.PersonalSettings.index', ['section' => 'x']]] as [$route, $params]) {
			$this->assertSame(60, $p->getOrder($route, $params));
		}
	}

	public function testConstants(): void {
		$this->assertSame(3, PaperlessSearchProvider::MIN_TERM_LENGTH);
		$this->assertSame(200, PaperlessSearchProvider::MAX_TERM_LENGTH);
		$this->assertSame(50, PaperlessSearchProvider::MAX_PAGE);
		$this->assertSame(200, PaperlessSearchProvider::TITLE_MAX);
		$this->assertSame(240, PaperlessSearchProvider::EXCERPT_MAX);
	}

	// -------------------------------------------------------- empty branches

	public function testHappyPathMakesExactlyOneRequest(): void {
		$r = $this->doSearch();
		$this->assertCount(1, $this->docRequests());
		$this->assertCount(1, $r['entries']);
	}

	public function testNotConfiguredIsEmptyWithoutAnyRequestOrRateLimitUse(): void {
		$this->configure('');
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->cacheSets);
	}

	public function testInvalidPublicUrlIsEmptyWithoutAnyRequestOrRateLimitUse(): void {
		// Written around saveAdmin(): no usable link base, so no hit could be opened and nothing is requested.
		$this->configure(self::INTERNAL, 'javascript:alert(1)');
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->cacheSets);
	}

	public function testGroupRestrictionNotMember(): void {
		$this->configure(self::INTERNAL, '', false, ['family', 'admins']);
		$this->userGroups['alice'] = ['other'];
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->cacheSets);
		$this->assertSame([['alice', 'family'], ['alice', 'admins']], $this->groupChecks);
	}

	public function testGroupRestrictionMemberOfAny(): void {
		$this->configure(self::INTERNAL, '', false, ['family', 'admins']);
		$this->userGroups['alice'] = ['admins'];
		$r = $this->doSearch();
		$this->assertCount(1, $r['entries']);
		$this->assertCount(1, $this->docRequests());
	}

	public function testNoGroupRestrictionMeansNoGroupLookup(): void {
		$this->doSearch();
		$this->assertSame([], $this->groupChecks);
	}

	public function testNoTokenIsEmpty(): void {
		$this->assertEmptyResult($this->doSearch('rechnung', null, 5, 'bob'));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->cacheSets);
	}

	public function testTokenBoundToOtherUrlIsNeverSent(): void {
		$this->seedToken('alice', self::TOKEN, 'http://attacker.example:8000');
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
	}

	public function testStoredGarbageTokenIsNeverSent(): void {
		$this->creds['alice'][self::CRED_ID] = self::TOKEN . "\r\nX-Evil: 1";
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
	}

	public static function shortTerms(): array {
		return [
			'empty' => [''],
			'two chars' => ['ab'],
			'padded two chars' => ["  ab  "],
			'two multibyte' => ["\u{00E4}\u{00F6}"],
			'newlines then two chars' => ["\n\n\nab"],
			'only control chars' => ["\x01\x01\x01"],
			'two chars plus control' => ["ab\x01"],
			'only spaces' => ['       '],
			'nul padded' => ["a\0\0"],
		];
	}

	#[DataProvider('shortTerms')]
	public function testTooShortTermIsEmptyWithoutRequest(string $term): void {
		$this->assertEmptyResult($this->doSearch($term), $term);
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->cacheSets, 'invalid terms must not consume rate-limit budget');
	}

	public function testTermLengthBoundaries(): void {
		$this->assertCount(1, $this->doSearch('abc')['entries']);
		$this->assertCount(1, $this->doSearch("\u{00E4}\u{00F6}\u{00FC}")['entries'], '3 chars (6 bytes) counts as 3');
		$this->assertCount(1, $this->doSearch(str_repeat('a', 200))['entries']);
		$this->requests = [];
		$this->assertEmptyResult($this->doSearch(str_repeat('a', 201)));
		$this->assertEmptyResult($this->doSearch(str_repeat("\u{00E4}", 201)));
		$this->assertEmptyResult($this->doSearch(str_repeat('a', 100_000)));
		$this->assertSame([], $this->requests);
	}

	public function testTermIsTrimmedAndControlCharsBecomeSpaces(): void {
		$this->doSearch("  rechnung  ");
		$this->assertSame('rechnung', $this->requests[0]['options']['query']['query']);
		$this->requests = [];
		$this->doSearch("foo\r\nbar");
		$this->assertSame('foo  bar', $this->requests[0]['options']['query']['query']);
		$this->requests = [];
		$this->doSearch("a\x00b\x7Fc");
		$this->assertSame('a b c', $this->requests[0]['options']['query']['query']);
		$this->requests = [];
		$this->doSearch("\x01\x01rechnung\x1F");
		$this->assertSame('rechnung', $this->requests[0]['options']['query']['query']);
	}

	public function testTermWithOnlyShortContentAfterControlRemovalIsEmpty(): void {
		$this->assertEmptyResult($this->doSearch("\x01\x01ab\x01\x01"));
		$this->assertSame([], $this->requests);
	}

	public function testTermIsPassedAsQueryArrayNeverInUrl(): void {
		$this->doSearch('x&y=1 #z');
		$this->assertSame('http://192.0.2.10:8000/api/documents/', $this->requests[0]['uri']);
		$this->assertSame('x&y=1 #z', $this->requests[0]['options']['query']['query']);
	}

	// ----------------------------------------------------------------- cursor

	public static function goodCursors(): array {
		return [
			'null' => [null, 1],
			'int 1' => [1, 1],
			'int 2' => [2, 2],
			'string 2' => ['2', 2],
			'string 02' => ['02', 2],
			'string 050' => ['050', 50],
			'int 50' => [50, 50],
			'string 50' => ['50', 50],
			'string 1' => ['1', 1],
			'string 001' => ['001', 1],
		];
	}

	#[DataProvider('goodCursors')]
	public function testValidCursor(mixed $cursor, int $page): void {
		$this->doSearch('rechnung', $cursor);
		$this->assertCount(1, $this->docRequests());
		$this->assertSame($page, $this->requests[0]['options']['query']['page']);
	}

	public static function badCursors(): array {
		return [
			'string -1' => ['-1'],
			'string 0' => ['0'],
			'string 000' => ['000'],
			'string 51' => ['51'],
			'string 999' => ['999'],
			'string 1e3' => ['1e3'],
			'leading space' => [' 2'],
			'trailing space' => ['2 '],
			'letters' => ['abc'],
			'empty string' => [''],
			'four digits' => ['1234'],
			'hex' => ['0x2'],
			'plus' => ['+2'],
			'float string' => ['2.5'],
			'dot' => ['2.'],
			'sql' => ["2' OR '1'='1"],
			'url' => ['http://evil.example/'],
			'path' => ['../../etc/passwd'],
			'array' => [[]],
			'array with value' => [[2]],
			'int 0' => [0],
			'int -1' => [-1],
			'int 51' => [51],
			'int huge' => [PHP_INT_MAX],
			'int min' => [PHP_INT_MIN],
			'float' => [2.5],
			'float whole' => [2.0],
			'bool true' => [true],
			'bool false' => [false],
			'object' => [new \stdClass()],
			'unicode digits' => ["\u{0662}"],
			'fullwidth digit' => ["\u{FF12}"],
			'nul' => ["2\0"],
			'tab' => ["\t2"],
		];
	}

	#[DataProvider('badCursors')]
	public function testInvalidCursorIsEmptyWithoutRequest(mixed $cursor): void {
		$this->assertEmptyResult($this->doSearch('rechnung', $cursor));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->cacheSets);
	}

	// ------------------------------------------------------------------ limit

	public static function limits(): array {
		return [[0, 1], [-5, 1], [1, 1], [5, 5], [10, 10], [11, 10], [100_000, 10], [PHP_INT_MAX, 10], [PHP_INT_MIN, 1]];
	}

	#[DataProvider('limits')]
	public function testLimitClamping(int $limit, int $expected): void {
		$this->doSearch('rechnung', null, $limit);
		$this->assertSame($expected, $this->requests[0]['options']['query']['page_size']);
	}

	// ------------------------------------------------------------ rate limit

	public function testRateLimitExhaustedIsEmptyWithoutRequest(): void {
		$this->now = 1_800_000_000;
		$this->cacheStore['alice:' . intdiv($this->now, 60)] = 30;
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
	}

	public function testThirtyAllowedThen31stBlocked(): void {
		$p = $this->provider();
		$u = $this->user();
		for ($i = 1; $i <= 30; $i++) {
			$r = $this->json($p->search($u, $this->query('rechnung')));
			$this->assertCount(2, $r['entries'], 'search ' . $i . ': the hit and the all-results entry');
		}
		$this->assertCount(30, $this->docRequests());
		$r = $this->json($p->search($u, $this->query('rechnung')));
		$this->assertEmptyResult($r);
		$this->assertCount(30, $this->docRequests(), 'no request once the limit is reached');
		$this->now += 60;
		$this->assertCount(2, $this->json($p->search($u, $this->query('rechnung')))['entries']);
	}

	public function testRateLimitIsPerUser(): void {
		$this->seedToken('bob');
		$this->now = 1_800_000_000;
		$this->cacheStore['alice:' . intdiv($this->now, 60)] = 30;
		$this->assertEmptyResult($this->doSearch());
		$this->assertCount(1, $this->doSearch('rechnung', null, 5, 'bob')['entries']);
	}

	// --------------------------------------------------------- client failures

	public static function failures(): array {
		return [
			'redirect' => [fn (self $t) => $t->respond(302, '', ['Location' => 'http://evil.example/'])],
			'unauthorized' => [fn (self $t) => $t->respond(401, '')],
			'forbidden' => [fn (self $t) => $t->respond(403, '')],
			'http error' => [fn (self $t) => $t->respond(500, 'oops')],
			'too large' => [fn (self $t) => $t->respond(200, str_repeat(' ', 2_000_001))],
			'bad json' => [fn (self $t) => $t->respond(200, '{"results":')],
			'unreachable' => [fn (self $t) => $t->respondThrows(new \RuntimeException('boom'))],
		];
	}

	#[DataProvider('failures')]
	public function testClientFailureYieldsEmptyResultNotException(callable $setup): void {
		$setup($this);
		$this->assertEmptyResult($this->doSearch());
		$this->assertCount(1, $this->docRequests());
		$this->assertCount(1, $this->logger->records, 'the client logs once; the provider adds nothing');
	}

	// ----------------------------------------------------------------- entries

	public function testEntryFieldsExact(): void {
		$this->respondJson(['next' => null, 'results' => [[
			'id' => 42, 'title' => 'Stromrechnung', 'created' => '2024-05-17',
			'__search_hit__' => ['highlights' => '<span class="match">Rechnung</span> Strom'],
		]]]);
		$r = $this->doSearch();
		$this->assertSame('Paperless', $r['name']);
		$this->assertCount(1, $r['entries']);
		$e = $r['entries'][0];
		$this->assertSame('', $e['thumbnailUrl']);
		$this->assertSame('Stromrechnung', $e['title']);
		$this->assertSame("2024-05-17 \u{00B7} Rechnung Strom", $e['subline']);
		$this->assertSame('https://paperless.example.org/documents/42/details', $e['resourceUrl']);
		$this->assertSame('IMG:paperless_direct_search:app.svg', $e['icon']);
		$this->assertFalse($e['rounded']);
		$this->assertSame([], $e['attributes']);
	}

	public function testSublineVariants(): void {
		$cases = [
			['created' => '2024-05-17', 'hl' => 'Treffer', "2024-05-17 \u{00B7} Treffer"],
			['created' => null, 'hl' => 'Treffer', 'Treffer'],
			['created' => '2024-05-17', 'hl' => '', '2024-05-17'],
			['created' => '2024-05-17', 'hl' => null, '2024-05-17'],
			['created' => null, 'hl' => '', ''],
			['created' => 'garbage', 'hl' => null, ''],
			['created' => '2024-05-17', 'hl' => '<b></b>', '2024-05-17'],
		];
		foreach ($cases as $i => $c) {
			$item = ['id' => 1, 'title' => 'T', 'created' => $c['created']];
			if ($c['hl'] !== null) {
				$item['__search_hit__'] = ['highlights' => $c['hl']];
			}
			$this->respondJson(['results' => [$item]]);
			$this->assertSame($c[0], $this->doSearch()['entries'][0]['subline'], 'case ' . $i);
		}
	}

	public function testResourceUrlFallsBackToInternalUrl(): void {
		$this->configure(self::INTERNAL, '');
		$this->respondJson(['results' => [['id' => 7, 'title' => 'x']]]);
		$this->assertSame('http://192.0.2.10:8000/documents/7/details', $this->doSearch()['entries'][0]['resourceUrl']);
	}

	public function testResourceUrlWithSubpath(): void {
		$this->configure(self::INTERNAL, 'https://example.org/paperless');
		$this->respondJson(['results' => [['id' => 7, 'title' => 'x']]]);
		$this->assertSame('https://example.org/paperless/documents/7/details', $this->doSearch()['entries'][0]['resourceUrl']);
	}

	public function testResourceUrlIsBuiltOnlyFromBaseAndIntegerId(): void {
		$this->respondJson(['results' => [[
			'id' => 5, 'title' => 'x', 'url' => 'http://evil.example/', 'download_url' => 'javascript:alert(1)',
			'__search_hit__' => ['highlights' => 'http://evil.example/'],
		]]]);
		$e = $this->doSearch()['entries'][0];
		$this->assertSame('https://paperless.example.org/documents/5/details', $e['resourceUrl']);
		$this->assertStringNotContainsString('evil', $e['resourceUrl']);
		$this->assertStringNotContainsString('evil', $e['thumbnailUrl']);
		$this->assertStringNotContainsString('evil', $e['icon']);
	}

	public function testHostileContentNeverReachesTheJson(): void {
		$this->respondJson(['results' => [[
			'id' => 1,
			'title' => '<img src=x onerror=alert(1)>&lt;script&gt;alert(2)&lt;/script&gt;' . "\u{202E}",
			'created' => '2024-05-17',
			'__search_hit__' => ['highlights' => '<script>alert(3)</script><span class="match">x</span>'],
		]]]);
		$e = $this->doSearch()['entries'][0];
		foreach (['title', 'subline'] as $f) {
			$this->assertStringNotContainsString('<', $e[$f], $f);
			$this->assertStringNotContainsString('>', $e[$f], $f);
			$this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $e[$f], $f);
		}
	}

	public function testEntriesAreOrderedAndEveryHitBecomesAnEntry(): void {
		$this->respondHits(7);
		$r = $this->doSearch('rechnung', null, 10);
		$this->assertSame(
			array_map(fn (int $i) => 'Doc ' . $i, range(1, 7)),
			array_column($r['entries'], 'title'),
		);
		$this->assertTrue(array_is_list($r['entries']));
	}

	public function testTokenIsSentToTheClientAsConfigured(): void {
		$this->doSearch();
		$this->assertSame('Token ' . self::TOKEN, $this->requests[0]['options']['headers']['Authorization']);
	}

	public function testAnotherUsersTokenIsNeverUsed(): void {
		$this->seedToken('bob', self::OTHER_TOKEN);
		$this->doSearch('rechnung', null, 5, 'bob');
		$this->assertSame('Token ' . self::OTHER_TOKEN, $this->requests[0]['options']['headers']['Authorization']);
	}

	public function testResultNeverContainsTokenOrInternalUrl(): void {
		$this->respondHits(3, true);
		$all = (string)json_encode($this->doSearch());
		$this->assertStringNotContainsString(self::TOKEN, $all);
		$this->assertStringNotContainsString('192.0.2.10', $all);
	}

	// -------------------------------------------------------------- pagination

	public function testPaginatedWhenMoreAndBelowMaxPage(): void {
		$this->respondHits(2, true);
		$r = $this->doSearch();
		$this->assertTrue($r['isPaginated']);
		$this->assertSame(2, $r['cursor']);
		$this->assertCount(2, $r['entries']);
		$this->assertCount(1, $this->docRequests(), 'next is never followed');
	}

	public function testPaginatedCursorAdvancesFromCurrentPage(): void {
		$this->respondHits(2, true);
		$r = $this->doSearch('rechnung', '7');
		$this->assertTrue($r['isPaginated']);
		$this->assertSame(8, $r['cursor']);
		$this->assertSame(7, $this->requests[0]['options']['query']['page']);
		$r = $this->doSearch('rechnung', 49);
		$this->assertSame(50, $r['cursor']);
	}

	public function testCompleteOnLastAllowedPageEvenIfHasMore(): void {
		$this->respondHits(2, true);
		$r = $this->doSearch('rechnung', 50);
		$this->assertFalse($r['isPaginated']);
		$this->assertNull($r['cursor']);
		$this->assertCount(2, $r['entries']);
	}

	public function testCompleteWhenNoMore(): void {
		$this->respondHits(2, false);
		$r = $this->doSearch();
		$this->assertFalse($r['isPaginated']);
		$this->assertNull($r['cursor']);
		$this->assertSame('Paperless', $r['name']);
	}

	public function testEmptyHitListIsComplete(): void {
		$this->respondJson(['results' => [], 'next' => null]);
		$this->assertEmptyResult($this->doSearch());
	}

	public function testAnyThrowableFromTheClientYieldsEmptyResult(): void {
		foreach ([new \Error('boom'), new \TypeError('bad'), new \ValueError('v'), new \RuntimeException('r'), new \LogicException('l')] as $ex) {
			$this->requests = [];
			$this->respondThrows($ex);
			$this->assertEmptyResult($this->doSearch());
		}
	}

	public function testCredentialManagerErrorYieldsEmptyResult(): void {
		$this->retrieveThrows = new \Error('decrypt');
		$this->assertEmptyResult($this->doSearch());
		$this->assertSame([], $this->requests);
	}

	public function testClassIsAnIProviderAndFinalIsNotRequired(): void {
		$this->assertTrue((new \ReflectionClass(PaperlessSearchProvider::class))->implementsInterface(IProvider::class));
		$this->assertSame(10, PaperlessClient::MAX_PAGE_SIZE);
	}
}
