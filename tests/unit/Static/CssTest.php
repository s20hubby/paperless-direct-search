<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use OCA\PaperlessDirectSearch\Tests\Support\TemplateRenderer as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 0.2.1 A21 / A26: css/settings.css. */
final class CssTest extends TestCase {
	private const REL = 'css/settings.css';

	private static function raw(): string {
		$p = PDS_APP_ROOT . '/' . self::REL;
		if (!is_file($p)) {
			self::fail('missing file: ' . self::REL . ' (A21)');
		}
		return str_replace("\r\n", "\n", (string)file_get_contents($p)); // the repo mixes CRLF and LF files
	}

	private static function stripComments(string $css): string {
		return (string)preg_replace('#/\*.*?\*/#s', '', $css);
	}

	/**
	 * Flat list of style rules (rules inside @media/@supports are included, other at-rules are reported).
	 *
	 * @return array{rules: list<array{selectors: list<string>, decls: array<string, string>, nested: bool}>, atRules: list<string>, balanced: bool}
	 */
	private static function parse(): array {
		$css = self::stripComments(self::raw());
		$rules = [];
		$at = [];
		$balanced = true;
		$walk = function (string $s, bool $nested = false) use (&$walk, &$rules, &$at, &$balanced): void {
			$i = 0;
			$n = strlen($s);
			while ($i < $n) {
				$open = strpos($s, '{', $i);
				if ($open === false) {
					if (trim(substr($s, $i)) !== '') {
						$balanced = false;
					}
					return;
				}
				$prelude = trim(substr($s, $i, $open - $i));
				$depth = 1;
				$j = $open + 1;
				while ($j < $n && $depth > 0) {
					if ($s[$j] === '{') {
						$depth++;
					} elseif ($s[$j] === '}') {
						$depth--;
					}
					$j++;
				}
				if ($depth !== 0) {
					$balanced = false;
					return;
				}
				$body = substr($s, $open + 1, $j - $open - 2);
				if (str_starts_with($prelude, '@')) {
					$at[] = $prelude;
					if (preg_match('/^@(media|supports)\b/i', $prelude)) {
						$walk($body, true);
					}
				} else {
					$decls = [];
					foreach (explode(';', $body) as $d) {
						if (trim($d) === '' || !str_contains($d, ':')) {
							continue;
						}
						[$prop, $val] = explode(':', $d, 2);
						$decls[strtolower(trim($prop))] = trim($val);
					}
					$rules[] = ['selectors' => self::splitSelectors($prelude), 'decls' => $decls, 'nested' => $nested];
				}
				$i = $j;
			}
		};
		$walk($css);
		return ['rules' => $rules, 'atRules' => $at, 'balanced' => $balanced];
	}

	/** @return list<string> */
	private static function splitSelectors(string $prelude): array {
		$out = [];
		$depth = 0;
		$cur = '';
		foreach (str_split($prelude) as $c) {
			if ($c === '(' || $c === '[') {
				$depth++;
			} elseif ($c === ')' || $c === ']') {
				$depth--;
			}
			if ($c === ',' && $depth === 0) {
				$out[] = trim((string)preg_replace('/\s+/', ' ', $cur));
				$cur = '';
				continue;
			}
			$cur .= $c;
		}
		$out[] = trim((string)preg_replace('/\s+/', ' ', $cur));
		return $out;
	}

	/** Declarations of every rule whose selector list contains $selector (exact, whitespace-normalised), merged in order. */
	private static function decls(string $selector): array {
		$out = [];
		foreach (self::parse()['rules'] as $r) {
			if (!$r['nested'] && in_array($selector, $r['selectors'], true)) {
				$out = array_merge($out, $r['decls']);
			}
		}
		return $out;
	}

	/** Declarations of rules where some selector contains all $parts. */
	private static function declsContaining(string ...$parts): array {
		$out = [];
		foreach (self::parse()['rules'] as $r) {
			if ($r['nested']) {
				continue; // media queries refine, the base look is what the spec binds
			}
			foreach ($r['selectors'] as $s) {
				$ok = true;
				foreach ($parts as $p) {
					$ok = $ok && str_contains($s, $p);
				}
				if ($ok) {
					$out = array_merge($out, $r['decls']);
					break;
				}
			}
		}
		return $out;
	}

	/** @param string $prop one property, or alternatives separated by "|" (shorthand or longhand are both fine) */
	private function assertDecl(array $decls, string $prop, string $valueRegex, string $what): void {
		$found = null;
		foreach (explode('|', $prop) as $candidate) {
			if (isset($decls[$candidate])) {
				$found = $candidate;
				break;
			}
		}
		$this->assertNotNull($found, $what . ': missing property ' . $prop);
		$this->assertMatchesRegularExpression($valueRegex, $decls[$found], $what . ': ' . $found . ' = ' . $decls[$found]);
	}

	/** First number (px) of a value, with var(..., fallback) resolved to its fallback. */
	private static function px(string $value): ?float {
		if (preg_match('/var\([^,]+,\s*(-?[\d.]+)px/', $value, $m)) {
			return (float)$m[1];
		}
		if (preg_match('/(-?[\d.]+)px/', $value, $m)) {
			return (float)$m[1];
		}
		return null;
	}

	private function assertPx(array $decls, string $prop, float $expected, string $what, float $tol = 2.0): void {
		// Longhand may be given through the shorthand (e.g. margin: 0 0 20px).
		if (!array_key_exists($prop, $decls) && preg_match('/^(margin|padding)-(top|right|bottom|left)$/', $prop, $m) && isset($decls[$m[1]])) {
			$parts = preg_split('/\s+/', trim($decls[$m[1]]));
			$n = count($parts);
			$idx = ['top' => 0, 'right' => 1, 'bottom' => 2, 'left' => 3][$m[2]];
			$map = [1 => [0, 0, 0, 0], 2 => [0, 1, 0, 1], 3 => [0, 1, 2, 1], 4 => [0, 1, 2, 3]][$n] ?? null;
			if ($map !== null) {
				$decls[$prop] = $parts[$map[$idx]];
			}
		}
		$this->assertArrayHasKey($prop, $decls, $what . ': missing ' . $prop);
		$px = self::px($decls[$prop]);
		$this->assertNotNull($px, $what . ': ' . $prop . ' has no px value: ' . $decls[$prop]);
		$this->assertEqualsWithDelta($expected, $px, $tol, $what . ': ' . $prop . ' = ' . $decls[$prop]);
	}

	// ------------------------------------------------------------- file level

	public function testFileHeaderIsSpdx(): void {
		$raw = self::raw();
		$lines = explode("\n", $raw);
		$this->assertSame('/* SPDX-FileCopyrightText: 2026 s20hubby */', rtrim($lines[0]), 'first line');
		$this->assertSame('/* SPDX-License-Identifier: AGPL-3.0-or-later */', rtrim($lines[1]), 'second line');
	}

	public function testFileIsUtf8WithoutBom(): void {
		$raw = self::raw();
		$this->assertNotSame('', $raw);
		$this->assertStringStartsNotWith("\xEF\xBB\xBF", $raw);
		$this->assertTrue(mb_check_encoding($raw, 'UTF-8'));
		$this->assertStringNotContainsString("\0", $raw);
		$this->assertStringEndsWith("\n", $raw);
	}

	public function testRulesParseAndAreBalanced(): void {
		$p = self::parse();
		$this->assertTrue($p['balanced'], 'braces are balanced and there is no trailing junk');
		$this->assertGreaterThanOrEqual(25, count($p['rules']), 'a stylesheet for both pages has at least 25 rules');
		foreach ($p['rules'] as $r) {
			$this->assertNotSame([], $r['decls'], 'rule without declarations: ' . implode(', ', $r['selectors']));
		}
	}

	public static function forbidden(): array {
		return array_map(static fn (string $t) => [$t], ['url(', '@import', 'expression(', 'behavior', 'javascript:', 'http:', 'https:', '@font-face', '!important', ':root']);
	}

	#[DataProvider('forbidden')]
	public function testForbiddenTokensAreAbsent(string $token): void {
		$this->assertStringNotContainsStringIgnoringCase($token, self::raw(), 'css/settings.css must not contain "' . $token . '"');
	}

	public function testNoOtherAtRulesThanMediaAndSupports(): void {
		foreach (self::parse()['atRules'] as $a) {
			$this->assertMatchesRegularExpression('/^@(media|supports)\b/i', $a, 'at-rule not allowed: ' . $a);
		}
		$this->assertDoesNotMatchRegularExpression('/@(import|font-face|charset|namespace|keyframes|property)\b/i', self::raw());
	}

	// -------------------------------------------------------------- selectors

	public function testEverySelectorIsScopedUnderPdsSettings(): void {
		$seen = 0;
		foreach (self::parse()['rules'] as $r) {
			foreach ($r['selectors'] as $s) {
				$seen++;
				$this->assertMatchesRegularExpression('/^\.pds-settings(?![A-Za-z0-9_-])/', $s, 'selector "' . $s . '" must start with .pds-settings');
				$this->assertDoesNotMatchRegularExpression('/(^|[\s>+~,(])(body|html|:root|\*)(?![A-Za-z0-9_-])/i', $s, 'no global selector inside "' . $s . '"');
				$this->assertStringNotContainsString('#', $s, 'no id selectors: ' . $s);
			}
		}
		$this->assertGreaterThanOrEqual(25, $seen);
	}

	public function testHiddenVisuallyIsNotDefinedHere(): void {
		$this->assertStringNotContainsString('hidden-visually', self::raw(), 'Nextcloud core provides .hidden-visually');
	}

	public function testOnlyNextcloudVariablesWithLiteralFallbacks(): void {
		$css = self::stripComments(self::raw());
		$total = preg_match_all('/var\(/', $css);
		$this->assertGreaterThanOrEqual(15, $total, 'the stylesheet is built on Nextcloud variables');
		$good = preg_match_all('/var\(\s*(--[a-z0-9-]+)\s*,\s*[^)\s][^)]*\)/', $css, $m);
		$this->assertSame($total, $good, 'every var() needs a literal fallback');
		foreach (array_unique($m[1]) as $name) {
			$this->assertMatchesRegularExpression('/^--(color-[a-z-]+|border-radius(-[a-z]+)?|default-[a-z-]+|font-[a-z-]+|border-width-input(-focused)?|[a-z]+-[a-z-]+)$/', $name, $name);
		}
		$this->assertDoesNotMatchRegularExpression('/var\([^)]*var\(/', $css, 'no nested var() fallbacks, keep literals');
	}

	public function testEveryClassTheTemplatesUseIsStyled(): void {
		$styled = [];
		foreach (self::parse()['rules'] as $r) {
			foreach ($r['selectors'] as $s) {
				preg_match_all('/\.(pds-[a-z0-9-]+)/', $s, $m);
				foreach ($m[1] as $c) {
					$styled[$c] = true;
				}
			}
		}
		$used = [];
		foreach (['templates/personal.php', 'templates/admin.php'] as $rel) {
			$src = (string)file_get_contents(PDS_APP_ROOT . '/' . $rel);
			preg_match_all('/class="([^"]*)"/', $src, $m);
			foreach ($m[1] as $attr) {
				foreach (preg_split('/\s+/', $attr) ?: [] as $c) {
					if (str_starts_with($c, 'pds-') && !str_contains($c, '<')) {
						$used[$c] = true;
					}
				}
			}
		}
		foreach (['pds-settings', 'pds-group', 'pds-field', 'pds-label-row', 'pds-input', 'pds-textarea', 'pds-help', 'pds-secret', 'pds-iconbtn', 'pds-info', 'pds-badge', 'pds-actions', 'pds-status', 'pds-danger', 'pds-notice', 'pds-optional'] as $c) {
			$this->assertArrayHasKey($c, $used, 'the templates should use .' . $c);
		}
		foreach (array_keys($used) as $c) {
			$this->assertArrayHasKey($c, $styled, 'class .' . $c . ' is used in a template but not styled in css/settings.css');
		}
		// the badge modifiers are built in the template from a branch, so check them against the render
		foreach (['pds-badge--ok', 'pds-badge--none', 'pds-badge--warn'] as $c) {
			$this->assertArrayHasKey($c, $styled, '.' . $c);
		}
	}

	public function testEveryClassOfA21IsDefined(): void {
		$selectors = [];
		foreach (self::parse()['rules'] as $r) {
			foreach ($r['selectors'] as $s) {
				$selectors[] = $s;
			}
		}
		$all = implode("\n", $selectors);
		foreach (['.pds-group', '.pds-group legend', '.pds-field', '.pds-label-row', '.pds-label-row label', '.pds-input', '.pds-textarea', '.pds-help', '.pds-secret', '.pds-iconbtn', '.pds-info', '.pds-info ol', '.pds-info p', '.pds-info[hidden]', '.pds-badge', '.pds-badge::before', '.pds-badge--ok', '.pds-badge--none', '.pds-badge--warn', '.pds-actions', '.pds-status', '.pds-danger', '.pds-notice', '.pds-optional', '.pds-check'] as $part) {
			$this->assertStringContainsString($part, $all, 'A21 requires a rule for ' . $part);
		}
		$this->assertStringContainsString(':focus', $all, 'focus styles');
		$this->assertStringContainsString(':focus-visible', $all, '.pds-iconbtn:focus-visible');
		$this->assertStringContainsString('[aria-expanded="true"]', str_replace("'", '"', $all));
		$this->assertStringContainsString('[aria-pressed="true"]', str_replace("'", '"', $all));
		$this->assertStringContainsString(':hover', $all);
	}

	// ---------------------------------------------------------------- the look

	public function testInputsAndTextareaAreBigAndFlexible(): void {
		foreach (['.pds-settings .pds-input', '.pds-settings .pds-textarea'] as $sel) {
			$d = self::decls($sel);
			$this->assertNotSame([], $d, 'a rule for ' . $sel);
			$this->assertDecl($d, 'box-sizing', '/^border-box$/', $sel);
			$this->assertDecl($d, 'width', '/^100%$/', $sel);
			$this->assertPx($d, 'max-width', 600, $sel);
			if ($sel === '.pds-settings .pds-input') {
				$this->assertDecl($d, 'min-height', '/default-clickable-area/', $sel . ' (34px via Nextcloud variable)');
			}
			$this->assertDecl($d, 'border|border-color', '/--color-border-dark/', $sel);
			$this->assertDecl($d, 'border|border-width', '/2px/', $sel);
			$this->assertDecl($d, 'border-radius', '/--border-radius-element/', $sel);
			$this->assertDecl($d, 'font', '/^inherit$/', $sel);
			$this->assertDecl($d, 'padding', '/6px\s+12px/', $sel);
		}
		$ta = self::decls('.pds-settings .pds-textarea');
		$this->assertPx($ta, 'min-height', 96, '.pds-textarea');
		$this->assertDecl($ta, 'resize', '/^vertical$/', '.pds-textarea');
		$this->assertDecl($ta, 'font-family', '/monospace/i', '.pds-textarea');
	}

	public function testInputFocusUsesThePrimaryColour(): void {
		$d = self::declsContaining('.pds-input', ':focus');
		$this->assertNotSame([], $d, 'a :focus rule for .pds-input');
		$this->assertDecl($d, 'border-color', '/--color-primary-element/', '.pds-input:focus');
	}

	public function testGroupFieldsetCard(): void {
		$d = self::decls('.pds-settings .pds-group');
		$this->assertDecl($d, 'border|border-color', '/--color-border(?![a-z-])/', '.pds-group');
		$this->assertDecl($d, 'border|border-width', '/1px/', '.pds-group');
		$this->assertDecl($d, 'border-radius', '/--border-radius-large/', '.pds-group');
		$this->assertDecl($d, 'padding', '/16px\s+20px\s+6px/', '.pds-group');
		$this->assertPx($d, 'margin-bottom', 20, '.pds-group');
		$this->assertPx($d, 'max-width', 640, '.pds-group');
		$l = self::decls('.pds-settings .pds-group legend');
		$this->assertDecl($l, 'font-weight', '/^(bold|[6-9]00)$/', '.pds-group legend');
		$this->assertPx($l, 'font-size', 16, '.pds-group legend');
		$this->assertDecl($l, 'padding', '/^0\s+6px$/', '.pds-group legend');
	}

	public function testFieldAndLabelRow(): void {
		$this->assertPx(self::decls('.pds-settings .pds-field'), 'margin-bottom', 18, '.pds-field');
		$d = self::decls('.pds-settings .pds-label-row');
		$this->assertDecl($d, 'display', '/^flex$/', '.pds-label-row');
		$this->assertDecl($d, 'align-items', '/^center$/', '.pds-label-row');
		$this->assertPx($d, 'gap', 6, '.pds-label-row');
		$this->assertPx($d, 'margin-bottom', 6, '.pds-label-row');
		$this->assertDecl(self::decls('.pds-settings .pds-label-row label'), 'font-weight', '/^(bold|[6-9]00)$/', '.pds-label-row label');
	}

	public function testHelpText(): void {
		$d = self::decls('.pds-settings .pds-help');
		$this->assertDecl($d, 'color', '/--color-text-maxcontrast/', '.pds-help');
		$this->assertPx($d, 'font-size', 13, '.pds-help');
		$this->assertDecl($d, 'margin', '/^6px\s+0\s+0$/', '.pds-help');
		$this->assertPx($d, 'max-width', 600, '.pds-help');
	}

	public function testSecretWrapperAndIconButton(): void {
		$s = self::decls('.pds-settings .pds-secret');
		$this->assertDecl($s, 'position', '/^relative$/', '.pds-secret');
		$this->assertPx($s, 'max-width', 600, '.pds-secret');
		$in = self::declsContaining('.pds-secret', '.pds-input');
		$this->assertPx($in, 'padding-right', 46, '.pds-secret .pds-input');
		$this->assertDecl($in, 'font-family', '/monospace/i', '.pds-secret .pds-input');
		$b = self::declsContaining('.pds-secret', '.pds-iconbtn');
		$this->assertDecl($b, 'position', '/^absolute$/', '.pds-secret .pds-iconbtn');
		$this->assertPx($b, 'right', 2, '.pds-secret .pds-iconbtn');
		$this->assertArrayHasKey('top', $b, 'vertically centred');

		$i = self::decls('.pds-settings .pds-iconbtn');
		$this->assertDecl($i, 'border|border-width', '/^(none|0)/', '.pds-iconbtn');
		$this->assertDecl($i, 'background|background-color', '/^transparent$/', '.pds-iconbtn');
		$this->assertDecl($i, 'border-radius', '/50%|999|--border-radius-pill|100%/', '.pds-iconbtn round');
		$this->assertPx($i, 'width', 34, '.pds-iconbtn');
		$this->assertPx($i, 'height', 34, '.pds-iconbtn');
		$this->assertDecl($i, 'display', '/^inline-flex$/', '.pds-iconbtn');
		$this->assertDecl($i, 'color', '/--color-text-maxcontrast/', '.pds-iconbtn');
		$hover = self::declsContaining('.pds-iconbtn', ':hover');
		$this->assertDecl($hover, 'background|background-color', '/--color-background-hover/', '.pds-iconbtn:hover');
		$this->assertDecl($hover, 'color', '/--color-main-text/', '.pds-iconbtn:hover');
		$focus = self::declsContaining('.pds-iconbtn', ':focus-visible');
		$this->assertDecl($focus, 'outline', '/2px.*--color-primary-element/', '.pds-iconbtn:focus-visible');
	}

	public function testInfoBox(): void {
		$d = self::decls('.pds-settings .pds-info');
		$this->assertDecl($d, 'background|background-color', '/--color-primary-element-light/', '.pds-info');
		$this->assertPx($d, 'border-radius', 8, '.pds-info');
		$this->assertDecl($d, 'padding', '/^12px\s+16px$/', '.pds-info');
		$this->assertDecl($d, 'margin', '/^0\s+0\s+12px$/', '.pds-info');
		$this->assertPx($d, 'max-width', 600, '.pds-info');
		$this->assertPx($d, 'font-size', 14, '.pds-info');
		$this->assertDecl($d, 'line-height', '/^1\.5$/', '.pds-info');
		$this->assertDecl(self::decls('.pds-settings .pds-info[hidden]'), 'display', '/^none$/', '.pds-info[hidden]');
		$this->assertPx(self::decls('.pds-settings .pds-info ol'), 'padding-left', 20, '.pds-info ol');
		$this->assertDecl(self::decls('.pds-settings .pds-info ol'), 'margin', '/^6px\s+0\s+8px$/', '.pds-info ol');
		$this->assertDecl(self::decls('.pds-settings .pds-info p'), 'margin', '/^0\s+0\s+6px$/', '.pds-info p');
	}

	/** A30: status colours as text use Nextcloud's readable *-text variants (the plain ones are surface colours). */
	public function testStatusTextUsesReadableTextVariants(): void {
		foreach (['.pds-settings .pds-badge--ok' => 'success', '.pds-settings .pds-badge--warn' => 'warning', '.pds-settings .pds-danger' => 'error'] as $sel => $c) {
			$this->assertDecl(self::decls($sel), 'color', '/^var\(--color-' . $c . '-text,\s*#[0-9a-f]{6}\)$/i', $sel);
		}
		foreach (['.pds-settings .pds-badge--ok', '.pds-settings .pds-badge--warn'] as $sel) {
			$this->assertDecl(self::decls($sel), 'background|background-color', '/--color-background-hover/', $sel . ' neutral background');
		}
	}

	public function testBadge(): void {
		$d = self::decls('.pds-settings .pds-badge');
		$this->assertDecl($d, 'display', '/^inline-flex$/', '.pds-badge');
		$this->assertPx($d, 'gap', 6, '.pds-badge');
		$this->assertDecl($d, 'padding', '/^3px\s+10px$/', '.pds-badge');
		$this->assertPx($d, 'font-size', 13, '.pds-badge');
		$this->assertDecl($d, 'font-weight', '/^(bold|[6-9]00)$/', '.pds-badge');
		$this->assertDecl($d, 'margin', '/^0\s+0\s+18px$/', '.pds-badge');
		$this->assertArrayHasKey('border-radius', $d, 'pill radius');
		$dot = self::declsContaining('.pds-badge', '::before');
		$this->assertDecl($dot, 'content', '/^(""|\'\')$/', '.pds-badge::before');
		$this->assertPx($dot, 'width', 8, '.pds-badge::before');
		$this->assertPx($dot, 'height', 8, '.pds-badge::before');
		$this->assertDecl($dot, 'background|background-color', '/currentColor/i', '.pds-badge::before dot in currentColor');
		$this->assertDecl(self::decls('.pds-settings .pds-badge--ok'), 'color', '/--color-success/', '.pds-badge--ok');
		$none = self::decls('.pds-settings .pds-badge--none');
		$this->assertDecl($none, 'color', '/--color-text-maxcontrast/', '.pds-badge--none');
		$this->assertDecl($none, 'background|background-color', '/--color-background-hover/', '.pds-badge--none');
		$this->assertDecl(self::decls('.pds-settings .pds-badge--warn'), 'color', '/--color-warning/', '.pds-badge--warn');
	}

	public function testActionsStatusDangerOptionalCheck(): void {
		$a = self::decls('.pds-settings .pds-actions');
		$this->assertDecl($a, 'display', '/^flex$/', '.pds-actions');
		$this->assertDecl($a, 'flex-wrap', '/^wrap$/', '.pds-actions');
		$this->assertDecl($a, 'align-items', '/^center$/', '.pds-actions');
		$this->assertPx($a, 'gap', 10, '.pds-actions');
		$this->assertPx($a, 'margin-bottom', 20, '.pds-actions');
		$this->assertPx(self::decls('.pds-settings .pds-status'), 'font-size', 14, '.pds-status');
		$this->assertDecl(self::decls('.pds-settings .pds-danger'), 'color', '/--color-error/', '.pds-danger');
		$o = self::decls('.pds-settings .pds-optional');
		$this->assertDecl($o, 'font-weight', '/^(normal|400)$/', '.pds-optional');
		$this->assertDecl($o, 'color', '/--color-text-maxcontrast/', '.pds-optional');
		$c = self::decls('.pds-settings .pds-check');
		$this->assertDecl($c, 'display', '/^flex$/', '.pds-check');
		$this->assertPx($c, 'gap', 10, '.pds-check');
		$this->assertDecl($c, 'align-items', '/^flex-start$/', '.pds-check');
		$this->assertPx($c, 'max-width', 600, '.pds-check');
	}

	/** 0.3.0 A33: a long target address wraps. */
	public function testTargetAddressWraps(): void {
		$this->assertDecl(self::decls('.pds-settings .pds-target'), 'overflow-wrap', '/^anywhere$/', '.pds-target');
	}

	public function testNotice(): void {
		$d = self::decls('.pds-settings .pds-notice');
		$this->assertDecl($d, 'display', '/^flex$/', '.pds-notice');
		$this->assertPx($d, 'gap', 10, '.pds-notice');
		$this->assertDecl($d, 'border-left|border-left-color', '/--color-warning(?![a-z-])/', '.pds-notice');
		$this->assertDecl($d, 'border-left|border-left-width', '/4px/', '.pds-notice');
		$this->assertDecl($d, 'background|background-color', '/--color-warning-light.*#fbf1dc/i', '.pds-notice (light warning with fallback)');
		$this->assertPx($d, 'border-radius', 8, '.pds-notice');
		$this->assertDecl($d, 'padding', '/^12px\s+16px$/', '.pds-notice');
		$this->assertPx($d, 'max-width', 640, '.pds-notice');
		$this->assertPx($d, 'font-size', 14, '.pds-notice');
	}

	public function testRenderedBadgeClassesAreAllDefined(): void {
		$styled = [];
		foreach (self::parse()['rules'] as $r) {
			foreach ($r['selectors'] as $s) {
				preg_match_all('/\.(pds-[a-z0-9-]+)/', $s, $m);
				foreach ($m[1] as $c) {
					$styled[$c] = true;
				}
			}
		}
		foreach ([['needsRenewal' => true, 'hasToken' => true], ['hasToken' => true], []] as $over) {
			$html = R::render('templates/personal.php', $over + ['allowed' => true, 'configured' => true, 'hasToken' => false, 'needsRenewal' => false, 'linkBase' => '', 'targetUrl' => 'https://paperless.example.org', 'insecureTransport' => true, 'autoSearch' => true]);
			preg_match_all('/class="([^"]*)"/', $html, $m);
			foreach ($m[1] as $attr) {
				foreach (preg_split('/\s+/', $attr) ?: [] as $c) {
					if (str_starts_with($c, 'pds-')) {
						$this->assertArrayHasKey($c, $styled, 'rendered class .' . $c . ' has no rule');
					}
				}
			}
		}
	}
}
