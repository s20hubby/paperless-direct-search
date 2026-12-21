<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec 0.2.1 A21/A26: both settings pages load css/settings.css right before their script (source scan; Util is static). */
final class SettingsStyleScanTest extends TestCase {
	public static function classes(): array {
		return [
			'admin' => ['lib/Settings/AdminSettings.php', 'admin'],
			'personal' => ['lib/Settings/PersonalSettings.php', 'personal'],
		];
	}

	/** getForm() body without comments. */
	private static function body(string $rel): string {
		$p = PDS_APP_ROOT . '/' . $rel;
		if (!is_file($p)) {
			self::fail('missing file: ' . $rel);
		}
		$code = '';
		foreach (token_get_all(str_replace("\r\n", "\n", (string)file_get_contents($p))) as $t) {
			if (is_array($t)) {
				if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
					continue;
				}
				$code .= $t[1];
			} else {
				$code .= $t;
			}
		}
		self::assertSame(1, preg_match('/function\s+getForm\s*\(\s*\)[^{]*\{(.*?)\n\t\}\n/s', $code, $m), $rel . ': getForm() not found');
		return $m[1];
	}

	#[DataProvider('classes')]
	public function testGetFormAddsTheStyleBeforeTheScript(string $rel, string $script): void {
		$body = self::body($rel);
		$style = "Util::addStyle(Application::APP_ID, 'settings');";
		$this->assertSame(1, substr_count($body, $style), $rel . ' must call ' . $style . ' exactly once');
		$this->assertSame(1, preg_match_all('/Util::addScript\(\s*Application::APP_ID\s*,\s*\'' . $script . '\'\s*\)\s*;/', $body), $rel . ' still adds the script "' . $script . '"');
		$this->assertLessThan(strpos($body, 'Util::addScript('), strpos($body, $style), $rel . ': addStyle must come before addScript');
		$this->assertSame(0, preg_match_all('/Util::addStyle\(/', $body) - 1, $rel . ': only one stylesheet');
	}

	#[DataProvider('classes')]
	public function testTheStyleIsAddedUnconditionally(string $rel, string $script): void {
		$body = self::body($rel);
		$pos = strpos($body, 'Util::addStyle(');
		$this->assertNotFalse($pos, $rel);
		$before = substr($body, 0, (int)$pos);
		$this->assertDoesNotMatchRegularExpression('/\b(if|else|elseif|return|match|switch|foreach|while)\b/', $before, $rel . ': nothing conditional before addStyle');
		// the stylesheet and the script are adjacent: nothing but whitespace between the two calls
		$this->assertMatchesRegularExpression('/Util::addStyle\([^;]*;\s*Util::addScript\(/', $body, $rel . ': addStyle is called right before addScript');
	}

	#[DataProvider('classes')]
	public function testTheNamedStylesheetExists(string $rel, string $script): void {
		$this->assertFileExists(PDS_APP_ROOT . '/css/settings.css', 'Util::addStyle(APP_ID, "settings") needs css/settings.css');
	}

	#[DataProvider('classes')]
	public function testTemplateNameAndParamsAreUnchanged(string $rel, string $script): void {
		$body = self::body($rel);
		$this->assertMatchesRegularExpression("/new TemplateResponse\\(Application::APP_ID, '" . $script . "', \\[/", $body);
		$this->assertMatchesRegularExpression("/\\], ''\\);/", $body, 'blank render mode unchanged');
		$this->assertDoesNotMatchRegularExpression('/[\'"]token[\'"]\s*=>/i', $body, 'never a token key');
		$this->assertDoesNotMatchRegularExpression('/getToken|retrieveToken|loadToken/', $body);
	}

	public function testNoOtherPhpFileLoadsStyles(): void {
		foreach (['lib/Listener/LoadNewTabScript.php', 'lib/Search/PaperlessSearchProvider.php'] as $rel) {
			$p = PDS_APP_ROOT . '/' . $rel;
			if (is_file($p)) {
				$this->assertStringNotContainsString('addStyle', (string)file_get_contents($p), $rel . ': the stylesheet belongs to the settings pages only');
			}
		}
	}
}
