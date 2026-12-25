<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Static scans of the shipped app files (lib/, js/, templates/, appinfo/, img/)
 * located at PDS_APP_ROOT. Spec sections 0 (S1-S10), 1, 12.
 */
final class StaticScanTest extends TestCase {
	private const EXPECTED_LIB = [
		'AppInfo/Application.php',
		'Controller/AdminController.php',
		'Controller/PersonalController.php',
		'Listener/LoadNewTabScript.php',
		'Listener/UserDeletedListener.php',
		'Migration/RemoveTokensOnUninstall.php',
		'Search/PaperlessSearchProvider.php',
		'Service/ConfigService.php',
		'Service/PaperlessClient.php',
		'Service/PaperlessException.php',
		'Service/RateLimiter.php',
		'Service/Clock.php',
		'Service/SearchSlots.php',
		'Service/TextSanitizer.php',
		'Service/TokenValidator.php',
		'Service/UrlValidator.php',
		'Model/Facet.php',
		'Model/Hit.php',
		'Model/SearchPage.php',
		'Settings/AdminSettings.php',
		'Settings/PersonalSettings.php',
	];

	private static function root(): string {
		return PDS_APP_ROOT;
	}

	/** @return list<string> relative paths (forward slashes), sorted */
	private static function files(string $dir, string $ext): array {
		$base = self::root() . '/' . $dir;
		if (!is_dir($base)) {
			return [];
		}
		$out = [];
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
		foreach ($it as $f) {
			/** @var \SplFileInfo $f */
			if ($f->isFile() && ($ext === '' || strtolower($f->getExtension()) === $ext)) {
				$out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1));
			}
		}
		sort($out);
		return $out;
	}

	private static function read(string $rel): string {
		$p = self::root() . '/' . $rel;
		if (!is_file($p)) {
			self::fail('missing file: ' . $rel);
		}
		return (string)file_get_contents($p);
	}

	/** @return array<string, string> rel path => raw content */
	private static function libFiles(): array {
		$out = [];
		foreach (self::files('lib', 'php') as $f) {
			$out['lib/' . $f] = self::read('lib/' . $f);
		}
		return $out;
	}

	/** PHP source without comments (strings kept). */
	private static function code(string $php): string {
		$out = '';
		foreach (token_get_all($php) as $t) {
			if (is_array($t)) {
				if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
					continue;
				}
				$out .= $t[1];
			} else {
				$out .= $t;
			}
		}
		return $out;
	}

	private static function jsCode(string $js): string {
		$js = (string)preg_replace('#/\*.*?\*/#s', '', $js);
		return (string)preg_replace('#(?<![:"\'\\\\])//[^\n]*#', '', $js);
	}

	public static function libProvider(): array {
		$out = [];
		foreach (self::libFiles() as $rel => $_) {
			$out[$rel] = [$rel];
		}
		return $out ?: ['(no lib files yet)' => ['lib/MISSING.php']];
	}

	// ---------------------------------------------------------------- layout

	public function testLibContainsExactlyTheSpecifiedFiles(): void {
		$expected = self::EXPECTED_LIB;
		sort($expected);
		$this->assertSame($expected, self::files('lib', ''), 'no extra, no missing files under lib/');
	}

	public function testJsAndTemplatesAreExactlyTheSpecifiedFiles(): void {
		$this->assertSame(['admin.js', 'newtab.js', 'personal.js'], self::files('js', ''), 'spec A17');
		$this->assertSame(['de.js', 'de.json', 'de_DE.js', 'de_DE.json', 'es.js', 'es.json', 'fr.js', 'fr.json', 'it.js', 'it.json', 'nl.js', 'nl.json', 'pl.js', 'pl.json'], self::files('l10n', ''), 'spec A17 + A24/A25 (0.2.1: seven languages)');
		$this->assertSame(['settings.css'], self::files('css', ''), 'spec A21/A25 (0.2.1)');
		$this->assertSame(['admin.php', 'personal.php'], self::files('templates', ''));
	}

	public function testImagesExistAndAreInert(): void {
		foreach (['img/app.svg', 'img/app-dark.svg'] as $svg) {
			$s = self::read($svg);
			$this->assertStringContainsString('<svg', $s, $svg);
			$this->assertDoesNotMatchRegularExpression('/<script|<foreignObject|\son[a-z]+\s*=|javascript:|<!ENTITY|<iframe|<image[^>]+href\s*=\s*["\']https?:|xlink:href\s*=\s*["\']https?:|<use[^>]+href\s*=\s*["\']https?:/i', $s, $svg);
		}
	}

	public function testNoRoutesFileNoOcsNoExtraEntryPoints(): void {
		$this->assertFileDoesNotExist(self::root() . '/appinfo/routes.php');
		$this->assertFileDoesNotExist(self::root() . '/appinfo/Application.php');
		$this->assertFileExists(self::root() . '/appinfo/info.xml');
		foreach (self::libFiles() as $rel => $src) {
			$this->assertDoesNotMatchRegularExpression('/\b(OCSController|ApiRoute|ApiController|PublicPage|NoCSRFRequired|NoTwoFactorRequired|AuthorizedAdminSetting|AnonRateLimit|CORS|ExAppRequired|AppApiAdminAccessWithoutUser|BruteForceProtection)\b/', self::code($src), $rel);
		}
	}

	public function testExactlyFourFrontpageRoutes(): void {
		$n = 0;
		foreach (self::libFiles() as $src) {
			$n += preg_match_all('/#\[\s*FrontpageRoute\s*\(/', $src);
		}
		$this->assertSame(4, $n, 'POST /admin/settings, POST /personal/token, DELETE /personal/token, POST /personal/preferences');
	}

	public function testNoAdminRequiredOnlyInPersonalController(): void {
		foreach (self::libFiles() as $rel => $src) {
			if ($rel === 'lib/Controller/PersonalController.php') {
				$this->assertStringContainsString('NoAdminRequired', $src);
			} else {
				$this->assertStringNotContainsString('NoAdminRequired', self::code($src), $rel);
			}
		}
	}

	// ------------------------------------------------------------- PHP hygiene

	#[DataProvider('libProvider')]
	public function testPhpFileHeader(string $rel): void {
		$src = self::read($rel);
		$this->assertStringStartsWith('<?php', $src, $rel);
		$head = implode("\n", array_slice(explode("\n", $src), 0, 12));
		$this->assertMatchesRegularExpression('/^declare\(strict_types=1\);\s*$/m', $src, $rel . ' strict_types');
		$this->assertStringContainsString('// SPDX-FileCopyrightText: 2026 s20hubby', $head, $rel);
		$this->assertStringContainsString('// SPDX-License-Identifier: AGPL-3.0-or-later', $head, $rel);
	}

	public function testTemplatesCarrySpdxAndStrictTypes(): void {
		foreach (['templates/admin.php', 'templates/personal.php'] as $rel) {
			$src = self::read($rel);
			$this->assertStringStartsWith('<?php', $src, $rel);
			$this->assertStringContainsString('SPDX-License-Identifier: AGPL-3.0-or-later', $src, $rel);
			$this->assertStringContainsString('SPDX-FileCopyrightText: 2026 s20hubby', $src, $rel);
			$this->assertStringContainsString('declare(strict_types=1);', $src, $rel);
		}
	}

	public function testSpecForbiddenSubstringsAreAbsentFromEveryLibFile(): void {
		foreach (self::libFiles() as $rel => $src) {
			foreach (['allow_local_remote_servers', 'print_unescaped', 'unserialize(', 'eval(', 'exec(', 'shell_exec(', 'curl_'] as $needle) {
				$this->assertStringNotContainsString($needle, $src, $rel . ' contains ' . $needle);
			}
		}
	}

	public function testAdditionalDangerousConstructsAreAbsent(): void {
		$patterns = [
			'system exec family' => '/(?<![A-Za-z0-9_>:$])(system|passthru|popen|proc_open|pcntl_exec|assert|create_function|extract|parse_str|call_user_func(_array)?|forward_static_call(_array)?|register_shutdown_function)\s*\(/',
			'backticks' => '/`[^`\n]+`/',
			'raw file io' => '/(?<![A-Za-z0-9_>:$])(file_get_contents|file_put_contents|fopen|fwrite|fputs|unlink|rename|copy|mkdir|rmdir|touch|chmod|readfile|file|tempnam|tmpfile|symlink|move_uploaded_file|simplexml_load_file|simplexml_load_string|stream_context_create|fsockopen|pfsockopen|stream_socket_client|get_headers|gethostbyname|dns_get_record|socket_create)\s*\(/',
			'superglobals' => '/\$_(GET|POST|REQUEST|SERVER|COOKIE|FILES|ENV|SESSION)\b|\$GLOBALS\b/',
			'env/ini' => '/(?<![A-Za-z0-9_>:$])(getenv|putenv|ini_set|ini_get|set_time_limit|error_reporting|setcookie|header|http_response_code|mail|phpinfo|var_dump|print_r|var_export|error_log|debug_zval_refcount|debug_print_backtrace|debug_backtrace|trigger_error)\s*\(/',
			'weak hashes/rng' => '/(?<![A-Za-z0-9_>:$])(md5|sha1|crc32|rand|mt_rand|uniqid|srand|mt_srand|str_shuffle|shuffle)\s*\(/',
			'private core api' => '/(?<![A-Za-z0-9_])OC\\\\|\\\\OC::|(?<![A-Za-z0-9_\\\\])OC::|\\\\OC_[A-Za-z]+|OC_[A-Z][a-z]+::/',
			'dynamic include' => '/(?<![A-Za-z0-9_>:$])(include|include_once|require|require_once)\s*[\(\'"$]/',
			'insecure TLS or proxy options' => '/[\'"](verify|proxy|cert|ssl_key|cookies|sink|on_stats|debug|stream|curl|force_ip_resolution|expect|auth|body|json|form_params|multipart)[\'"]\s*=>/',
		];
		foreach (self::libFiles() as $rel => $src) {
			$code = self::code($src);
			foreach ($patterns as $label => $re) {
				$this->assertDoesNotMatchRegularExpression($re, $code, $rel . ': ' . $label);
			}
		}
	}

	public function testNoHostsOrIpLiteralsInCode(): void {
		foreach (self::libFiles() as $rel => $src) {
			$code = self::code($src);
			$this->assertDoesNotMatchRegularExpression('#https?://#i', $code, $rel . ' hardcoded URL');
			$this->assertDoesNotMatchRegularExpression('/\b(?!127\.0\.0\.1\b)\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', $code, $rel . ' hardcoded IP (loopback allowed, spec A3)');
			$this->assertDoesNotMatchRegularExpression('/\b(169\.254\.|metadata\.google)\b/i', $code, $rel);
			if ($rel !== 'lib/Service/ConfigService.php') { // A3: isInsecureTransport() names the loopback hosts
				$this->assertDoesNotMatchRegularExpression('/\b(localhost|127\.0\.0\.1)\b/i', $code, $rel);
			}
		}
	}

	public function testLoggingIsOnlyWarningAndOnlyInTheClient(): void {
		foreach (self::libFiles() as $rel => $src) {
			$code = self::code($src);
			$this->assertDoesNotMatchRegularExpression('/->\s*(debug|info|notice|error|critical|alert|emergency|log|logException)\s*\(/', $code, $rel);
			if ($rel !== 'lib/Service/PaperlessClient.php') {
				$this->assertDoesNotMatchRegularExpression('/LoggerInterface|->\s*warning\s*\(|\bLogger\b|ILogger/', $code, $rel . ' must not log');
			}
		}
		$client = self::code(self::read('lib/Service/PaperlessClient.php'));
		$this->assertSame(1, preg_match_all('/->\s*warning\s*\(/', $client), 'a single log call site in the client');
		$this->assertStringContainsString("'Paperless request failed: '", $client);
	}

	public function testClientHardcodesSecureOptionsAndExactlyFourEndpoints(): void {
		$client = self::code(self::read('lib/Service/PaperlessClient.php'));
		$this->assertMatchesRegularExpression('/[\'"]allow_redirects[\'"]\s*=>\s*false/', $client);
		$this->assertMatchesRegularExpression('/[\'"]http_errors[\'"]\s*=>\s*false/', $client);
		$this->assertMatchesRegularExpression('/[\'"]allow_local_address[\'"]/', $client);
		$this->assertMatchesRegularExpression('/[\'"]nextcloud[\'"]/', $client);
		$this->assertDoesNotMatchRegularExpression('/allow_redirects[\'"]\s*=>\s*(true|\[)/', $client);
		// spec A11/A13 (S1): exactly the four fixed paths, each spelled once (private constant map), nothing else below /api
		preg_match_all('#/api\b[A-Za-z0-9_./-]*#', $client, $m);
		$found = $m[0];
		sort($found);
		$this->assertSame(['/api/correspondents/', '/api/document_types/', '/api/documents/', '/api/tags/'], $found);
		$this->assertGreaterThanOrEqual(1, preg_match_all('/->\s*get\s*\(/', $client));
		$this->assertDoesNotMatchRegularExpression('/->\s*(post|put|patch|delete|head|options|request|sendRequest|getAsync|postAsync)\s*\(/', $client);
		$this->assertStringContainsString('JSON_THROW_ON_ERROR', $client);
		$this->assertStringContainsString('MAX_BODY_BYTES', $client);
	}

	public function testConfigServiceUsesConstantTimeCompareAndSha256(): void {
		$cfg = self::code(self::read('lib/Service/ConfigService.php'));
		$this->assertStringContainsString('hash_equals', $cfg);
		$this->assertMatchesRegularExpression('/[\'"]sha256[\'"]/', $cfg);
		$this->assertStringContainsString('ICredentialsManager', $cfg);
		$this->assertDoesNotMatchRegularExpression('/getSystemValue|setSystemValue|getAppValue|setAppValue/', $cfg);
	}

	public function testControllersNeverReturnThrowableMessagesOrTokens(): void {
		foreach (['lib/Controller/AdminController.php', 'lib/Controller/PersonalController.php'] as $rel) {
			$code = self::code(self::read($rel));
			if ($rel === 'lib/Controller/AdminController.php') {
				// 0.3.0 A34 tells the two 400 codes apart by the exception message: only comparing it is allowed.
				$code = (string)preg_replace('/(\$\w+->getMessage\(\)\s*[!=]==\s*\'http_not_confirmed\'|\'http_not_confirmed\'\s*[!=]==\s*\$\w+->getMessage\(\)|match\s*\(\s*\$\w+->getMessage\(\)\s*\))/', 'COMPARED', $code);
			}
			$this->assertDoesNotMatchRegularExpression('/->\s*getMessage\s*\(|->\s*getTraceAsString|->\s*getTrace\s*\(|\(string\)\s*\$e\b|\$e->__toString/', $code, $rel . ' must not echo exception details');
			$this->assertStringContainsString('JSONResponse', $code);
		}
	}

	// ---------------------------------------------------------------------- JS

	public static function jsProvider(): array {
		return [['js/admin.js'], ['js/personal.js']];
	}

	#[DataProvider('jsProvider')]
	public function testJsForbiddenConstructs(string $rel): void {
		$raw = self::read($rel);
		$code = self::jsCode($raw);
		foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'eval(', 'new Function', 'document.write', 'srcdoc', 'DOMParser', 'createContextualFragment', 'importScripts', 'XMLHttpRequest', 'sendBeacon', 'WebSocket', 'EventSource', 'localStorage', 'sessionStorage', 'indexedDB', 'document.cookie', 'postMessage', 'window.open', 'location.href', 'location.assign', 'location.replace', 'javascript:', 'console.', 'debugger', 'atob(', 'btoa('] as $needle) {
			$this->assertStringNotContainsString($needle, $code, $rel . ' contains ' . $needle);
		}
		$this->assertDoesNotMatchRegularExpression('/\bset(Timeout|Interval)\s*\(\s*[\'"`]/', $code, $rel . ' string timer');
		$this->assertDoesNotMatchRegularExpression('/(?<![A-Za-z0-9_$.])Function\s*\(/', $code, $rel . ' Function()');
		$this->assertDoesNotMatchRegularExpression('/^\s*(import|export)\s/m', $code, $rel . ' module syntax');
		$this->assertDoesNotMatchRegularExpression('/\brequire\s*\(/', $code, $rel);
		$this->assertDoesNotMatchRegularExpression('/\.\s*(on[a-z]+)\s*=\s*[\'"`]/', $code, $rel . ' string event handler');
		$this->assertDoesNotMatchRegularExpression('/setAttribute\(\s*[^\'"\s]/', $code, $rel . ': setAttribute must use constant attribute names');
		$this->assertDoesNotMatchRegularExpression('/setAttribute\(\s*[\'"]on/i', $code, $rel);
		$this->assertDoesNotMatchRegularExpression('/createElement\(\s*[^\'"\s]/', $code, $rel . ': createElement must use constant tag names');
		$this->assertDoesNotMatchRegularExpression('/createElement\(\s*[\'"]script/i', $code, $rel);
	}

	#[DataProvider('jsProvider')]
	public function testJsContainsNoExternalHostsAndOnlyOwnEndpoints(string $rel): void {
		$code = self::jsCode(self::read($rel));
		$this->assertDoesNotMatchRegularExpression('#(https?:)?//[a-z0-9][a-z0-9.-]*\.[a-z]{2,}#i', $code, $rel . ' external host');
		$this->assertDoesNotMatchRegularExpression('#[\'"`]https?:#i', $code, $rel);
		if (preg_match_all('/OC\.generateUrl\(\s*([\'"`])([^\'"`]*)/', $code, $m)) {
			foreach ($m[2] as $path) {
				$this->assertStringStartsWith('/apps/paperless_direct_search/', $path, $rel);
			}
		}
		// every fetch( must be fed by generateUrl, directly or via a variable assigned from it
		$fetches = preg_match_all('/\bfetch\s*\(/', $code);
		if ($fetches) {
			$this->assertGreaterThanOrEqual(1, preg_match_all('/OC\.generateUrl\(/', $code), $rel . ' fetch without generateUrl');
			preg_match_all('/\bfetch\s*\(\s*([^,)]*)/', $code, $args);
			foreach ($args[1] as $arg) {
				$arg = trim($arg);
				$this->assertTrue(
					str_starts_with($arg, 'OC.generateUrl(') || preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $arg) === 1,
					$rel . ' fetch target must be generateUrl(...) or a variable: ' . $arg,
				);
				if (preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $arg)) {
					$this->assertMatchesRegularExpression('/\b' . preg_quote($arg, '/') . '\s*=\s*OC\.generateUrl\(/', $code, $rel . ' variable ' . $arg . ' must come from generateUrl');
				}
			}
		}
	}

	#[DataProvider('jsProvider')]
	public function testJsSendsCsrfTokenAndNoCorsGames(string $rel): void {
		$code = self::jsCode(self::read($rel));
		$this->assertMatchesRegularExpression('/requesttoken/i', $code, $rel . ' must send the request token');
		$this->assertDoesNotMatchRegularExpression('/mode\s*:\s*[\'"]no-cors|credentials\s*:\s*[\'"]omit/', $code, $rel);
		$this->assertMatchesRegularExpression('/[\'"]POST[\'"]|[\'"]DELETE[\'"]/', $code, $rel);
	}

	public function testPersonalJsClearsTheTokenField(): void {
		$code = self::jsCode(self::read('js/personal.js'));
		$this->assertMatchesRegularExpression('/\.value\s*=\s*(\'\'|""|``)/', $code, 'token input must be cleared after submit');
		$this->assertMatchesRegularExpression('/[\'"]DELETE[\'"]/', $code);
	}

	// --------------------------------------------------------------- templates

	public static function templateProvider(): array {
		return [['templates/admin.php'], ['templates/personal.php']];
	}

	#[DataProvider('templateProvider')]
	public function testTemplatesEscapeEverything(string $rel): void {
		$src = self::read($rel);
		$this->assertStringNotContainsString('print_unescaped', $src, $rel);
		$this->assertDoesNotMatchRegularExpression('/<\?=/', $src, $rel . ' short echo');
		$this->assertDoesNotMatchRegularExpression('/\b(echo|print)\s*[\(\$\'"]/', $src, $rel . ' raw output');
		$this->assertDoesNotMatchRegularExpression('/\b(eval|include|require|file_get_contents|unserialize)\s*\(/', $src, $rel);
		$this->assertMatchesRegularExpression('/\bp\s*\(/', $src, $rel . ' must use p()');
		$this->assertDoesNotMatchRegularExpression('/<script\b/i', $src, $rel . ' no inline script');
		$this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $src, $rel . ' no inline handlers');
		$this->assertDoesNotMatchRegularExpression('/javascript:/i', $src, $rel);
		$this->assertDoesNotMatchRegularExpression('/<iframe|<object|<embed/i', $src, $rel);
		if (preg_match_all('/<a\b[^>]*target\s*=\s*["\']_blank["\'][^>]*>/i', $src, $m)) {
			foreach ($m[0] as $a) {
				$this->assertMatchesRegularExpression('/rel\s*=\s*["\'][^"\']*noopener/i', $a, $rel . ' target=_blank needs rel=noopener');
			}
		}
	}

	public function testAdminTemplateUsesItsParameters(): void {
		$src = self::read('templates/admin.php');
		foreach (['internalUrl', 'publicUrl', 'allowLocal', 'groups', 'allowHttp', 'cacheMissing'] as $k) {
			$this->assertStringContainsString($k, $src);
		}
	}

	public function testPersonalTemplateTokenFieldAndNoTokenVariable(): void {
		$src = self::read('templates/personal.php');
		$this->assertMatchesRegularExpression('/type\s*=\s*"password"/', $src);
		$this->assertMatchesRegularExpression('/autocomplete\s*=\s*"off"/', $src);
		$this->assertDoesNotMatchRegularExpression('/\$_\[\s*[\'"]token[\'"]\s*\]|\$token\b/', $src, 'template must never see a token');
		foreach (['configured', 'hasToken', 'needsRenewal', 'targetUrl', 'insecureTransport', 'autoSearch'] as $k) {
			$this->assertStringContainsString($k, $src);
		}
		$this->assertStringNotContainsString('/profile', $src, 'Paperless has no /profile route; 0.2.1 links to <linkBase>/ (A22)');
		$this->assertStringNotContainsString('linkBase', $src, 'A29: no link, the link base is not printed');
		$this->assertStringNotContainsString('<a ', $src, 'A29: no link');
		// the token field must not be pre-filled
		$this->assertDoesNotMatchRegularExpression('/type\s*=\s*"password"[^>]*\bvalue\s*=/i', $src);
		$this->assertDoesNotMatchRegularExpression('/\bvalue\s*=[^>]*type\s*=\s*"password"/i', $src);
	}

	// ------------------------------------------------------------------- misc

	public function testNoPersonalNamesAnywhereInShippedFiles(): void {
		$files = [];
		foreach (['lib', 'js', 'templates', 'img', 'appinfo', 'l10n', 'css'] as $d) {
			foreach (self::files($d, '') as $f) {
				$files[] = $d . '/' . $f;
			}
		}
		$this->assertNotEmpty($files);
		foreach ($files as $rel) {
			$s = self::read($rel);
			// Names that must never ship come from the environment, so the list itself is not published:
			// PDS_FORBIDDEN_NAMES="name1,name2" vendor/bin/phpunit
			foreach (array_filter(array_map('trim', explode(',', (string)getenv('PDS_FORBIDDEN_NAMES')))) as $name) {
				$this->assertDoesNotMatchRegularExpression('/\b' . preg_quote($name, '/') . '\b/i', $s, $rel . ' contains a forbidden name');
			}
			$this->assertDoesNotMatchRegularExpression('#[A-Za-z]:\\\\(Users|dev)\\\\|/home/[a-z]+/|/Users/[A-Za-z]+/#', $s, $rel . ' absolute local path');
		}
	}

	public function testComposerJsonHasNoRuntimeDependencies(): void {
		$p = self::root() . '/composer.json';
		$this->assertFileExists($p);
		$j = json_decode((string)file_get_contents($p), true, 32, JSON_THROW_ON_ERROR);
		$require = $j['require'] ?? [];
		$this->assertSame([], array_values(array_diff(array_keys($require), ['php'])), 'S10: no runtime packages besides php');
	}

	public function testNoNodeBuildArtifacts(): void {
		foreach (['package.json', 'package-lock.json', 'webpack.config.js', 'vite.config.js', 'rollup.config.js', 'src', 'node_modules'] as $n) {
			$this->assertFileDoesNotExist(self::root() . '/' . $n, 'S10: no npm/build step: ' . $n);
		}
	}

	public function testInfoXml(): void {
		$path = self::root() . '/appinfo/info.xml';
		$this->assertFileExists($path);
		$raw = (string)file_get_contents($path);
		$this->assertStringNotContainsString('<!ENTITY', $raw);
		$this->assertStringNotContainsString('<!DOCTYPE', $raw);
		$x = simplexml_load_string($raw, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOENT);
		$this->assertInstanceOf(\SimpleXMLElement::class, $x);

		$this->assertSame('paperless_direct_search', trim((string)$x->id));
		$this->assertSame('Paperless Direct Search', trim((string)$x->name));
		$this->assertSame('PaperlessDirectSearch', trim((string)$x->namespace));
		$this->assertMatchesRegularExpression('/^agpl/i', trim((string)$x->licence));
		$this->assertCount(1, $x->author);
		$this->assertSame('s20hubby', trim((string)$x->author[0]));
		$this->assertSame('0.3.1', trim((string)$x->version), 'spec A45');

		$nc = $x->dependencies->nextcloud;
		$this->assertSame('32', (string)$nc['min-version']);
		$this->assertSame('35', (string)$nc['max-version']);
		$this->assertSame('8.2', (string)$x->dependencies->php['min-version']);

		$steps = [];
		foreach ($x->{'repair-steps'}->uninstall->step ?? [] as $s) {
			$steps[] = trim((string)$s);
		}
		$this->assertSame(['OCA\PaperlessDirectSearch\Migration\RemoveTokensOnUninstall'], $steps);
	}

	public function testInfoXmlDeclaresNoUnneededSurface(): void {
		$x = simplexml_load_string((string)file_get_contents(self::root() . '/appinfo/info.xml'), \SimpleXMLElement::class, LIBXML_NONET);
		foreach (['background-jobs', 'commands', 'public', 'remote', 'activity', 'navigations', 'contactsmenu', 'trash', 'sabre', 'collaboration', 'cron', 'dav', 'webdav', 'two-factor-providers', 'logging', 'external'] as $tag) {
			$this->assertCount(0, $x->{$tag}, 'info.xml must not declare <' . $tag . '>');
		}
		$this->assertCount(0, $x->{'repair-steps'}->{'post-migration'} ?? [], 'only the uninstall step');
		$this->assertCount(0, $x->{'repair-steps'}->install ?? [], 'only the uninstall step');
		$this->assertCount(0, $x->{'repair-steps'}->{'live-migration'} ?? [], 'only the uninstall step');
	}

	public function testInfoXmlRegistersBothSettingsPages(): void {
		// Not stated verbatim in the spec, but section 12 requires the pages to exist and
		// IRegistrationContext (section 13) has no settings registration: info.xml is the only way.
		$x = simplexml_load_string((string)file_get_contents(self::root() . '/appinfo/info.xml'), \SimpleXMLElement::class, LIBXML_NONET);
		$this->assertSame('OCA\PaperlessDirectSearch\Settings\AdminSettings', trim((string)$x->settings->admin));
		$this->assertSame('OCA\PaperlessDirectSearch\Settings\PersonalSettings', trim((string)$x->settings->personal));
	}

	public static function finalClasses(): array {
		return array_map(static fn (string $c) => [$c], [
			'OCA\PaperlessDirectSearch\Service\UrlValidator',
			'OCA\PaperlessDirectSearch\Service\TokenValidator',
			'OCA\PaperlessDirectSearch\Service\TextSanitizer',
			'OCA\PaperlessDirectSearch\Service\ConfigService',
			'OCA\PaperlessDirectSearch\Service\PaperlessClient',
			'OCA\PaperlessDirectSearch\Service\RateLimiter',
			'OCA\PaperlessDirectSearch\Service\SearchSlots',
			'OCA\PaperlessDirectSearch\Model\Hit',
			'OCA\PaperlessDirectSearch\Model\Facet',
			'OCA\PaperlessDirectSearch\Listener\LoadNewTabScript',
			'OCA\PaperlessDirectSearch\Model\SearchPage',
		]);
	}

	#[DataProvider('finalClasses')]
	public function testSpecifiedClassesAreFinal(string $class): void {
		$this->assertTrue(class_exists($class), 'missing class ' . $class);
		$this->assertTrue((new \ReflectionClass($class))->isFinal(), $class);
	}
}
