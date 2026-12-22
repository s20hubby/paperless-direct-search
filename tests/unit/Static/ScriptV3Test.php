<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 0.3.0: the script parts of A32-A35, as static scans (there is no JavaScript engine in this suite). */
final class ScriptV3Test extends TestCase {
	private const ENABLE = '/\.disabled\s*=\s*(?:false|!1)\b|removeAttribute\(\s*[\'"]disabled[\'"]\s*\)|toggleAttribute\(\s*[\'"]disabled[\'"]\s*,\s*false\s*\)/';
	private const PREFS = '/apps/paperless_direct_search/personal/preferences';

	private static function code(string $rel): string {
		$p = PDS_APP_ROOT . '/' . $rel;
		if (!is_file($p)) {
			self::fail('missing file: ' . $rel);
		}
		$js = str_replace("\r\n", "\n", (string)file_get_contents($p));
		$js = (string)preg_replace('#/\*.*?\*/#s', '', $js);
		return (string)preg_replace('#(?<![:"\'\\\\])//[^\n]*#', '', $js);
	}

	/** Text between the bracket at $open and its partner (brackets inside strings are not expected here). */
	private static function balanced(string $s, int $open, string $l, string $r): int {
		$depth = 0;
		for ($i = $open, $n = strlen($s); $i < $n; $i++) {
			if ($s[$i] === $l) {
				$depth++;
			} elseif ($s[$i] === $r && --$depth === 0) {
				return $i;
			}
		}
		self::fail('unbalanced ' . $l . $r);
	}

	private static function initBody(string $code): string {
		self::assertSame(1, preg_match('/function\s+init\s*\([^)]*\)\s*\{/', $code, $m, PREG_OFFSET_CAPTURE), 'function init() (A32: enabling is its last step)');
		$open = $m[0][1] + strlen($m[0][0]) - 1;
		return substr($code, $open + 1, self::balanced($code, $open, '{', '}') - $open - 1);
	}

	/** Replaces every addEventListener(...) call, including its handler, by a marker. */
	private static function markListeners(string $body): string {
		while (($pos = strpos($body, 'addEventListener(')) !== false) {
			$open = $pos + strlen('addEventListener');
			$end = self::balanced($body, $open, '(', ')');
			preg_match('/^\(\s*[\'"]([a-z]+)[\'"]/', substr($body, $open, 40), $m);
			$body = substr($body, 0, $pos) . '@@LISTEN:' . ($m[1] ?? '?') . '@@' . substr($body, $end + 1);
		}
		return $body;
	}

	public static function scripts(): array {
		return [['js/admin.js'], ['js/personal.js']];
	}

	#[DataProvider('scripts')]
	public function testControlsAreEnabledOnlyAsTheLastStepOfInit(string $rel): void {
		$code = self::code($rel);
		$body = self::markListeners(self::initBody($code));
		$submit = strpos($body, '@@LISTEN:submit@@');
		$this->assertNotFalse($submit, 'init() registers the submit listener');

		// enabling: a direct statement, or a call to a helper that contains one
		$positions = [];
		preg_match_all(self::ENABLE, $body, $m, PREG_OFFSET_CAPTURE);
		foreach ($m[0] as [, $off]) {
			$positions[] = $off;
		}
		if (preg_match_all('/function\s+([A-Za-z_$][\w$]*)\s*\([^)]*\)\s*\{/', $code, $fn, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
			foreach ($fn as $f) {
				$open = $f[0][1] + strlen($f[0][0]) - 1;
				if ($f[1][0] !== 'init' && preg_match(self::ENABLE, substr($code, $open, self::balanced($code, $open, '{', '}') - $open)) === 1) {
					preg_match_all('/(?<!function )\b' . preg_quote($f[1][0], '/') . '\s*\(/', $body, $calls, PREG_OFFSET_CAPTURE);
					foreach ($calls[0] as [, $off]) {
						$positions[] = $off;
					}
				}
			}
		}
		$this->assertNotSame([], $positions, $rel . ' enables the controls the template renders disabled');
		$this->assertGreaterThan(strrpos($body, '@@LISTEN:'), min($positions), $rel . ': nothing before all handlers are attached');
		$this->assertGreaterThan($submit, min($positions));

		// nothing outside init() and its helpers enables anything either
		$rest = $code;
		while (preg_match('/function\s+[A-Za-z_$][\w$]*\s*\([^)]*\)\s*\{/', $rest, $f, PREG_OFFSET_CAPTURE) === 1) {
			$open = $f[0][1] + strlen($f[0][0]) - 1;
			$rest = substr($rest, 0, $f[0][1]) . substr($rest, self::balanced($rest, $open, '{', '}') + 1);
		}
		$this->assertDoesNotMatchRegularExpression(self::ENABLE, $rest, $rel);
	}

	/** Body of the braces that follow the first match of $pattern. */
	private static function block(string $code, string $pattern, string $what): string {
		self::assertSame(1, preg_match($pattern, $code, $m, PREG_OFFSET_CAPTURE), $what);
		$open = $m[0][1] + strlen($m[0][0]) - 1;
		return substr($code, $open + 1, self::balanced($code, $open, '{', '}') - $open - 1);
	}

	/** Name of the variable that holds the element with this id. */
	private static function variableOf(string $code, string $id): string {
		self::assertSame(1, preg_match('/(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*document\.getElementById\(\s*\'' . $id . '\'\s*\)/', $code, $m), '#' . $id . ' is looked up into a variable');
		return preg_quote($m[1], '/');
	}

	#[DataProvider('scripts')]
	public function testEverySubmitHandlerPreventsTheNativeSubmitFirst(string $rel): void {
		$code = self::code($rel);
		$n = preg_match_all('/addEventListener\(\s*\'submit\'\s*,/', $code);
		$this->assertGreaterThan(0, $n);
		$this->assertSame($n, preg_match_all('/addEventListener\(\s*\'submit\'\s*,\s*(?:async\s*)?\(\s*([A-Za-z_$][\w$]*)\s*\)\s*=>\s*\{\s*\1\.preventDefault\(\)\s*;/', $code), 'preventDefault() is the first statement');
	}

	public function testChangingTheInternalUrlWithdrawsTheHttpConfirmation(): void {
		$code = self::code('js/admin.js');
		$url = self::variableOf($code, 'pds-internal-url');
		$box = self::variableOf($code, 'pds-allow-http');
		$handler = self::block($code, '/\b' . $url . '\.addEventListener\(\s*\'input\'\s*,\s*\(\s*\)\s*=>\s*\{/', 'an input listener on the internal URL');
		$this->assertMatchesRegularExpression('/\b' . $box . '\.checked\s*=\s*false\s*;/', $handler);
	}

	public function testTheTargetIsTakenFromTheForm(): void {
		$code = self::code('js/personal.js');
		$form = self::variableOf($code, 'pds-personal-form');
		$submit = self::block($code, '/addEventListener\(\s*\'submit\'\s*,\s*\(\s*event\s*\)\s*=>\s*\{/', 'the submit handler');
		$this->assertMatchesRegularExpression('/\bconst\s+target\s*=\s*' . $form . '\.dataset\.target\s*\|\|\s*\'\'\s*;/', $submit);
		$this->assertSame(1, preg_match_all('/\btarget\s*=(?!=)/', $code), 'target is assigned nowhere else');
		$this->assertMatchesRegularExpression('/call\(\s*\'POST\'\s*,\s*\{\s*token\s*,\s*target\s*\}\s*\)/', $submit);
	}

	public function testTheSwitchSendsItsStateAndBothFailureBranchesRestoreIt(): void {
		$code = self::code('js/personal.js');
		$box = self::variableOf($code, 'pds-auto-search');
		$change = self::block($code, '/\b' . $box . '\.addEventListener\(\s*\'change\'\s*,\s*async\s*\(\s*\)\s*=>\s*\{/', 'the change handler');
		$this->assertMatchesRegularExpression('/\bconst\s+wanted\s*=\s*' . $box . '\.checked\s*;/', $change);
		$this->assertMatchesRegularExpression('/\{\s*autoSearch\s*:\s*wanted\s*\}/', $change, 'the box\'s state is sent');
		$restore = '/\b' . $box . '\.checked\s*=\s*!\s*wanted\s*;/';
		$failed = self::block($change, '/if\s*\(\s*result\.ok\s*\)\s*\{[^{}]*\}\s*else\s*\{/', 'the branch for an error response');
		$this->assertMatchesRegularExpression($restore, $failed);
		$thrown = self::block($change, '/\bcatch\s*\(\s*e\s*\)\s*\{/', 'the branch for a failed request');
		$this->assertMatchesRegularExpression($restore, $thrown);
	}

	public static function enabledIds(): array {
		return [
			['js/admin.js', 'pds-admin-save'], ['js/personal.js', 'pds-token'], ['js/personal.js', 'pds-token-reveal'],
			['js/personal.js', 'pds-token-save'], ['js/personal.js', 'pds-delete'], ['js/personal.js', 'pds-auto-search'],
		];
	}

	#[DataProvider('enabledIds')]
	public function testEveryDisabledControlIsLookedUp(string $rel, string $id): void {
		$this->assertMatchesRegularExpression('/[\'"]#?' . preg_quote($id, '/') . '[\'"]/', self::code($rel), $rel . ' refers to #' . $id);
	}

	// ----------------------------------------------------------- admin.js

	public function testAdminPayloadCarriesAllowHttp(): void {
		$code = self::code('js/admin.js');
		$this->assertMatchesRegularExpression('/allowHttp\s*:[^,\n}]*\.checked|allowHttp\s*[,}]/', $code);
		$this->assertMatchesRegularExpression('/[\'"]pds-allow-http[\'"]/', $code);
	}

	public function testAdminShowsTheHttpConfirmationMessage(): void {
		$code = self::code('js/admin.js');
		$this->assertMatchesRegularExpression('/[\'"]http_not_confirmed[\'"]/', $code);
		$this->assertStringContainsString("t('paperless_direct_search', 'Please confirm the unencrypted connection (HTTP) or use an HTTPS address.')", $code);
		$this->assertStringContainsString("'Invalid settings.'", $code, 'other failures keep their message');
		$this->assertMatchesRegularExpression('/try\s*\{[^{}]*\.json\(\)|\.json\(\)\s*\.catch\(/', $code, 'an unparsable body is treated as {}');
	}

	// ----------------------------------------------------------- personal.js

	public function testTheTokenIsSentWithTheTargetReadAtSubmitTime(): void {
		$code = self::code('js/personal.js');
		$this->assertMatchesRegularExpression('/\bdataset\.target\s*\|\|\s*(\'\'|"")/', $code, "form.dataset.target || ''");
		$this->assertMatchesRegularExpression('/\{\s*token\s*,\s*target\b|\btarget\s*:/', $code, 'body { token, target }');
		$submit = strpos($code, "addEventListener('submit'");
		$this->assertNotFalse($submit);
		$this->assertGreaterThan($submit, strpos($code, 'dataset.target'), 'read when the form is submitted, not at load');
	}

	public function testTheAddressChangedMessage(): void {
		$code = self::code('js/personal.js');
		$this->assertMatchesRegularExpression('/\baddress_changed\b/', $code);
		$this->assertStringContainsString("t('paperless_direct_search', 'The server address has changed. Reload the page and check it before you enter your token.')", $code);
	}

	public function testTheSearchSwitchIsSaved(): void {
		$code = self::code('js/personal.js');
		$this->assertStringContainsString(self::PREFS, $code);
		$this->assertMatchesRegularExpression('/addEventListener\(\s*[\'"]change[\'"]/', $code);
		$this->assertMatchesRegularExpression('/\bautoSearch\s*:/', $code, 'body { autoSearch: <checked> }');
		$this->assertMatchesRegularExpression('/\.checked\b/', $code);
		$this->assertMatchesRegularExpression('/\.disabled\s*=\s*(true|!0)|setAttribute\(\s*[\'"]disabled|toggleAttribute\(\s*[\'"]disabled[\'"]\s*,\s*true/', $code, 'disabled while saving');
		$this->assertMatchesRegularExpression('/\.checked\s*=/', $code, 'restored on failure');
		$this->assertMatchesRegularExpression('/[\'"]pds-search-status[\'"]/', $code);
	}

	public function testTheSearchSwitchIsOptional(): void {
		$code = self::code('js/personal.js');
		$this->assertDoesNotMatchRegularExpression('/\bif\s*\(\s*!form\b[^)]*(autoSearch|searchStatus|prefs?)[^)]*\)\s*\{?\s*return/i', $code, 'the switch is not part of the guard of the required elements');
		foreach (['pds-auto-search', 'pds-search-status'] as $id) {
			$this->assertSame(1, preg_match('/(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*document\.(?:getElementById\(\s*[\'"]|querySelector\(\s*[\'"]#)' . $id . '[\'"]\s*\)/', $code, $m), '#' . $id . ' is looked up into a variable');
			$this->assertMatchesRegularExpression('/\bif\s*\([^{;]*\b' . preg_quote($m[1], '/') . '\b/', $code, 'a guard on #' . $id);
		}
	}

	public function testOnlyTheTokenAndPreferencesRoutesAreCalled(): void {
		$code = self::code('js/personal.js');
		foreach (['/apps/paperless_direct_search/personal/token', self::PREFS] as $path) {
			$this->assertStringContainsString($path, $code);
		}
		preg_match_all('#/apps/[A-Za-z0-9_/.-]+#', $code, $m);
		$this->assertSame([], array_values(array_diff($m[0], ['/apps/paperless_direct_search/personal/token', self::PREFS])));
	}
}
