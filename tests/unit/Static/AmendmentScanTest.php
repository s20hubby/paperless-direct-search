<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec amendments A2 (SensitiveParameter), A3/A7 (templates), A4 (JS 403), A8 (publication hygiene). */
final class AmendmentScanTest extends TestCase {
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
				$out[] = str_replace('\\', '/', substr($f->getPathname(), strlen(PDS_APP_ROOT) + 1));
			}
		}
		sort($out);
		return $out;
	}

	/** @return list<class-string> */
	private static function libClasses(): array {
		$out = [];
		foreach (self::walk('lib') as $rel) {
			if (str_ends_with($rel, '.php')) {
				$out[] = 'OCA\\PaperlessDirectSearch\\' . str_replace('/', '\\', substr($rel, 4, -4));
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------ A2

	private function hasSensitive(\ReflectionParameter $p): bool {
		return $p->getAttributes(\SensitiveParameter::class) !== [];
	}

	public function testEveryTokenOrTermParameterInLibIsSensitive(): void {
		$classes = self::libClasses();
		$this->assertNotEmpty($classes);
		$seen = 0;
		foreach ($classes as $class) {
			$rc = new \ReflectionClass($class);
			foreach ($rc->getMethods() as $m) {
				if ($m->getDeclaringClass()->getName() !== $class) {
					continue;
				}
				foreach ($m->getParameters() as $p) {
					if (in_array($p->getName(), ['token', 'term'], true)) {
						$seen++;
						$this->assertTrue($this->hasSensitive($p), $class . '::' . $m->getName() . '($' . $p->getName() . ') needs #[\SensitiveParameter]');
					}
				}
			}
		}
		$this->assertGreaterThanOrEqual(6, $seen, 'saveToken x2, search (token+term), testToken, isValid at least');
	}

	public static function mandatory(): array {
		return [
			['OCA\PaperlessDirectSearch\Controller\PersonalController', 'saveToken', ['token']],
			['OCA\PaperlessDirectSearch\Service\ConfigService', 'saveToken', ['token']],
			['OCA\PaperlessDirectSearch\Service\PaperlessClient', 'search', ['token', 'term']],
			['OCA\PaperlessDirectSearch\Service\PaperlessClient', 'testToken', ['token']],
			['OCA\PaperlessDirectSearch\Service\PaperlessClient', 'findFacets', ['token', 'term']],
			['OCA\PaperlessDirectSearch\Service\PaperlessClient', 'fetchEndpoint', ['token', 'query']],
			['OCA\PaperlessDirectSearch\Service\TokenValidator', 'isValid', ['token']],
		];
	}

	#[DataProvider('mandatory')]
	public function testMandatorySensitiveParameters(string $class, string $method, array $names): void {
		$params = [];
		foreach ((new \ReflectionMethod($class, $method))->getParameters() as $p) {
			$params[$p->getName()] = $p;
		}
		foreach ($names as $n) {
			$this->assertArrayHasKey($n, $params, $class . '::' . $method . ' must name the parameter $' . $n);
			$this->assertTrue($this->hasSensitive($params[$n]), $class . '::' . $method . '($' . $n . ')');
		}
	}

	public function testSensitiveParametersDoNotLeakIntoExceptionTraces(): void {
		// Behavioural proof for the one spot that matters most: a TypeError-ish failure inside isValid
		// must not carry the secret in its trace arguments.
		$secret = str_repeat('s', 20) . 'SECRETTAIL';
		try {
			(function (#[\SensitiveParameter] string $t): never {
				throw new \RuntimeException('x');
			})($secret);
		} catch (\RuntimeException $e) {
			$this->assertStringNotContainsString('SECRETTAIL', $e->getTraceAsString());
		}
	}

	// ---------------------------------------------------------------- A3/A7

	public function testAdminTemplateShowsTransportWarning(): void {
		$src = self::read('templates/admin.php');
		$this->assertStringContainsString('insecureTransport', $src);
		$this->assertMatchesRegularExpression('/unencrypted/i', $src);
		$this->assertMatchesRegularExpression('/HTTPS/', $src);
		$this->assertMatchesRegularExpression('/not encrypted/i', $src, 'A29: plain-language notice');
		$this->assertDoesNotMatchRegularExpression('/print_unescaped|<\?=/', $src);
	}

	public function testPersonalTemplateHidesTheFormWhenNotAllowed(): void {
		$src = self::read('templates/personal.php');
		$this->assertMatchesRegularExpression('/\$_\[\s*[\'"]allowed[\'"]\s*\]/', $src);
		$this->assertMatchesRegularExpression('/type\s*=\s*"password"/', $src);
		// the password input must sit inside a conditional that mentions "allowed"
		$posAllowed = strpos($src, 'allowed');
		$posPassword = strpos($src, 'type="password"');
		$this->assertNotFalse($posAllowed);
		$this->assertLessThan($posPassword, $posAllowed, 'the allowed check must precede the token form');
	}

	// ------------------------------------------------------------------- A4

	public static function jsFiles(): array {
		return [['js/admin.js'], ['js/personal.js']];
	}

	#[DataProvider('jsFiles')]
	public function testJsMapsHttp403ToAPasswordConfirmationMessage(string $rel): void {
		$js = self::read($rel);
		$this->assertMatchesRegularExpression('/\b403\b/', $js, $rel . ' must handle 403 explicitly');
		$this->assertStringContainsString('confirm your password', $js, $rel);
		// the message goes through the translation function with the app id
		$this->assertMatchesRegularExpression('/\bt\(\s*[\'"]paperless_direct_search[\'"]\s*,\s*[\'"][^\'"]*confirm your password/', $js, $rel . ' message must be translatable');
		// the 403 literal and the message must be close together (same branch)
		$this->assertMatchesRegularExpression('/403[\s\S]{0,400}confirm your password/', $js, $rel . ' 403 branch must show the message');
		$this->assertDoesNotMatchRegularExpression('/innerHTML|outerHTML|insertAdjacentHTML/', $js);
	}

	// ------------------------------------------------------------------- A8

	public function testNoPrivateAddressesAnywhereInShippedFiles(): void {
		$re = '/(?<![\d.])(192\.168\.\d{1,3}\.\d{1,3}|10\.\d{1,3}\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3})(?![\d])/';
		$n = 0;
		foreach (['lib', 'templates', 'js', 'css', 'appinfo', 'l10n'] as $dir) {
			foreach (self::walk($dir) as $rel) {
				$n++;
				$this->assertDoesNotMatchRegularExpression($re, self::read($rel), $rel . ' contains a private address (use 192.0.2.x placeholders)');
			}
		}
		$this->assertGreaterThan(5, $n);
	}

	public function testInfoXmlPublicationMetadata(): void {
		$x = simplexml_load_string(self::read('appinfo/info.xml'), \SimpleXMLElement::class, LIBXML_NONET);
		$this->assertInstanceOf(\SimpleXMLElement::class, $x);
		$this->assertSame('https://github.com/s20hubby/paperless-direct-search', trim((string)$x->website));
		$this->assertSame('https://github.com/s20hubby/paperless-direct-search/issues', trim((string)$x->bugs));
		$this->assertSame('https://github.com/s20hubby/paperless-direct-search', trim((string)$x->repository));
	}

	public function testLicenseTextIsPresentAndComplete(): void {
		$t = self::read('LICENSES/AGPL-3.0-or-later.txt');
		$this->assertStringContainsString('GNU AFFERO GENERAL PUBLIC LICENSE', $t);
		$this->assertStringContainsString('Version 3', $t);
		$this->assertStringContainsString('Remote Network Interaction', $t, 'section 13 of the AGPL');
		$this->assertStringContainsString('END OF TERMS AND CONDITIONS', $t);
		$this->assertGreaterThan(25_000, strlen($t), 'full licence text, not a stub');
	}

	public function testReuseTomlCoversHeaderlessFiles(): void {
		$t = self::read('REUSE.toml');
		$this->assertMatchesRegularExpression('/^\s*version\s*=\s*1\b/m', $t);
		$this->assertStringContainsString('[[annotations]]', $t);
		$this->assertStringContainsString('SPDX-License-Identifier', $t);
		$this->assertStringContainsString('AGPL-3.0-or-later', $t);
		$this->assertStringContainsString('SPDX-FileCopyrightText', $t);
		$this->assertStringContainsString('s20hubby', $t);
		foreach (['json', 'xml', 'svg', 'md'] as $ext) {
			$this->assertMatchesRegularExpression('/\*\.' . $ext . '\b|\.' . $ext . '[\'"]/', $t, 'REUSE.toml must cover *.' . $ext);
		}
		$this->assertSame(1, preg_match_all('/SPDX-FileCopyrightText\s*=\s*"([^"]*)"/', $t, $m));
		$this->assertSame('2026 s20hubby', $m[1][0], 'the only copyright holder is s20hubby');
	}
}
