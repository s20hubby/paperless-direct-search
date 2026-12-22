<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 0.2.1 A22 (js/personal.js additions) and the personal.js part of A26 — static checks only. */
final class PersonalJsTest extends TestCase {
	private const REL = 'js/personal.js';

	private static function raw(): string {
		$p = PDS_APP_ROOT . '/' . self::REL;
		if (!is_file($p)) {
			self::fail('missing file: ' . self::REL);
		}
		return str_replace("\r\n", "\n", (string)file_get_contents($p)); // the repo mixes CRLF and LF files
	}

	/** Source without comments. */
	private static function code(): string {
		$js = (string)preg_replace('#/\*.*?\*/#s', '', self::raw());
		return (string)preg_replace('#(?<![:"\'\\\\])//[^\n]*#', '', $js);
	}

	public static function needles(): array {
		return array_map(static fn (string $n) => [$n], [
			'pds-help-toggle', 'pds-token-help', 'aria-expanded', 'Escape', 'keydown', 'pds-token-reveal', 'pds-token', 'aria-pressed',
			"'password'", "'text'", 'pds-badge--ok', 'pds-badge--none', 'pds-token-state', 'aria-label', 'title',
		]);
	}

	#[DataProvider('needles')]
	public function testContains(string $needle): void {
		$this->assertStringContainsString($needle, self::code(), 'js/personal.js (0.2.1) must contain ' . $needle);
	}

	public function testTranslatableLiteralsForTheRevealButton(): void {
		$code = self::code();
		foreach (['Show token', 'Hide token'] as $s) {
			$this->assertMatchesRegularExpression('/\bt\(\s*[\'"]paperless_direct_search[\'"]\s*,\s*[\'"]' . preg_quote($s, '/') . '[\'"]\s*\)/', $code, 't(\'paperless_direct_search\', \'' . $s . '\') must appear literally');
		}
		$this->assertStringContainsString("t('paperless_direct_search', 'Show token')", $code, 'literal as in A26 (single quotes, one space)');
		$this->assertStringContainsString("t('paperless_direct_search', 'Hide token')", $code);
	}

	public function testBadgeTextsStayTranslatable(): void {
		$code = self::code();
		foreach (['A token is saved.', 'No token saved.'] as $s) {
			$this->assertMatchesRegularExpression('/\bt\(\s*[\'"]paperless_direct_search[\'"]\s*,\s*[\'"]' . preg_quote($s, '/') . '[\'"]\s*\)/', $code, $s);
		}
	}

	public function testBadgeClassesAreConstantStrings(): void {
		$code = self::code();
		// either classList.remove/add with constants or setAttribute('class', '<constant>')
		$this->assertMatchesRegularExpression('/classList\s*\.\s*(remove|add)\(|setAttribute\(\s*[\'"]class[\'"]\s*,\s*[\'"][^\'"]*pds-badge[^\'"]*[\'"]\s*\)/', $code);
		$this->assertDoesNotMatchRegularExpression('/\.className\s*=\s*[^\'"\s]/', $code, 'no computed class names');
		$this->assertDoesNotMatchRegularExpression('/setAttribute\(\s*[\'"]class[\'"]\s*,\s*[^\'"\s]/', $code, 'no computed class names');
	}

	public function testHelpToggleChangesHiddenAndAriaExpanded(): void {
		$code = self::code();
		$this->assertMatchesRegularExpression('/\.hidden\b|toggleAttribute\(\s*[\'"]hidden|(set|remove)Attribute\(\s*[\'"]hidden/', $code, 'toggles the hidden state of #pds-token-help');
		$this->assertMatchesRegularExpression('/setAttribute\(\s*[\'"]aria-expanded[\'"]\s*,/', $code);
		$this->assertMatchesRegularExpression('/[\'"]true[\'"]/', $code);
		$this->assertMatchesRegularExpression('/[\'"]false[\'"]/', $code);
		$this->assertMatchesRegularExpression('/getElementById\(\s*[\'"]pds-help-toggle[\'"]\s*\)/', $code);
		$this->assertMatchesRegularExpression('/getElementById\(\s*[\'"]pds-token-help[\'"]\s*\)/', $code);
		$this->assertMatchesRegularExpression('/getElementById\(\s*[\'"]pds-token-reveal[\'"]\s*\)/', $code);
	}

	public function testEscapeClosesAndFocusesTheToggle(): void {
		$code = self::code();
		$this->assertMatchesRegularExpression('/addEventListener\(\s*[\'"]keydown[\'"]/', $code);
		$this->assertMatchesRegularExpression('/[\'"]Escape[\'"]/', $code);
		$this->assertMatchesRegularExpression('/\.focus\(\s*\)/', $code, 'focus returns to the toggle');
	}

	public function testRevealSwitchesTypeAndLabels(): void {
		$code = self::code();
		$this->assertMatchesRegularExpression('/\.type\s*=|setAttribute\(\s*[\'"]type[\'"]/', $code);
		$this->assertMatchesRegularExpression('/setAttribute\(\s*[\'"]aria-pressed[\'"]\s*,/', $code);
		$this->assertMatchesRegularExpression('/setAttribute\(\s*[\'"]aria-label[\'"]\s*,/', $code, 'aria-label follows the state');
		$this->assertMatchesRegularExpression('/setAttribute\(\s*[\'"]title[\'"]\s*,|\.title\s*=/', $code, 'title follows the state');
	}

	/** @return list<string> names of functions whose first 400 characters mention 'password' */
	private static function resetHelpers(string $code): array {
		$names = [];
		if (preg_match_all('/(?:function\s+([A-Za-z_$][A-Za-z0-9_$]*)\s*\([^)]*\)|(?:const|let|var)\s+([A-Za-z_$][A-Za-z0-9_$]*)\s*=\s*(?:function\s*\([^)]*\)|\([^)]*\)\s*=>|[A-Za-z_$][A-Za-z0-9_$]*\s*=>))\s*\{/', $code, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
			foreach ($m as $x) {
				$name = ($x[1][0] ?? '') !== '' ? $x[1][0] : ($x[2][0] ?? '');
				if ($name !== '' && preg_match("/['\"]password['\"]/", substr($code, $x[0][1], 400))) {
					$names[] = $name;
				}
			}
		}
		return $names;
	}

	private function assertResets(string $region, array $helpers, string $what): void {
		$direct = preg_match("/['\"]password['\"]/", $region) === 1;
		$viaHelper = false;
		foreach ($helpers as $h) {
			$viaHelper = $viaHelper || preg_match('/\b' . preg_quote($h, '/') . '\s*\(/', $region) === 1;
		}
		$this->assertTrue($direct || $viaHelper, $what . ': the token input must be reset to type "password" (directly or through a helper) here');
	}

	public function testTokenFieldIsResetToPasswordOnSubmitAndAfterDelete(): void {
		$code = self::code();
		$this->assertMatchesRegularExpression('/\.value\s*=\s*(\'\'|"")/', $code, 'the token field is still cleared on submit');
		$helpers = self::resetHelpers($code);
		$this->assertSame(1, preg_match("/addEventListener\\(\\s*['\"]submit['\"]([\\s\\S]*?)withConfirmation\\(/", $code, $sub), 'submit handler calls withConfirmation');
		$this->assertMatchesRegularExpression('/\.value\s*=\s*(\'\'|"")/', $sub[1], 'value is cleared before the request');
		$this->assertResets($sub[1], $helpers, 'on submit, right where input.value = \'\' happens');
		$pos = strpos($code, "call('DELETE')");
		$this->assertNotFalse($pos, "the delete handler calls call('DELETE')");
		$this->assertResets(substr($code, (int)$pos, 900), $helpers, 'after a successful delete');
	}

	public function testItOnlyTalksToTheTokenAndPreferencesRoutes(): void {
		$code = self::code();
		preg_match_all('/OC\.generateUrl\(\s*([\'"`])([^\'"`]*)\1/', $code, $m);
		$this->assertNotEmpty($m[2], 'generateUrl is used');
		foreach ($m[2] as $path) {
			$this->assertContains($path, ['/apps/paperless_direct_search/personal/token', '/apps/paperless_direct_search/personal/preferences']);
		}
		$sites = preg_match_all('/\bfetch\s*\(/', $code);
		$this->assertGreaterThanOrEqual(1, $sites);
		$this->assertLessThanOrEqual(2, $sites, 'at most one fetch() call site per route (0.3.0 adds the preferences route)');
		$this->assertDoesNotMatchRegularExpression('/\bfetch\s*\(\s*[\'"`]/', $code, 'fetch is never fed a literal URL');
		$this->assertMatchesRegularExpression('/[\'"]POST[\'"]/', $code);
		$this->assertMatchesRegularExpression('/[\'"]DELETE[\'"]/', $code);
	}

	public function testStillNoForbiddenConstructsAndNoMarkupInjection(): void {
		$code = self::code();
		foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'eval(', 'new Function', 'document.write', 'DOMParser', 'XMLHttpRequest', 'sendBeacon', 'localStorage', 'sessionStorage', 'document.cookie', 'window.open', 'console.', 'debugger', 'javascript:'] as $needle) {
			$this->assertStringNotContainsString($needle, $code, 'js/personal.js must not contain ' . $needle);
		}
		$this->assertDoesNotMatchRegularExpression('/\.\s*on[a-z]+\s*=/', $code, 'no on* property handlers');
		$this->assertDoesNotMatchRegularExpression('/setAttribute\(\s*[\'"]on/i', $code);
	}

	public function testIifeAndStrictModeRemain(): void {
		$raw = self::raw();
		$this->assertStringStartsWith("// SPDX-FileCopyrightText: 2026 s20hubby\n// SPDX-License-Identifier: AGPL-3.0-or-later\n", $raw);
		$this->assertStringContainsString("(function () {\n\t'use strict';", $raw);
		$this->assertMatchesRegularExpression('/\}\)\(\);\s*\z/', $raw);
	}

	public function testMissingHelpOrRevealElementsAreSkippedSilently(): void {
		$code = self::code();
		foreach (['pds-help-toggle', 'pds-token-help', 'pds-token-reveal'] as $id) {
			$this->assertSame(1, preg_match('/(?:const|let|var)\s+([A-Za-z_$][A-Za-z0-9_$]*)\s*=\s*document\.getElementById\(\s*[\'"]' . preg_quote($id, '/') . '[\'"]\s*\)/', $code, $m), '#' . $id . ' is looked up into a variable');
			$this->assertMatchesRegularExpression('/\bif\s*\([^)]*\b' . preg_quote($m[1], '/') . '\b/', $code, 'a guard on ' . $m[1] . ' (#' . $id . ' may be missing)');
			// the mandatory-elements guard of 0.2.0 must not be widened by the optional ones
			$this->assertDoesNotMatchRegularExpression('/\bif\s*\(\s*!form\b[^)]*\b' . preg_quote($m[1], '/') . '\b[^)]*\)\s*\{\s*return/', $code, '#' . $id . ' must not be part of the early-return guard');
		}
		$this->assertMatchesRegularExpression('/if\s*\(\s*!form\s*\|\|/', $code, 'the original guard for the required elements stays');
	}
}
