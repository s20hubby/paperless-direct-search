<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Model\Hit;
use OCA\PaperlessDirectSearch\Model\SearchPage;
use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Service\PaperlessException;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use OCA\PaperlessDirectSearch\Tests\Support\CountingStream;
use OCP\Http\Client\LocalServerException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec section 8; S1, S2, S4, S5, S8, S9. */
final class PaperlessClientTest extends BaseTestCase {
	private const TERM = 'xxxxxxxxxxxxxxxxLEAKTERM';
	private const OPTION_KEYS = ['allow_redirects', 'connect_timeout', 'decode_content', 'headers', 'http_errors', 'nextcloud', 'on_headers', 'progress', 'query', 'timeout'];

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
	}

	private function assertReason(string $reason, callable $fn): PaperlessException {
		try {
			$fn();
		} catch (PaperlessException $e) {
			$this->assertSame($reason, $e->getMessage());
			$this->assertSame($reason, $e->reason());
			return $e;
		}
		$this->fail('expected PaperlessException ' . $reason);
	}

	private function search(int $page = 1, int $size = 5, string $term = 'rechnung', string $token = self::TOKEN): SearchPage {
		return $this->client()->search($token, $term, $page, $size);
	}

	private function assertLogged(string $reason, int $status): void {
		$this->assertCount(1, $this->logger->records, 'exactly one log record per failure');
		$r = $this->logger->records[0];
		$this->assertSame('warning', $r['level']);
		$this->assertSame('Paperless request failed: ' . $reason, $r['message']);
		$ctx = $r['context'];
		ksort($ctx);
		$this->assertSame(['app' => self::APP, 'status' => $status], $ctx);
	}

	private function assertNoLeak(string $haystack): void {
		foreach ([self::TOKEN, 'LEAKTOKEN', 'LEAKTERM', 'LEAKBODY', '192.0.2.10', '/api/documents', 'Authorization'] as $needle) {
			$this->assertStringNotContainsString($needle, $haystack, 'leaked: ' . $needle);
		}
	}

	// ------------------------------------------------------ constants/shape

	public function testConstants(): void {
		$this->assertSame(3, PaperlessClient::CONNECT_TIMEOUT);
		$this->assertSame(8, PaperlessClient::TIMEOUT);
		$this->assertSame(2_000_000, PaperlessClient::MAX_BODY_BYTES);
		$this->assertSame(10, PaperlessClient::MAX_PAGE_SIZE);
		$this->assertTrue((new \ReflectionClass(PaperlessClient::class))->isFinal());
	}

	// ----------------------------------------------------- request building

	public function testSearchRequestIsExactlyAsSpecified(): void {
		$this->respondHits(1);
		$this->search(2, 7, 'rechnung');
		$this->assertCount(1, $this->requests);
		$this->assertSame(1, $this->newClientCalls);
		$req = $this->requests[0];
		$this->assertSame('http://192.0.2.10:8000/api/documents/', $req['uri']);
		$o = $req['options'];
		$keys = array_keys($o);
		sort($keys);
		$this->assertSame(self::OPTION_KEYS, $keys, 'options must contain exactly the specified keys');
		$this->assertSame(false, $o['allow_redirects']);
		$this->assertSame(false, $o['http_errors']);
		$this->assertSame(8, $o['timeout']);
		$this->assertSame(3, $o['connect_timeout']);
		$this->assertEquals(['Authorization' => 'Token ' . self::TOKEN, 'Accept' => 'application/json', 'Accept-Encoding' => 'identity'], $o['headers']);
		$this->assertCount(3, $o['headers']);
		$this->assertSame(false, $o['decode_content']);
		$this->assertIsCallable($o['on_headers']);
		$this->assertIsCallable($o['progress']);
		$this->assertArrayNotHasKey('stream', $o);
		$this->assertSame(['allow_local_address' => false], $o['nextcloud']);
		$this->assertSame(
			['query' => 'rechnung', 'page' => 2, 'page_size' => 7, 'fields' => 'id,title,created,__search_hit__'],
			$o['query'],
		);
	}

	public function testUrlHasNoQueryStringAndTermIsNotConcatenated(): void {
		$this->respondHits(1, true);
		$this->search(1, 5, 'a&page=9#frag?x=y');
		$uri = $this->requests[0]['uri'];
		$this->assertStringNotContainsString('?', $uri);
		$this->assertStringNotContainsString('&', $uri);
		$this->assertStringNotContainsString('#', $uri);
		$this->assertSame('a&page=9#frag?x=y', $this->requests[0]['options']['query']['query']);
	}

	public function testSubpathInstall(): void {
		$this->configure('https://paperless.example.org/sub');
		$this->respondHits(0);
		$this->search();
		$this->assertSame('https://paperless.example.org/sub/api/documents/', $this->requests[0]['uri']);
	}

	public function testPublicUrlIsNeverRequested(): void {
		$this->configure('http://192.0.2.55:8000', 'https://public.example');
		$this->respondHits(0);
		$this->search();
		$this->assertSame('http://192.0.2.55:8000/api/documents/', $this->requests[0]['uri']);
	}

	public function testAllowLocalPassThrough(): void {
		foreach ([true, false] as $flag) {
			$this->requests = [];
			$this->configure(self::INTERNAL, '', $flag);
			$this->respondHits(0);
			$this->search();
			$this->assertSame(['allow_local_address' => $flag], $this->requests[0]['options']['nextcloud']);
			$this->requests = [];
			$this->respond(200, '');
			$this->client()->testToken(self::TOKEN);
			$this->assertSame(['allow_local_address' => $flag], $this->requests[0]['options']['nextcloud']);
		}
	}

	public function testNeverUsesSystemConfigForLocalAddresses(): void {
		// iConfigMock throws LogicException on any getSystemValue*/setSystemValue call
		$this->configure(self::INTERNAL, '', true);
		$this->respondHits(0);
		$this->search();
		$this->assertCount(1, $this->requests);
		foreach ($this->appWrites as $w) {
			$this->assertNotSame('allow_local_remote_servers', $w[2]);
		}
	}

	public static function pageClamps(): array {
		return [
			[0, 1], [-5, 1], [1, 1], [25, 25], [50, 50], [51, 50], [1000, 50], [PHP_INT_MAX, 50], [PHP_INT_MIN, 1],
		];
	}

	#[DataProvider('pageClamps')]
	public function testPageClamping(int $in, int $expected): void {
		$this->respondHits(0);
		$this->search($in, 5);
		$this->assertSame($expected, $this->requests[0]['options']['query']['page']);
	}

	public static function sizeClamps(): array {
		return [
			[0, 1], [-1, 1], [1, 1], [5, 5], [10, 10], [11, 10], [100, 10], [PHP_INT_MAX, 10], [PHP_INT_MIN, 1],
		];
	}

	#[DataProvider('sizeClamps')]
	public function testPageSizeClamping(int $in, int $expected): void {
		$this->respondHits(0);
		$this->search(1, $in);
		$this->assertSame($expected, $this->requests[0]['options']['query']['page_size']);
	}

	// ------------------------------------------------------ pre-flight checks

	#[DataProvider('invalidStoredUrls')]
	public function testInvalidStoredUrlMakesNoRequest(string $stored): void {
		// Written around saveAdmin() (occ, database): never requested, the token never leaves.
		$this->configure($stored);
		$this->respondHits(0);
		$this->assertReason('not_configured', fn () => $this->search());
		$this->assertReason('not_configured', fn () => $this->client()->testToken(self::TOKEN));
		$this->assertReason('not_configured', fn () => $this->client()->findFacets(self::TOKEN, 'rechnung', 'tag'));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->logger->records, 'no request was made, nothing is logged');
	}

	public static function invalidStoredUrls(): array {
		return [
			'other scheme' => ['ftp://192.0.2.10'],
			'credentials' => ['http://user:pass@192.0.2.10:8000'],
			'query' => ['http://192.0.2.10:8000/?next=1'],
			'fragment' => ['http://192.0.2.10:8000/#x'],
			'numeric host shorthand' => ['http://2130706433'],
			'path traversal' => ['http://192.0.2.10:8000/../x'],
			'no scheme' => ['192.0.2.10:8000'],
		];
	}

	public function testNotConfiguredMakesNoRequest(): void {
		$this->configure('');
		$this->respondHits(0);
		$this->assertReason('not_configured', fn () => $this->search());
		$this->assertReason('not_configured', fn () => $this->client()->testToken(self::TOKEN));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->logger->records, 'no request was made, nothing is logged');
	}

	public static function badTokens(): array {
		return [
			'empty' => [''],
			'short' => ['short'],
			'newline' => [str_repeat('a', 40) . "\n"],
			'header injection' => [str_repeat('a', 40) . "\r\nX-Evil: 1"],
			'space' => [str_repeat('a', 20) . ' ' . str_repeat('a', 20)],
			'too long' => [str_repeat('a', 129)],
		];
	}

	#[DataProvider('badTokens')]
	public function testInvalidTokenMakesNoRequest(string $token): void {
		$this->respondHits(0);
		$this->assertReason('unauthorized', fn () => $this->search(1, 5, 'rechnung', $token));
		$this->assertReason('unauthorized', fn () => $this->client()->testToken($token));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->logger->records);
	}

	// ------------------------------------------------------------- statuses

	public static function redirects(): array {
		return [[301], [302], [303], [307], [308]];
	}

	#[DataProvider('redirects')]
	public function testRedirectStatusesAreNotFollowed(int $status): void {
		$this->respond($status, 'LEAKBODY', ['Location' => 'http://169.254.169.254/latest/meta-data/']);
		$e = $this->assertReason('redirect', fn () => $this->search());
		$this->assertCount(1, $this->requests, 'redirect must not be followed');
		$this->assertLogged('redirect', $status);
		$this->assertNoLeak($this->logger->dump() . (string)$e);

		$this->requests = [];
		$this->logger->records = [];
		$this->assertReason('redirect', fn () => $this->client()->testToken(self::TOKEN));
		$this->assertCount(1, $this->requests);
		$this->assertLogged('redirect', $status);
	}

	public static function unauthorized(): array {
		return [[401], [403]];
	}

	#[DataProvider('unauthorized')]
	public function testAuthStatusSearchThrowsUnauthorized(int $status): void {
		$this->respond($status, 'LEAKBODY');
		$e = $this->assertReason('unauthorized', fn () => $this->search());
		$this->assertLogged('unauthorized', $status);
		$this->assertNoLeak($this->logger->dump() . (string)$e);
	}

	#[DataProvider('unauthorized')]
	public function testAuthStatusTestTokenReturnsFalse(int $status): void {
		$this->respond($status, 'LEAKBODY');
		$this->assertFalse($this->client()->testToken(self::TOKEN));
		$this->assertCount(1, $this->requests);
	}

	public static function otherStatuses(): array {
		$out = [];
		foreach ([100, 201, 202, 204, 206, 300, 304, 305, 400, 402, 404, 405, 408, 409, 410, 418, 429, 500, 501, 502, 503, 504, 999] as $s) {
			$out['status ' . $s] = [$s];
		}
		return $out;
	}

	#[DataProvider('otherStatuses')]
	public function testOtherStatusesAreHttpError(int $status): void {
		$this->respond($status, '{"results":[{"id":1}]}');
		$e = $this->assertReason('http_error', fn () => $this->search());
		$this->assertLogged('http_error', $status);
		$this->assertNoLeak($this->logger->dump() . (string)$e);

		$this->requests = [];
		$this->logger->records = [];
		$this->assertReason('http_error', fn () => $this->client()->testToken(self::TOKEN));
		$this->assertLogged('http_error', $status);
	}

	public function testStatusIsEvaluatedBeforeTheBody(): void {
		$this->respond(500, str_repeat('x', 3_000_000));
		$this->assertReason('http_error', fn () => $this->search());
		$this->respond(302, str_repeat('x', 3_000_000));
		$this->assertReason('redirect', fn () => $this->search());
	}

	public function testThrownExceptionsBecomeUnreachableWithoutLeaks(): void {
		$msg = 'cURL error 7: Failed to connect to 192.0.2.10 port 8000 for http://192.0.2.10:8000/api/documents/?query='
			. self::TERM . ' with Token ' . self::TOKEN . ' LEAKBODY';
		$throwables = [
			new \RuntimeException($msg),
			new \Exception($msg),
			new \InvalidArgumentException($msg),
			new LocalServerException($msg),
		];
		foreach ($throwables as $ex) {
			$this->logger->records = [];
			$this->requests = [];
			$this->respondThrows($ex);
			$e = $this->assertReason('unreachable', fn () => $this->client()->search(self::TOKEN, self::TERM, 1, 5));
			$this->assertLogged('unreachable', 0);
			$this->assertNoLeak($this->logger->dump() . (string)$e);
			$this->assertSame(1, count($this->requests));

			$this->logger->records = [];
			$e = $this->assertReason('unreachable', fn () => $this->client()->testToken(self::TOKEN));
			$this->assertLogged('unreachable', 0);
			$this->assertNoLeak($this->logger->dump() . (string)$e);
		}
	}

	// ----------------------------------------------------------------- body

	public function testOversizedStringBody(): void {
		$this->respond(200, str_repeat(' ', PaperlessClient::MAX_BODY_BYTES + 1));
		$this->assertReason('too_large', fn () => $this->search());
		$this->assertLogged('too_large', 200);
		$this->logger->records = [];
		$this->assertReason('too_large', fn () => $this->client()->testToken(self::TOKEN));
		$this->assertLogged('too_large', 200);
	}

	public function testStringBodyAtExactlyTheLimitIsAccepted(): void {
		$json = '{"results":[]}';
		$this->respond(200, $json . str_repeat(' ', PaperlessClient::MAX_BODY_BYTES - strlen($json)));
		$this->assertSame([], $this->search()->hits);
		$this->assertSame([], $this->logger->records);
	}

	public function testOversizedStreamBody(): void {
		$s = fopen('php://memory', 'r+');
		fwrite($s, str_repeat('a', PaperlessClient::MAX_BODY_BYTES + 5));
		rewind($s);
		$this->respond(200, $s);
		$this->assertReason('too_large', fn () => $this->search());
	}

	public function testStreamBodyAtExactlyTheLimitIsAccepted(): void {
		$json = '{"results":[]}';
		$s = fopen('php://memory', 'r+');
		fwrite($s, $json . str_repeat(' ', PaperlessClient::MAX_BODY_BYTES - strlen($json)));
		rewind($s);
		$this->respond(200, $s);
		$this->assertSame([], $this->search()->hits);
	}

	public function testStreamBodyOneOverTheLimitIsRejected(): void {
		$s = fopen('php://memory', 'r+');
		fwrite($s, str_repeat(' ', PaperlessClient::MAX_BODY_BYTES + 1));
		rewind($s);
		$this->respond(200, $s);
		$this->assertReason('too_large', fn () => $this->search());
	}

	public function testStreamIsNeverReadBeyondTheCap(): void {
		$this->respond(200, CountingStream::open());
		$this->assertReason('too_large', fn () => $this->search());
		$this->assertLessThanOrEqual(
			PaperlessClient::MAX_BODY_BYTES + 1 + 65_536,
			CountingStream::$bytesRead,
			'must read at most MAX_BODY_BYTES + 1 bytes, not the whole (hostile) stream',
		);
		$this->assertGreaterThan(PaperlessClient::MAX_BODY_BYTES, CountingStream::$bytesRead, 'sanity: the cap was reached');
	}

	public function testStreamBodyIsParsed(): void {
		$s = fopen('php://memory', 'r+');
		fwrite($s, json_encode(['results' => [['id' => 3, 'title' => 'Stream']]]));
		rewind($s);
		$this->respond(200, $s);
		$page = $this->search();
		$this->assertCount(1, $page->hits);
		$this->assertSame('Stream', $page->hits[0]->title);
	}

	public function testTestTokenReturnsTrueOn200WithoutParsingBody(): void {
		foreach (['', 'not json', '{', 'LEAKBODY', '[]'] as $body) {
			$this->respond(200, $body);
			$this->assertTrue($this->client()->testToken(self::TOKEN), $body);
		}
		$this->assertSame([], $this->logger->records);
	}

	public function testTestTokenRequest(): void {
		$this->respond(200, '');
		$this->client()->testToken(self::TOKEN);
		$this->assertCount(1, $this->requests);
		$r = $this->requests[0];
		$this->assertSame('http://192.0.2.10:8000/api/documents/', $r['uri']);
		$this->assertSame(['page_size' => 1, 'fields' => 'id'], $r['options']['query']);
		$keys = array_keys($r['options']);
		sort($keys);
		$this->assertSame(self::OPTION_KEYS, $keys);
		$this->assertSame(false, $r['options']['allow_redirects']);
		$this->assertSame(false, $r['options']['http_errors']);
		$this->assertEquals(['Authorization' => 'Token ' . self::TOKEN, 'Accept' => 'application/json', 'Accept-Encoding' => 'identity'], $r['options']['headers']);
		$this->assertSame(8, $r['options']['timeout']);
		$this->assertSame(3, $r['options']['connect_timeout']);
	}

	// ------------------------------------------------------- JSON handling

	public static function badJson(): array {
		return [
			'empty' => [''],
			'garbage' => ['not json'],
			'truncated' => ['{"results":['],
			'null' => ['null'],
			'string' => ['"results"'],
			'number' => ['123'],
			'bool' => ['true'],
			'list without results' => ['[1,2,3]'],
			'empty object' => ['{}'],
			'missing results' => ['{"count":0}'],
			'results string' => ['{"results":"x"}'],
			'results null' => ['{"results":null}'],
			'results number' => ['{"results":5}'],
			'results object not list' => ['{"results":{"a":{"id":1,"title":"x"}}}'],
			'too deep' => [str_repeat('[', 40) . str_repeat(']', 40)],
			'deep results' => ['{"results":' . str_repeat('[', 40) . str_repeat(']', 40) . '}'],
			'invalid utf8 string' => ["{\"results\":[{\"id\":1,\"title\":\"\xFF\"}]}"],
		];
	}

	#[DataProvider('badJson')]
	public function testMalformedBodiesAreInvalidResponse(string $body): void {
		$this->respond(200, $body);
		$this->assertReason('invalid_response', fn () => $this->search());
		$this->assertLogged('invalid_response', 200);
	}

	public function testBodyContentNeverReachesLogsOrExceptions(): void {
		$this->respond(200, '{"results":"LEAKBODY"}');
		$e = $this->assertReason('invalid_response', fn () => $this->search());
		$this->assertNoLeak($this->logger->dump() . (string)$e);
	}

	public function testHasMoreOnlyTestedNeverRequested(): void {
		foreach ([
			'http://evil.example/api/documents/?page=2',
			'http://169.254.169.254/latest/meta-data/',
			'/api/documents/?page=2',
			'http://192.0.2.10:8000/api/documents/?page=2',
			'file:///etc/passwd',
		] as $next) {
			$this->requests = [];
			$this->respondJson(['count' => 99, 'next' => $next, 'previous' => 'http://evil.example/prev', 'results' => [['id' => 1, 'title' => 'a']]]);
			$page = $this->search();
			$this->assertTrue($page->hasMore, $next);
			$this->assertCount(1, $this->requests, 'next link must never be requested: ' . $next);
			$this->assertSame('http://192.0.2.10:8000/api/documents/', $this->requests[0]['uri']);
		}
	}

	public static function notMore(): array {
		return [
			'null' => [null], 'empty string' => [''], 'true' => [true], 'int' => [5], 'array' => [['http://x']], 'false' => [false],
		];
	}

	#[DataProvider('notMore')]
	public function testHasMoreFalseUnlessNonEmptyString(mixed $next): void {
		$this->respondJson(['next' => $next, 'results' => []]);
		$this->assertFalse($this->search()->hasMore);
	}

	public function testHasMoreFalseWhenNextMissing(): void {
		$this->respondJson(['results' => []]);
		$this->assertFalse($this->search()->hasMore);
	}

	// ----------------------------------------------------------- item parsing

	public function testItemParsingTable(): void {
		$items = [
			['id' => 1, 'title' => 'Good', 'created' => '2024-05-17', '__search_hit__' => ['highlights' => '<span class="match">Rechnung</span> von Strom']],
			['id' => '2', 'title' => 'string id'],
			['id' => 2.5, 'title' => 'float id'],
			['id' => 0, 'title' => 'zero'],
			['id' => -3, 'title' => 'negative'],
			['id' => true, 'title' => 'bool id'],
			['id' => null, 'title' => 'null id'],
			['title' => 'no id'],
			'a string item',
			42,
			null,
			[['id' => 99]],
			['id' => 4, 'created' => '2024-05-17T10:00:00+02:00'],
			['id' => 5, 'title' => '   ', 'created' => 'garbage'],
			['id' => 6, 'title' => '<b></b>', 'created' => null],
			['id' => 7, 'title' => 12345, 'created' => 20240517],
			['id' => 8, 'title' => ['x'], 'created' => ' 2024-05-17'],
			['id' => 9, 'title' => '<script>alert(1)</script>Rechnung', 'created' => '2024-05-17<script>'],
		];
		$this->respondJson(['next' => null, 'results' => $items]);
		$hits = $this->search()->hits;
		$byId = [];
		foreach ($hits as $h) {
			$this->assertInstanceOf(Hit::class, $h);
			$byId[$h->id] = $h;
		}
		$this->assertTrue(array_is_list($hits));
		$this->assertSame([1, 4, 5, 6, 7, 8, 9], array_keys($byId), 'only items with a positive int id survive, in order');

		$this->assertSame('Good', $byId[1]->title);
		$this->assertSame('2024-05-17', $byId[1]->created);
		$this->assertSame('Rechnung von Strom', $byId[1]->excerpt);

		$this->assertSame('#4', $byId[4]->title, 'missing title falls back to #id');
		$this->assertSame('2024-05-17', $byId[4]->created, 'only the date part is kept');
		$this->assertSame('', $byId[4]->excerpt);

		$this->assertSame('#5', $byId[5]->title, 'blank title');
		$this->assertNull($byId[5]->created);
		$this->assertSame('#6', $byId[6]->title, 'title empty after sanitizing');
		$this->assertNull($byId[6]->created);
		$this->assertSame('#7', $byId[7]->title, 'non-string title');
		$this->assertNull($byId[7]->created, 'non-string created');
		$this->assertSame('#8', $byId[8]->title);
		$this->assertNull($byId[8]->created, 'regex is anchored at the start');
		$this->assertSame('alert(1)Rechnung', $byId[9]->title);
		$this->assertSame('2024-05-17', $byId[9]->created);
	}

	public function testHostileHighlightShapesDoNotCrash(): void {
		$items = [
			['id' => 1, 'title' => 'a', '__search_hit__' => 'a string, not an array'],
			['id' => 2, 'title' => 'b', '__search_hit__' => null],
			['id' => 3, 'title' => 'c', '__search_hit__' => 5],
			['id' => 4, 'title' => 'd', '__search_hit__' => []],
			['id' => 5, 'title' => 'e', '__search_hit__' => ['highlights' => ['x']]],
			['id' => 6, 'title' => 'f', '__search_hit__' => ['highlights' => null]],
			['id' => 7, 'title' => 'g', '__search_hit__' => ['highlights' => 12]],
			['id' => 8, 'title' => 'h', '__search_hit__' => ['score' => 1.0]],
			['id' => 9, 'title' => 'i', '__search_hit__' => ['highlights' => '']],
			['id' => 10, 'title' => 'j', '__search_hit__' => ['highlights' => '<img src=x onerror=alert(1)>ok']],
		];
		$this->respondJson(['results' => $items]);
		$hits = $this->search()->hits;
		$this->assertCount(10, $hits);
		foreach ($hits as $h) {
			$this->assertStringNotContainsString('<', $h->excerpt);
			if ($h->id !== 10) {
				$this->assertSame('', $h->excerpt, 'id ' . $h->id);
			}
		}
		$this->assertSame('ok', $hits[9]->excerpt);
	}

	public function testHostileTitlesAreReducedToPlainText(): void {
		$titles = [
			'<img src=x onerror=alert(1)>Rechnung',
			'&lt;script&gt;alert(1)&lt;/script&gt;Titel',
			"Titel\u{202E}gnp.exe",
			"Zero\u{200B}Width",
			"Line\r\nbreak",
		];
		$items = [];
		foreach ($titles as $i => $t) {
			$items[] = ['id' => $i + 1, 'title' => $t, '__search_hit__' => ['highlights' => $t]];
		}
		$this->respondJson(['results' => $items]);
		$hits = $this->search()->hits;
		foreach ($hits as $h) {
			foreach ([$h->title, $h->excerpt] as $s) {
				$this->assertStringNotContainsString('<', $s);
				$this->assertStringNotContainsString('>', $s);
				$this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $s);
			}
		}
		$this->assertSame('Rechnung', $hits[0]->title);
		$this->assertSame('alert(1)Titel', $hits[1]->title);
		$this->assertSame('Titelgnp.exe', $hits[2]->title);
		$this->assertSame('ZeroWidth', $hits[3]->title);
		$this->assertSame('Line break', $hits[4]->title);
	}

	public function testTitleAndExcerptLengthCaps(): void {
		$this->respondJson(['results' => [['id' => 1, 'title' => str_repeat('t', 500), '__search_hit__' => ['highlights' => str_repeat('e', 500)]]]]);
		$h = $this->search()->hits[0];
		$this->assertSame(PaperlessSearchProvider::TITLE_MAX, mb_strlen($h->title));
		$this->assertStringEndsWith("\u{2026}", $h->title);
		$this->assertSame(PaperlessSearchProvider::EXCERPT_MAX, mb_strlen($h->excerpt));
		$this->assertStringEndsWith("\u{2026}", $h->excerpt);
	}

	public function testAtMostMaxPageSizeHits(): void {
		$this->respondHits(25);
		$hits = $this->search(1, 10)->hits;
		$this->assertCount(PaperlessClient::MAX_PAGE_SIZE, $hits);
		$this->assertSame(1, $hits[0]->id);
		$this->assertSame(10, $hits[9]->id);
		$this->assertTrue(array_is_list($hits));
	}

	public function testExtraFieldsFromPaperlessAreIgnored(): void {
		$this->respondJson(['results' => [[
			'id' => 3, 'title' => 'x', 'download_url' => 'http://evil.example/', 'url' => 'javascript:alert(1)',
			'owner' => 1, 'notes' => ['<script>'], 'created' => '2024-01-02',
		]]]);
		$h = $this->search()->hits[0];
		$this->assertSame(['id', 'title', 'created', 'excerpt'], array_keys(get_object_vars($h)));
		$this->assertStringNotContainsString('evil', (string)json_encode(get_object_vars($h)));
	}

	public function testEmptyResultList(): void {
		$this->respondJson(['count' => 0, 'next' => null, 'previous' => null, 'results' => []]);
		$page = $this->search();
		$this->assertSame([], $page->hits);
		$this->assertFalse($page->hasMore);
	}

	// ---------------------------------------------------------- logging (S9)

	public function testSuccessLogsNothing(): void {
		$this->respondHits(3, true);
		$this->search();
		$this->respond(200, '');
		$this->client()->testToken(self::TOKEN);
		$this->respond(401, '');
		$this->client()->testToken(self::TOKEN);
		$this->assertSame([], $this->logger->records);
	}

	public function testLoggerNeverSeesTokenTermUrlOrBodyAcrossAllFailures(): void {
		$scenarios = [
			fn () => $this->respond(302, 'LEAKBODY'),
			fn () => $this->respond(401, 'LEAKBODY'),
			fn () => $this->respond(500, 'LEAKBODY'),
			fn () => $this->respond(200, 'LEAKBODY'),
			fn () => $this->respond(200, str_repeat('LEAKBODY', 400_000)),
			fn () => $this->respondThrows(new \RuntimeException('LEAKBODY ' . self::TOKEN . ' ' . self::TERM . ' http://192.0.2.10:8000/api/documents/')),
		];
		foreach ($scenarios as $setup) {
			$setup();
			try {
				$this->client()->search(self::TOKEN, self::TERM, 1, 5);
				$this->fail('expected exception');
			} catch (PaperlessException $e) {
				$this->assertNoLeak((string)$e . $e->getMessage());
			}
		}
		$this->assertCount(count($scenarios), $this->logger->records);
		$this->assertNoLeak($this->logger->dump());
		foreach ($this->logger->records as $r) {
			$this->assertSame('warning', $r['level']);
			$keys = array_keys($r['context']);
			sort($keys);
			$this->assertSame(['app', 'status'], $keys);
		}
	}
}
