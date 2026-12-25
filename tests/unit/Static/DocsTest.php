<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\TestCase;

/** Spec 0.3.0 A39: documentation. Only facts are checked, not wording. */
final class DocsTest extends TestCase {
	private static function read(string $rel): string {
		$p = PDS_APP_ROOT . '/' . $rel;
		if (!is_file($p)) {
			self::fail('missing file: ' . $rel);
		}
		return str_replace("\r\n", "\n", (string)file_get_contents($p));
	}

	private static function serverSection(): string {
		$md = self::read('docs/SECURITY.md');
		self::assertSame(1, preg_match('/^## Server-side requests[^\n]*\n(.*?)(?=^## |\z)/ms', $md, $m), 'section "Server-side requests"');
		return $m[1];
	}

	public function testSecurityDocListsAllFourEndpointsInATable(): void {
		$rows = implode("\n", preg_grep('/^\s*\|/', explode("\n", self::serverSection())) ?: []);
		foreach (['/api/documents/', '/api/tags/', '/api/correspondents/', '/api/document_types/'] as $path) {
			$this->assertStringContainsString($path, $rows, 'table row for ' . $path);
		}
		$this->assertMatchesRegularExpression('/\b8\s*s(ec(onds?)?)?\b/', $rows);
		$this->assertMatchesRegularExpression('/\b2\s*s(ec(onds?)?)?\b/', $rows);
	}

	public function testSecurityDocSaysWhereTokenAndTermTravel(): void {
		$md = self::read('docs/SECURITY.md');
		$this->assertStringContainsString('Authorization', $md);
		$this->assertMatchesRegularExpression('/query\s+string/i', $md);
		$this->assertMatchesRegularExpression('/\blog/i', $md);
		$this->assertMatchesRegularExpression('/\bDNS\b/', $md);
	}

	public function testSecurityDocDescribesTheNewProtections(): void {
		$md = self::read('docs/SECURITY.md');
		$this->assertStringContainsString('pl:', $md);
		$this->assertStringContainsString('HTTPS', $md);
		$this->assertMatchesRegularExpression('/JavaScript/i', $md);
		$this->assertMatchesRegularExpression('/\b(six|6)\b[^.]{0,80}\b(slots?|searches)\b|\bslots?\b[^.]{0,80}\b(six|6)\b/i', $md, 'six slots across all users');
		$this->assertMatchesRegularExpression('/memory\s+cache/i', $md);
	}

	public function testSecurityDocHasNoStatementsThatAreNowWrong(): void {
		$md = self::read('docs/SECURITY.md');
		$this->assertStringNotContainsString('requests exactly one URL', $md);
	}

	/** Spec A45: the App Store shows the section whose heading is the version in info.xml. */
	public function testChangelogHasASectionForTheCurrentVersion(): void {
		$x = simplexml_load_string(self::read('appinfo/info.xml'), \SimpleXMLElement::class, LIBXML_NONET);
		$this->assertInstanceOf(\SimpleXMLElement::class, $x);
		$version = preg_quote(trim((string)$x->version), '/');
		$this->assertMatchesRegularExpression('/^## ' . $version . ' - [^\n]+\n+### /m', self::read('CHANGELOG.md'));
	}

	public function testReadme(): void {
		$md = self::read('README.md');
		$this->assertSame(1, preg_match('/^\|\s*Internal URL\s*\|([^|]*)\|/mi', $md, $m), 'the Internal URL row');
		$this->assertStringContainsString('https://', $m[1], 'HTTPS example');
		$this->assertStringNotContainsString('http://', $m[1]);
		$this->assertMatchesRegularExpression('/^\|[^\n]*\bHTTP\b[^\n]*\|/m', $md, 'a row for the HTTP confirmation');
		$this->assertStringContainsString('pl:', $md);
		$this->assertMatchesRegularExpression('/\bview/i', $md, 'recommends a view-only account');
		$this->assertStringContainsString('240', $md, 'excerpts of up to 240 characters pass through Nextcloud');
	}
}
