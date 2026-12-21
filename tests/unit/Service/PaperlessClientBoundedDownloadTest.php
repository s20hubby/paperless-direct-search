<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Service\PaperlessException;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec amendment A1: the download is bounded while it happens (on_headers / progress callbacks). */
final class PaperlessClientBoundedDownloadTest extends BaseTestCase {
	private const MAX = 2_000_000; // == PaperlessClient::MAX_BODY_BYTES (asserted in PaperlessClientTest)

	protected function setUp(): void {
		parent::setUp();
		$this->configure();
	}

	/** Captures the options of the (single) request. */
	private function capture(): array {
		$this->respond(200, '{"results":[]}');
		$this->client()->search(self::TOKEN, 'rechnung', 1, 5);
		return $this->requests[0]['options'];
	}

	private function onHeaders(array $headers): void {
		$o = $this->capture();
		($o['on_headers'])($this->psrResponse($headers));
	}

	private function progress(int $total, int $done, int $upTotal = 0, int $up = 0): void {
		$o = $this->capture();
		($o['progress'])($total, $done, $upTotal, $up);
	}

	private function assertTooLargeThrown(callable $fn, string $why): void {
		try {
			$fn();
		} catch (\RuntimeException $e) {
			$this->assertSame('too_large', $e->getMessage(), $why);
			return;
		}
		$this->fail('callback did not throw: ' . $why);
	}

	// ----------------------------------------------------- option shape

	public function testSearchAndTestTokenSendIdentityEncodingAndNoDecoding(): void {
		foreach ([fn () => $this->client()->search(self::TOKEN, 'rechnung', 1, 5), fn () => $this->client()->testToken(self::TOKEN)] as $call) {
			$this->requests = [];
			$this->respond(200, '{"results":[]}');
			$call();
			$o = $this->requests[0]['options'];
			$keys = array_keys($o);
			sort($keys);
			$this->assertSame(['allow_redirects', 'connect_timeout', 'decode_content', 'headers', 'http_errors', 'nextcloud', 'on_headers', 'progress', 'query', 'timeout'], $keys);
			$this->assertSame(false, $o['decode_content']);
			$this->assertSame('identity', $o['headers']['Accept-Encoding']);
			$this->assertArrayNotHasKey('stream', $o);
			$this->assertArrayNotHasKey('sink', $o);
			$this->assertArrayNotHasKey('verify', $o);
			$this->assertIsCallable($o['on_headers']);
			$this->assertIsCallable($o['progress']);
		}
	}

	// ------------------------------------------------------- on_headers

	public static function badContentLength(): array {
		return [
			'one over' => [(string)(self::MAX + 1)],
			'huge' => ['99999999999999999999'],
			'letters' => ['abc'],
			'negative' => ['-1'],
			'float' => ['1.5'],
			'exponent' => ['1e3'],
			'hex' => ['0x10'],
			'trailing space inside' => ['12 3'],
			'plus' => ['+5'],
			'comma list' => ['5, 6'],
		];
	}

	#[DataProvider('badContentLength')]
	public function testOnHeadersRejectsBadContentLength(string $len): void {
		$this->assertTooLargeThrown(fn () => $this->onHeaders(['Content-Length' => $len]), $len);
	}

	public static function goodContentLength(): array {
		return [['0'], ['1'], ['1234'], [(string)self::MAX], ['0000100']];
	}

	#[DataProvider('goodContentLength')]
	public function testOnHeadersAcceptsReasonableContentLength(string $len): void {
		$this->onHeaders(['Content-Length' => $len]);
		$this->addToAssertionCount(1);
	}

	public function testOnHeadersWithoutContentLengthIsFine(): void {
		$this->onHeaders(['Content-Type' => 'application/json']);
		$this->addToAssertionCount(1);
	}

	public function testOnHeadersHeaderNameIsCaseInsensitive(): void {
		$this->assertTooLargeThrown(fn () => $this->onHeaders(['content-length' => (string)(self::MAX + 1)]), 'lowercase name');
	}

	public static function badEncodings(): array {
		return [['gzip'], ['br'], ['deflate'], ['GZIP'], [' gzip '], ['zstd'], ['compress'], ['gzip, br'], ['identity, gzip'], ['x-unknown']];
	}

	#[DataProvider('badEncodings')]
	public function testOnHeadersRejectsContentEncoding(string $enc): void {
		$this->assertTooLargeThrown(fn () => $this->onHeaders(['Content-Encoding' => $enc]), $enc);
	}

	public static function goodEncodings(): array {
		return [['identity'], ['Identity'], [' IDENTITY '], ['']];
	}

	#[DataProvider('goodEncodings')]
	public function testOnHeadersAcceptsIdentityEncoding(string $enc): void {
		$this->onHeaders(['Content-Encoding' => $enc, 'Content-Length' => '10']);
		$this->addToAssertionCount(1);
	}

	// ---------------------------------------------------------- progress

	public static function badProgress(): array {
		return [
			'downloaded over' => [0, self::MAX + 1],
			'total over' => [self::MAX + 1, 0],
			'both over' => [self::MAX + 10, self::MAX + 5],
			'int max' => [PHP_INT_MAX, 0],
		];
	}

	#[DataProvider('badProgress')]
	public function testProgressRejectsOversize(int $total, int $done): void {
		$this->assertTooLargeThrown(fn () => $this->progress($total, $done), "$total/$done");
	}

	public static function goodProgress(): array {
		return [[0, 0], [100, 50], [self::MAX, self::MAX], [0, self::MAX]];
	}

	#[DataProvider('goodProgress')]
	public function testProgressAcceptsWithinLimit(int $total, int $done): void {
		$this->progress($total, $done);
		$this->addToAssertionCount(1);
	}

	public function testProgressIgnoresUploadCounters(): void {
		$this->progress(0, 0, self::MAX * 5, self::MAX * 5);
		$this->addToAssertionCount(1);
	}

	// ----------------------------------------- mapping of get() exceptions

	/** @return list<array{string, callable(array): void}> */
	private function triggers(): array {
		return [
			'on_headers oversize length' => fn (array $o) => ($o['on_headers'])($this->psrResponse(['Content-Length' => (string)(self::MAX + 1)])),
			'on_headers non numeric length' => fn (array $o) => ($o['on_headers'])($this->psrResponse(['Content-Length' => 'abc'])),
			'on_headers gzip' => fn (array $o) => ($o['on_headers'])($this->psrResponse(['Content-Encoding' => 'gzip'])),
			'on_headers br' => fn (array $o) => ($o['on_headers'])($this->psrResponse(['Content-Encoding' => 'br'])),
			'progress downloaded' => fn (array $o) => ($o['progress'])(0, self::MAX + 1, 0, 0),
			'progress total' => fn (array $o) => ($o['progress'])(self::MAX + 1, 0, 0, 0),
		];
	}

	public function testCallbackViolationThenGetThrowsYieldsTooLarge(): void {
		foreach ($this->triggers() as $label => $trigger) {
			foreach (['search', 'testToken'] as $method) {
				$this->logger->records = [];
				$this->responder = static function (string $uri, array $o) use ($trigger): never {
					$trigger($o); // throws the callback's own exception, as Guzzle would propagate it
					throw new \LogicException('unreachable');
				};
				try {
					$method === 'search'
						? $this->client()->search(self::TOKEN, 'rechnung', 1, 5)
						: $this->client()->testToken(self::TOKEN);
					$this->fail("$label/$method: expected PaperlessException");
				} catch (PaperlessException $e) {
					$this->assertSame('too_large', $e->reason(), "$label/$method");
					$this->assertSame('too_large', $e->getMessage());
				}
				$this->assertCount(1, $this->logger->records, "$label/$method");
				$this->assertSame('Paperless request failed: too_large', $this->logger->records[0]['message']);
			}
		}
	}

	public function testMarkSurvivesADifferentWrappedException(): void {
		// Guzzle may wrap the callback exception: the mark, not the message, decides
		$this->responder = function (string $uri, array $o): never {
			try {
				($o['progress'])(0, self::MAX + 1, 0, 0);
			} catch (\RuntimeException) {
				// swallowed
			}
			throw new \RuntimeException('cURL error 23: Failed writing body ' . self::TOKEN);
		};
		try {
			$this->client()->search(self::TOKEN, 'rechnung', 1, 5);
			$this->fail('expected exception');
		} catch (PaperlessException $e) {
			$this->assertSame('too_large', $e->reason());
			$this->assertStringNotContainsString('LEAKTOKEN', (string)$e . $this->logger->dump());
		}
	}

	public function testPlainExceptionWithoutMarkIsUnreachable(): void {
		$this->respondThrows(new \RuntimeException('too_large'));
		try {
			$this->client()->search(self::TOKEN, 'rechnung', 1, 5);
			$this->fail('expected exception');
		} catch (PaperlessException $e) {
			$this->assertSame('unreachable', $e->reason(), 'an exception that merely says too_large is not a mark');
		}
	}

	public function testHarmlessCallbackCallsDoNotMark(): void {
		$this->responder = function (string $uri, array $o): never {
			($o['on_headers'])($this->psrResponse(['Content-Length' => '100', 'Content-Encoding' => 'identity']));
			($o['progress'])(100, 50, 0, 0);
			throw new \RuntimeException('connection reset');
		};
		try {
			$this->client()->search(self::TOKEN, 'rechnung', 1, 5);
			$this->fail('expected exception');
		} catch (PaperlessException $e) {
			$this->assertSame('unreachable', $e->reason());
		}
	}

	public function testMarkDoesNotLeakIntoTheNextRequest(): void {
		$client = $this->client();
		$this->responder = function (string $uri, array $o): never {
			($o['progress'])(0, self::MAX + 1, 0, 0);
			throw new \LogicException('unreachable');
		};
		try {
			$client->search(self::TOKEN, 'rechnung', 1, 5);
			$this->fail('expected too_large');
		} catch (PaperlessException $e) {
			$this->assertSame('too_large', $e->reason());
		}
		// same instance, plain failure now
		$this->respondThrows(new \RuntimeException('boom'));
		try {
			$client->search(self::TOKEN, 'rechnung', 1, 5);
			$this->fail('expected unreachable');
		} catch (PaperlessException $e) {
			$this->assertSame('unreachable', $e->reason(), 'stale too_large mark');
		}
		try {
			$client->testToken(self::TOKEN);
			$this->fail('expected unreachable');
		} catch (PaperlessException $e) {
			$this->assertSame('unreachable', $e->reason());
		}
		// and a healthy request still works
		$this->respondHits(1);
		$this->assertCount(1, $client->search(self::TOKEN, 'rechnung', 1, 5)->hits);
	}

	// ------------------------------------------- real Nextcloud body shape

	public function testRealResponseShapeBodyIsAString(): void {
		$json = (string)json_encode(['results' => [['id' => 5, 'title' => 'Real']]]);
		$this->respond(200, $json);
		$page = $this->client()->search(self::TOKEN, 'rechnung', 1, 5);
		$this->assertSame('Real', $page->hits[0]->title);
	}

	public function testOversizedStringBodyIsTooLargeEvenWithoutCallbacks(): void {
		$this->respond(200, str_repeat(' ', self::MAX + 1));
		try {
			$this->client()->search(self::TOKEN, 'rechnung', 1, 5);
			$this->fail('expected too_large');
		} catch (PaperlessException $e) {
			$this->assertSame('too_large', $e->reason());
		}
		$this->assertCount(1, $this->logger->records);
		$this->assertSame('Paperless request failed: too_large', $this->logger->records[0]['message']);
	}
}
