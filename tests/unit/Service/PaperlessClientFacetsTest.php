<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Model\Facet;
use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Service\PaperlessException;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 0.2.0: A11 (S1), A12, A13 and the PaperlessClient part of A18. */
final class PaperlessClientFacetsTest extends BaseTestCase {
	private const TERM = 'xxxxxxxxxxxxxxxxLEAKTERM';
	private const OPTION_KEYS = ['allow_redirects', 'connect_timeout', 'decode_content', 'headers', 'http_errors', 'nextcloud', 'on_headers', 'progress', 'query', 'timeout'];
	private const TYPES = ['tag', 'correspondent', 'document_type'];

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
	}

	/** @return list<Facet> */
	private function facets(string $type = 'tag', string $term = 'rechnung', string $token = self::TOKEN): array {
		return $this->client()->findFacets($token, $term, $type);
	}

	private function respondItems(array $items): void {
		$this->respondJson(['count' => count($items), 'next' => null, 'results' => $items]);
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
		foreach ([self::TOKEN, 'LEAKTOKEN', 'LEAKTERM', 'LEAKBODY', '192.0.2.10', '/api/', 'Authorization', 'name__icontains'] as $needle) {
			$this->assertStringNotContainsString($needle, $haystack, 'leaked: ' . $needle);
		}
	}

	public static function types(): array {
		return [
			'tag' => ['tag', '/api/tags/'],
			'correspondent' => ['correspondent', '/api/correspondents/'],
			'document_type' => ['document_type', '/api/document_types/'],
		];
	}

	// ------------------------------------------------------ constants / shape

	public function testFacetPageSizeConstant(): void {
		$this->assertSame(3, PaperlessClient::FACET_PAGE_SIZE);
	}

	public function testFacetTimeoutConstantsAreShorterThanTheSearchOnes(): void {
		$this->assertSame(2, PaperlessClient::FACET_TIMEOUT);
		$this->assertSame(1, PaperlessClient::FACET_CONNECT_TIMEOUT);
		$this->assertSame(8, PaperlessClient::TIMEOUT);
		$this->assertSame(3, PaperlessClient::CONNECT_TIMEOUT);
		$this->assertLessThan(PaperlessClient::TIMEOUT, PaperlessClient::FACET_TIMEOUT);
		$this->assertLessThan(PaperlessClient::CONNECT_TIMEOUT, PaperlessClient::FACET_CONNECT_TIMEOUT);
	}

	public function testFacetRequestsUseTheShortTimeoutsSearchAndTestTokenKeepTheLongOnes(): void {
		$this->respondHits(1);
		$this->client()->search(self::TOKEN, 'rechnung', 1, 5);
		$this->client()->testToken(self::TOKEN);
		foreach (self::TYPES as $type) {
			$this->client()->findFacets(self::TOKEN, 'rechnung', $type);
		}
		$this->assertCount(5, $this->requests);
		foreach ([0, 1] as $i) {
			$this->assertSame(8, $this->requests[$i]['options']['timeout'], 'documents request ' . $i);
			$this->assertSame(3, $this->requests[$i]['options']['connect_timeout'], 'documents request ' . $i);
		}
		foreach ([2, 3, 4] as $i) {
			$this->assertSame(2, $this->requests[$i]['options']['timeout'], 'facet request ' . $i);
			$this->assertSame(1, $this->requests[$i]['options']['connect_timeout'], 'facet request ' . $i);
		}
	}

	public function testEndpointMapIsAPrivateConstantWithExactlyFourPaths(): void {
		$c = new \ReflectionClassConstant(PaperlessClient::class, 'ENDPOINTS');
		$this->assertTrue($c->isPrivate(), 'the path map is private: nothing from outside can add a path');
		$this->assertSame([
			'documents' => '/api/documents/',
			'tag' => '/api/tags/',
			'correspondent' => '/api/correspondents/',
			'document_type' => '/api/document_types/',
		], $c->getValue());
	}

	public function testFindFacetsSignature(): void {
		$m = new \ReflectionMethod(PaperlessClient::class, 'findFacets');
		$this->assertTrue($m->isPublic());
		$this->assertFalse($m->isStatic());
		$this->assertSame('array', (string)$m->getReturnType());
		$names = [];
		foreach ($m->getParameters() as $p) {
			$names[$p->getName()] = (string)$p->getType();
			if (in_array($p->getName(), ['token', 'term'], true)) {
				$this->assertNotSame([], $p->getAttributes(\SensitiveParameter::class), '$' . $p->getName() . ' must be #[\SensitiveParameter]');
			}
		}
		$this->assertSame(['token' => 'string', 'term' => 'string', 'type' => 'string'], $names);
	}

	public function testPrivateHelperIsFetchEndpoint(): void {
		$rc = new \ReflectionClass(PaperlessClient::class);
		$this->assertFalse($rc->hasMethod('fetchDocuments'), 'renamed to fetchEndpoint');
		$m = $rc->getMethod('fetchEndpoint');
		$this->assertTrue($m->isPrivate());
		$params = [];
		foreach ($m->getParameters() as $p) {
			$params[] = $p->getName() . ':' . $p->getType();
		}
		$this->assertSame(['endpoint:string', 'token:string', 'query:array'], array_slice($params, 0, 3));
		$rest = array_slice($params, 3);
		sort($rest);
		$this->assertSame(['connectTimeout:int', 'timeout:int'], $rest, 'A19.2: two extra int parameters');
		$this->assertNotSame([], $m->getParameters()[1]->getAttributes(\SensitiveParameter::class), '$token');
		$this->assertNotSame([], $m->getParameters()[2]->getAttributes(\SensitiveParameter::class), 'A19.4: $query carries the term');
		foreach (['request', 'error', 'send', 'fetch'] as $forbidden) {
			$this->assertFalse($rc->hasMethod($forbidden), 'no method named ' . $forbidden . ' (static scans look for the word)');
		}
		$src = (string)file_get_contents(PDS_APP_ROOT . '/lib/Service/PaperlessClient.php');
		$this->assertStringNotContainsString('fetchDocuments', $src);
	}

	// ------------------------------------------------------- request building

	#[DataProvider('types')]
	public function testRequestIsExactlyAsSpecified(string $type, string $path): void {
		$this->respondItems([]);
		$this->assertSame([], $this->facets($type, 'rechnung'));
		$this->assertCount(1, $this->requests);
		$this->assertSame(1, $this->newClientCalls);
		$req = $this->requests[0];
		$this->assertSame('http://192.0.2.10:8000' . $path, $req['uri']);
		$o = $req['options'];
		$keys = array_keys($o);
		sort($keys);
		$this->assertSame(self::OPTION_KEYS, $keys, 'options exactly as A1, nothing added for facets');
		$this->assertSame(false, $o['allow_redirects']);
		$this->assertSame(false, $o['http_errors']);
		$this->assertSame(2, $o['timeout'], 'A19.2');
		$this->assertSame(1, $o['connect_timeout'], 'A19.2');
		$this->assertSame(false, $o['decode_content']);
		$this->assertEquals(['Authorization' => 'Token ' . self::TOKEN, 'Accept' => 'application/json', 'Accept-Encoding' => 'identity'], $o['headers']);
		$this->assertCount(3, $o['headers']);
		$this->assertIsCallable($o['on_headers']);
		$this->assertIsCallable($o['progress']);
		$this->assertArrayNotHasKey('stream', $o);
		$this->assertArrayNotHasKey('sink', $o);
		$this->assertSame(['allow_local_address' => false], $o['nextcloud']);
		$this->assertSame(
			['name__icontains' => 'rechnung', 'ordering' => '-document_count', 'page_size' => 3],
			$o['query'],
		);
	}

	#[DataProvider('types')]
	public function testSubpathInstallAndPublicUrlIsNeverRequested(string $type, string $path): void {
		$this->configure('https://paperless.example.org/sub', 'https://public.example');
		$this->respondItems([]);
		$this->facets($type);
		$this->assertSame('https://paperless.example.org/sub' . $path, $this->requests[0]['uri']);
	}

	public function testAllowLocalPassThrough(): void {
		foreach ([true, false] as $flag) {
			foreach (self::TYPES as $type) {
				$this->requests = [];
				$this->configure(self::INTERNAL, '', $flag);
				$this->respondItems([]);
				$this->facets($type);
				$this->assertSame(['allow_local_address' => $flag], $this->requests[0]['options']['nextcloud']);
			}
		}
	}

	public static function awkwardTerms(): array {
		return [
			'ampersand and hash' => ['a&page=9#frag?x=y'],
			'path traversal' => ['../../etc/passwd'],
			'url' => ['http://evil.example/api/tags/'],
			'padding is not trimmed by the client' => ['  haus  '],
			'umlauts and quotes' => ["\u{00FC}ber \u{201C}x\u{201D}"],
			'percent' => ['100%25'],
			'very long' => [str_repeat('a', 5000)],
			'empty' => [''],
		];
	}

	#[DataProvider('awkwardTerms')]
	public function testTermTravelsOnlyAsTheQueryValue(string $term): void {
		$this->respondItems([]);
		$this->facets('tag', $term);
		$uri = $this->requests[0]['uri'];
		$this->assertSame('http://192.0.2.10:8000/api/tags/', $uri);
		$this->assertStringNotContainsString('?', $uri);
		$this->assertStringNotContainsString('&', $uri);
		$this->assertStringNotContainsString('#', $uri);
		$q = $this->requests[0]['options']['query'];
		$this->assertSame($term, $q['name__icontains']);
		$this->assertSame(['name__icontains', 'ordering', 'page_size'], array_keys($q));
		$this->assertSame('-document_count', $q['ordering']);
		$this->assertSame(3, $q['page_size']);
	}

	public function testEachCallIsOneRequestToItsOwnPath(): void {
		$this->respondItems([]);
		$this->facets('tag');
		$this->facets('correspondent');
		$this->facets('document_type');
		$this->assertSame(
			['http://192.0.2.10:8000/api/tags/', 'http://192.0.2.10:8000/api/correspondents/', 'http://192.0.2.10:8000/api/document_types/'],
			array_column($this->requests, 'uri'),
		);
	}

	public function testSearchAndTestTokenStillUseTheDocumentsPathUnchanged(): void {
		$this->respondHits(1);
		$this->client()->search(self::TOKEN, 'rechnung', 1, 5);
		$this->client()->testToken(self::TOKEN);
		$this->assertSame('http://192.0.2.10:8000/api/documents/', $this->requests[0]['uri']);
		$this->assertSame('http://192.0.2.10:8000/api/documents/', $this->requests[1]['uri']);
		$this->assertSame(['query' => 'rechnung', 'page' => 1, 'page_size' => 5, 'fields' => 'id,title,created,__search_hit__'], $this->requests[0]['options']['query']);
		$this->assertSame(['page_size' => 1, 'fields' => 'id'], $this->requests[1]['options']['query']);
	}

	// ------------------------------------------------------------ unknown type

	public static function unknownTypes(): array {
		return [
			'plural tags' => ['tags'],
			'empty' => [''],
			'upper TAG' => ['TAG'],
			'capitalised Tag' => ['Tag'],
			'documents (a key of the endpoint map, not a facet type)' => ['documents'],
			'document' => ['document'],
			'plural correspondents' => ['correspondents'],
			'plural document_types' => ['document_types'],
			'hyphen' => ['document-type'],
			'space after' => ['tag '],
			'space before' => [' tag'],
			'newline' => ["tag\n"],
			'nul suffix' => ["tag\0"],
			'path' => ['/api/tags/'],
			'traversal' => ['tag/../documents'],
			'zero' => ['0'],
			'null word' => ['null'],
			'query injection' => ['tag?x=1'],
			'scheme' => ['http://evil.example/'],
		];
	}

	#[DataProvider('unknownTypes')]
	public function testUnknownTypeReturnsEmptyListWithoutRequest(string $type): void {
		$this->respondItems([['id' => 1, 'name' => 'X', 'document_count' => 1]]);
		$this->assertSame([], $this->facets($type));
		$this->assertSame([], $this->requests, 'strict allow-list: no request for ' . var_export($type, true));
		$this->assertSame([], $this->logger->records);
	}

	// ---------------------------------------------------------- pre-flight

	#[DataProvider('types')]
	public function testNotConfiguredMakesNoRequest(string $type): void {
		$this->configure('');
		$this->respondItems([]);
		$this->assertReason('not_configured', fn () => $this->facets($type));
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->logger->records);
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
		$this->respondItems([]);
		foreach (self::TYPES as $type) {
			$this->assertReason('unauthorized', fn () => $this->facets($type, 'rechnung', $token));
		}
		$this->assertSame([], $this->requests);
		$this->assertSame([], $this->logger->records);
	}

	// -------------------------------------------------------------- statuses

	public static function redirects(): array {
		return [[301], [302], [303], [307], [308]];
	}

	#[DataProvider('redirects')]
	public function testRedirectIsNotFollowed(int $status): void {
		$this->respond($status, 'LEAKBODY', ['Location' => 'http://169.254.169.254/latest/meta-data/']);
		$e = $this->assertReason('redirect', fn () => $this->facets());
		$this->assertCount(1, $this->requests);
		$this->assertLogged('redirect', $status);
		$this->assertNoLeak($this->logger->dump() . (string)$e);
	}

	public static function unauthorizedStatuses(): array {
		return [[401], [403]];
	}

	#[DataProvider('unauthorizedStatuses')]
	public function testUnauthorizedIsAnExceptionNotAnEmptyList(int $status): void {
		$this->respond($status, 'LEAKBODY');
		$this->assertReason('unauthorized', fn () => $this->facets());
		$this->assertLogged('unauthorized', $status);
		$this->assertNoLeak($this->logger->dump());
	}

	public static function otherStatuses(): array {
		return [[201], [202], [204], [206], [304], [400], [404], [405], [409], [429], [500], [502], [503], [504]];
	}

	#[DataProvider('otherStatuses')]
	public function testAnyOtherNon200IsHttpErrorEvenWithAValidBody(int $status): void {
		$this->respond($status, '{"results":[{"id":1,"name":"Valid","document_count":1}]}');
		$this->assertReason('http_error', fn () => $this->facets());
		$this->assertLogged('http_error', $status);
	}

	public function testGetExceptionIsUnreachableAndNothingLeaks(): void {
		$msg = 'cURL error 7: LEAKBODY ' . self::TOKEN . ' ' . self::TERM . ' http://192.0.2.10:8000/api/tags/?name__icontains=' . self::TERM;
		$this->respondThrows(new \RuntimeException($msg));
		$e = $this->assertReason('unreachable', fn () => $this->facets('tag', self::TERM));
		$this->assertLogged('unreachable', 0);
		$this->assertNoLeak($this->logger->dump() . $e->getMessage() . $e->reason());
	}

	public function testOversizedBodyViaProgressCallbackIsTooLarge(): void {
		$this->responder = function (string $uri, array $options) {
			($options['progress'])(0, PaperlessClient::MAX_BODY_BYTES + 1, 0, 0);
			return $this->response(200, '{"results":[]}');
		};
		$this->assertReason('too_large', fn () => $this->facets());
		$this->assertLogged('too_large', 0);
	}

	public function testOversizedContentLengthViaOnHeadersIsTooLarge(): void {
		$this->responder = function (string $uri, array $options) {
			($options['on_headers'])($this->psrResponse(['Content-Length' => (string)(PaperlessClient::MAX_BODY_BYTES + 1)]));
			return $this->response(200, '{"results":[]}');
		};
		$this->assertReason('too_large', fn () => $this->facets('correspondent'));
		$this->assertLogged('too_large', 0);
	}

	public function testOversizedStringBodyAndExactLimit(): void {
		$this->respond(200, str_repeat(' ', PaperlessClient::MAX_BODY_BYTES + 1));
		$this->assertReason('too_large', fn () => $this->facets());
		$this->assertLogged('too_large', 200);

		$this->logger->records = [];
		$json = '{"results":[]}';
		$this->respond(200, $json . str_repeat(' ', PaperlessClient::MAX_BODY_BYTES - strlen($json)));
		$this->assertSame([], $this->facets());
		$this->assertSame([], $this->logger->records);
	}

	public function testOversizedStreamBody(): void {
		$s = fopen('php://memory', 'r+');
		fwrite($s, str_repeat('a', PaperlessClient::MAX_BODY_BYTES + 5));
		rewind($s);
		$this->respond(200, $s);
		$this->assertReason('too_large', fn () => $this->facets());
	}

	public function testStreamBodyIsParsed(): void {
		$s = fopen('php://memory', 'r+');
		fwrite($s, '{"results":[{"id":4,"name":"Haus","document_count":9}]}');
		rewind($s);
		$this->respond(200, $s);
		$f = $this->facets();
		$this->assertCount(1, $f);
		$this->assertSame(4, $f[0]->id);
	}

	public static function invalidBodies(): array {
		$deep = str_repeat('[', 40) . str_repeat(']', 40);
		return [
			'empty' => [''],
			'truncated' => ['{"results":'],
			'html' => ['<html>login</html>'],
			'invalid utf-8' => ["{\"results\":[{\"id\":1,\"name\":\"Ab\xFF\",\"document_count\":2}]}"],
			'number' => ['5'],
			'string' => ['"x"'],
			'null' => ['null'],
			'true' => ['true'],
			'empty list' => ['[]'],
			'no results key' => ['{"count":0}'],
			'results null' => ['{"results":null}'],
			'results string' => ['{"results":"x"}'],
			'results number' => ['{"results":3}'],
			'results assoc' => ['{"results":{"a":{"id":1,"name":"X","document_count":1}}}'],
			'results sparse keys' => ['{"results":{"0":{"id":1,"name":"X"},"2":{"id":2,"name":"Y"}}}'],
			'nesting too deep' => ['{"results":' . $deep . '}'],
		];
	}

	#[DataProvider('invalidBodies')]
	public function testInvalidResponses(string $body): void {
		$this->respond(200, $body);
		$e = $this->assertReason('invalid_response', fn () => $this->facets());
		$this->assertLogged('invalid_response', 200);
		$this->assertNoLeak($this->logger->dump() . $e->getMessage());
	}

	public function testEmptyResultListIsEmptyArray(): void {
		$this->respondItems([]);
		$this->assertSame([], $this->facets());
		$this->assertSame([], $this->logger->records);
	}

	// ------------------------------------------------------------ item parsing

	/** @return array<string, array{0: array, 1: ?array{0: int, 1: string, 2: ?int}}> */
	public static function itemTable(): array {
		$ok = static fn (array $over = []) => array_merge(['id' => 5, 'name' => 'Rechnung', 'document_count' => 7], $over);
		$without = static function (string $key) use ($ok): array {
			$a = $ok();
			unset($a[$key]);
			return $a;
		};
		return [
			// the happy case and extra fields
			'complete' => [$ok(), [5, 'Rechnung', 7]],
			'extra fields ignored' => [$ok(['slug' => 'rechnung', 'url' => 'http://evil.example/', 'owner' => 3, 'match' => 'auto']), [5, 'Rechnung', 7]],
			'huge id' => [$ok(['id' => PHP_INT_MAX]), [PHP_INT_MAX, 'Rechnung', 7]],
			// id: int > 0 only
			'id string' => [$ok(['id' => '5']), null],
			'id numeric string with junk' => [$ok(['id' => '5; DROP']), null],
			'id zero' => [$ok(['id' => 0]), null],
			'id negative' => [$ok(['id' => -3]), null],
			'id float' => [$ok(['id' => 5.0]), null],
			'id float fraction' => [$ok(['id' => 5.5]), null],
			'id null' => [$ok(['id' => null]), null],
			'id true' => [$ok(['id' => true]), null],
			'id array' => [$ok(['id' => [5]]), null],
			'id missing' => [$without('id'), null],
			// name: plain text, non-empty
			'name missing' => [$without('name'), null],
			'name empty' => [$ok(['name' => '']), null],
			'name spaces' => [$ok(['name' => "  \t \n "]), null],
			'name only tags' => [$ok(['name' => '<b></i>']), null],
			'name only invisible' => [$ok(['name' => "\u{200B}\u{202E}"]), null],
			'name int' => [$ok(['name' => 5]), null],
			'name null' => [$ok(['name' => null]), null],
			'name true' => [$ok(['name' => true]), null],
			'name array' => [$ok(['name' => ['Haus']]), null],
			'name html' => [$ok(['name' => '<script>alert(1)</script>Rechn&amp;ung']), [5, 'alert(1)Rechn&ung', 7]],
			'name entity-encoded tag' => [$ok(['name' => '&lt;img src=x onerror=alert(1)&gt;Evil']), [5, 'Evil', 7]],
			'name bidi and zero width' => [$ok(['name' => "Re\u{202E}ch\u{200B}nung"]), [5, 'Rechnung', 7]],
			'name whitespace folded' => [$ok(['name' => "  Haus\n\tBank  "]), [5, 'Haus Bank', 7]],
			'name umlauts and quotes survive' => [$ok(['name' => "K\u{00FC}che \u{201C}neu\u{201D}"]), [5, "K\u{00FC}che \u{201C}neu\u{201D}", 7]],
			'name exactly 100' => [$ok(['name' => str_repeat('a', 100)]), [5, str_repeat('a', 100), 7]],
			'name 101 is cut with ellipsis' => [$ok(['name' => str_repeat('a', 101)]), [5, str_repeat('a', 99) . "\u{2026}", 7]],
			'name multibyte 150 is cut by characters' => [$ok(['name' => str_repeat("\u{00E4}", 150)]), [5, str_repeat("\u{00E4}", 99) . "\u{2026}", 7]],
			// document_count: int >= 0 else null; 0 drops the item
			'count 1' => [$ok(['document_count' => 1]), [5, 'Rechnung', 1]],
			'count big' => [$ok(['document_count' => PHP_INT_MAX]), [5, 'Rechnung', PHP_INT_MAX]],
			'count zero drops the item' => [$ok(['document_count' => 0]), null],
			'count missing' => [$without('document_count'), [5, 'Rechnung', null]],
			'count null' => [$ok(['document_count' => null]), [5, 'Rechnung', null]],
			'count string' => [$ok(['document_count' => '7']), [5, 'Rechnung', null]],
			'count string zero is not zero' => [$ok(['document_count' => '0']), [5, 'Rechnung', null]],
			'count float' => [$ok(['document_count' => 7.0]), [5, 'Rechnung', null]],
			'count float fraction' => [$ok(['document_count' => 7.5]), [5, 'Rechnung', null]],
			'count float zero is not zero' => [$ok(['document_count' => 0.0]), [5, 'Rechnung', null]],
			'count negative' => [$ok(['document_count' => -1]), [5, 'Rechnung', null]],
			'count true' => [$ok(['document_count' => true]), [5, 'Rechnung', null]],
			'count false' => [$ok(['document_count' => false]), [5, 'Rechnung', null]],
			'count array' => [$ok(['document_count' => [7]]), [5, 'Rechnung', null]],
		];
	}

	#[DataProvider('itemTable')]
	public function testItemParsing(array $item, ?array $expected): void {
		foreach (self::TYPES as $type) {
			$this->respondItems([$item]);
			$got = $this->facets($type);
			if ($expected === null) {
				$this->assertSame([], $got, $type);
				continue;
			}
			$this->assertCount(1, $got, $type);
			$this->assertInstanceOf(Facet::class, $got[0]);
			$this->assertSame($type, $got[0]->type, 'the requested type is stamped on every facet');
			$this->assertSame($expected[0], $got[0]->id);
			$this->assertSame($expected[1], $got[0]->name);
			$this->assertSame($expected[2], $got[0]->count);
		}
		$this->assertSame([], $this->logger->records, 'skipping an item is silent');
	}

	public function testNonArrayItemsAreSkippedSilently(): void {
		$this->respondItems(['text', 5, null, true, [], 'id', 5.5, ['id' => 9, 'name' => 'Gut', 'document_count' => 2]]);
		$f = $this->facets();
		$this->assertCount(1, $f);
		$this->assertSame(9, $f[0]->id);
		$this->assertSame([], $this->logger->records);
	}

	public function testResultIsAListOfFacetsInResponseOrderNotSorted(): void {
		$this->respondItems([
			['id' => 30, 'name' => 'C', 'document_count' => 1],
			['id' => 10, 'name' => 'A', 'document_count' => 9],
			['id' => 20, 'name' => 'B', 'document_count' => 5],
		]);
		$f = $this->facets('correspondent');
		$this->assertTrue(array_is_list($f));
		$this->assertSame([30, 10, 20], array_map(static fn (Facet $x) => $x->id, $f));
		$this->assertSame(['C', 'A', 'B'], array_map(static fn (Facet $x) => $x->name, $f));
		$this->assertSame(['correspondent', 'correspondent', 'correspondent'], array_map(static fn (Facet $x) => $x->type, $f));
	}

	public function testSkippedItemsLeaveNoGapInTheList(): void {
		$this->respondItems([
			['id' => 0, 'name' => 'bad', 'document_count' => 1],
			['id' => 1, 'name' => 'A', 'document_count' => 1],
			['id' => 2, 'name' => 'zero', 'document_count' => 0],
			['id' => 3, 'name' => 'B', 'document_count' => 1],
		]);
		$f = $this->facets();
		$this->assertTrue(array_is_list($f));
		$this->assertSame([1, 3], array_map(static fn (Facet $x) => $x->id, $f));
	}

	public function testAtMostFacetPageSizeFacetsAreReturned(): void {
		$items = [];
		for ($i = 1; $i <= 8; $i++) {
			$items[] = ['id' => $i * 10, 'name' => 'N' . $i, 'document_count' => $i];
		}
		foreach ([3, 4, 8] as $n) {
			$this->respondItems(array_slice($items, 0, $n));
			$f = $this->facets();
			$this->assertSame([10, 20, 30], array_map(static fn (Facet $x) => $x->id, $f), 'the first three, in response order, for ' . $n . ' items');
		}
		$this->respondItems(array_slice($items, 0, 2));
		$this->assertCount(2, $this->facets());
		$this->respondItems(array_slice($items, 0, 1));
		$this->assertCount(1, $this->facets());
	}

	public function testNextIsNeverRequested(): void {
		$this->respondJson([
			'count' => 99,
			'next' => 'http://evil.example/api/tags/?page=2',
			'results' => [['id' => 1, 'name' => 'A', 'document_count' => 3]],
		]);
		$this->assertCount(1, $this->facets());
		$this->assertCount(1, $this->requests);
		$this->assertSame('http://192.0.2.10:8000/api/tags/', $this->requests[0]['uri']);
	}

	public function testSuccessLogsNothing(): void {
		$this->respondItems([['id' => 1, 'name' => 'A', 'document_count' => 3]]);
		$this->facets();
		$this->assertSame([], $this->logger->records);
		$this->assertSame(1, $this->newClientCalls);
	}

	public function testHostileFacetNameNeverCarriesMarkup(): void {
		$this->respondItems([['id' => 1, 'name' => '<img src=x onerror=alert(1)>&lt;script&gt;alert(2)&lt;/script&gt;Name' . "\u{202E}", 'document_count' => 1]]);
		$f = $this->facets();
		$this->assertCount(1, $f);
		$this->assertStringNotContainsString('<', $f[0]->name);
		$this->assertStringNotContainsString('>', $f[0]->name);
		$this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $f[0]->name);
		$this->assertLessThanOrEqual(PaperlessSearchProvider::NAME_MAX, mb_strlen($f[0]->name));
	}
}
