<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spec A15 / S11: js/newtab.js. No JS runtime is available to the suite, so the script is verified
 * statically: (1) the code must be the specified code (whitespace/quote-insensitive), (2) the
 * security-relevant lines are pinned individually so a failure says what is wrong, (3) forbidden constructs.
 */
final class NewTabScriptTest extends TestCase {
	private const REL = 'js/newtab.js';

	/** The code block of spec A15, verbatim. */
	private const SPEC_CODE = <<<'JS'
(function () {
	'use strict'
	if (typeof window.navigation === 'undefined' || typeof window.OCP === 'undefined'
		|| !window.OCP.InitialState || typeof window.OCP.InitialState.loadState !== 'function') {
		return
	}
	let base
	try {
		base = new URL(window.OCP.InitialState.loadState('paperless_direct_search', 'link_base'))
	} catch (e) {
		return
	}
	if (base.protocol !== 'https:' && base.protocol !== 'http:') {
		return
	}
	const prefix = base.pathname.replace(/\/+$/, '') + '/documents'
	let fallback = false
	window.navigation.addEventListener('navigate', (event) => {
		if (fallback || !event.cancelable || event.navigationType !== 'push' || event.hashChange
			|| event.downloadRequest !== null || event.formData !== null) {
			return
		}
		let dest
		try {
			dest = new URL(event.destination.url)
		} catch (e) {
			return
		}
		if (dest.origin !== base.origin || (dest.pathname !== prefix && !dest.pathname.startsWith(prefix + '/'))) {
			return
		}
		event.preventDefault()
		const opened = window.open(dest.href, '_blank')
		if (opened) {
			opened.opener = null
		} else {
			fallback = true
			window.location.assign(dest.href)
		}
	})
})()
JS;

	private static function raw(): string {
		$p = PDS_APP_ROOT . '/' . self::REL;
		if (!is_file($p)) {
			self::fail('missing file: ' . self::REL);
		}
		return (string)file_get_contents($p);
	}

	private static function jsCode(string $js): string {
		$js = (string)preg_replace('#/\*.*?\*/#s', '', $js);
		return (string)preg_replace('#(?<![:"\'\\\\])//[^\n]*#', '', $js);
	}

	private static function code(): string {
		return self::jsCode(self::raw());
	}

	/** Whitespace-free, single-quoted, semicolon-free form for comparing code. */
	private static function squash(string $code): string {
		$s = (string)preg_replace('/\s+/', '', $code);
		$s = str_replace('"', "'", $s);
		$s = str_replace(';', '', $s);
		return $s;
	}

	// ------------------------------------------------------------ file basics

	public function testHeaderAndPlainFileHygiene(): void {
		$raw = self::raw();
		$this->assertStringStartsWith('// SPDX-FileCopyrightText: 2026 s20hubby', $raw, 'js files are not covered by REUSE.toml: they carry the header');
		$this->assertStringContainsString('// SPDX-License-Identifier: AGPL-3.0-or-later', substr($raw, 0, 200));
		$this->assertStringNotContainsString("\r", $raw, 'LF');
		$this->assertStringStartsNotWith("\xEF\xBB\xBF", $raw);
		$this->assertTrue(mb_check_encoding($raw, 'UTF-8'));
		$this->assertLessThan(6000, strlen($raw), 'a tiny script');
	}

	public function testItIsAnIifeInStrictModeWithoutModules(): void {
		$code = self::code();
		$trim = trim($code);
		$this->assertMatchesRegularExpression('/\A\(function\s*\(\s*\)\s*\{\s*[\'"]use strict[\'"]/', $trim);
		$this->assertMatchesRegularExpression('/\}\s*\)\s*\(\s*\)\s*;?\z/', $trim, 'IIFE is closed and invoked at the very end, nothing after it');
		$this->assertDoesNotMatchRegularExpression('/^\s*(import|export)\b/m', $code);
		$this->assertDoesNotMatchRegularExpression('/\brequire\s*\(/', $code);
		$this->assertDoesNotMatchRegularExpression('/\bawait\b|\basync\b|=>\s*await/', $code, 'no promises, nothing deferred');
		$this->assertSame(1, preg_match_all('/[\'"]use strict[\'"]/', $code));
	}

	public function testReasonsAreDocumentedAsEnglishComments(): void {
		$raw = self::raw();
		$this->assertMatchesRegularExpression('#//[^\n]*opener|/\*.*opener.*\*/#is', $raw, 'why opener is cleared by hand');
		$this->assertMatchesRegularExpression('#//[^\n]*noopener|/\*.*noopener.*\*/#is', $raw, 'why "noopener" is not used');
		$this->assertMatchesRegularExpression('#//[^\n]*fallback|/\*.*fallback.*\*/#is', $raw, 'why the fallback flag exists');
	}

	// ------------------------------------------------------- the code itself

	public function testCodeIsExactlyTheSpecifiedCode(): void {
		$this->assertSame(
			self::squash(self::SPEC_CODE),
			self::squash(self::code()),
			'js/newtab.js must be the code of spec A15 (comments, whitespace and quote style aside)',
		);
	}

	public function testSpecSnippetSelfCheck(): void {
		// guards the guard: the pinned snippet itself contains what S11 demands
		$spec = self::SPEC_CODE;
		foreach (['navigate', 'preventDefault', 'opener = null', 'origin', '_blank', 'link_base'] as $needle) {
			$this->assertStringContainsString($needle, $spec);
		}
	}

	// ----------------------------------------- the security-relevant lines, pinned

	public function testItListensToTheNavigationApiNavigateEventOnly(): void {
		$code = self::code();
		$this->assertSame(1, preg_match_all('/window\.navigation\.addEventListener\(\s*[\'"]navigate[\'"]/', $code));
		$this->assertSame(1, preg_match_all('/addEventListener\s*\(/', $code), 'a single listener');
		$this->assertDoesNotMatchRegularExpression('/document\.addEventListener|window\.addEventListener|addEventListener\(\s*[\'"]click|MutationObserver|querySelector|getElementBy|\.closest\(|\.href\s*=[^=]/', $code, 'no click hooks, no DOM scraping');
	}

	public function testItDoesNothingWithoutTheNavigationApiOrInitialState(): void {
		$code = self::code();
		$this->assertMatchesRegularExpression('/typeof\s+window\.navigation\s*===\s*[\'"]undefined[\'"]/', $code);
		$this->assertMatchesRegularExpression('/typeof\s+window\.OCP\s*===\s*[\'"]undefined[\'"]/', $code);
		$this->assertMatchesRegularExpression('/typeof\s+window\.OCP\.InitialState\.loadState\s*!==\s*[\'"]function[\'"]/', $code);
		$this->assertMatchesRegularExpression('/loadState\(\s*[\'"]paperless_direct_search[\'"]\s*,\s*[\'"]link_base[\'"]\s*\)/', $code, 'reads exactly the state the listener provides');
		$this->assertSame(1, preg_match_all('/loadState\(/', $code), 'reads nothing else from the initial state');
	}

	public function testOnlyHttpAndHttpsBasesAreAccepted(): void {
		$code = self::code();
		$this->assertMatchesRegularExpression('/base\.protocol\s*!==\s*[\'"]https:[\'"]\s*&&\s*base\.protocol\s*!==\s*[\'"]http:[\'"]/', $code);
		$this->assertMatchesRegularExpression('/try\s*\{[^}]*new URL\(/s', $code, 'a malformed base must not throw');
	}

	public function testOnlyCancelablePushNavigationsToTheLinkBaseDocumentsPathAreIntercepted(): void {
		$code = self::code();
		foreach ([
			'!event.cancelable' => '/!\s*event\.cancelable/',
			'push only' => '/event\.navigationType\s*!==\s*[\'"]push[\'"]/',
			'no hash changes' => '/event\.hashChange/',
			'no downloads' => '/event\.downloadRequest\s*!==\s*null/',
			'no form submissions (A19.3)' => '/event\.downloadRequest\s*!==\s*null\s*\|\|\s*event\.formData\s*!==\s*null\s*\)\s*\{\s*return/',
			'origin equality' => '/dest\.origin\s*!==\s*base\.origin/',
			'exact path or path + slash' => '/dest\.pathname\s*!==\s*prefix\s*&&\s*!\s*dest\.pathname\.startsWith\(\s*prefix\s*\+\s*[\'"]\/[\'"]\s*\)/',
			'prefix is base path + /documents' => '/const\s+prefix\s*=\s*base\.pathname\.replace\(\s*\/\\\\\/\+\$\/\s*,\s*[\'"]{2}\s*\)\s*\+\s*[\'"]\/documents[\'"]/',
			'destination is parsed, not string-matched' => '/new URL\(\s*event\.destination\.url\s*\)/',
		] as $what => $re) {
			$this->assertMatchesRegularExpression($re, $code, $what);
		}
		$this->assertDoesNotMatchRegularExpression('/startsWith\(\s*prefix\s*\)/', $code, 'prefix without the slash would also match /documentsEvil');
		$this->assertDoesNotMatchRegularExpression('/\.(includes|indexOf|match|test|search)\s*\(/', $code, 'no substring or regex matching of the destination');
		$this->assertSame(1, preg_match_all('/preventDefault\(\)/', $code), 'prevented exactly once, after all checks');
		$this->assertGreaterThan(
			(int)strrpos($code, 'dest.origin'),
			(int)strpos($code, 'preventDefault'),
			'preventDefault comes after the origin and path checks',
		);
	}

	public function testItOpensTheDestinationInANewTabWithoutNoopenerAndClearsOpenerByHand(): void {
		$code = self::code();
		$this->assertSame(1, preg_match_all('/window\.open\(/', $code), 'a single window.open');
		$this->assertMatchesRegularExpression('/window\.open\(\s*dest\.href\s*,\s*[\'"]_blank[\'"]\s*\)/', $code, 'two arguments: "noopener" in the features would make open() return null and hide a blocked pop-up');
		$this->assertStringNotContainsString('noopener', $code);
		$this->assertStringNotContainsString('noreferrer', $code);
		$this->assertMatchesRegularExpression('/opened\.opener\s*=\s*null/', $code);
		$this->assertMatchesRegularExpression('/const\s+opened\s*=\s*window\.open/', $code);
	}

	public function testBlockedPopupFallsBackToTheSameTabExactlyOnceWithoutBeingInterceptedAgain(): void {
		$code = self::code();
		$this->assertMatchesRegularExpression('/let\s+fallback\s*=\s*false/', $code);
		$this->assertMatchesRegularExpression('/if\s*\(\s*fallback\s*\|\|/', $code, 'checked first in the handler');
		$this->assertMatchesRegularExpression('/fallback\s*=\s*true\s*\n?\s*window\.location\.assign\(\s*dest\.href\s*\)/', $code, 'flag set before the same-tab navigation');
		$this->assertSame(1, preg_match_all('/window\.location\.assign\(/', $code));
		$this->assertSame(1, preg_match_all('/fallback\s*=\s*true/', $code));
		$this->assertSame(2, preg_match_all('/\bfallback\s*=[^=]/', $code), 'declared false once, set true once, never reset');
		$this->assertDoesNotMatchRegularExpression('/\bdocument\b/', $code, 'never reads or writes the DOM');
	}

	// ---------------------------------------------------- forbidden constructs

	public static function forbidden(): array {
		$needles = [
			// §12 JS rules
			'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'eval(', 'new Function', 'document.write', 'srcdoc', 'DOMParser',
			'createContextualFragment', 'importScripts', 'javascript:', 'console.', 'debugger', 'atob(', 'btoa(',
			// S11: no request, no DOM, no token
			'fetch', 'XMLHttpRequest', 'sendBeacon', 'WebSocket', 'EventSource', 'postMessage', 'Worker', 'import(',
			'localStorage', 'sessionStorage', 'indexedDB', 'cookie', 'requesttoken', 'requestToken', 'getRequestToken',
			'OC.generateUrl', 'generateUrl', 'OC.', 'OCA', 'OCS', 'Authorization', 'token', 'Token', 'password', 'Password',
			'location.href', 'location.replace', 'location =', 'history.', 'setTimeout', 'setInterval', 'requestAnimationFrame',
			'Function(', 'with (', 'new Image', 'createElement', 'setAttribute', 'appendChild', 'textContent', 'innerText',
		];
		return array_map(static fn (string $n) => [$n], $needles);
	}

	#[DataProvider('forbidden')]
	public function testForbiddenConstruct(string $needle): void {
		$this->assertStringNotContainsString($needle, self::code(), 'js/newtab.js must not contain ' . $needle);
	}

	public function testNoHostNamesNoUrlsNoIpAddresses(): void {
		$code = self::code();
		$this->assertDoesNotMatchRegularExpression('#(https?:)?//[a-z0-9][a-z0-9.-]*\.[a-z]{2,}#i', $code, 'external host');
		$this->assertDoesNotMatchRegularExpression('#https?://#i', $code);
		$this->assertDoesNotMatchRegularExpression('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', $code);
		$this->assertDoesNotMatchRegularExpression('/\b(localhost|example\.(org|com)|paperless\.)/i', $code, 'no host names at all: the base comes from the initial state');
		// the only quoted protocol strings are the two scheme checks
		preg_match_all('/[\'"`]([a-z]+:)[\'"`]/i', $code, $m);
		sort($m[1]);
		$this->assertSame(['http:', 'https:'], $m[1]);
	}

	public function testOnlyTheLinkBaseOriginAndPathAreEverTargetedByWindowOpen(): void {
		$code = self::code();
		preg_match_all('/window\.(open|location\.assign)\(\s*([^,)]*)/', $code, $m);
		$this->assertSame(['dest.href', 'dest.href'], $m[2], 'the destination handed to open/assign is the already validated dest.href');
	}

	public function testNoPersonalDataAnywhere(): void {
		$raw = self::raw();
		$this->assertDoesNotMatchRegularExpression('#[A-Za-z]:\\\\(Users|dev)\\\\|/home/[a-z]+/|/Users/[A-Za-z]+/#', $raw);
		$this->assertDoesNotMatchRegularExpression('/(?<![\d.])(192\.168\.\d+\.\d+|10\.\d+\.\d+\.\d+|172\.(1[6-9]|2\d|3[01])\.\d+\.\d+)(?!\d)/', $raw);
		foreach (array_filter(array_map('trim', explode(',', (string)getenv('PDS_FORBIDDEN_NAMES')))) as $name) {
			$this->assertDoesNotMatchRegularExpression('/\b' . preg_quote($name, '/') . '\b/i', $raw);
		}
	}
}
