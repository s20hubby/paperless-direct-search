<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Static;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec A16 and A24 (translations, 0.2.1: seven languages) and the l10n part of A18/A26. */
final class L10nTest extends TestCase {
	private const LANGS = ['de', 'de_DE', 'fr', 'es', 'it', 'nl', 'pl'];
	private const OTHER_LANGS = ['fr', 'es', 'it', 'nl', 'pl'];
	private const PLURAL_KEY = '_%n document in Paperless_::_%n documents in Paperless_';

	/** A24: exact pluralForm strings and the matching plural array length. */
	private const PLURAL_FORMS = [
		'de' => 'nplurals=2; plural=(n != 1);',
		'de_DE' => 'nplurals=2; plural=(n != 1);',
		'es' => 'nplurals=2; plural=(n != 1);',
		'it' => 'nplurals=2; plural=(n != 1);',
		'nl' => 'nplurals=2; plural=(n != 1);',
		'fr' => 'nplurals=2; plural=(n > 1);',
		'pl' => 'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
	];
	private const NPLURALS = ['de' => 2, 'de_DE' => 2, 'fr' => 2, 'es' => 2, 'it' => 2, 'nl' => 2, 'pl' => 3];

	/** A24: values may equal their English key only for these. German additionally keeps "Tag: %s" (bound by the table). */
	/** A24 + orchestrator decision 0.2.1: Paperless itself calls a tag "Tag" in every shipped language. */
	private const EQUAL_ALLOWED = ['Paperless', 'Paperless Direct Search', '…', '(optional)', 'Tag: %s'];
	/** Dutch: Paperless' own nl UI says "Correspondent". */
	private const EQUAL_ALLOWED_EXTRA = ['de' => ['Tag: %s'], 'de_DE' => ['Tag: %s'], 'nl' => ['Correspondent: %s']];

	private const K_PROFILE = 'Click your name in the top right corner and choose “My Profile”.';
	private const K_TOKEN = 'Next to “API Auth Token”, click the copy icon and paste the token here.';
	private const K_REGEN = 'Each person has exactly one token in Paperless; you cannot create more. Do not click “Regenerate auth token”: the old token stops working at once, also in other programs that already use it.';

	/** A24: Paperless' own labels, verbatim: [My Profile, API Auth Token, Regenerate auth token]. */
	private const LABELS = [
		'de' => ['Mein Profil', 'API-Authentifizierungstoken', 'Authentifizierungstoken neu generieren'],
		'de_DE' => ['Mein Profil', 'API-Authentifizierungstoken', 'Authentifizierungstoken neu generieren'],
		'fr' => ['Mon profil', 'Jeton d\'authentification d\'API', 'Régénérer le jeton d\'authentification'],
		'es' => ['Mi Perfil', 'Token de autenticación de la API', 'Volver a generar el token de autenticación'],
		'it' => ['Il mio profilo', 'Token di autenticazione API', 'Rigenera token di autenticazione'],
		'nl' => ['Mijn profiel', 'API authenticatie token', 'Authenticatie token opnieuw genereren'],
		'pl' => ['Mój profil', 'Token autoryzacyjny interfejsu API', 'Wygeneruj ponownie token autoryzacyjny'],
	];

	/** A24: quotation marks per language [open, close]; fr has no-break spaces (U+00A0) inside. */
	private const QUOTES = [
		'de' => ['„', '“'],
		'de_DE' => ['„', '“'],
		'fr' => ["«\u{A0}", "\u{A0}»"],
		'es' => ['«', '»'],
		'it' => ['«', '»'],
		'nl' => ['“', '”'],
		'pl' => ['„', '”'],
	];

	/**
	 * The German binding table: A16 minus the four removed source strings, plus the A24 rows.
	 * [source, de, de_DE or null when identical]. The plural row is [[singular, plural], [de singular, de plural], null].
	 */
	private const TABLE = [
		['A token is saved.', 'Ein Token ist gespeichert.', null],
		['API token', 'API-Token', null],
		['Allow this server to contact a local network address', 'Diesem Server erlauben, eine Adresse im lokalen Netz anzusprechen', null],
		['An administrator has not configured Paperless yet.', 'Paperless wurde noch nicht von einem Administrator eingerichtet.', null],
		['Enter your personal Paperless API token to search your documents from Nextcloud.', 'Gib dein persönliches Paperless-API-Token ein, um deine Dokumente aus Nextcloud heraus zu durchsuchen.', 'Geben Sie Ihr persönliches Paperless-API-Token ein, um Ihre Dokumente aus Nextcloud heraus zu durchsuchen.'],
		['No token saved.', 'Kein Token gespeichert.', null],
		['Paperless Direct Search', 'Paperless Direct Search', null],
		['Remove token', 'Token entfernen', null],
		['Save token', 'Token speichern', null],
		['Save', 'Speichern', null],
		['Search the full text of Paperless-ngx from Nextcloud. Results open in Paperless; nothing is copied.', 'Volltextsuche in Paperless-ngx aus Nextcloud heraus. Treffer öffnen sich in Paperless, nichts wird kopiert.', null],
		['The server address changed. Please enter your token again.', 'Die Serveradresse hat sich geändert. Bitte gib dein Token erneut ein.', 'Die Serveradresse hat sich geändert. Bitte geben Sie Ihr Token erneut ein.'],
		['The connection to Paperless is not encrypted (HTTP). Anyone listening on the network can read the access tokens. Use an HTTPS address instead.', 'Die Verbindung zu Paperless ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann die Zugangs-Tokens lesen. Stelle besser auf eine HTTPS-Adresse um.', 'Die Verbindung zu Paperless ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann die Zugangs-Tokens lesen. Stellen Sie besser auf eine HTTPS-Adresse um.'],
		['You are not allowed to use Paperless search.', 'Du darfst die Paperless-Suche nicht verwenden.', 'Sie dürfen die Paperless-Suche nicht verwenden.'],
		['Paperless', 'Paperless', null],
		['Invalid settings.', 'Ungültige Einstellungen.', null],
		['Paperless could not be reached.', 'Paperless ist nicht erreichbar.', null],
		['Please confirm your password: reload the page and try again.', 'Bitte bestätige dein Passwort: Lade die Seite neu und versuche es noch einmal.', 'Bitte bestätigen Sie Ihr Passwort: Laden Sie die Seite neu und versuchen Sie es noch einmal.'],
		['Removing failed.', 'Entfernen fehlgeschlagen.', null],
		['Saved.', 'Gespeichert.', null],
		['Saving failed.', 'Speichern fehlgeschlagen.', null],
		['The token was not accepted by Paperless.', 'Paperless hat das Token nicht angenommen.', null],
		['Token removed.', 'Token entfernt.', null],
		['You are not logged in.', 'Du bist nicht angemeldet.', 'Sie sind nicht angemeldet.'],
		['…', '…', null],
		['Tag: %s', 'Tag: %s', null],
		['Correspondent: %s', 'Korrespondent: %s', null],
		['Document type: %s', 'Dokumenttyp: %s', null],
		['Open in Paperless', 'In Paperless öffnen', null],
		['All results for “%s” in Paperless', 'Alle Treffer für „%s“ in Paperless', null],
		['Open the full result list in Paperless', 'Die vollständige Trefferliste in Paperless öffnen', null],
		[['%n document in Paperless', '%n documents in Paperless'], ['%n Dokument in Paperless', '%n Dokumente in Paperless'], null],
		// ---- A24 (new in 0.2.1)
		['Where do I find my token?', 'Wo finde ich mein Token?', null],
		['How to find your token', 'So findest du dein Token', 'So finden Sie Ihr Token'],
		['Open Paperless and sign in.', 'Öffne Paperless und melde dich an.', 'Öffnen Sie Paperless und melden Sie sich an.'],
		['Click your name in the top right corner and choose “My Profile”.', 'Klicke oben rechts auf deinen Namen und wähle „Mein Profil“.', 'Klicken Sie oben rechts auf Ihren Namen und wählen Sie „Mein Profil“.'],
		['Next to “API Auth Token”, click the copy icon and paste the token here.', 'Klicke beim Feld „API-Authentifizierungstoken“ auf das Kopieren-Symbol und füge das Token hier ein.', 'Klicken Sie beim Feld „API-Authentifizierungstoken“ auf das Kopieren-Symbol und fügen Sie das Token hier ein.'],
		['Each person has exactly one token in Paperless; you cannot create more. Do not click “Regenerate auth token”: the old token stops working at once, also in other programs that already use it.', 'Jede Person hat in Paperless genau ein Token, weitere lassen sich nicht anlegen. Klicke nicht auf „Authentifizierungstoken neu generieren“: Das alte Token wird sofort ungültig, auch in anderen Programmen, die es schon nutzen.', 'Jede Person hat in Paperless genau ein Token, weitere lassen sich nicht anlegen. Klicken Sie nicht auf „Authentifizierungstoken neu generieren“: Das alte Token wird sofort ungültig, auch in anderen Programmen, die es schon nutzen.'],
		['Paste the token from Paperless', 'Token aus Paperless einfügen', null],
		['Show token', 'Token anzeigen', null],
		['Hide token', 'Token verbergen', null],
		['For your safety the field stays empty even when a token is saved.', 'Zu deiner Sicherheit bleibt das Feld leer, auch wenn ein Token gespeichert ist.', 'Zu Ihrer Sicherheit bleibt das Feld leer, auch wenn ein Token gespeichert ist.'],
		['Each person enters their own Paperless token in their personal settings.', 'Jede Person trägt ihr eigenes Paperless-Token in den persönlichen Einstellungen ein.', null],
		['Unencrypted connection.', 'Unverschlüsselte Verbindung.', null],
		['Connection', 'Verbindung', null],
		['Internal Paperless URL', 'Interne Paperless-URL', null],
		['The Nextcloud server queries Paperless at this address. It must be reachable from the server, not from the browser.', 'Über diese Adresse fragt der Nextcloud-Server Paperless ab. Sie muss vom Server aus erreichbar sein, nicht vom Browser.', null],
		['Public Paperless URL', 'Öffentliche Paperless-URL', null],
		['(optional)', '(optional)', null],
		['Links to results are built with this address. Leave empty if it is the same as the internal one.', 'Mit dieser Adresse werden Links zu Treffern gebaut. Leer lassen, wenn sie mit der internen übereinstimmt.', null],
		['Needed when Paperless runs in your local network (for example 192.168.x.x). Without it, Nextcloud blocks such addresses to prevent misuse.', 'Nötig, wenn Paperless im lokalen Netz läuft (z. B. 192.168.x.x). Ohne diese Einstellung blockiert Nextcloud solche Adressen zum Schutz vor Missbrauch.', null],
		['Access', 'Zugriff', null],
		['Only members of these groups can use the Paperless search and save a token.', 'Nur Mitglieder dieser Gruppen können die Paperless-Suche nutzen und ein Token speichern.', null],
		['Allowed Nextcloud groups', 'Erlaubte Nextcloud-Gruppen', null],
		['What someone can see in Paperless is still decided by the permissions in Paperless.', 'Was jemand in Paperless sieht, bestimmen weiterhin die Rechte in Paperless.', null],
		['One group ID per line, as shown under Accounts. Empty = everyone may search.', 'Eine Gruppen-ID pro Zeile, wie unter Konten angezeigt. Leer = alle dürfen suchen.', null],
		// ---- A38 (new in 0.3.0)
		['This page needs JavaScript. Without it nothing can be saved.', 'Diese Seite braucht JavaScript. Ohne JavaScript lässt sich nichts speichern.', null],
		['Your token and your searches are sent to this address:', 'Dein Token und deine Suchbegriffe gehen an diese Adresse:', 'Ihr Token und Ihre Suchbegriffe gehen an diese Adresse:'],
		['This connection is not encrypted (HTTP). Anyone listening on the network can read your token and your searches.', 'Diese Verbindung ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann dein Token und deine Suchbegriffe lesen.', 'Diese Verbindung ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann Ihr Token und Ihre Suchbegriffe lesen.'],
		['The token has all rights of its Paperless account. Recommended: use an account that may only view documents.', 'Das Token hat alle Rechte seines Paperless-Kontos. Empfohlen: ein Konto, das Dokumente nur ansehen darf.', null],
		['The server address has changed. Reload the page and check it before you enter your token.', 'Die Serveradresse hat sich geändert. Lade die Seite neu und prüfe die Adresse, bevor du dein Token eingibst.', 'Die Serveradresse hat sich geändert. Laden Sie die Seite neu und prüfen Sie die Adresse, bevor Sie Ihr Token eingeben.'],
		['Search', 'Suche', null],
		['Ask Paperless on every search', 'Paperless bei jeder Suche mitfragen', null],
		['On: everything you type into the Nextcloud search is also sent to Paperless. Off: only searches that start with “pl:” are sent, for example “pl: invoice”.', 'An: Alles, was du in die Nextcloud-Suche eingibst, geht auch an Paperless. Aus: Nur Suchen, die mit „pl:“ beginnen, gehen an Paperless, zum Beispiel „pl: Rechnung“.', 'An: Alles, was Sie in die Nextcloud-Suche eingeben, geht auch an Paperless. Aus: Nur Suchen, die mit „pl:“ beginnen, gehen an Paperless, zum Beispiel „pl: Rechnung“.'],
		['Allow an unencrypted connection (HTTP)', 'Unverschlüsselte Verbindung (HTTP) erlauben', null],
		['Only needed when the internal address starts with http://. Tokens, search terms and results then cross the network in readable form.', 'Nur nötig, wenn die interne Adresse mit http:// beginnt. Tokens, Suchbegriffe und Treffer gehen dann lesbar durchs Netz.', null],
		['Please confirm the unencrypted connection (HTTP) or use an HTTPS address.', 'Bitte bestätige die unverschlüsselte Verbindung (HTTP) oder nutze eine HTTPS-Adresse.', 'Bitte bestätigen Sie die unverschlüsselte Verbindung (HTTP) oder nutzen Sie eine HTTPS-Adresse.'],
		['No memory cache.', 'Kein Zwischenspeicher.', null],
		['Nextcloud has no memory cache (APCu or Redis). Without one, the limits on the number of searches do not work.', 'Nextcloud hat keinen Zwischenspeicher (APCu oder Redis). Ohne ihn wirken die Grenzen für die Zahl der Suchen nicht.', null],
	];

	/** The one German value whose "Sie" is the pronoun for "die Adresse", not the formal address. */
	private const DE_SIE_EXEMPT = 'The Nextcloud server queries Paperless at this address. It must be reachable from the server, not from the browser.';

	// ---------------------------------------------------------------- helpers

	private static function read(string $rel): string {
		$p = PDS_APP_ROOT . '/' . $rel;
		if (!is_file($p)) {
			self::fail('missing file: ' . $rel);
		}
		return (string)file_get_contents($p);
	}

	/** @return list<string> relative paths below $dir, sorted */
	private static function walk(string $dir, string $ext): array {
		$base = PDS_APP_ROOT . '/' . $dir;
		if (!is_dir($base)) {
			return [];
		}
		$out = [];
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $f) {
			/** @var \SplFileInfo $f */
			if ($f->isFile() && strtolower($f->getExtension()) === $ext) {
				$out[] = $dir . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1));
			}
		}
		sort($out);
		return $out;
	}

	/** Unescapes the content of a PHP/JS string literal enough for the strings used here. */
	private static function unescape(string $s, string $quote): string {
		$s = (string)preg_replace_callback('/\\\\u\{([0-9A-Fa-f]+)\}|\\\\u([0-9A-Fa-f]{4})/', static fn (array $m) => mb_chr((int)hexdec($m[1] !== '' ? $m[1] : $m[2]), 'UTF-8'), $s);
		return strtr($s, ['\\\\' => '\\', '\\' . $quote => $quote]);
	}

	/**
	 * Every source string the app asks to translate, found the way the spec describes:
	 * t('paperless_direct_search', '...') in js, ->t('...') in php and templates, ->n('a', 'b', ...) as _a_::_b_.
	 *
	 * @return array<string, true>
	 */
	private static function sourceStrings(): array {
		$str = '(\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")';
		$found = [];
		$pick = static function (array $m, int $single, int $double): string {
			return ($m[$single] ?? '') !== '' || ($m[$double] ?? '') === ''
				? self::unescape($m[$single] ?? '', "'")
				: self::unescape($m[$double], '"');
		};
		foreach ([...self::walk('lib', 'php'), ...self::walk('templates', 'php')] as $rel) {
			$src = self::read($rel);
			if (preg_match_all('/->\s*t\(\s*' . $str . '/', $src, $m, PREG_SET_ORDER)) {
				foreach ($m as $x) {
					$found[$pick($x, 2, 3)] = true;
				}
			}
			if (preg_match_all('/->\s*n\(\s*' . $str . '\s*,\s*' . $str . '/', $src, $m, PREG_SET_ORDER)) {
				foreach ($m as $x) {
					$found['_' . $pick($x, 2, 3) . '_::_' . $pick($x, 5, 6) . '_'] = true;
				}
			}
		}
		foreach (self::walk('js', 'js') as $rel) {
			$src = self::read($rel);
			if (preg_match_all('/\bt\(\s*[\'"]paperless_direct_search[\'"]\s*,\s*' . $str . '/', $src, $m, PREG_SET_ORDER)) {
				foreach ($m as $x) {
					$found[$pick($x, 2, 3)] = true;
				}
			}
			if (preg_match_all('/\bn\(\s*[\'"]paperless_direct_search[\'"]\s*,\s*' . $str . '\s*,\s*' . $str . '/', $src, $m, PREG_SET_ORDER)) {
				foreach ($m as $x) {
					$found['_' . $pick($x, 2, 3) . '_::_' . $pick($x, 5, 6) . '_'] = true;
				}
			}
		}
		return $found;
	}

	/** @return array<string, string|list<string>> */
	private static function json(string $lang): array {
		$j = json_decode(self::read('l10n/' . $lang . '.json'), true, 16, JSON_THROW_ON_ERROR);
		self::assertIsArray($j);
		self::assertSame(['translations', 'pluralForm'], array_keys($j), $lang . '.json top-level keys');
		self::assertSame(self::PLURAL_FORMS[$lang], $j['pluralForm'], $lang . '.json pluralForm (A24, exact)');
		self::assertIsArray($j['translations']);
		return $j['translations'];
	}

	/** @return array<string, string|list<string>> */
	private static function js(string $lang): array {
		$raw = self::read('l10n/' . $lang . '.js');
		$ok = preg_match('/\AOC\.L10N\.register\(\s*"paperless_direct_search"\s*,\s*(\{.*\})\s*,\s*"' . preg_quote(self::PLURAL_FORMS[$lang], '/') . '"\s*\)\s*;\s*\z/s', $raw, $m);
		self::assertSame(1, $ok, $lang . '.js must be OC.L10N.register("paperless_direct_search", {...}, "' . self::PLURAL_FORMS[$lang] . '");');
		$body = (string)preg_replace('/,(\s*\})\z/', '$1', $m[1]); // tolerate a trailing comma, it is valid JS
		$t = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
		self::assertIsArray($t);
		return $t;
	}

	/** @return list<string> */
	private static function placeholders(string $s): array {
		preg_match_all('/%(?:\d+\$)?[sdn]/', $s, $m);
		sort($m[0]);
		return $m[0];
	}

	/** @return array<string, array{0: string|list<string>, 1: string|list<string>}> key => [de, de_DE] from TABLE */
	private static function expected(): array {
		$out = [];
		foreach (self::TABLE as [$src, $de, $dede]) {
			$key = is_array($src) ? '_' . $src[0] . '_::_' . $src[1] . '_' : $src;
			$out[$key] = [$de, $dede ?? $de];
		}
		return $out;
	}

	public static function langs(): array {
		return array_map(static fn (string $l) => [$l], self::LANGS);
	}

	public static function otherLangs(): array {
		return array_map(static fn (string $l) => [$l], self::OTHER_LANGS);
	}

	public static function deLangs(): array {
		return [['de'], ['de_DE']];
	}

	// ----------------------------------------------------------- file hygiene

	public function testExactlyTheSevenLanguagesOfA24Exist(): void {
		$files = [];
		$dir = PDS_APP_ROOT . '/l10n';
		$this->assertDirectoryExists($dir);
		foreach (new \DirectoryIterator($dir) as $f) {
			if (!$f->isDot()) {
				$files[] = $f->getFilename();
			}
		}
		sort($files);
		$expected = [];
		foreach (self::LANGS as $l) {
			$expected[] = $l . '.js';
			$expected[] = $l . '.json';
		}
		sort($expected);
		$this->assertSame($expected, $files, 'A24: de, de_DE, fr, es, it, nl, pl as .js + .json pairs, nothing else (English needs no file)');
	}

	public static function files(): array {
		$out = [];
		foreach (self::LANGS as $l) {
			foreach (['js', 'json'] as $e) {
				$out[$l . '.' . $e] = ['l10n/' . $l . '.' . $e];
			}
		}
		return $out;
	}

	#[DataProvider('files')]
	public function testFileIsUtf8WithoutBomWithLfOnly(string $rel): void {
		$raw = self::read($rel);
		$this->assertNotSame('', $raw);
		$this->assertStringStartsNotWith("\xEF\xBB\xBF", $raw, 'no BOM');
		$this->assertStringNotContainsString("\r", $raw, 'LF line endings only');
		$this->assertTrue(mb_check_encoding($raw, 'UTF-8'), 'valid UTF-8');
		$this->assertStringNotContainsString("\0", $raw);
		$this->assertDoesNotMatchRegularExpression('/\\\\u[0-9a-fA-F]{4}/', $raw, 'characters are written as UTF-8, not as \\u escapes');
	}

	public function testJsonFilesHaveNextcloudsShape(): void {
		foreach (self::LANGS as $l) {
			$raw = self::read('l10n/' . $l . '.json');
			$this->assertMatchesRegularExpression('/\A\{\s*"translations"\s*:\s*\{\n/', $raw, $l . '.json start');
			$this->assertMatchesRegularExpression('/\n\s*\}\s*,\s*"pluralForm"\s*:\s*"' . preg_quote(self::PLURAL_FORMS[$l], '/') . '"\s*\}\s*\z/', $raw, $l . '.json end');
		}
	}

	public function testJsFilesHaveNextcloudsShape(): void {
		foreach (self::LANGS as $l) {
			$raw = self::read('l10n/' . $l . '.js');
			$this->assertMatchesRegularExpression('/\AOC\.L10N\.register\(\n\s*"paperless_direct_search",\n\s*\{\n/', $raw, $l . '.js start');
			$this->assertMatchesRegularExpression('/\n\s*\},\n"' . preg_quote(self::PLURAL_FORMS[$l], '/') . '"\);\s*\z/', $raw, $l . '.js end');
			$this->assertStringNotContainsString('eval(', $raw);
			$this->assertStringNotContainsString('<script', $raw);
		}
	}

	#[DataProvider('langs')]
	public function testPluralFormIsExactAndTheArrayLengthMatches(string $lang): void {
		$j = json_decode(self::read('l10n/' . $lang . '.json'), true, 16, JSON_THROW_ON_ERROR);
		$this->assertSame(self::PLURAL_FORMS[$lang], $j['pluralForm'], $lang . ' pluralForm');
		$this->assertSame(1, preg_match('/^nplurals=(\d+);/', $j['pluralForm'], $m));
		$this->assertSame(self::NPLURALS[$lang], (int)$m[1]);
		$plural = $j['translations'][self::PLURAL_KEY] ?? null;
		$this->assertIsArray($plural, $lang . ': the plural entry is a list');
		$this->assertTrue(array_is_list($plural));
		$this->assertCount(self::NPLURALS[$lang], $plural, $lang . ': plural array length == nplurals');
		self::js($lang); // the .js file carries the same pluralForm string (checked inside)
	}

	#[DataProvider('langs')]
	public function testJsAndJsonOfOneLanguageMapIdentically(string $lang): void {
		$j = self::json($lang);
		$s = self::js($lang);
		$this->assertSame($j, $s, 'identical mapping, also in order');
	}

	public function testNoDuplicateKeysInTheRawFiles(): void {
		foreach (self::LANGS as $l) {
			foreach (['js', 'json'] as $e) {
				$raw = self::read('l10n/' . $l . '.' . $e);
				preg_match_all('/^\s*"((?:[^"\\\\]|\\\\.)*)"\s*:/m', $raw, $m);
				$keys = array_filter($m[1], static fn (string $k) => $k !== 'translations');
				$this->assertSame(count($keys), count(array_unique($keys)), $l . '.' . $e . ' has a duplicate key (json_decode would hide it)');
			}
		}
	}

	public function testReuseTomlCoversTheL10nFiles(): void {
		$t = self::read('REUSE.toml');
		$this->assertMatchesRegularExpression('#["\']l10n/\*\*["\']#', $t, 'REUSE.toml must cover l10n/** (json/js carry no SPDX header)');
		$this->assertSame(1, preg_match_all('/SPDX-FileCopyrightText\s*=\s*"([^"]*)"/', $t, $m));
		$this->assertSame('2026 s20hubby', $m[1][0]);
		foreach (self::LANGS as $l) {
			$this->assertStringNotContainsString('SPDX', self::read('l10n/' . $l . '.json'), 'JSON cannot carry a header');
		}
	}

	// -------------------------------------------------------------- key sets

	public function testTheScannerFindsTheStringsItShould(): void {
		$found = self::sourceStrings();
		$this->assertArrayHasKey('Paperless', $found, 'PaperlessSearchProvider::getName');
		$this->assertArrayHasKey('Save', $found, 'admin template');
		$this->assertArrayHasKey('Saved.', $found, 'js');
		$this->assertArrayHasKey('Tag: %s', $found, 'provider');
		$this->assertArrayHasKey(self::PLURAL_KEY, $found, 'provider n()');
		$this->assertArrayHasKey('All results for “%s” in Paperless', $found, 'provider');
		$this->assertArrayHasKey('Where do I find my token?', $found, 'personal template (0.2.1)');
		$this->assertArrayHasKey('Connection', $found, 'admin template (0.2.1)');
		$this->assertArrayHasKey('Show token', $found, 'personal.js (0.2.1)');
		$this->assertArrayHasKey('Hide token', $found, 'personal.js (0.2.1)');
		$this->assertArrayHasKey(self::K_REGEN, $found, 'personal template (0.2.1), with typographic quotes');
		$this->assertArrayNotHasKey('Where do I create a token?', $found, 'removed in 0.2.1');
		foreach (['Search', 'No memory cache.', 'Please confirm the unencrypted connection (HTTP) or use an HTTPS address.', 'The server address has changed. Reload the page and check it before you enter your token.', 'This page needs JavaScript. Without it nothing can be saved.'] as $new) {
			$this->assertArrayHasKey($new, $found, '0.3.0: ' . $new);
		}
		$this->assertGreaterThanOrEqual(68, count($found));
	}

	#[DataProvider('langs')]
	public function testKeySetEqualsTheSourceStringsOfLibTemplatesAndJs(string $lang): void {
		$expected = array_keys(self::sourceStrings());
		$keys = array_keys(self::json($lang));
		sort($expected);
		sort($keys);
		$this->assertSame([], array_values(array_diff($expected, $keys)), $lang . ': source strings without translation');
		$this->assertSame([], array_values(array_diff($keys, $expected)), $lang . ': keys that no source uses ("no other keys")');
		$this->assertSame($expected, $keys);
	}

	#[DataProvider('langs')]
	public function testTheBindingTableCoversExactlyTheKeys(string $lang): void {
		$keys = array_keys(self::json($lang));
		$table = array_keys(self::expected());
		sort($keys);
		sort($table);
		$this->assertSame($table, $keys);
		$this->assertCount(count(self::TABLE), self::expected(), 'no duplicate rows in the table');
	}

	// ------------------------------------------------------------- the values

	#[DataProvider('langs')]
	public function testEveryValueIsNonEmptyAndKeepsThePlaceholdersOfItsKey(string $lang): void {
		foreach (self::json($lang) as $key => $value) {
			if ($key === self::PLURAL_KEY) {
				$this->assertIsArray($value, $lang . ': plural entry is a list');
				$this->assertCount(self::NPLURALS[$lang], $value, 'nplurals');
				$this->assertTrue(array_is_list($value));
				foreach ($value as $i => $form) {
					$this->assertIsString($form);
					$this->assertNotSame('', trim($form), $lang . ' plural form ' . $i);
					$this->assertSame(['%n'], self::placeholders($form), $lang . ' plural form ' . $i . ' keeps %n exactly once');
					$this->assertDoesNotMatchRegularExpression('/[{<>]/', $form, $lang . ' plural form ' . $i);
				}
				continue;
			}
			$this->assertIsString($value, $lang . ': ' . $key);
			$this->assertNotSame('', trim($value), $lang . ': empty value for ' . $key);
			$this->assertSame(self::placeholders((string)$key), self::placeholders($value), $lang . ': placeholders of ' . $key);
			foreach (['<', '>', '{'] as $bad) {
				$this->assertStringNotContainsString($bad, $value, $lang . ': "' . $bad . '" in the value of ' . $key . ' (values are shown as text, no markup)');
			}
			$this->assertSame($value, trim($value), $lang . ': leading/trailing whitespace in the value of ' . $key);
		}
	}

	#[DataProvider('langs')]
	public function testNoValueEqualsItsKeyExceptTheAllowList(string $lang): void {
		$allowed = array_merge(self::EQUAL_ALLOWED, self::EQUAL_ALLOWED_EXTRA[$lang] ?? []);
		foreach (self::json($lang) as $key => $value) {
			if (is_string($value) && !in_array((string)$key, $allowed, true)) {
				$this->assertNotSame((string)$key, $value, $lang . ': value left untranslated: ' . $key);
			}
		}
		if (is_array($v = self::json($lang)[self::PLURAL_KEY] ?? null)) {
			$this->assertNotSame(['%n document in Paperless', '%n documents in Paperless'], $v, $lang . ': plural left untranslated');
		}
	}

	#[DataProvider('otherLangs')]
	public function testNoValueIsCopiedFromTheGermanFile(string $lang): void {
		$de = self::json('de');
		// Genuine homographs: Dutch "Token verbergen" is the same words as German.
		$allowed = array_merge(self::EQUAL_ALLOWED, $lang === 'nl' ? ['Hide token', 'Internal Paperless URL'] : []);
		foreach (self::json($lang) as $key => $value) {
			if (is_string($value) && !in_array((string)$key, $allowed, true)) {
				$this->assertNotSame($de[$key] ?? null, $value, $lang . ': identical to the German value for ' . $key);
			}
		}
	}

	#[DataProvider('langs')]
	public function testProductNamesStay(string $lang): void {
		foreach (self::json($lang) as $key => $value) {
			if (!is_string($value)) {
				continue;
			}
			foreach (['Paperless-ngx', 'Nextcloud', 'HTTPS', 'HTTP', 'URL', 'API', 'Paperless'] as $name) {
				if (preg_match('/(?<![A-Za-z-])' . preg_quote($name, '/') . '(?![A-Za-z])/', (string)$key)) {
					$this->assertStringContainsString($name, $value, $lang . ': product name "' . $name . '" must stay in the value of ' . $key);
				}
			}
		}
	}

	#[DataProvider('langs')]
	public function testPluralEntryKeepsPaperlessAndTheCountPlaceholder(string $lang): void {
		foreach (self::json($lang)[self::PLURAL_KEY] as $form) {
			$this->assertStringContainsString('Paperless', $form);
			$this->assertSame(1, substr_count($form, '%n'));
		}
	}

	#[DataProvider('langs')]
	public function testPunctuationCharactersOfTheKeyAreKeptExactly(string $lang): void {
		[$open, $close] = self::QUOTES[$lang];
		foreach (self::json($lang) as $key => $value) {
			if (!is_string($value)) {
				continue;
			}
			if ($key === '…') {
				$this->assertSame('…', $value);
			}
			if (str_contains((string)$key, '“')) {
				$n = substr_count((string)$key, '“');
				$this->assertSame($n, substr_count($value, $open), $lang . ': opening quote ' . json_encode($open, JSON_UNESCAPED_UNICODE) . ' x' . $n . ' for ' . $key);
				$this->assertSame($n, substr_count($value, $close), $lang . ': closing quote ' . json_encode($close, JSON_UNESCAPED_UNICODE) . ' x' . $n . ' for ' . $key);
				$this->assertStringNotContainsString('"', $value, $lang . ': no straight double quotes in ' . $key);
				if ($lang === 'de' || $lang === 'de_DE') {
					$this->assertStringNotContainsString('”', $value, $lang . ': ' . $key);
				}
				if ($lang === 'fr') {
					$this->assertDoesNotMatchRegularExpression('/«(?!\x{00A0})|(?<!\x{00A0})»/u', $value, 'fr: no-break spaces inside « »');
				}
			}
		}
	}

	// ---------------------------------------------- Paperless labels (A24, A26)

	public static function labelRows(): array {
		$out = [];
		foreach (self::LANGS as $l) {
			foreach ([[0, self::K_PROFILE, 'My Profile'], [1, self::K_TOKEN, 'API Auth Token'], [2, self::K_REGEN, 'Regenerate auth token']] as [$i, $key, $what]) {
				$out[$l . ': ' . $what] = [$l, $i, $key];
			}
		}
		return $out;
	}

	#[DataProvider('labelRows')]
	public function testPaperlessLabelAppearsVerbatimInItsQuotesInTheMatchingKey(string $lang, int $i, string $key): void {
		$label = self::LABELS[$lang][$i];
		[$open, $close] = self::QUOTES[$lang];
		foreach (['json' => self::json($lang), 'js' => self::js($lang)] as $format => $map) {
			$this->assertArrayHasKey($key, $map, $lang . '.' . $format);
			$this->assertStringContainsString($open . $label . $close, $map[$key], $lang . '.' . $format . ': the Paperless label ' . $open . $label . $close . ' must appear verbatim');
		}
	}

	// ------------------------------------------------------------- the register

	public function testInformalAndFormalAddressAreNotMixedUp(): void {
		foreach (self::json('de') as $key => $value) {
			if (is_string($value) && $key !== self::DE_SIE_EXEMPT) {
				$this->assertDoesNotMatchRegularExpression('/\b(Sie|Ihr|Ihre|Ihren|Ihnen|Ihrem|Ihrer)\b/u', $value, 'de must use "du": ' . $key);
			}
		}
		// the one exemption: "Sie muss vom Server aus erreichbar sein" refers to the address, and must be there
		$this->assertArrayHasKey(self::DE_SIE_EXEMPT, self::json('de'));
		$this->assertStringContainsString('Sie muss', (string)(self::json('de')[self::DE_SIE_EXEMPT] ?? ''));
		foreach (self::json('de_DE') as $key => $value) {
			if (is_string($value)) {
				$this->assertDoesNotMatchRegularExpression('/\b(du|dein|deine|deinen|deinem|deiner|dich|dir|gib|nutze|darfst|bestätige|versuche|lade|öffne|melde|klicke|wähle|füge)\b/u', $value, 'de_DE must use "Sie": ' . $key);
			}
		}
	}

	public function testDeDeUsesSieWhereTheNewStringsAddressTheUser(): void {
		$deDe = self::json('de_DE');
		foreach (['Open Paperless and sign in.', self::K_PROFILE, self::K_TOKEN, self::K_REGEN, 'For your safety the field stays empty even when a token is saved.', 'How to find your token',
			'Your token and your searches are sent to this address:', 'The server address has changed. Reload the page and check it before you enter your token.',
			'Please confirm the unencrypted connection (HTTP) or use an HTTPS address.'] as $key) {
			$this->assertArrayHasKey($key, $deDe, 'de_DE: ' . $key);
			$this->assertMatchesRegularExpression('/\b(Sie|Ihr|Ihre|Ihren|Ihnen|Ihrem|Ihrer)\b/u', (string)$deDe[$key], 'de_DE: ' . $key);
		}
	}

	public function testRegisterOfTheOtherLanguages(): void {
		// negative checks for the wrong register: fr "vous" (not tu), es "tú" (not usted), nl "je" (not u), pl informal (not Pan/Pani)
		$wrong = [
			'fr' => '/\b(tu|ton|toi|tes)\b/iu',
			'es' => '/\b(usted|ustedes)\b/iu',
			'nl' => '/(?<![\p{L}-])u(?![\p{L}-])/u',
			'pl' => '/\b(Pan|Pani|Panu|Pana|Państwo|Państwa)\b/u',
		];
		foreach ($wrong as $lang => $re) {
			foreach (self::json($lang) as $key => $value) {
				foreach ((array)$value as $v) {
					$this->assertDoesNotMatchRegularExpression($re, (string)$v, $lang . ': wrong register in the value of ' . $key);
				}
			}
		}
		$this->assertArrayHasKey('Open Paperless and sign in.', self::json('fr'));
		$this->assertMatchesRegularExpression('/\bvous\b/iu', (string)(self::json('fr')['Open Paperless and sign in.'] ?? ''), 'fr addresses the user with "vous"');
	}

	/** A38: "pl:" is never translated, the example word after it is. */
	#[DataProvider('langs')]
	public function testThePrefixStaysAndTheExampleWordIsTranslated(string $lang): void {
		$key = 'On: everything you type into the Nextcloud search is also sent to Paperless. Off: only searches that start with “pl:” are sent, for example “pl: invoice”.';
		foreach ([self::json($lang), self::js($lang)] as $map) {
			$this->assertArrayHasKey($key, $map, $lang);
			$value = (string)$map[$key];
			$this->assertSame(2, substr_count($value, 'pl:'), $lang . ': "pl:" twice, untranslated');
			$this->assertDoesNotMatchRegularExpression('/pl:[\s\x{00A0}]*invoice/iu', $value, $lang . ': translate the example word');
			$this->assertMatchesRegularExpression('/pl: \p{L}{3,}/u', $value, $lang . ': an example "pl: <word>"');
		}
		$http = 'Only needed when the internal address starts with http://. Tokens, search terms and results then cross the network in readable form.';
		$this->assertStringContainsString('http://', (string)(self::json($lang)[$http] ?? ''), $lang);
	}

	// ----------------------------------------------------- the German binding

	public static function tableRows(): array {
		$out = [];
		foreach (self::TABLE as [$src, $de, $dede]) {
			$name = is_array($src) ? 'plural: ' . $src[0] : $src;
			$out[mb_substr($name, 0, 70)] = [$src, $de, $dede];
		}
		return $out;
	}

	#[DataProvider('tableRows')]
	public function testBindingTranslationsAreExact(string|array $src, string|array $de, string|array|null $dede): void {
		$key = is_array($src) ? '_' . $src[0] . '_::_' . $src[1] . '_' : $src;
		$expectedDe = $de;
		$expectedDeDe = $dede ?? $de;
		foreach (['json', 'js'] as $format) {
			$deMap = $format === 'json' ? self::json('de') : self::js('de');
			$deDeMap = $format === 'json' ? self::json('de_DE') : self::js('de_DE');
			$this->assertArrayHasKey($key, $deMap, 'de.' . $format);
			$this->assertArrayHasKey($key, $deDeMap, 'de_DE.' . $format);
			$this->assertSame($expectedDe, $deMap[$key], 'de.' . $format . ' ' . $key);
			$this->assertSame($expectedDeDe, $deDeMap[$key], 'de_DE.' . $format . ' ' . $key);
		}
	}

	public function testTheFourRemovedA16RowsAreNotInTheTable(): void {
		$keys = array_keys(self::expected());
		foreach (['Where do I create a token?', 'Internal Paperless URL (used by the server)', 'Public Paperless URL (used for links, optional)', 'Allowed groups, one per line (empty = all users)'] as $removed) {
			$this->assertNotContains($removed, $keys);
			foreach (self::LANGS as $l) {
				$this->assertArrayNotHasKey($removed, self::json($l), $l . ': removed source string must not stay as a key');
			}
		}
	}

	public function testDeAndDeDeDifferOnlyInTheRowsTheTableMarks(): void {
		$de = self::json('de');
		$deDe = self::json('de_DE');
		$differing = [];
		foreach ($de as $key => $value) {
			if (($deDe[$key] ?? null) !== $value) {
				$differing[] = $key;
			}
		}
		$marked = [];
		foreach (self::TABLE as [$src, , $dede]) {
			if ($dede !== null) {
				$marked[] = is_array($src) ? '_' . $src[0] . '_::_' . $src[1] . '_' : $src;
			}
		}
		sort($differing);
		sort($marked);
		$this->assertSame($marked, $differing);
		$this->assertCount(17, $marked, 'seventeen rows differ between informal and formal German (six of A16, six of A24, five of A38)');
	}
}
