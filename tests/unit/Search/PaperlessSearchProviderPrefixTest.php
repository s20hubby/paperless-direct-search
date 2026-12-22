<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Search;

use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\TextSanitizer;
use OCA\PaperlessDirectSearch\Tests\Support\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 0.3.0 A35: the "search on every input" switch and the "pl:" prefix. */
final class PaperlessSearchProviderPrefixTest extends BaseTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->configure(self::INTERNAL, self::PUBLIC_URL);
		$this->seedToken('alice');
		$this->respondByPath([
			'/api/documents/' => [200, ['results' => [['id' => 1, 'title' => 'Doc 1']]]],
			'/api/tags/' => [200, ['results' => []]],
			'/api/correspondents/' => [200, ['results' => []]],
			'/api/document_types/' => [200, ['results' => []]],
		]);
	}

	private function auto(?bool $on, string $uid = 'alice'): void {
		if ($on === null) {
			unset($this->userValues[$uid][self::APP]['auto_search']);
		} else {
			$this->userValues[$uid][self::APP]['auto_search'] = $on ? '1' : '0';
		}
	}

	private function doSearch(string $term, mixed $cursor = null): array {
		return $this->json($this->provider()->search($this->user(), $this->query($term, $cursor)));
	}

	private function assertNothingTouched(array $result, string $why = ''): void {
		$this->assertSame([], $result['entries'], $why);
		$this->assertFalse($result['isPaginated'], $why);
		$this->assertSame([], $this->requests, $why . ' no request');
		$this->assertSame(0, $this->newClientCalls, $why . ' client untouched');
		$this->assertSame([], $this->cacheSets, $why . ' rate limiter untouched');
		$this->assertSame([], $this->slotCache->calls, $why . ' slots untouched');
	}

	private function assertSent(array $result, string $sent, string $why = ''): void {
		$this->assertCount(4, $this->requests, $why);
		$this->assertSame($sent, $this->requests[0]['options']['query']['query'], $why . ' document query');
		foreach ([1, 2, 3] as $i) {
			$this->assertSame($sent, $this->requests[$i]['options']['query']['name__icontains'], $why . ' facet query ' . $i);
		}
		$all = $result['entries'][array_key_last($result['entries'])];
		$this->assertSame(self::PUBLIC_URL . '/documents?query=' . rawurlencode($sent), $all['resourceUrl'], $why);
		$this->assertSame('All results for “' . TextSanitizer::toPlain($sent, 60) . '” in Paperless', $all['title'], $why);
	}

	public function testPrefixConstant(): void {
		$this->assertTrue(defined(PaperlessSearchProvider::class . '::PREFIX'), 'PREFIX');
		$this->assertSame('pl:', constant(PaperlessSearchProvider::class . '::PREFIX'));
	}

	/** term => [sent with the switch on (null: nothing), sent with the switch off (null: nothing)] */
	private const TABLE = [
		'plain' => ['rechnung', 'rechnung', null],
		'pl: rechnung' => ['pl: rechnung', 'rechnung', 'rechnung'],
		'PL:rechnung' => ['PL:rechnung', 'rechnung', 'rechnung'],
		'mixed case Pl:' => ['Pl: Rechnung', 'Rechnung', 'Rechnung'],
		'mixed case pL:' => ['pL:rechnung', 'rechnung', 'rechnung'],
		'padded' => ['  pl:   rechnung ', 'rechnung', 'rechnung'],
		'pl:ab is too short' => ['pl:ab', null, null],
		'pl: alone' => ['pl:', null, null],
		'pl: and blanks' => ['pl:     ', null, null],
		'only one prefix is removed' => ['pl: pl: abc', 'pl: abc', 'pl: abc'],
		'only one prefix, no blanks' => ['pl:pl:abc', 'pl:abc', 'pl:abc'],
		'plan is no prefix' => ['plan', 'plan', null],
		'xpl: is no prefix' => ['xpl: abc', 'xpl: abc', null],
		'space before the colon' => ['pl : abc', 'pl : abc', null],
		'prefix in the middle' => ['abc pl: def', 'abc pl: def', null],
		'control chars around the prefix' => ["\x01pl:\x01rechnung", 'rechnung', 'rechnung'],
		'newline after the prefix' => ["pl:\nrechnung", 'rechnung', 'rechnung'],
		'three multibyte characters' => ["pl: \u{00E4}\u{00F6}\u{00FC}", "\u{00E4}\u{00F6}\u{00FC}", "\u{00E4}\u{00F6}\u{00FC}"],
		'two multibyte characters' => ["pl: \u{00E4}\u{00F6}", null, null],
	];

	/** @return array<string, array{0: string, 1: ?bool, 2: ?string}> */
	public static function prefixRows(): array {
		$out = [];
		foreach (self::TABLE as $name => [$term, $on, $off]) {
			$out[$name . ' / switch unset'] = [$term, null, $on];
			$out[$name . ' / switch on'] = [$term, true, $on];
			$out[$name . ' / switch off'] = [$term, false, $off];
		}
		return $out;
	}

	#[DataProvider('prefixRows')]
	public function testPrefixAndSwitch(string $term, ?bool $switch, ?string $sent): void {
		$this->auto($switch);
		$r = $this->doSearch($term);
		if ($sent === null) {
			$this->assertNothingTouched($r);
		} else {
			$this->assertSent($r, $sent);
		}
	}

	public function testTheLengthLimitAppliesToTheTermWithoutThePrefix(): void {
		$this->auto(false);
		$long = str_repeat('a', 200);
		$this->assertSent($this->doSearch('pl: ' . $long), $long);
		$this->requests = [];
		$this->cacheSets = [];
		$this->newClientCalls = 0;
		$this->slotCache->calls = [];
		$this->assertNothingTouched($this->doSearch('pl: ' . $long . 'a'));
	}

	public function testThePrefixIsStrippedOnLaterPagesToo(): void {
		$this->auto(false);
		$this->doSearch('pl: rechnung', 2);
		$this->assertCount(1, $this->requests);
		$this->assertSame('rechnung', $this->requests[0]['options']['query']['query']);
	}

	public function testThePrefixAppearsNowhereInTheResult(): void {
		$this->auto(false);
		$json = (string)json_encode($this->doSearch('PL: rechnung'));
		$this->assertStringContainsString('query=rechnung', stripslashes($json));
		$this->assertStringNotContainsStringIgnoringCase('pl:', $json);
		$this->assertStringNotContainsStringIgnoringCase('pl%3A', $json);
	}

	public function testTheSwitchIsPerUser(): void {
		$this->seedToken('bob', self::OTHER_TOKEN);
		$this->auto(false, 'bob');
		$this->assertNotSame([], $this->doSearch('rechnung')['entries']);
		$before = count($this->requests);
		$this->assertSame([], $this->json($this->provider()->search($this->user('bob'), $this->query('rechnung')))['entries']);
		$this->assertCount($before, $this->requests);
	}

	public function testThePrefixDoesNotOverrideTheOtherChecks(): void {
		$this->auto(false);
		$this->configure(self::INTERNAL, '', false, ['family']);
		$this->assertNothingTouched($this->doSearch('pl: rechnung'), 'group');
		$this->configure(self::INTERNAL, '');
		$this->seedToken('alice', self::TOKEN, 'http://old.example');
		$this->assertNothingTouched($this->doSearch('pl: rechnung'), 'unbound token');
	}

	public function testAnExistingHttpConfigurationWithoutConfirmationStillSearches(): void {
		$this->assertArrayNotHasKey('allow_http', $this->appValues[self::APP]);
		$this->assertNotSame([], $this->doSearch('rechnung')['entries']);
		$this->appValues[self::APP]['allow_http'] = false;
		$this->requests = [];
		$this->assertNotSame([], $this->doSearch('rechnung')['entries']);
		$this->assertSame([], $this->appWrites);
	}
}
