<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Settings;

use OCA\PaperlessDirectSearch\Tests\Support\TemplateRenderer as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 0.2.1 A22 (personal page) and the personal-template part of A26, rendered with a stub p() / $l. */
final class PersonalTemplateTest extends TestCase {
	private const LINK = 'https://paperless.example.org';
	private const TARGET = 'https://internal.example.org';

	/** @return array<string, mixed> */
	private static function params(array $over = []): array {
		return $over + ['allowed' => true, 'configured' => true, 'hasToken' => false, 'needsRenewal' => false, 'linkBase' => self::LINK, 'targetUrl' => self::TARGET, 'insecureTransport' => false, 'autoSearch' => true];
	}

	/** @param list<string> $translated */
	private static function render(array $over = [], array &$translated = []): string {
		return R::render('templates/personal.php', self::params($over), $translated);
	}

	private static function xp(array $over = []): \DOMXPath {
		return R::xpath(self::render($over));
	}

	private function el(\DOMXPath $xp, string $query, string $what): \DOMElement {
		$e = R::one($xp, $query);
		$this->assertNotNull($e, 'personal.php must render ' . $what . ' (' . $query . ')');
		return $e;
	}

	// ------------------------------------------------------- root and branches

	public function testRootSectionAndHeading(): void {
		$xp = self::xp();
		$root = $this->el($xp, '//div[@id="paperless-direct-search-personal"]', 'the section root');
		$this->assertSame(['section', 'pds-settings'], R::classes($root), 'root class is "section pds-settings"');
		$h2 = $this->el($xp, '//div[@id="paperless-direct-search-personal"]/h2', 'the heading');
		$this->assertSame('Paperless Direct Search', R::text($h2));
	}

	public function testNotAllowedShowsOnlyTheHint(): void {
		foreach ([true, false] as $configured) {
			$xp = self::xp(['allowed' => false, 'configured' => $configured, 'hasToken' => true]);
			$hints = R::find($xp, '//div[@id="paperless-direct-search-personal"]/p[' . R::cls('settings-hint') . ']');
			$this->assertCount(1, $hints, 'exactly one hint (configured=' . var_export($configured, true) . ')');
			$this->assertSame('You are not allowed to use Paperless search.', R::text($hints[0]));
			foreach (['//form', '//input', '//button', '//*[@id="pds-token-state"]', '//*[@id="pds-token-help"]', '//svg'] as $q) {
				$this->assertSame([], R::find($xp, $q), 'nothing but the hint when not allowed: ' . $q);
			}
		}
	}

	public function testNotConfiguredShowsOnlyTheHint(): void {
		$xp = self::xp(['configured' => false, 'linkBase' => '']);
		$hints = R::find($xp, '//div[@id="paperless-direct-search-personal"]/p[' . R::cls('settings-hint') . ']');
		$this->assertCount(1, $hints);
		$this->assertSame('An administrator has not configured Paperless yet.', R::text($hints[0]));
		foreach (['//form', '//input', '//button', '//*[@id="pds-token-state"]', '//svg'] as $q) {
			$this->assertSame([], R::find($xp, $q), 'nothing but the hint when not configured: ' . $q);
		}
	}

	public function testFormBranchHasTheIntroHintAndEverythingElse(): void {
		$xp = self::xp();
		$hint = $this->el($xp, '//div[@id="paperless-direct-search-personal"]/p[' . R::cls('settings-hint') . ']', 'the intro hint');
		$this->assertSame('Enter your personal Paperless API token to search your documents from Nextcloud.', R::text($hint));
		$this->el($xp, '//form[@id="pds-personal-form"]', 'the form');
	}

	// ------------------------------------------------------------------ badge

	public static function badges(): array {
		return [
			'renewal (with token)' => [['needsRenewal' => true, 'hasToken' => true], 'warn', 'The server address changed. Please enter your token again.'],
			'renewal wins over token' => [['needsRenewal' => true, 'hasToken' => false], 'warn', 'The server address changed. Please enter your token again.'],
			'has token' => [['hasToken' => true, 'needsRenewal' => false], 'ok', 'A token is saved.'],
			'no token' => [['hasToken' => false, 'needsRenewal' => false], 'none', 'No token saved.'],
		];
	}

	#[DataProvider('badges')]
	public function testBadgeClassTextAndRole(array $over, string $modifier, string $text): void {
		$xp = self::xp($over);
		$badge = $this->el($xp, '//p[@id="pds-token-state"]', 'the token badge');
		$this->assertSame(['pds-badge', 'pds-badge--' . $modifier], R::classes($badge));
		$this->assertSame('status', $badge->getAttribute('role'));
		$this->assertSame($text, R::text($badge));
		$this->assertCount(1, R::find($xp, '//*[starts-with(@id, "pds-token-state")]'));
	}

	// -------------------------------------------------------------- help toggle

	public function testHelpToggleButton(): void {
		$xp = self::xp();
		$b = $this->el($xp, '//button[@id="pds-help-toggle"]', 'the help toggle');
		$this->assertSame('button', $b->getAttribute('type'));
		$this->assertSame(['pds-iconbtn'], R::classes($b));
		$this->assertSame('false', $b->getAttribute('aria-expanded'));
		$this->assertSame('pds-token-help', $b->getAttribute('aria-controls'));
		$this->assertSame('Where do I find my token?', $b->getAttribute('title'));
		$sr = $this->el($xp, '//button[@id="pds-help-toggle"]/span[' . R::cls('hidden-visually') . ']', 'the screen-reader label');
		$this->assertSame('Where do I find my token?', R::text($sr));
		$this->assertCount(1, R::find($xp, '//button[@id="pds-help-toggle"]/svg'), 'one info icon');
		$this->assertSame('true', R::one($xp, '//button[@id="pds-help-toggle"]/svg')->getAttribute('aria-hidden'));
		$this->assertNotNull($this->el($xp, '//*[@id="' . $b->getAttribute('aria-controls') . '"]', 'the element aria-controls points at'));
	}

	public function testHelpToggleSitsInTheLabelRowNextToTheLabel(): void {
		$xp = self::xp();
		$row = $this->el($xp, '//div[' . R::cls('pds-label-row') . ']', 'the label row');
		$label = R::one($xp, './label[@for="pds-token"]', $row);
		$this->assertNotNull($label, 'label[for=pds-token] inside .pds-label-row');
		$this->assertSame('API token', R::text($label));
		$this->assertNotNull(R::one($xp, './button[@id="pds-help-toggle"]', $row), 'toggle inside .pds-label-row');
	}

	public function testHelpBoxIsHiddenAndStructured(): void {
		$xp = self::xp();
		$box = $this->el($xp, '//div[@id="pds-token-help"]', 'the help box');
		$this->assertSame(['pds-info'], R::classes($box));
		$this->assertTrue($box->hasAttribute('hidden'), '#pds-token-help must carry the hidden attribute');
		$this->assertSame('How to find your token', R::text($this->el($xp, '//div[@id="pds-token-help"]/p/strong', 'the help title')));
		$items = R::find($xp, '//div[@id="pds-token-help"]/ol/li');
		$this->assertSame([
			'Open Paperless and sign in.',
			'Click your name in the top right corner and choose “My Profile”.',
			'Next to “API Auth Token”, click the copy icon and paste the token here.',
		], array_map(R::text(...), $items));
		$paragraphs = array_map(R::text(...), R::find($xp, '//div[@id="pds-token-help"]/p'));
		$this->assertContains('Each person has exactly one token in Paperless; you cannot create more. Do not click “Regenerate auth token”: the old token stops working at once, also in other programs that already use it.', $paragraphs);
	}

	public function testHelpBoxPrecedesTheInputField(): void {
		$html = self::render();
		$this->assertLessThan(strpos($html, 'id="pds-token"'), strpos($html, 'id="pds-token-help"'), 'help box before the input, as in the spec');
		$this->assertLessThan(strpos($html, 'id="pds-help-toggle"'), strpos($html, 'for="pds-token"'), 'label before the toggle');
	}

	// ------------------------------------------------------------------- link

	public function testThereIsNoLinkInAnyBranch(): void {
		foreach ([[], ['hasToken' => true], ['linkBase' => ''], ['linkBase' => 'https://x.example"><script>alert(1)</script>'], ['needsRenewal' => true, 'hasToken' => true]] as $over) {
			$html = self::render($over);
			$this->assertSame(0, preg_match_all('/<a\\b/i', $html), json_encode($over) . ': the page links nowhere (the Paperless address of the user is not known)');
			$this->assertStringNotContainsString('href=', $html);
			$this->assertStringNotContainsString('/profile', $html);
			$this->assertStringNotContainsString('x.example', $html, 'the link base is not printed at all');
		}
	}

	public function testHelpBoxStillExistsWithoutALink(): void {
		$this->el(self::xp(['linkBase' => '']), '//div[@id="pds-token-help"]', 'the help box');
	}

	// ------------------------------------------------------------ token input

	public function testTokenInput(): void {
		$xp = self::xp();
		$in = $this->el($xp, '//input[@id="pds-token"]', 'the token input');
		$this->assertSame('password', $in->getAttribute('type'));
		$this->assertFalse($in->hasAttribute('name'), 'A32: a native submit can never carry the token');
		$this->assertSame(['pds-input'], R::classes($in));
		$this->assertSame('off', $in->getAttribute('autocomplete'));
		$this->assertSame('128', $in->getAttribute('maxlength'));
		$this->assertSame('false', $in->getAttribute('spellcheck'));
		$this->assertSame('off', $in->getAttribute('autocapitalize'));
		$this->assertSame('off', $in->getAttribute('autocorrect'));
		foreach (['data-gramm', 'data-gramm_editor', 'data-enable-grammarly', 'data-lt-active'] as $a) {
			$this->assertSame('false', $in->getAttribute($a), $a . ': writing-assistant extensions must not read a revealed token');
		}
		$this->assertSame('Paste the token from Paperless', $in->getAttribute('placeholder'));
		$this->assertSame('pds-token-note pds-token-rights', $in->getAttribute('aria-describedby'));
		$this->assertFalse($in->hasAttribute('value'), 'the token field is never pre-filled');
		$this->assertFalse($in->hasAttribute('size'));
		$this->assertFalse($in->hasAttribute('style'));
	}

	public function testTokenInputHasNoValueAttributeInAnyBranch(): void {
		foreach ([['hasToken' => true], ['hasToken' => false], ['needsRenewal' => true, 'hasToken' => true], ['linkBase' => '']] as $over) {
			$html = self::render($over);
			$this->assertDoesNotMatchRegularExpression('/<input\b[^>]*\bvalue\s*=/i', $html, json_encode($over) . ': no input carries a value');
		}
	}

	public function testTokenNoteExistsAndIsReferencedByTheInput(): void {
		$xp = self::xp();
		$note = $this->el($xp, '//p[@id="pds-token-note"]', 'the token note');
		$this->assertSame(['pds-help'], R::classes($note));
		$this->assertSame('For your safety the field stays empty even when a token is saved.', R::text($note));
	}

	public function testRevealButton(): void {
		$xp = self::xp();
		$b = $this->el($xp, '//button[@id="pds-token-reveal"]', 'the reveal button');
		$this->assertSame('button', $b->getAttribute('type'));
		$this->assertSame(['pds-iconbtn'], R::classes($b));
		$this->assertSame('false', $b->getAttribute('aria-pressed'));
		$this->assertSame('pds-token', $b->getAttribute('aria-controls'));
		$this->assertSame('Show token', $b->getAttribute('aria-label'));
		$this->assertSame('Show token', $b->getAttribute('title'));
		$this->assertCount(1, R::find($xp, '//button[@id="pds-token-reveal"]/svg'));
		$this->assertSame('true', R::one($xp, '//button[@id="pds-token-reveal"]/svg')->getAttribute('aria-hidden'));
		$wrap = R::one($xp, '//div[' . R::cls('pds-secret') . ']');
		$this->assertNotNull($wrap, 'input and reveal button sit in .pds-secret');
		$this->assertNotNull(R::one($xp, './input[@id="pds-token"]', $wrap));
		$this->assertNotNull(R::one($xp, './button[@id="pds-token-reveal"]', $wrap));
	}

	public function testEveryDescribedByAndControlsTargetExists(): void {
		$html = self::render();
		$xp = R::xpath($html);
		$ids = [];
		foreach (R::find($xp, '//*[@id]') as $e) {
			$ids[] = $e->getAttribute('id');
		}
		$this->assertSame(array_values(array_unique($ids)), $ids, 'ids are unique');
		foreach (R::find($xp, '//*[@aria-describedby or @aria-controls]') as $e) {
			foreach (['aria-describedby', 'aria-controls'] as $attr) {
				if ($e->hasAttribute($attr)) {
					foreach (preg_split('/\s+/', trim($e->getAttribute($attr))) ?: [] as $target) {
						$this->assertContains($target, $ids, $attr . ' target');
					}
				}
			}
		}
	}

	// ----------------------------------------------------------------- actions

	public function testActionsAndStatus(): void {
		$xp = self::xp();
		$actions = $this->el($xp, '//form[@id="pds-personal-form"]/div[' . R::cls('pds-actions') . ']', 'the action row');
		$save = R::one($xp, './button[@type="submit"]', $actions);
		$this->assertNotNull($save);
		$this->assertSame('pds-token-save', $save->getAttribute('id'));
		$this->assertSame(['primary'], R::classes($save));
		$this->assertSame('Save token', R::text($save));
		$del = R::one($xp, './button[@id="pds-delete"]', $actions);
		$this->assertNotNull($del);
		$this->assertSame('button', $del->getAttribute('type'));
		$this->assertSame(['pds-danger'], R::classes($del));
		$this->assertSame('Remove token', R::text($del));
		$st = R::one($xp, './span[@id="pds-personal-status"]', $actions);
		$this->assertNotNull($st);
		$this->assertSame(['pds-status'], R::classes($st));
		$this->assertSame('status', $st->getAttribute('role'));
		$this->assertSame('', R::text($st), 'the status line starts empty');
		$form = $this->el($xp, '//form[@id="pds-personal-form"]', 'the form');
		$this->assertSame('off', $form->getAttribute('autocomplete'));
	}

	public function testIdsTheScriptNeedsAreAllPresent(): void {
		$xp = self::xp();
		foreach (['pds-personal-form', 'pds-token', 'pds-personal-status', 'pds-token-state', 'pds-delete', 'pds-help-toggle', 'pds-token-help', 'pds-token-reveal', 'pds-token-save', 'pds-auto-search', 'pds-search-status', 'pds-target'] as $id) {
			$this->assertCount(1, R::find($xp, '//*[@id="' . $id . '"]'), '#' . $id);
		}
	}

	// ------------------------------------------------------------- translation

	public function testEveryVisibleStringGoesThroughTheTranslator(): void {
		$translated = [];
		self::render(['hasToken' => true], $translated);
		$expected = [
			'Paperless Direct Search',
			'Enter your personal Paperless API token to search your documents from Nextcloud.',
			'A token is saved.',
			'API token',
			'Where do I find my token?',
			'Where do I find my token?',
			'How to find your token',
			'Open Paperless and sign in.',
			'Click your name in the top right corner and choose “My Profile”.',
			'Next to “API Auth Token”, click the copy icon and paste the token here.',
			'Each person has exactly one token in Paperless; you cannot create more. Do not click “Regenerate auth token”: the old token stops working at once, also in other programs that already use it.',
			'Paste the token from Paperless',
			'Show token',
			'Show token',
			'For your safety the field stays empty even when a token is saved.',
			'Save token',
			'Remove token',
			'This page needs JavaScript. Without it nothing can be saved.',
			'Your token and your searches are sent to this address:',
			'The token has all rights of its Paperless account. Recommended: use an account that may only view documents.',
			'Search',
			'Ask Paperless on every search',
			'On: everything you type into the Nextcloud search is also sent to Paperless. Off: only searches that start with “pl:” are sent, for example “pl: invoice”.',
		];
		$this->assertEqualsCanonicalizing($expected, $translated, 'source strings of the personal page, branch "has token" with link');
		// the visible text nodes consist of nothing but translated strings (the stub returns the source)
		$html = self::render(['hasToken' => true]);
		$text = R::text(R::xpath($html)->document->documentElement);
		foreach (array_unique($expected) as $s) {
			if (in_array($s, ['Paste the token from Paperless', 'Show token'], true)) {
				continue; // attribute values (placeholder, aria-label, title), not text nodes
			}
			$this->assertStringContainsString($s, $text);
		}
	}

	public function testNoStringIsTranslatedTwiceOutsideTheDocumentedRepeats(): void {
		$translated = [];
		self::render([], $translated);
		$counts = array_count_values($translated);
		foreach ($counts as $s => $n) {
			$this->assertLessThanOrEqual(2, $n, $s);
		}
		$this->assertSame(2, $counts['Where do I find my token?'] ?? 0, 'title + screen-reader label');
		$this->assertSame(2, $counts['Show token'] ?? 0, 'aria-label + title');
	}

	public function testBranchesUseExactlyTheirStrings(): void {
		$t = [];
		self::render(['allowed' => false], $t);
		$this->assertSame(['Paperless Direct Search', 'You are not allowed to use Paperless search.'], $t);
		$t = [];
		self::render(['configured' => false], $t);
		$this->assertSame(['Paperless Direct Search', 'An administrator has not configured Paperless yet.'], $t);
		$t = [];
		self::render(['needsRenewal' => true, 'hasToken' => true], $t);
		$this->assertContains('The server address changed. Please enter your token again.', $t);
		$this->assertNotContains('A token is saved.', $t);
		$this->assertNotContains('No token saved.', $t);
		$t = [];
		self::render(['linkBase' => ''], $t);
		$this->assertNotContains('Open Paperless', $t, 'the link and its string are gone');
		$this->assertContains('No token saved.', $t);
	}

	// -------------------------------------------------------------------- misc

	public function testRenderedPageHasNoSizeStyleScriptOrHandlers(): void {
		foreach ([[], ['hasToken' => true], ['linkBase' => ''], ['needsRenewal' => true, 'hasToken' => true]] as $over) {
			$html = self::render($over);
			$this->assertDoesNotMatchRegularExpression('/\ssize\s*=/i', $html);
			$this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
			$this->assertDoesNotMatchRegularExpression('/<script/i', $html);
			$this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html);
		}
	}

	public function testTemplateNeverReadsATokenParameter(): void {
		$src = (string)file_get_contents(PDS_APP_ROOT . '/templates/personal.php');
		$this->assertDoesNotMatchRegularExpression('/\$_\[\s*[\'"]token[\'"]\s*\]/', $src);
		// rendering with a hostile extra "token" parameter must not leak it
		$html = R::render('templates/personal.php', self::params(['hasToken' => true]) + ['token' => 'LEAKTOKEN123']);
		$this->assertStringNotContainsString('LEAKTOKEN123', $html);
	}
}
