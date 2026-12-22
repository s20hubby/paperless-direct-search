<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Settings;

use OCA\PaperlessDirectSearch\Tests\Support\TemplateRenderer as R;
use PHPUnit\Framework\TestCase;

/** Spec 0.2.1 A23 (admin page) and the admin-template part of A26, rendered with a stub p() / $l. */
final class AdminTemplateTest extends TestCase {
	private const WARNING = 'The connection to Paperless is not encrypted (HTTP). Anyone listening on the network can read the access tokens. Use an HTTPS address instead.';

	/** @return array<string, mixed> */
	private static function params(array $over = []): array {
		return $over + [
			'internalUrl' => 'http://192.0.2.10:8000',
			'publicUrl' => 'https://paperless.example.org',
			'allowLocal' => true,
			'insecureTransport' => false,
			'groups' => ['family', 'admins'],
			'allowHttp' => false,
			'cacheMissing' => false,
		];
	}

	private static function render(array $over = [], array &$translated = []): string {
		return R::render('templates/admin.php', self::params($over), $translated);
	}

	private static function xp(array $over = []): \DOMXPath {
		return R::xpath(self::render($over));
	}

	private function el(\DOMXPath $xp, string $query, string $what): \DOMElement {
		$e = R::one($xp, $query);
		$this->assertNotNull($e, 'admin.php must render ' . $what . ' (' . $query . ')');
		return $e;
	}

	public function testRootAndIntro(): void {
		$xp = self::xp();
		$root = $this->el($xp, '//div[@id="paperless-direct-search-admin"]', 'the section root');
		$this->assertSame(['section', 'pds-settings'], R::classes($root));
		$this->assertSame('Paperless Direct Search', R::text($this->el($xp, '//div[@id="paperless-direct-search-admin"]/h2', 'the heading')));
		$hint = $this->el($xp, '//div[@id="paperless-direct-search-admin"]/p[' . R::cls('settings-hint') . ']', 'the intro hint');
		$text = R::text($hint);
		$first = 'Search the full text of Paperless-ngx from Nextcloud. Results open in Paperless; nothing is copied.';
		$second = 'Each person enters their own Paperless token in their personal settings.';
		$this->assertStringStartsWith($first, $text);
		$this->assertStringEndsWith($second, $text);
		$this->assertSame([$first, $second], array_map('trim', [substr($text, 0, strlen($first)), substr($text, -strlen($second))]));
	}

	public function testNoticeOnlyWhenTransportIsInsecure(): void {
		$xp = self::xp(['insecureTransport' => true]);
		$n = $this->el($xp, '//div[' . R::cls('pds-notice') . ']', 'the notice');
		$this->assertSame('alert', $n->getAttribute('role'));
		$icon = R::one($xp, './span[@aria-hidden="true"]', $n);
		$this->assertNotNull($icon, 'decorative warning sign hidden from assistive technology');
		$this->assertSame('⚠', R::text($icon));
		$this->assertSame('Unencrypted connection.', R::text($this->el($xp, '//div[' . R::cls('pds-notice') . ']/p/strong', 'the notice title')));
		$this->assertSame('Unencrypted connection. ' . self::WARNING, R::text($this->el($xp, '//div[' . R::cls('pds-notice') . ']/p', 'the notice text')));
		$this->assertCount(1, R::find($xp, '//*[@role="alert"]'));

		$html = self::render(['insecureTransport' => false]);
		$xp = R::xpath($html);
		$this->assertSame([], R::find($xp, '//*[' . R::cls('pds-notice') . ']'), 'no notice on a secure transport');
		$this->assertSame([], R::find($xp, '//*[@role="alert"]'));
		$this->assertStringNotContainsString('Unencrypted', $html);
		$this->assertStringNotContainsString('plain HTTP', $html);
	}

	public function testNoticePrecedesTheForm(): void {
		$html = self::render(['insecureTransport' => true]);
		$this->assertLessThan(strpos($html, '<form'), strpos($html, 'pds-notice'));
	}

	public function testTwoFieldsetsWithLegends(): void {
		$xp = self::xp();
		$sets = R::find($xp, '//form[@id="pds-admin-form"]/fieldset');
		$this->assertCount(2, $sets, 'two fieldsets directly inside the form');
		$this->assertCount(2, R::find($xp, '//fieldset'));
		$legends = [];
		foreach ($sets as $s) {
			$this->assertSame(['pds-group'], R::classes($s));
			$l = R::find($xp, './legend', $s);
			$this->assertCount(1, $l);
			$this->assertSame($l[0], $s->firstElementChild, 'legend is the first child');
			$legends[] = R::text($l[0]);
		}
		$this->assertSame(['Connection', 'Access'], $legends);
		$form = $this->el($xp, '//form[@id="pds-admin-form"]', 'the form');
		$this->assertSame('off', $form->getAttribute('autocomplete'));
	}

	public function testInternalUrlField(): void {
		$xp = self::xp();
		$in = $this->el($xp, '//input[@id="pds-internal-url"]', 'the internal URL input');
		$this->assertSame('text', $in->getAttribute('type'));
		$this->assertSame('internalUrl', $in->getAttribute('name'));
		$this->assertSame(['pds-input'], R::classes($in));
		$this->assertSame('2048', $in->getAttribute('maxlength'));
		$this->assertSame('https://paperless.example.org', $in->getAttribute('placeholder'));
		$this->assertSame('http://192.0.2.10:8000', $in->getAttribute('value'));
		$this->assertSame('pds-internal-url-help', $in->getAttribute('aria-describedby'));
		$this->assertSame('false', $in->getAttribute('spellcheck'));
		$this->assertSame('off', $in->getAttribute('autocapitalize'));
		$this->assertSame('Internal Paperless URL', R::text($this->el($xp, '//div[' . R::cls('pds-label-row') . ']/label[@for="pds-internal-url"]', 'its label in a label row')));
		$this->assertSame('The Nextcloud server queries Paperless at this address. It must be reachable from the server, not from the browser.', R::text($this->el($xp, '//p[@id="pds-internal-url-help"]', 'its help')));
	}

	public function testPublicUrlField(): void {
		$xp = self::xp();
		$in = $this->el($xp, '//input[@id="pds-public-url"]', 'the public URL input');
		$this->assertSame('text', $in->getAttribute('type'));
		$this->assertSame('publicUrl', $in->getAttribute('name'));
		$this->assertSame(['pds-input'], R::classes($in));
		$this->assertSame('2048', $in->getAttribute('maxlength'));
		$this->assertSame('https://paperless.example.org', $in->getAttribute('placeholder'));
		$this->assertSame('https://paperless.example.org', $in->getAttribute('value'));
		$this->assertSame('pds-public-url-help', $in->getAttribute('aria-describedby'));
		$label = $this->el($xp, '//div[' . R::cls('pds-label-row') . ']/label[@for="pds-public-url"]', 'its label');
		$opt = R::one($xp, './span[' . R::cls('pds-optional') . ']', $label);
		$this->assertNotNull($opt, '(optional) in span.pds-optional inside the label');
		$this->assertSame('(optional)', R::text($opt));
		$this->assertSame('Public Paperless URL (optional)', R::text($label));
		$this->assertSame('Links to results are built with this address. Leave empty if it is the same as the internal one.', R::text($this->el($xp, '//p[@id="pds-public-url-help"]', 'its help')));
	}

	public function testAllowLocalCheckboxKeepsNextcloudsPattern(): void {
		foreach ([true, false] as $on) {
			$xp = self::xp(['allowLocal' => $on]);
			$cb = $this->el($xp, '//input[@id="pds-allow-local"]', 'the checkbox');
			$this->assertSame('checkbox', $cb->getAttribute('type'));
			$this->assertSame('allowLocal', $cb->getAttribute('name'));
			$this->assertSame(['checkbox'], R::classes($cb));
			$this->assertSame('pds-allow-local-help', $cb->getAttribute('aria-describedby'));
			$this->assertSame($on, $cb->hasAttribute('checked'), 'checked iff allowLocal');
			$label = $this->el($xp, '//label[@for="pds-allow-local"]', 'the label after the checkbox');
			$this->assertSame('Allow this server to contact a local network address', R::text($label));
			$this->assertSame([], R::find($xp, './/input', $label), 'the input is not wrapped in the label');
			$this->assertSame('label', $cb->nextElementSibling?->nodeName ?? '', 'label directly follows the input');
			$this->assertSame('Needed when Paperless runs in your local network (for example 192.168.x.x). Without it, Nextcloud blocks such addresses to prevent misuse.', R::text($this->el($xp, '//p[@id="pds-allow-local-help"]', 'its help')));
		}
	}

	public function testGroupsTextarea(): void {
		$xp = self::xp();
		$ta = $this->el($xp, '//textarea[@id="pds-groups"]', 'the groups textarea');
		$this->assertSame('groups', $ta->getAttribute('name'));
		$this->assertSame(['pds-textarea'], R::classes($ta));
		$this->assertSame('4', $ta->getAttribute('rows'));
		$this->assertSame('false', $ta->getAttribute('spellcheck'));
		$this->assertSame('pds-groups-help', $ta->getAttribute('aria-describedby'));
		$this->assertFalse($ta->hasAttribute('cols'), 'width comes from the stylesheet');
		$this->assertSame("family\nadmins", str_replace("\r", '', $ta->textContent));
		$this->assertSame('Allowed Nextcloud groups', R::text($this->el($xp, '//div[' . R::cls('pds-label-row') . ']/label[@for="pds-groups"]', 'its label')));
		$this->assertSame('One group ID per line, as shown under Accounts. Empty = everyone may search.', R::text($this->el($xp, '//p[@id="pds-groups-help"]', 'its help')));
		$empty = $this->el(self::xp(['groups' => []]), '//textarea[@id="pds-groups"]', 'the textarea without groups');
		$this->assertSame('', trim($empty->textContent));
	}

	public function testFieldsAreInTheRightFieldsetAndHelpTextsUseTheHelpClass(): void {
		$xp = self::xp();
		$sets = R::find($xp, '//form/fieldset');
		$this->assertCount(2, $sets);
		foreach (['pds-internal-url', 'pds-allow-http', 'pds-public-url', 'pds-allow-local'] as $id) {
			$this->assertNotNull(R::one($xp, './/*[@id="' . $id . '"]', $sets[0]), '#' . $id . ' belongs to "Connection"');
		}
		$this->assertNotNull(R::one($xp, './/*[@id="pds-groups"]', $sets[1]), '#pds-groups belongs to "Access"');
		foreach (['pds-internal-url-help', 'pds-allow-http-help', 'pds-public-url-help', 'pds-allow-local-help', 'pds-groups-help'] as $id) {
			$p = $this->el($xp, '//*[@id="' . $id . '"]', $id);
			$this->assertSame('p', $p->nodeName);
			$this->assertSame(['pds-help'], R::classes($p));
		}
		foreach (R::find($xp, '//fieldset//div[' . R::cls('pds-field') . ']') as $field) {
			$this->assertSame('div', $field->nodeName);
		}
		$this->assertCount(5, R::find($xp, '//div[' . R::cls('pds-field') . ']'));
	}

	public function testEveryInputAndTextareaIsLabelledAndDescribedByAnExistingId(): void {
		foreach ([[], ['insecureTransport' => true], ['allowLocal' => false, 'groups' => []]] as $over) {
			$xp = self::xp($over);
			$ids = array_map(static fn (\DOMElement $e) => $e->getAttribute('id'), R::find($xp, '//*[@id]'));
			$this->assertSame(array_values(array_unique($ids)), $ids, 'ids are unique');
			$controls = R::find($xp, '//input | //textarea');
			$this->assertCount(5, $controls, 'four inputs and one textarea');
			foreach ($controls as $c) {
				$id = $c->getAttribute('id');
				$this->assertNotSame('', $id);
				$this->assertCount(1, R::find($xp, '//label[@for="' . $id . '"]'), '#' . $id . ' has a label');
				$this->assertTrue($c->hasAttribute('aria-describedby'), '#' . $id . ' needs aria-describedby');
				foreach (preg_split('/\s+/', trim($c->getAttribute('aria-describedby'))) ?: [] as $t) {
					$this->assertContains($t, $ids, '#' . $id . ' aria-describedby target ' . $t);
				}
			}
		}
	}

	public function testActionsAndStatus(): void {
		$xp = self::xp();
		$actions = $this->el($xp, '//form[@id="pds-admin-form"]/div[' . R::cls('pds-actions') . ']', 'the action row');
		$b = R::one($xp, './button[@type="submit"]', $actions);
		$this->assertNotNull($b);
		$this->assertSame(['primary'], R::classes($b));
		$this->assertSame('Save', R::text($b));
		$st = R::one($xp, './span[@id="pds-admin-status"]', $actions);
		$this->assertNotNull($st);
		$this->assertSame(['pds-status'], R::classes($st));
		$this->assertSame('status', $st->getAttribute('role'));
		$this->assertSame('', R::text($st));
	}

	public function testTranslatedStringsExactly(): void {
		$t = [];
		self::render(['insecureTransport' => true], $t);
		$expected = [
			'Paperless Direct Search',
			'Search the full text of Paperless-ngx from Nextcloud. Results open in Paperless; nothing is copied.',
			'Each person enters their own Paperless token in their personal settings.',
			'This page needs JavaScript. Without it nothing can be saved.',
			'Allow an unencrypted connection (HTTP)',
			'Only needed when the internal address starts with http://. Tokens, search terms and results then cross the network in readable form.',
			'Unencrypted connection.',
			self::WARNING,
			'Connection',
			'Internal Paperless URL',
			'The Nextcloud server queries Paperless at this address. It must be reachable from the server, not from the browser.',
			'Public Paperless URL',
			'(optional)',
			'Links to results are built with this address. Leave empty if it is the same as the internal one.',
			'Allow this server to contact a local network address',
			'Needed when Paperless runs in your local network (for example 192.168.x.x). Without it, Nextcloud blocks such addresses to prevent misuse.',
			'Access',
			'Only members of these groups can use the Paperless search and save a token.',
			'What someone can see in Paperless is still decided by the permissions in Paperless.',
			'Allowed Nextcloud groups',
			'One group ID per line, as shown under Accounts. Empty = everyone may search.',
			'Save',
		];
		$this->assertEqualsCanonicalizing($expected, $t);
		$t = [];
		self::render(['insecureTransport' => false], $t);
		$this->assertEqualsCanonicalizing(array_values(array_diff($expected, ['Unencrypted connection.', self::WARNING])), $t);
	}

	public function testAccessGroupHasAPlainIntroUnderTheLegend(): void {
		$xp = R::xpath(self::render([]));
		$sets = R::find($xp, '//fieldset');
		$this->assertCount(2, $sets);
		$intro = R::one($xp, './p[' . R::cls('pds-intro') . ']', $sets[1]);
		$this->assertNotNull($intro, 'intro paragraph in "Access"');
		$this->assertSame('Only members of these groups can use the Paperless search and save a token. What someone can see in Paperless is still decided by the permissions in Paperless.', R::text($intro), 'Nextcloud groups gate the app; Paperless keeps its own permissions');
		$this->assertSame($intro, $sets[1]->firstElementChild->nextElementSibling, 'directly after the legend');
	}

	public function testWarningIsPlainLanguage(): void {
		$this->assertStringNotContainsString('eavesdropping', self::WARNING);
		$this->assertStringNotContainsString('firewall', strtolower(self::WARNING));
		$this->assertLessThan(160, strlen(self::WARNING), 'short enough to read at a glance');
	}

	public function testRemovedStringsAreGone(): void {
		$t = [];
		self::render(['insecureTransport' => true], $t);
		foreach (['Internal Paperless URL (used by the server)', 'Public Paperless URL (used for links, optional)', 'Allowed groups, one per line (empty = all users)'] as $old) {
			$this->assertNotContains($old, $t);
		}
	}

	// ---------------------------------------------------------------- escaping

	public function testValuesAreEscaped(): void {
		$evil = '"><script>alert(1)</script>';
		$html = self::render([
			'internalUrl' => 'http://a.example' . $evil,
			'publicUrl' => 'https://b.example' . $evil,
			'groups' => ['g1' . $evil, "</textarea><script>alert(2)</script>"],
			'insecureTransport' => true,
		]);
		$this->assertStringNotContainsString('<script', $html);
		$this->assertSame(1, preg_match_all('#</textarea>#i', $html), 'a group name cannot close the textarea');
		$this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
		$xp = R::xpath($html);
		$this->assertSame('http://a.example' . $evil, $this->el($xp, '//input[@id="pds-internal-url"]', 'internal input')->getAttribute('value'));
		$this->assertSame('https://b.example' . $evil, $this->el($xp, '//input[@id="pds-public-url"]', 'public input')->getAttribute('value'));
		$this->assertSame("g1" . $evil . "\n</textarea><script>alert(2)</script>", str_replace("\r", '', $this->el($xp, '//textarea[@id="pds-groups"]', 'groups')->textContent));
		$this->assertSame(4, preg_match_all('/<input\b/i', $html), 'exactly the four inputs: the payload opened nothing');
	}

	public function testRenderedPageHasNoSizeStyleScriptOrHandlers(): void {
		foreach ([[], ['insecureTransport' => true], ['allowLocal' => false, 'groups' => []]] as $over) {
			$html = self::render($over);
			$this->assertDoesNotMatchRegularExpression('/\ssize\s*=/i', $html);
			$this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
			$this->assertDoesNotMatchRegularExpression('/<script/i', $html);
			$this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html);
			$this->assertSame([], R::find(R::xpath($html), '//svg'), 'the admin page has no icons');
		}
	}
}
