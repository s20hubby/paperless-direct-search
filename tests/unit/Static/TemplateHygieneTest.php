<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use OCA\PaperlessDirectSearch\Tests\Support\TemplateRenderer as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 0.2.1 A22/A23/A26: template source rules, SVG restrictions, the dead /profile link, removed strings. */
final class TemplateHygieneTest extends TestCase {
	private static function read(string $rel): string {
		$p = PDS_APP_ROOT . '/' . $rel;
		if (!is_file($p)) {
			self::fail('missing file: ' . $rel);
		}
		return (string)file_get_contents($p);
	}

	/** @return list<string> */
	private static function walk(string $dir): array {
		$base = PDS_APP_ROOT . '/' . $dir;
		if (!is_dir($base)) {
			return [];
		}
		$out = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $f) {
			/** @var \SplFileInfo $f */
			if ($f->isFile()) {
				$out[] = $dir . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1));
			}
		}
		sort($out);
		return $out;
	}

	public static function templates(): array {
		return [['templates/admin.php'], ['templates/personal.php']];
	}

	#[DataProvider('templates')]
	public function testNoSizeStylePrintUnescapedOrScript(string $rel): void {
		$src = self::read($rel);
		$this->assertDoesNotMatchRegularExpression('/\ssize\s*=/i', $src, $rel . ': no size= attributes (width comes from css/settings.css)');
		$this->assertDoesNotMatchRegularExpression('/\scols\s*=/i', $src, $rel . ': no cols= attribute either');
		$this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $src, $rel . ': no inline style attributes (CSP, A22)');
		$this->assertStringNotContainsString('print_unescaped', $src, $rel);
		$this->assertDoesNotMatchRegularExpression('/<script/i', $src, $rel . ': inline script is forbidden by the CSP');
		$this->assertDoesNotMatchRegularExpression('/<style/i', $src, $rel . ': no inline style element');
		$this->assertDoesNotMatchRegularExpression('/<link\b/i', $src, $rel);
		$this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $src, $rel);
	}

	#[DataProvider('templates')]
	public function testEveryDynamicValueGoesThroughP(string $rel): void {
		$src = self::read($rel);
		// every PHP island that outputs must do so via p(); the only other statements are control flow
		$this->assertDoesNotMatchRegularExpression('/<\?=/', $src, $rel);
		$this->assertDoesNotMatchRegularExpression('/\b(echo|print|printf|vprintf)\s*[\(\$\'"]/', $src, $rel);
		$this->assertDoesNotMatchRegularExpression('/\b(htmlspecialchars|htmlentities|json_encode)\s*\(/', $src, $rel . ': escaping is p()');
		// each $l->t( call sits inside p(
		preg_match_all('/\$l\s*->\s*t\(/', $src, $all, PREG_OFFSET_CAPTURE);
		$this->assertNotEmpty($all[0], $rel . ' translates something');
		foreach ($all[0] as [, $off]) {
			$this->assertMatchesRegularExpression('/\bp\(\s*$/', substr($src, max(0, $off - 8), 8), $rel . ': $l->t() at offset ' . $off . ' must be wrapped directly in p()');
		}
	}

	public function testAdminTemplateAttributesStayLiteral(): void {
		$src = self::read('templates/admin.php');
		foreach (['internalUrl', 'publicUrl', 'allowLocal', 'groups', 'insecureTransport', 'allowHttp', 'cacheMissing'] as $k) {
			$this->assertMatchesRegularExpression('/\$_\[\s*[\'"]' . $k . '[\'"]\s*\]/', $src, 'admin.php uses $_[\'' . $k . '\']');
		}
		$this->assertDoesNotMatchRegularExpression('/\$_\[\s*[\'"](?!internalUrl|publicUrl|allowLocal|groups|insecureTransport|allowHttp|cacheMissing)[a-zA-Z]+[\'"]\s*\]/', $src, 'no other parameters');
	}

	public function testPersonalTemplateUsesOnlyItsParameters(): void {
		$src = self::read('templates/personal.php');
		preg_match_all('/\$_\[\s*[\'"]([a-zA-Z]+)[\'"]\s*\]/', $src, $m);
		$used = array_values(array_unique($m[1]));
		sort($used);
		$this->assertSame(['allowed', 'autoSearch', 'configured', 'hasToken', 'insecureTransport', 'needsRenewal', 'targetUrl'], $used, 'A29: linkBase is passed but no longer printed');
		$this->assertDoesNotMatchRegularExpression('/\$token\b/', $src);
	}

	// ----------------------------------------------------------------- /profile

	public function testNoProfileLinkAnywhereInLibTemplatesJsCss(): void {
		$n = 0;
		foreach (['lib', 'templates', 'js', 'css'] as $dir) {
			foreach (self::walk($dir) as $rel) {
				$n++;
				$this->assertStringNotContainsString('/profile', self::read($rel), $rel . ': Paperless has no /profile route (0.2.0 bug); link to <linkBase>/ and describe the dialog');
			}
		}
		$this->assertGreaterThan(20, $n);
	}

	public function testPersonalTemplateHasNoLink(): void {
		$src = self::read('templates/personal.php');
		$this->assertStringNotContainsString('<a ', $src, 'A29: the help box links nowhere');
		$this->assertStringNotContainsString('href', $src);
	}

	public function testRemovedSourceStringsAreGoneEverywhere(): void {
		$removed = [
			'Where do I create a token?',
			'Internal Paperless URL (used by the server)',
			'Public Paperless URL (used for links, optional)',
			'Allowed groups, one per line (empty = all users)',
		];
		foreach (['lib', 'templates', 'js', 'l10n'] as $dir) {
			foreach (self::walk($dir) as $rel) {
				$s = self::read($rel);
				foreach ($removed as $r) {
					$this->assertStringNotContainsString($r, $s, $rel . ' still contains the removed string "' . $r . '"');
				}
			}
		}
	}

	// ---------------------------------------------------------------------- SVG

	/** @return list<string> the raw <svg>…</svg> blocks of the rendered personal page */
	private static function svgs(): array {
		$html = R::render('templates/personal.php', ['allowed' => true, 'configured' => true, 'hasToken' => false, 'needsRenewal' => false, 'linkBase' => 'https://paperless.example.org', 'targetUrl' => 'https://paperless.example.org', 'insecureTransport' => false, 'autoSearch' => true]);
		preg_match_all('#<svg\b.*?</svg>#is', $html, $m);
		return $m[0];
	}

	public function testPersonalPageHasExactlyTheInfoAndTheEyeIcon(): void {
		$svgs = self::svgs();
		$this->assertCount(2, $svgs, 'info circle (help toggle) and eye (reveal button)');
	}

	public function testSvgsAreStaticAndInert(): void {
		$this->assertNotEmpty(self::svgs(), 'the personal page must contain its two inline SVG icons');
		foreach (self::svgs() as $i => $svg) {
			$label = 'svg #' . ($i + 1);
			$this->assertDoesNotMatchRegularExpression('/\bhref\s*=|xlink|<use\b|<script|<style|<foreignObject|<image|<a\b|<img/i', $svg, $label . ': no href/xlink/use/script/style/foreignObject');
			$this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $svg, $label . ': no event handler attributes');
			$this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $svg, $label . ': no style attribute');
			$this->assertDoesNotMatchRegularExpression('/javascript:|data:|https?:/i', $svg, $label);
			$this->assertStringNotContainsString('<?php', $svg, $label . ': static literal markup, no PHP inside');
			$this->assertSame(1, preg_match('/^<svg\b([^>]*)>/i', $svg, $head), $label);
			foreach (['width="20"', 'height="20"', 'viewBox="0 0 24 24"', 'aria-hidden="true"', 'focusable="false"'] as $attr) {
				$this->assertStringContainsString($attr, $head[1], $label . ' needs ' . $attr);
			}
			// only circle/path children
			preg_match_all('/<\/?([a-zA-Z][a-zA-Z0-9]*)/', substr($svg, 4, -6), $tags);
			foreach (array_unique($tags[1]) as $tag) {
				$this->assertContains(strtolower($tag), ['circle', 'path'], $label . ': only circle and path elements, found <' . $tag . '>');
			}
			// fill / stroke only currentColor (or none)
			preg_match_all('/\b(?:fill|stroke)\s*=\s*"([^"]*)"/i', $svg, $paint);
			$this->assertNotEmpty($paint[1], $label . ' must use fill/stroke="currentColor"');
			foreach ($paint[1] as $v) {
				$this->assertContains($v, ['currentColor', 'none'], $label . ': paint must be currentColor, found ' . $v);
			}
			$this->assertStringContainsString('currentColor', $svg, $label);
		}
	}

	public function testInfoIconIsACircleWithBarAndDotAndEyeHasAlmondAndPupil(): void {
		$svgs = self::svgs();
		$this->assertCount(2, $svgs);
		[$info, $eye] = $svgs;
		$this->assertMatchesRegularExpression('/<circle\b[^>]*\br="10"[^>]*\bstroke="currentColor"|<circle\b[^>]*\bstroke="currentColor"[^>]*\br="10"/', $info, 'info: circle r=10, stroked');
		$this->assertGreaterThanOrEqual(1, preg_match_all('/<path\b|<circle\b/i', $info) - 1, 'info: bar and dot are extra path/circle elements');
		$this->assertMatchesRegularExpression('/<path\b[^>]*\bstroke="currentColor"/', $eye, 'eye: stroked almond path');
		$this->assertMatchesRegularExpression('/<circle\b[^>]*\br="3"/', $eye, 'eye: pupil circle r=3');
		$this->assertMatchesRegularExpression('/<circle\b[^>]*\bfill="currentColor"|<circle\b[^>]*\br="3"[^>]*\bfill="currentColor"/', $eye, 'eye: filled pupil');
	}

	public function testInfoIconSitsInTheHelpToggleAndEyeInTheRevealButton(): void {
		$html = R::render('templates/personal.php', ['allowed' => true, 'configured' => true, 'hasToken' => false, 'needsRenewal' => false, 'linkBase' => '', 'targetUrl' => 'https://paperless.example.org', 'insecureTransport' => false, 'autoSearch' => true]);
		$xp = R::xpath($html);
		$this->assertCount(1, R::find($xp, '//button[@id="pds-help-toggle"]//svg'));
		$this->assertCount(1, R::find($xp, '//button[@id="pds-token-reveal"]//svg'));
		$this->assertCount(2, R::find($xp, '//svg'));
	}
}
