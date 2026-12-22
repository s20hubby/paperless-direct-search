<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Settings;

use OCA\PaperlessDirectSearch\Tests\Support\TemplateRenderer as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 0.3.0: the template parts of A32, A33, A34, A35 and A37. */
final class TemplatesV3Test extends TestCase {
	private const TARGET = 'http://192.0.2.10:8000';
	private const NOSCRIPT = 'This page needs JavaScript. Without it nothing can be saved.';
	private const TARGET_TEXT = 'Your token and your searches are sent to this address:';
	private const HTTP_TEXT = 'This connection is not encrypted (HTTP). Anyone listening on the network can read your token and your searches.';
	private const RIGHTS = 'The token has all rights of its Paperless account. Recommended: use an account that may only view documents.';
	private const SWITCH_HELP = 'On: everything you type into the Nextcloud search is also sent to Paperless. Off: only searches that start with “pl:” are sent, for example “pl: invoice”.';
	private const ALLOW_HTTP_HELP = 'Only needed when the internal address starts with http://. Tokens, search terms and results then cross the network in readable form.';
	private const NO_CACHE = 'Nextcloud has no memory cache (APCu or Redis). Without one, the limits on the number of searches do not work.';

	private static function personal(array $over = [], array &$translated = []): string {
		return R::render('templates/personal.php', $over + [
			'allowed' => true, 'configured' => true, 'hasToken' => false, 'needsRenewal' => false,
			'linkBase' => 'https://paperless.example.org', 'targetUrl' => self::TARGET, 'insecureTransport' => false, 'autoSearch' => true,
		], $translated);
	}

	private static function admin(array $over = [], array &$translated = []): string {
		return R::render('templates/admin.php', $over + [
			'internalUrl' => self::TARGET, 'publicUrl' => '', 'allowLocal' => false, 'insecureTransport' => false,
			'groups' => [], 'allowHttp' => false, 'cacheMissing' => false,
		], $translated);
	}

	private function el(\DOMXPath $xp, string $query): \DOMElement {
		$e = R::one($xp, $query);
		$this->assertNotNull($e, 'missing element ' . $query);
		return $e;
	}

	// ----------------------------------------------------------- A32

	public static function forms(): array {
		return [['personal', 'pds-personal-form'], ['admin', 'pds-admin-form']];
	}

	#[DataProvider('forms')]
	public function testFormsPostAndHaveNoAction(string $page, string $id): void {
		$xp = R::xpath($page === 'admin' ? self::admin() : self::personal());
		$form = $this->el($xp, '//form[@id="' . $id . '"]');
		$this->assertSame('post', strtolower($form->getAttribute('method')), 'a native submit must never put a value into the URL');
		$this->assertFalse($form->hasAttribute('action'));
		$this->assertSame([], R::find($xp, '//*[@formaction or @formmethod]'));
	}

	public function testTheTokenInputCannotBeSubmittedNatively(): void {
		foreach ([['hasToken' => true], ['needsRenewal' => true], []] as $over) {
			$xp = R::xpath(self::personal($over));
			$in = $this->el($xp, '//input[@id="pds-token"]');
			$this->assertFalse($in->hasAttribute('name'), 'no name: the token is never part of a native submit');
			$this->assertFalse($in->hasAttribute('value'));
			$this->assertSame([], R::find($xp, '//input[@name="token"]'));
		}
	}

	public static function disabledControls(): array {
		return [
			['personal', 'pds-token'], ['personal', 'pds-token-reveal'], ['personal', 'pds-token-save'],
			['personal', 'pds-delete'], ['personal', 'pds-auto-search'], ['admin', 'pds-admin-save'],
		];
	}

	#[DataProvider('disabledControls')]
	public function testControlsStartDisabled(string $page, string $id): void {
		$xp = R::xpath($page === 'admin' ? self::admin() : self::personal(['hasToken' => true]));
		$e = $this->el($xp, '//*[@id="' . $id . '"]');
		$this->assertTrue($e->hasAttribute('disabled'), '#' . $id . ' is rendered disabled');
	}

	#[DataProvider('forms')]
	public function testTheSubmitButtonHasTheNewIdAndIsTheOnlySubmitter(string $page, string $form): void {
		$xp = R::xpath($page === 'admin' ? self::admin() : self::personal());
		$id = $page === 'admin' ? 'pds-admin-save' : 'pds-token-save';
		$b = $this->el($xp, '//form[@id="' . $form . '"]//button[@id="' . $id . '"]');
		$this->assertSame('submit', $b->getAttribute('type'));
		$this->assertSame([$b->getAttribute('id')], array_map(static fn (\DOMElement $e) => $e->getAttribute('id'), R::find($xp, '//button[@type="submit" or not(@type)] | //input[@type="submit" or @type="image"]')));
	}

	#[DataProvider('forms')]
	public function testNoscriptFollowsTheIntroDirectly(string $page, string $form): void {
		$html = $page === 'admin' ? self::admin() : self::personal();
		$this->assertMatchesRegularExpression('#<noscript>\s*<p class="pds-help">\s*' . preg_quote(self::NOSCRIPT, '#') . '\s*</p>\s*</noscript>#', $html);
		$hint = $this->el(R::xpath($html), '//p[' . R::cls('settings-hint') . ']');
		$next = $hint->nextElementSibling;
		$this->assertSame('noscript', $next?->nodeName, 'directly after the intro paragraph');
	}

	public function testNoNoscriptWithoutAForm(): void {
		foreach ([['allowed' => false], ['configured' => false]] as $over) {
			$html = self::personal($over);
			$this->assertStringNotContainsString('<noscript', $html);
			foreach (['pds-target', 'pds-auto-search', 'pds-token-rights', 'role="alert"', '<fieldset'] as $needle) {
				$this->assertStringNotContainsString($needle, $html);
			}
		}
	}

	// ----------------------------------------------------------- A33

	public function testTheTargetAddressIsShownBeforeTheTokenField(): void {
		$html = self::personal();
		$xp = R::xpath($html);
		$code = $this->el($xp, '//form[@id="pds-personal-form"]//code[@id="pds-target"]');
		$this->assertSame(['pds-target'], R::classes($code));
		$this->assertSame(self::TARGET, R::text($code));
		$field = $this->el($xp, '//form[@id="pds-personal-form"]/div[' . R::cls('pds-field') . '][.//code[@id="pds-target"]]');
		$help = $this->el($xp, '//form[@id="pds-personal-form"]/div[.//code[@id="pds-target"]]/p[' . R::cls('pds-help') . ']');
		$this->assertSame(self::TARGET_TEXT, R::text($help));
		$this->assertNotNull($field);
		$this->assertLessThan(strpos($html, 'id="pds-token"'), strpos($html, 'id="pds-target"'));
		$this->assertSame(self::TARGET, $this->el($xp, '//form[@id="pds-personal-form"]')->getAttribute('data-target'));
	}

	public function testNoAddressBlockWithoutAnAddress(): void {
		$t = [];
		$html = self::personal(['targetUrl' => ''], $t);
		$this->assertStringNotContainsString('pds-target', str_replace('data-target', '', $html));
		$this->assertNotContains(self::TARGET_TEXT, $t);
		$xp = R::xpath($html);
		$this->assertSame('', $this->el($xp, '//form[@id="pds-personal-form"]')->getAttribute('data-target'));
		$this->el($xp, '//input[@id="pds-token"]');
	}

	public function testTheTargetAddressIsEscaped(): void {
		$evil = 'http://a.example/"><script>alert(1)</script>';
		$html = self::personal(['targetUrl' => $evil]);
		$this->assertStringNotContainsString('<script', $html);
		$this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
		$xp = R::xpath($html);
		$this->assertSame($evil, $this->el($xp, '//code[@id="pds-target"]')->textContent);
		$this->assertSame($evil, $this->el($xp, '//form')->getAttribute('data-target'));
		$this->assertSame([], R::find($xp, '//a'));
	}

	public function testTheUnencryptedNoticeAppearsOnlyWhenInsecure(): void {
		$xp = R::xpath(self::personal(['insecureTransport' => true]));
		$form = $this->el($xp, '//form[@id="pds-personal-form"]');
		$notice = $form->previousElementSibling;
		$this->assertNotNull($notice);
		$this->assertSame(['pds-notice'], R::classes($notice), 'directly before the form');
		$this->assertSame('alert', $notice->getAttribute('role'));
		$this->assertSame('⚠', R::text($this->el($xp, '//div[' . R::cls('pds-notice') . ']/span[@aria-hidden="true"]')));
		$this->assertSame('Unencrypted connection.', R::text($this->el($xp, '//div[' . R::cls('pds-notice') . ']/p/strong')));
		$this->assertSame('Unencrypted connection. ' . self::HTTP_TEXT, R::text($this->el($xp, '//div[' . R::cls('pds-notice') . ']/p')));

		$t = [];
		$html = self::personal(['insecureTransport' => false], $t);
		$this->assertStringNotContainsString('pds-notice', $html);
		$this->assertStringNotContainsString('role="alert"', $html);
		$this->assertNotContains(self::HTTP_TEXT, $t);
	}

	public function testTheTokenRightsAreExplained(): void {
		$xp = R::xpath(self::personal());
		$p = $this->el($xp, '//p[@id="pds-token-rights"]');
		$this->assertSame(['pds-help'], R::classes($p));
		$this->assertSame(self::RIGHTS, R::text($p));
		$note = $this->el($xp, '//p[@id="pds-token-note"]');
		$this->assertTrue($note->parentNode->isSameNode($p->parentNode), 'same .pds-field');
		$this->assertContains('pds-field', R::classes($p->parentNode));
		$this->assertTrue($note->nextElementSibling?->isSameNode($p) ?? false, 'after the token note');
		$this->assertSame('pds-token-note pds-token-rights', $this->el($xp, '//input[@id="pds-token"]')->getAttribute('aria-describedby'));
	}

	// ----------------------------------------------------------- A35

	public function testTheSearchSwitch(): void {
		foreach ([true, false] as $on) {
			$xp = R::xpath(self::personal(['autoSearch' => $on]));
			$set = $this->el($xp, '//fieldset');
			$this->assertSame(['pds-group'], R::classes($set));
			$this->assertSame('Search', R::text($this->el($xp, '//fieldset/legend')));
			$this->assertSame([], R::find($xp, '//form//fieldset'), 'outside the token form');
			$form = $this->el($xp, '//form[@id="pds-personal-form"]');
			$this->assertTrue($form->nextElementSibling?->isSameNode($set) ?? false, 'after the token form');
			$cb = $this->el($xp, '//fieldset/div[' . R::cls('pds-field') . ']/input[@id="pds-auto-search"]');
			$this->assertSame('checkbox', $cb->getAttribute('type'));
			$this->assertSame(['checkbox'], R::classes($cb));
			$this->assertSame($on, $cb->hasAttribute('checked'), 'checked iff autoSearch');
			$this->assertTrue($cb->hasAttribute('disabled'));
			$this->assertSame('off', $cb->getAttribute('autocomplete'), 'no restored state after a reload');
			$this->assertSame('pds-auto-search-help', $cb->getAttribute('aria-describedby'));
			$this->assertSame('label', $cb->nextElementSibling?->nodeName);
			$this->assertSame('Ask Paperless on every search', R::text($this->el($xp, '//label[@for="pds-auto-search"]')));
			$this->assertSame(self::SWITCH_HELP, R::text($this->el($xp, '//p[@id="pds-auto-search-help"]')));
			$st = $this->el($xp, '//fieldset//span[@id="pds-search-status"]');
			$this->assertSame(['pds-status'], R::classes($st));
			$this->assertSame('status', $st->getAttribute('role'));
			$this->assertSame('', R::text($st));
		}
	}

	// ----------------------------------------------------------- A34 (admin)

	public function testAllowHttpFieldFollowsTheInternalUrl(): void {
		foreach ([true, false] as $on) {
			$xp = R::xpath(self::admin(['allowHttp' => $on]));
			$this->assertSame('https://paperless.example.org', $this->el($xp, '//input[@id="pds-internal-url"]')->getAttribute('placeholder'));
			$field = $this->el($xp, '//div[' . R::cls('pds-field') . '][.//input[@id="pds-internal-url"]]');
			$next = $field->nextElementSibling;
			$this->assertNotNull($next);
			$this->assertContains('pds-field', R::classes($next));
			$cb = R::one($xp, './input[@id="pds-allow-http"]', $next);
			$this->assertNotNull($cb, 'the new field is directly after the internal URL field');
			$this->assertSame('checkbox', $cb->getAttribute('type'));
			$this->assertSame('allowHttp', $cb->getAttribute('name'));
			$this->assertSame(['checkbox'], R::classes($cb));
			$this->assertSame($on, $cb->hasAttribute('checked'));
			$this->assertSame('pds-allow-http-help', $cb->getAttribute('aria-describedby'));
			$this->assertSame('label', $cb->nextElementSibling?->nodeName);
			$this->assertSame('Allow an unencrypted connection (HTTP)', R::text($this->el($xp, '//label[@for="pds-allow-http"]')));
			$help = $this->el($xp, '//p[@id="pds-allow-http-help"]');
			$this->assertSame(['pds-help'], R::classes($help));
			$this->assertSame(self::ALLOW_HTTP_HELP, R::text($help));
		}
	}

	// ----------------------------------------------------------- A37 (admin)

	public function testTheNoMemoryCacheNotice(): void {
		$t = [];
		$html = self::admin(['cacheMissing' => false], $t);
		$this->assertStringNotContainsString('pds-notice', $html);
		$this->assertNotContains('No memory cache.', $t);
		$this->assertNotContains(self::NO_CACHE, $t);

		$xp = R::xpath(self::admin(['cacheMissing' => true]));
		$notices = R::find($xp, '//div[' . R::cls('pds-notice') . ']');
		$this->assertCount(1, $notices);
		$this->assertSame('alert', $notices[0]->getAttribute('role'));
		$this->assertSame('No memory cache. ' . self::NO_CACHE, R::text($this->el($xp, '//div[' . R::cls('pds-notice') . ']/p')));
		$this->assertSame('No memory cache.', R::text($this->el($xp, '//div[' . R::cls('pds-notice') . ']/p/strong')));
		$this->assertTrue($notices[0]->nextElementSibling?->isSameNode($this->el($xp, '//form')) ?? false, 'before the form');
	}

	public function testBothNoticesInOrderHttpThenCache(): void {
		$xp = R::xpath(self::admin(['cacheMissing' => true, 'insecureTransport' => true]));
		$titles = array_map(R::text(...), R::find($xp, '//div[' . R::cls('pds-notice') . ']/p/strong'));
		$this->assertSame(['Unencrypted connection.', 'No memory cache.'], $titles);
	}
}
