# Paperless Direct Search — specification v1.0

Nextcloud app. Searches the full text of a Paperless-ngx instance from Nextcloud's unified
search. A hit opens the document **in Paperless**. Nothing is copied into Nextcloud.

This document is the single source of truth for two independent builders: one writes the
code, one writes the tests. Neither sees the other's work. **Every name, signature, constant,
route, error code and behaviour below is binding.** Where the spec says MUST, a test will
check it. Where something is not specified, choose the most restrictive safe option and do
not add features.

## 0. Threat model (read first)

Design from the view of a skilled attacker (CCC). Assets and attackers:

| Asset | Why it matters |
|---|---|
| Each user's Paperless API token | Grants that user's full Paperless rights (read, edit, delete). Paperless tokens do not expire. |
| Paperless documents | Private family documents. |
| The internal network | Nextcloud's server sits in a LAN with other services (Home Assistant, hypervisor). |

| Attacker | Capability |
|---|---|
| A1 Anonymous internet | Reaches Nextcloud through a reverse tunnel. |
| A2 Logged-in Nextcloud user | Calls any authenticated endpoint directly, scripts the OCS search API, sends arbitrary parameters and cursors. |
| A3 Hijacked session (XSS elsewhere, stolen cookie) | Acts as a user but does not know the password. |
| A4 Malicious Nextcloud admin / admin session | Changes app settings. |
| A5 Hostile content inside Paperless | Paperless auto-ingests e-mail attachments: titles, OCR text and highlights are attacker-controlled. |
| A6 Compromised/spoofed Paperless endpoint or MITM on LAN HTTP | Returns arbitrary status codes, headers, redirects, huge or malformed bodies. |

Security requirements (each maps to tests):

- **S1 No SSRF.** The server only ever requests `<internal_url>/api/...` built from the admin-set URL. No URL from a user, a cursor, or a Paperless response is ever requested. `next`/`previous` links in responses are never followed. Redirects are never followed (`allow_redirects => false`) on every request.
- **S2 Local address exception is scoped.** `allow_local` is passed per request as Guzzle option `'nextcloud' => ['allow_local_address' => bool]`. The app never reads or writes the system config `allow_local_remote_servers`.
- **S3 Tokens are bound to the URL they were saved for.** A token is stored together with `sha256(internal_url)`. If the admin later changes the internal URL, stored tokens are not sent anywhere until the user saves the token again (defeats A4 redirecting everyone's tokens to an attacker host).
- **S4 Tokens never leave the server.** Never in responses, initial state, templates, logs, exception messages or notifications. The UI only learns booleans.
- **S5 Only plain text reaches clients.** Titles and excerpts from Paperless are reduced to plain text; links are built only from the admin-set public URL plus an integer document id.
- **S6 Strict input.** Token charset is restricted (no header injection). Search term, page and limit are bounded. Cursors are integers in a range.
- **S7 Endpoints.** No `#[PublicPage]`, no `#[NoCSRFRequired]`, no `#[NoTwoFactorRequired]`. Admin endpoint admin-only. Token save requires password confirmation (defeats A3). Rate limits on every controller method.
- **S8 Bounded resources.** Timeouts, response size cap, per-user search rate limit, page size cap.
- **S9 Fail closed and quiet.** Any error → empty result for the search, a generic error code for the UI. Logs contain at most the HTTP status code or the exception class name, never token, search term, URL query or response body.
- **S10 No dependencies at runtime.** Only PHP and Nextcloud OCP. No composer runtime packages, no npm, no build step, no external hosts, no telemetry.

## 1. Identity and layout

- App id: `paperless_direct_search`
- Namespace: `OCA\PaperlessDirectSearch`
- Display name: `Paperless Direct Search`
- Licence: AGPL-3.0-or-later. Author: `s20hubby` (never any other name).
- Nextcloud: min-version 32, max-version 35. PHP >= 8.2. `declare(strict_types=1);` in every PHP file.
- Every PHP file starts with SPDX header:
  `// SPDX-FileCopyrightText: 2026 s20hubby` and `// SPDX-License-Identifier: AGPL-3.0-or-later`

```
appinfo/info.xml
lib/AppInfo/Application.php
lib/Controller/AdminController.php
lib/Controller/PersonalController.php
lib/Listener/UserDeletedListener.php
lib/Migration/RemoveTokensOnUninstall.php
lib/Search/PaperlessSearchProvider.php
lib/Service/ConfigService.php
lib/Service/PaperlessClient.php
lib/Service/PaperlessException.php
lib/Service/RateLimiter.php
lib/Service/TextSanitizer.php
lib/Service/TokenValidator.php
lib/Service/UrlValidator.php
lib/Model/Hit.php
lib/Model/SearchPage.php
lib/Settings/AdminSettings.php
lib/Settings/PersonalSettings.php
templates/admin.php
templates/personal.php
js/admin.js
js/personal.js
img/app.svg
img/app-dark.svg
```

Routes are declared with PHP attributes (`#[FrontpageRoute]`), there is no `appinfo/routes.php`.

## 2. Constants

In `OCA\PaperlessDirectSearch\AppInfo\Application`:

```php
public const APP_ID = 'paperless_direct_search';
```

In `ConfigService`:

```php
public const KEY_INTERNAL_URL = 'internal_url';   // IAppConfig string
public const KEY_PUBLIC_URL   = 'public_url';     // IAppConfig string
public const KEY_ALLOW_LOCAL  = 'allow_local';    // IAppConfig bool
public const KEY_GROUPS       = 'allowed_groups'; // IAppConfig array (list<string>)
public const USER_KEY_URL_HASH = 'token_url_hash'; // IConfig user value
public const CREDENTIAL_ID    = 'paperless_direct_search.token'; // ICredentialsManager identifier
```

In `PaperlessClient`:

```php
public const CONNECT_TIMEOUT = 3;           // seconds
public const TIMEOUT = 8;                   // seconds
public const MAX_BODY_BYTES = 2_000_000;    // larger bodies → PaperlessException('too_large')
public const MAX_PAGE_SIZE = 10;
```

In `PaperlessSearchProvider`:

```php
public const PROVIDER_ID = 'paperless_direct_search';
public const MIN_TERM_LENGTH = 3;   // after trim, in characters (mb_strlen)
public const MAX_TERM_LENGTH = 200; // longer → empty result, no request
public const MAX_PAGE = 50;
public const TITLE_MAX = 200;
public const EXCERPT_MAX = 240;
```

In `RateLimiter`:

```php
public const LIMIT = 30;   // searches
public const PERIOD = 60;  // seconds, per user
```

## 3. Value classes

`OCA\PaperlessDirectSearch\Model\Hit` — `final`, readonly promoted properties:

```php
public function __construct(
    public readonly int $id,          // > 0
    public readonly string $title,    // plain text, already sanitized
    public readonly ?string $created, // 'YYYY-MM-DD' or null
    public readonly string $excerpt,  // plain text, already sanitized, may be ''
) {}
```

`OCA\PaperlessDirectSearch\Model\SearchPage` — `final`:

```php
/** @param list<Hit> $hits */
public function __construct(
    public readonly array $hits,
    public readonly bool $hasMore,
) {}
```

`OCA\PaperlessDirectSearch\Service\PaperlessException extends \RuntimeException` — constructed
with a **reason code** as message. Allowed reason codes (exact strings):
`not_configured`, `unreachable`, `unauthorized`, `http_error`, `redirect`, `too_large`,
`invalid_response`. The message MUST be exactly the code (never a URL, token or body). Public
method `reason(): string` returns it.

## 4. UrlValidator

`final class UrlValidator` with one static method:

```php
/** @throws \InvalidArgumentException */
public static function normalize(string $url): string
```

Rules, in order:
1. Trim whitespace. Empty → exception.
2. Length > 2048 → exception.
3. Any ASCII control character or whitespace inside → exception.
4. `parse_url` must succeed and yield `scheme` and `host`.
5. Scheme, lowercased, MUST be `http` or `https`.
6. `user`, `pass`, `query`, `fragment` present (even empty, i.e. a literal `?` or `#` or `@` in the authority) → exception.
7. Path may be present (subpath installs). Remove trailing slashes from the path.
8. Return `scheme://host[:port][path]` with scheme and host lowercased, path unchanged except trailing slashes removed. IPv6 hosts keep brackets.

Examples: `" HTTP://192.0.2.10:8000/ "` → `http://192.0.2.10:8000`;
`https://paperless.example.org/sub/` → `https://paperless.example.org/sub`;
rejected: `ftp://x`, `http://user:pw@x`, `http://x/?a=1`, `http://x/#f`, `javascript:alert(1)`, `//x`, `http:///path`, `http://x/a b`.

## 5. TokenValidator

```php
final class TokenValidator {
    public static function isValid(string $token): bool
}
```
True iff `preg_match('/^[A-Za-z0-9]{20,128}$/D', $token) === 1`. (Paperless tokens are 40 hex chars; the `D` modifier forbids a trailing newline.)

## 6. TextSanitizer

```php
final class TextSanitizer {
    public static function toPlain(string $input, int $maxLength): string
}
```
Steps, in order:
1. If not valid UTF-8 → convert with `mb_convert_encoding($s, 'UTF-8', 'UTF-8')` (invalid bytes replaced).
2. `strip_tags`.
3. `html_entity_decode(..., ENT_QUOTES | ENT_HTML5, 'UTF-8')`.
4. `strip_tags` again (decoded entities may have formed tags).
5. Remove all characters in Unicode category Cc and Cf except none (i.e. remove every control and format char, including `\r`, `\n`, `\t`, U+200B–U+200F, U+202A–U+202E, U+2066–U+2069, U+FEFF), replacing runs of removed whitespace-like controls (`\r`, `\n`, `\t`) with a single space first.
6. Collapse runs of whitespace to a single space, trim.
7. Replace every `<` with `‹` (U+2039) and every `>` with `›` (U+203A) — defence in depth for clients that might render markup.
8. If `mb_strlen > $maxLength`: cut to `$maxLength - 1` characters and append `…` (U+2026). Result length is then exactly `$maxLength`.

## 7. ConfigService

```php
final class ConfigService {
    public function __construct(
        IAppConfig $appConfig,             // OCP\IAppConfig
        IConfig $config,                   // OCP\IConfig (user values only)
        ICredentialsManager $credentials,  // OCP\Security\ICredentialsManager
    ) {}

    public function getInternalUrl(): string;   // '' if unset
    public function getPublicUrl(): string;     // '' if unset → callers fall back to internal URL
    public function getLinkBaseUrl(): string;   // public URL if set, else internal URL, else ''
    public function allowLocal(): bool;         // default false
    /** @return list<string> */
    public function getAllowedGroups(): array;  // default []
    public function isConfigured(): bool;       // internal URL non-empty

    /** @param list<string> $groups @throws \InvalidArgumentException */
    public function saveAdmin(string $internalUrl, string $publicUrl, bool $allowLocal, array $groups): void;

    /** @throws \InvalidArgumentException */
    public function saveToken(string $userId, string $token): void;
    public function deleteToken(string $userId): void;
    public function getToken(string $userId): ?string;
    public function hasToken(string $userId): bool;          // a token is stored (bound or not)
    public function tokenNeedsRenewal(string $userId): bool; // stored but bound to another URL
}
```

Behaviour:
- `saveAdmin`: internal URL MUST be non-empty and pass `UrlValidator::normalize`. Public URL may be `''`; otherwise normalized. Groups: each must match `/^[^\x00-\x1F\x7F]{1,64}$/u`, duplicates removed, order kept, max 20 entries; otherwise exception. Writes via `setValueString`, `setValueBool`, `setValueArray` on `IAppConfig` with app id `paperless_direct_search`. Tokens stay stored; they become unbound automatically if the URL hash changed (S3).
- `saveToken`: requires `isConfigured()` (else `\InvalidArgumentException('not_configured')`) and `TokenValidator::isValid` (else `\InvalidArgumentException('invalid_token')`). Stores via `$credentials->store($userId, CREDENTIAL_ID, $token)` and sets user value `USER_KEY_URL_HASH` = `hash('sha256', getInternalUrl())`.
- `deleteToken`: `$credentials->delete($userId, CREDENTIAL_ID)` and `deleteUserValue(..., USER_KEY_URL_HASH)`.
- `getToken`: returns null when not configured, when no credential is stored, when the stored value is not a string or fails `TokenValidator::isValid`, when the user value hash is missing, or when it differs from `hash('sha256', getInternalUrl())` (compare with `hash_equals`). Any `\Throwable` from the credentials manager → null (no rethrow; nothing logged except the exception class).
- `hasToken`: credential retrievable and non-empty string. `tokenNeedsRenewal`: `hasToken() && getToken() === null`.

## 8. PaperlessClient

```php
final class PaperlessClient {
    public function __construct(
        IClientService $clientService,   // OCP\Http\Client\IClientService
        ConfigService $config,
        LoggerInterface $logger,         // Psr\Log\LoggerInterface
    ) {}

    /** @throws PaperlessException */
    public function search(string $token, string $term, int $page, int $pageSize): SearchPage;

    /** true: token accepted; false: 401/403. @throws PaperlessException for anything else */
    public function testToken(string $token): bool;
}
```

Request construction (both methods): `$clientService->newClient()->get($url, $options)` where

- `$url = getInternalUrl() . '/api/documents/'` — nothing else is ever requested.
- `$options` MUST contain exactly these keys:
  - `'headers' => ['Authorization' => 'Token ' . $token, 'Accept' => 'application/json']`
  - `'query' => [...]` (array, never concatenated into the URL)
  - `'timeout' => TIMEOUT`, `'connect_timeout' => CONNECT_TIMEOUT`
  - `'allow_redirects' => false`
  - `'http_errors' => false`
  - `'nextcloud' => ['allow_local_address' => $config->allowLocal()]`
- If not configured → `PaperlessException('not_configured')` without a request.
- If `TokenValidator::isValid($token)` is false → `PaperlessException('unauthorized')` without a request.

`search` query: `['query' => $term, 'page' => $page, 'page_size' => $pageSize, 'fields' => 'id,title,created,__search_hit__']`
with `$page` clamped to 1..PaperlessSearchProvider::MAX_PAGE and `$pageSize` clamped to 1..MAX_PAGE_SIZE.

`testToken` query: `['page_size' => 1, 'fields' => 'id']`.

Response handling (both):
- Any exception thrown by `get()` → `PaperlessException('unreachable')`.
- Status 301, 302, 303, 307, 308 → `PaperlessException('redirect')`.
- Status 401 or 403 → `search`: `PaperlessException('unauthorized')`; `testToken`: return `false`.
- Any other status != 200 → `PaperlessException('http_error')`.
- Body: read with `$response->getBody()`. If it is a resource/stream, read at most `MAX_BODY_BYTES + 1` bytes; if it is a string, use it. If length > `MAX_BODY_BYTES` → `PaperlessException('too_large')`.
- `testToken` with 200 → `true` (body not parsed).
- `search` 200: `json_decode($body, true, 32, JSON_THROW_ON_ERROR)`; failure or non-array → `invalid_response`. `results` must be a list (array with sequential keys) else `invalid_response`. `hasMore` = `isset($data['next']) && is_string($data['next']) && $data['next'] !== ''` — the value is only tested, **never requested**.
- For each result item (skip silently any item that is not an array):
  - `id`: must be `int` > 0 (a numeric string is NOT accepted) else skip item.
  - `title`: string → `TextSanitizer::toPlain($title, PaperlessSearchProvider::TITLE_MAX)`; missing/non-string or empty after sanitizing → `'#' . $id`.
  - `created`: string matching `/^(\d{4}-\d{2}-\d{2})/` → first capture group; else null.
  - `excerpt`: `$item['__search_hit__']['highlights']` if string → `toPlain(..., PaperlessSearchProvider::EXCERPT_MAX)`; else `''`.
  - At most `MAX_PAGE_SIZE` hits are returned even if Paperless sends more.
- Logging: on every PaperlessException thrown after a request, `$logger->warning('Paperless request failed: ' . $reason, ['app' => Application::APP_ID, 'status' => <int status or 0>])`. Nothing else is logged. The log message and context MUST NOT contain the token, the term, the URL or any body.

## 9. RateLimiter

```php
final class RateLimiter {
    public function __construct(ICacheFactory $cacheFactory, ITimeFactory $time) {}
    public function allow(string $userId): bool;
}
```
Uses `$cacheFactory->createDistributed('paperless_direct_search_rl')`. Fixed window: key
`$userId . ':' . intdiv($time->getTime(), PERIOD)`. Reads the counter (int, default 0); if
`>= LIMIT` return false; else store counter+1 with TTL `PERIOD` and return true. (`ITimeFactory`
is `OCP\AppFramework\Utility\ITimeFactory`.)

## 10. PaperlessSearchProvider

`implements OCP\Search\IProvider`.

```php
public function __construct(
    ConfigService $config,
    PaperlessClient $client,
    RateLimiter $rateLimiter,
    IGroupManager $groupManager,   // OCP\IGroupManager
    IL10N $l10n,                   // OCP\IL10N
    IURLGenerator $urlGenerator,   // OCP\IURLGenerator
) {}
public function getId(): string;   // PROVIDER_ID
public function getName(): string; // $l10n->t('Paperless')
public function getOrder(string $route, array $routeParameters): int; // 60
public function search(IUser $user, ISearchQuery $query): SearchResult;
```

`search` algorithm — every "empty" below means `SearchResult::complete($this->getName(), [])`, no request made:

1. `$config->isConfigured()` false → empty.
2. Allowed groups non-empty and user in none of them (`$groupManager->isInGroup($uid, $gid)`) → empty.
3. `$token = $config->getToken($uid)`; null → empty.
4. `$term = trim($query->getTerm())`; remove control characters (`/[\x00-\x1F\x7F]/u` → `' '`), trim again; `mb_strlen < MIN_TERM_LENGTH` or `> MAX_TERM_LENGTH` → empty.
5. Page from cursor: `$query->getCursor()`; null → 1. If int, or string matching `/^[0-9]{1,3}$/`, → (int); anything else → empty. Page < 1 or > MAX_PAGE → empty.
6. `$limit = $query->getLimit()` clamped to 1..PaperlessClient::MAX_PAGE_SIZE.
7. `$rateLimiter->allow($uid)` false → empty.
8. `$page = $client->search($token, $term, $pageNumber, $limit)`; `PaperlessException` → empty (no rethrow, the client already logged).
9. Build one `OCP\Search\SearchResultEntry` per hit:
   - thumbnailUrl: `''`
   - title: `$hit->title`
   - subline: `$hit->excerpt` if non-empty, else `$hit->created ?? ''`; if both non-empty: `$hit->created . ' · ' . $hit->excerpt`
   - resourceUrl: `$config->getLinkBaseUrl() . '/documents/' . $hit->id . '/details'`
   - icon: `$urlGenerator->imagePath(Application::APP_ID, 'app.svg')`
   - rounded: false
10. If `$page->hasMore` and `$pageNumber < MAX_PAGE` → `SearchResult::paginated($name, $entries, $pageNumber + 1)`; else `SearchResult::complete($name, $entries)`.

## 11. Controllers

Both extend `OCP\AppFramework\Controller`, constructor `(string $appName, IRequest $request, ...)`.
All methods return `OCP\AppFramework\Http\JSONResponse`. Error bodies are exactly
`['status' => 'error', 'code' => <code>]`, success bodies `['status' => 'ok', ...]`.

### AdminController(appName, request, ConfigService $config)

- `#[FrontpageRoute(verb: 'POST', url: '/admin/settings')]`
- `#[PasswordConfirmationRequired(strict: false)]`
- `#[UserRateLimit(limit: 10, period: 60)]`
- No `#[NoAdminRequired]` (default = admin only), no `#[AuthorizedAdminSetting]`.
- `save(string $internalUrl, string $publicUrl, bool $allowLocal, array $groups): JSONResponse`
  → `saveAdmin`; `\InvalidArgumentException` → 400 `code: invalid_settings`; success 200 `['status' => 'ok']`.

### PersonalController(appName, request, ConfigService $config, PaperlessClient $client, IUserSession $userSession)

- `saveToken(string $token): JSONResponse`
  - `#[FrontpageRoute(verb: 'POST', url: '/personal/token')]`, `#[NoAdminRequired]`, `#[PasswordConfirmationRequired(strict: false)]`, `#[UserRateLimit(limit: 5, period: 60)]`
  - No user → 401 `code: not_logged_in`.
  - Not configured → 400 `code: not_configured`.
  - Invalid format → 400 `code: invalid_token` (no request).
  - `$client->testToken($token)`: false → 400 `code: invalid_token`; `PaperlessException` → 502 `code: unreachable`.
  - true → `saveToken`, 200 `['status' => 'ok', 'configured' => true]`.
  - The token MUST NOT appear in any response.
- `deleteToken(): JSONResponse`
  - `#[FrontpageRoute(verb: 'DELETE', url: '/personal/token')]`, `#[NoAdminRequired]`, `#[UserRateLimit(limit: 10, period: 60)]`
  - deletes, 200 `['status' => 'ok', 'configured' => false]`.

No other routes. No OCS controller.

## 12. Settings pages

- `AdminSettings implements OCP\Settings\ISettings`: section `'additional'`, priority 50. Template `admin` with params `internalUrl`, `publicUrl`, `allowLocal` (bool), `groups` (list<string>). Plain form, posts JSON to the admin route with the `requesttoken` header; password confirmation via `OC.PasswordConfirmation.requirePasswordConfirmation` (or the Nextcloud dialog API available in NC 32+).
- `PersonalSettings implements OCP\Settings\ISettings`: section `'additional'`, priority 50. Template `personal` with params `configured` (bool = isConfigured), `hasToken` (bool), `needsRenewal` (bool), `linkBase` (string, for a hint link "where to create a token": `linkBase . '/profile'`, only when non-empty). **Never the token.** Token input is `type="password"`, `autocomplete="off"`; field cleared after submit.
- Templates escape everything with `p()`; `print_unescaped` is forbidden.
- JS: plain ES2020, no framework, no build. DOM only via `textContent`, `createElement`, `setAttribute` with constant attribute names. `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `eval`, `new Function`, string `setTimeout` are forbidden. `fetch` only to `OC.generateUrl('/apps/paperless_direct_search/...')`.
- All UI texts through `$l->t()` / `t('paperless_direct_search', ...)`, English source strings.

## 13. Lifecycle

- `Application` (`extends App implements IBootstrap`): `register()` calls `$context->registerSearchProvider(PaperlessSearchProvider::class)` and `$context->registerEventListener(OCP\User\Events\UserDeletedEvent::class, UserDeletedListener::class)`. `boot()` does nothing.
- `UserDeletedListener implements IEventListener<UserDeletedEvent>` → `$config->deleteToken($event->getUser()->getUID())`.
- `RemoveTokensOnUninstall implements OCP\Migration\IRepairStep`, registered in `info.xml` under `<repair-steps><uninstall>`: constructor `(ConfigService $config, IUserManager $userManager, IAppConfig $appConfig)`; `getName()` returns `'Remove stored Paperless tokens'`; `run(IOutput $output)` iterates `$userManager->callForSeenUsers(fn (IUser $u) => ...)` and calls `deleteToken($u->getUID())` for every user where `hasToken` is true, then `$appConfig->deleteApp(Application::APP_ID)`.

## 14. Tests (for the test builder)

- PHPUnit 11, dev-only, via `composer.json` `require-dev`: `phpunit/phpunit` and `nextcloud/ocp` (branch matching Nextcloud 35, e.g. `dev-stable35`; fall back to `dev-master` if that branch does not exist). Tests live in `tests/unit/`, bootstrap `tests/bootstrap.php` loads composer autoload and maps `OCA\PaperlessDirectSearch\` → `lib/`.
- Mock every OCP interface. No real network, no Nextcloud server.
- Required coverage: every MUST in sections 0 and 4–13, including at least:
  - UrlValidator accept/reject tables above.
  - TokenValidator incl. trailing `\n`, `\r\n`, header-injection attempts, 19/20/128/129 lengths.
  - TextSanitizer: script tags, entity-encoded tags (`&lt;script&gt;`), nested/encoded twice, bidi override chars, zero-width chars, invalid UTF-8, length cut with `…`.
  - PaperlessClient: exact options array (redirects false, allow_local passthrough true/false, query array, headers), only `/api/documents/` requested, `next` never requested, each status class → reason, oversized body, malformed JSON, string ids rejected, negative ids, missing title fallback, excerpt from highlights with `<span class="match">`, page/pageSize clamping, invalid token → no request, logger never receives token/term/body.
  - ConfigService: URL hash binding (S3) incl. admin URL change → `getToken` null and `tokenNeedsRenewal` true; credentials manager throwing → null.
  - PaperlessSearchProvider: each "empty" branch makes no client call; cursor fuzzing (`"2"`, `2`, `"-1"`, `"0"`, `"51"`, `"1e3"`, `" 2"`, `"2 "`, `"abc"`, `[]`), limit clamping, resourceUrl exact string, paginated vs complete, rate limit.
  - Controllers: via reflection, assert attributes exactly as specified (and absence of `PublicPage`, `NoCSRFRequired`, `NoTwoFactorRequired`, `AuthorizedAdminSetting`, `NoAdminRequired` on admin); response bodies never contain the token; status codes.
  - RateLimiter: 30 allowed, 31st denied, new window resets.
  - Static scan tests: no PHP file under `lib/` contains `allow_local_remote_servers`, `print_unescaped`, `unserialize(`, `eval(`, `exec(`, `shell_exec(`, `curl_`; no JS file contains `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `eval(`, `new Function`; `composer.json` has no `require` besides `php`.
- Tests must be deterministic and run with `vendor/bin/phpunit -c phpunit.xml`.

## 15. Amendments v1.1 (after the independent security review) — binding, override earlier sections

**A1 Bounded download (replaces "exactly these keys" in §8).** The options array of every request MUST contain exactly these keys:
`headers`, `query`, `timeout`, `connect_timeout`, `allow_redirects` (false), `http_errors` (false), `nextcloud` (`['allow_local_address' => bool]`), `decode_content` (false), `on_headers` (callable), `progress` (callable).
- `headers` = `['Authorization' => 'Token ' . $token, 'Accept' => 'application/json', 'Accept-Encoding' => 'identity']`.
- `on_headers(Psr\Http\Message\ResponseInterface $r)`: if header `Content-Length` is present and is not a string of digits, or its value > `MAX_BODY_BYTES` → mark "too large" and throw `\RuntimeException('too_large')`. If header `Content-Encoding` is present and, lowercased and trimmed, is not `''` or `identity` → mark "too large" and throw.
- `progress(int $downloadTotal, int $downloaded, int $uploadTotal, int $uploaded)`: if `$downloaded > MAX_BODY_BYTES` or `$downloadTotal > MAX_BODY_BYTES` → mark "too large" and throw `\RuntimeException('too_large')`.
- `stream` MUST NOT be set.
- When `get()` throws and a callback had marked "too large" → `PaperlessException('too_large')`; otherwise `unreachable`. The existing post-read length check stays.

**A2 Sensitive parameters.** Every parameter named `$token` or `$term` in `lib/` MUST carry `#[\SensitiveParameter]` (PersonalController::saveToken, ConfigService::saveToken, PaperlessClient::search/testToken and private helpers, TokenValidator::isValid). `PersonalController::saveToken` MUST catch any other `\Throwable` (after the specific handling) and return 500 `code: internal_error`. `PaperlessSearchProvider::search` MUST catch any `\Throwable` from the client and return empty.

**A3 Transport warning.** `ConfigService::isInsecureTransport(): bool` — true iff the internal URL scheme is `http` and the host is not `localhost`, `127.0.0.1` or `[::1]`. `AdminSettings` passes template param `insecureTransport` (bool); the admin template then shows a warning that tokens cross the network unencrypted and recommends HTTPS or a firewall restricting Paperless to the Nextcloud server.

**A4 Password confirmation in JS.** If `OC.PasswordConfirmation` is missing, do not send silently: still send, but a 403 response MUST be shown as a distinct message "Please confirm your password: reload the page and try again." (code path for any 403, admin and personal).

**A5 Rate limiter (replaces §9 algorithm).** Get `$cache = createDistributed(...)`; if `!$cache->isAvailable()` or not `instanceof OCP\IMemcache`, try `createLocal(...)`. If the chosen cache is an `IMemcache`: `$cache->add($key, 0, PERIOD)` then `$n = $cache->inc($key)`; allow iff `!is_int($n) || $n <= LIMIT` (a cache without real counters, such as Nextcloud's NullCache whose `inc` returns `true`, cannot limit; failing closed there would disable search on installs without memcache — amended v1.2 by the orchestrator). Otherwise fall back to the non-atomic get/set of §9 using the distributed cache. Key format unchanged.

**A6 Strict URL validation (adds to §4).** After parse_url:
- host: IPv4 (`filter_var(FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)`), or `[` IPv6 `]` where the inner part passes `FILTER_FLAG_IPV6`, or a hostname matching `/^(?=.{1,253}$)[a-z0-9]{1}(?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9]{1}(?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D` (lowercased). Anything else → exception (e.g. `http://h:8000:9000`, `http://exa_mple.org`, IDN in Unicode form).
- port, if present: integer 1–65535.
- path: must match `/^(\/[A-Za-z0-9._~-]*)*$/D` (no `%`, quotes, backslash, `<`, `>`); segments `.` and `..` rejected.

**A7 Group check everywhere.** Same rule as §10 step 2, applied also here: `PersonalController::saveToken` returns 403 `code: not_allowed` (before any request) when allowed groups are set and the user is in none; `PersonalController` gets `IGroupManager $groupManager` as an additional last constructor argument. `PersonalSettings` passes template param `allowed` (bool) and the template shows no token form when false.

**A8 Publication hygiene.** No private IPs in `lib/`, `templates/`, `js/`, `appinfo/` (placeholders use `http://192.0.2.10:8000` and `https://paperless.example.org`); tests use `192.0.2.10`. `info.xml` adds `<website>`, `<bugs>` and `<repository>` = `https://github.com/s20hubby/paperless-direct-search` (+ `/issues` for bugs). Repo root gets `LICENSES/AGPL-3.0-or-later.txt` (full licence text) and `REUSE.toml` covering files that cannot carry a header (json, xml, svg, md).

**A9 Shorthand hosts (v1.2, after re-review).** A hostname (not an IP literal) is accepted only if its last label starts with a letter, so `http://2130706433`, `http://0x7f.1` and `http://paperless.123` are rejected. The admin warning (A3) says HTTPS is recommended and that a firewall limits who can use a leaked token but does not stop eavesdropping. `info.xml` says tokens are "only ever sent to that Paperless server".
## 16. Amendments v2.0 (release 0.2.0) — binding, override earlier sections

Goal of 0.2.0, in the words of the user: search results must open in a new tab; with hundreds of documents the user
needs a way into the overview that Paperless itself offers (tag, correspondent, document type, full result list);
German UI. Paperless stays the only copy of every document — nothing about that changes.

Facts this section relies on (verified by the orchestrator, do not re-derive):
- Paperless-ngx 3.6.x. `GET /api/tags/`, `/api/correspondents/`, `/api/document_types/` accept
  `name__icontains`, `ordering` (incl. `-document_count`) and `page_size`; each item has `id` (int), `name` (string)
  and `document_count` (int). Unknown `ordering` values are ignored by Paperless.
- Paperless web UI document list understands the query parameters `query` (full text), `tags__id__all`,
  `correspondent__id__in`, `document_type__id__in` on the path `/documents`.
- Nextcloud 35 unified search renders a result as a listbox option and opens it with
  `window.location.assign(resourceUrl)`, in older layouts as `<a target="_self">`. A result entry cannot ask for a
  new tab. Ctrl/middle click already opens a new tab.

### A10 Version
`appinfo/info.xml` `<version>0.2.0</version>`. Everything else in info.xml unchanged.

### A11 Threat model changes (amend §0)
- **S1 (replaces):** The server only ever requests one of exactly four fixed paths below the admin-set internal URL:
  `/api/documents/`, `/api/tags/`, `/api/correspondents/`, `/api/document_types/`. The path is taken from a private
  constant map, never from input. Everything else in S1 stays (no `next`, no redirects, no URL from users or responses).
- **S5 (replaces):** Only plain text reaches clients. Every link is the admin-set link base (`getLinkBaseUrl()`)
  followed by exactly one of:
  `'/documents/' . <int id> . '/details'`, `'/documents?tags__id__all=' . <int id>`,
  `'/documents?correspondent__id__in=' . <int id>`, `'/documents?document_type__id__in=' . <int id>`,
  `'/documents?query=' . rawurlencode(<validated term>)`. Nothing from a Paperless response except integer ids ever
  becomes part of a URL.
- **S11 (new) New tab is a client-side convenience only.** The new-tab script never makes a request, never reads or
  writes the DOM, never touches a token, and only acts on navigations whose destination is the link base origin and
  path. If the browser lacks the Navigation API it does nothing (links then open in the same tab, as in 0.1.0).

### A12 New value class `lib/Model/Facet.php`
```php
final class Facet {
    public const TYPE_TAG = 'tag';
    public const TYPE_CORRESPONDENT = 'correspondent';
    public const TYPE_DOCUMENT_TYPE = 'document_type';
    public const TYPES = [self::TYPE_TAG, self::TYPE_CORRESPONDENT, self::TYPE_DOCUMENT_TYPE]; // this order
    public function __construct(
        public readonly string $type,   // one of TYPES
        public readonly int $id,        // > 0
        public readonly string $name,   // plain text, non-empty
        public readonly ?int $count,    // document_count >= 1, or null when Paperless did not send a valid count
    ) {}
}
```

### A13 PaperlessClient (amends §8 and A1)
New constant `public const FACET_PAGE_SIZE = 3;`.

- Private constant map (name exactly as here, the static test reads it):
  `private const ENDPOINTS = ['documents' => '/api/documents/', Facet::TYPE_TAG => '/api/tags/', Facet::TYPE_CORRESPONDENT => '/api/correspondents/', Facet::TYPE_DOCUMENT_TYPE => '/api/document_types/'];`
- The private request helper (rename `fetchDocuments` to `fetchEndpoint(string $endpoint, #[\SensitiveParameter] string $token, array $query)`) builds `$url = getInternalUrl() . self::ENDPOINTS[$endpoint]`. Options array exactly as A1, no change. `not_configured` / invalid token checks unchanged (no request). The helper is only called with literal keys.
  Do NOT name any method `request`, `error`, `send`, `fetch` alone (static scans look for those words).
- New public method:
  ```php
  /** @return list<Facet> @throws PaperlessException */
  public function findFacets(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $term, string $type): array;
  ```
  - `$type` not in `Facet::TYPES` (strict) → return `[]` without a request.
  - Query: `['name__icontains' => $term, 'ordering' => '-document_count', 'page_size' => self::FACET_PAGE_SIZE]`.
  - Response handling exactly like `search` (redirect → `redirect`, 401/403 → `unauthorized`, other non-200 →
    `http_error`, body cap, `json_decode(..., true, 32, JSON_THROW_ON_ERROR)`, `results` must be a list, else
    `invalid_response`; logging as §8).
  - Per item (skip silently anything that does not fit): array; `id` int > 0 (numeric string rejected);
    `name` string → `TextSanitizer::toPlain($name, PaperlessSearchProvider::NAME_MAX)`, empty → skip;
    `document_count`: int ≥ 0 → count, anything else (missing, string, float, negative) → `null`; count `0` → skip item.
  - At most `FACET_PAGE_SIZE` facets returned, in response order. `next` is never requested.
- `search()` and `testToken()` behave exactly as before (they now call `fetchEndpoint('documents', ...)`).

### A14 PaperlessSearchProvider (amends §10)
New constants: `NAME_MAX = 100`, `MAX_FACETS = 5`, `TERM_DISPLAY_MAX = 60`.

Constructor unchanged. Steps 1–8 unchanged (one rate-limiter call per search, made before any request).
If `$client->search()` throws → empty result, **no** facet requests. Then:

1. `$hitEntries`: one entry per hit exactly as §10 step 9.
2. Only when `$pageNumber === 1`:
   - `$facets`: for each `$type` of `Facet::TYPES` in that order, call `$client->findFacets($token, $term, $type)`
     inside `try { } catch (\Throwable) { }` — a failure of one type only drops that type. Concatenate, then keep the
     first `MAX_FACETS`.
   - Facet entry: thumbnail `''`; title by type:
     `$l10n->t('Tag: %s', [$facet->name])`, `$l10n->t('Correspondent: %s', [$facet->name])`,
     `$l10n->t('Document type: %s', [$facet->name])`;
     subline: count not null → `$l10n->n('%n document in Paperless', '%n documents in Paperless', $facet->count)`,
     else `$l10n->t('Open in Paperless')`;
     resourceUrl: link base + `'/documents?tags__id__all='`, `'/documents?correspondent__id__in='` or
     `'/documents?document_type__id__in='` + `$facet->id`; icon and rounded as hits.
   - All-results entry, only when `$page->hits !== []`: thumbnail `''`;
     title `$l10n->t('All results for “%s” in Paperless', [TextSanitizer::toPlain($term, self::TERM_DISPLAY_MAX)])`;
     subline `$l10n->t('Open the full result list in Paperless')`;
     resourceUrl link base + `'/documents?query=' . rawurlencode($term)`; icon and rounded as hits.
   - Entry order on page 1: facet entries, then hit entries, then the all-results entry.
3. Pages ≥ 2: only hit entries (no facet requests, no all-results entry).
4. Return value as §10 step 10 (paginated with cursor `$pageNumber + 1` when `hasMore` and below MAX_PAGE, else
   complete). Note for reviewers: Nextcloud shows its own "Load more results" button only when the number of entries
   equals the requested limit; with navigation entries on page 1 it hides that button, and the all-results entry is
   the way to the complete list. This is intended.
5. If the link base is `''` (cannot happen when configured, but defend) → return hit entries only, no facet or
   all-results entries and no facet requests.

### A15 New-tab script
New files `lib/Listener/LoadNewTabScript.php` and `js/newtab.js`.

`LoadNewTabScript implements OCP\EventDispatcher\IEventListener` (template type
`OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent`), `final`, constructor
`(ConfigService $config, OCP\AppFramework\Services\IInitialState $initialState)`.
`handle(Event $event): void`:
1. not `instanceof BeforeTemplateRenderedEvent` → return.
2. `$event->isLoggedIn()` false → return.
3. `$config->isConfigured()` false → return.
4. `$base = $config->getLinkBaseUrl()`; `''` → return.
5. A private bool guard: if already done in this request → return; set it.
6. `$initialState->provideInitialState('link_base', $base);` then
   `\OCP\Util::addScript(Application::APP_ID, 'newtab');`
No token, no user id, nothing else is provided.

`Application::register()` additionally calls
`$context->registerEventListener(BeforeTemplateRenderedEvent::class, LoadNewTabScript::class);`
(§13 otherwise unchanged; `boot()` still empty).

`js/newtab.js` — plain ES2020, no build, wrapped in an IIFE with `'use strict'`. Behaviour, exactly:
```js
(function () {
	'use strict'
	if (typeof window.navigation === 'undefined' || typeof window.OCP === 'undefined'
		|| !window.OCP.InitialState || typeof window.OCP.InitialState.loadState !== 'function') {
		return
	}
	let base
	try {
		base = new URL(window.OCP.InitialState.loadState('paperless_direct_search', 'link_base'))
	} catch (e) {
		return
	}
	if (base.protocol !== 'https:' && base.protocol !== 'http:') {
		return
	}
	const prefix = base.pathname.replace(/\/+$/, '') + '/documents'
	let fallback = false
	window.navigation.addEventListener('navigate', (event) => {
		if (fallback || !event.cancelable || event.navigationType !== 'push' || event.hashChange
			|| event.downloadRequest !== null) {
			return
		}
		let dest
		try {
			dest = new URL(event.destination.url)
		} catch (e) {
			return
		}
		if (dest.origin !== base.origin || (dest.pathname !== prefix && !dest.pathname.startsWith(prefix + '/'))) {
			return
		}
		event.preventDefault()
		const opened = window.open(dest.href, '_blank')
		if (opened) {
			opened.opener = null
		} else {
			fallback = true
			window.location.assign(dest.href)
		}
	})
})()
```
Reasons (keep as comments in the file, English): `noopener` would make `window.open` return null and hide a blocked
pop-up, therefore `opener` is cleared by hand; the `fallback` flag stops the same-tab fallback from being intercepted
again. All §12 JS rules apply (no `innerHTML`, no `eval`, no `fetch`, no external hosts).

### A16 Translations
New files `l10n/de.js`, `l10n/de.json` (informal German, "du") and `l10n/de_DE.js`, `l10n/de_DE.json` (formal German,
"Sie"). Format exactly like Nextcloud's generated files:

`de.json`:
```json
{ "translations": {
    "<source>" : "<translation>",
    "_%n document in Paperless_::_%n documents in Paperless_" : ["%n Dokument in Paperless","%n Dokumente in Paperless"]
},"pluralForm" :"nplurals=2; plural=(n != 1);"
}
```
`de.js`:
```js
OC.L10N.register(
    "paperless_direct_search",
    {
    "<source>" : "<translation>",
    ...
},
"nplurals=2; plural=(n != 1);");
```
The `.js` and the `.json` of one language MUST contain the identical mapping. Every source string used in
`lib/`, `templates/`, `js/` via `t(...)`, `$l->t(...)`, `$this->l10n->t(...)`, `$l10n->t(...)` and `n(...)` MUST be
present; no other keys. Placeholders (`%s`, `%n`) and the characters `“ ” „ …` are kept exactly. Files are UTF-8,
LF line endings, no BOM. They carry no SPDX header (JSON cannot) — `REUSE.toml` MUST cover `l10n/**`.

Binding translations (source → `de` / `de_DE`; one value means both are the same):

| Source | de | de_DE |
|---|---|---|
| `A token is saved.` | Ein Token ist gespeichert. | |
| `API token` | API-Token | |
| `Allow this server to contact a local network address` | Diesem Server erlauben, eine Adresse im lokalen Netz anzusprechen | |
| `Allowed groups, one per line (empty = all users)` | Erlaubte Gruppen, eine pro Zeile (leer = alle Benutzer) | |
| `An administrator has not configured Paperless yet.` | Paperless wurde noch nicht von einem Administrator eingerichtet. | |
| `Enter your personal Paperless API token to search your documents from Nextcloud.` | Gib dein persönliches Paperless-API-Token ein, um deine Dokumente aus Nextcloud heraus zu durchsuchen. | Geben Sie Ihr persönliches Paperless-API-Token ein, um Ihre Dokumente aus Nextcloud heraus zu durchsuchen. |
| `Internal Paperless URL (used by the server)` | Interne Paperless-URL (nutzt der Server) | |
| `No token saved.` | Kein Token gespeichert. | |
| `Paperless Direct Search` | Paperless Direct Search | |
| `Public Paperless URL (used for links, optional)` | Öffentliche Paperless-URL (für Links, optional) | |
| `Remove token` | Token entfernen | |
| `Save token` | Token speichern | |
| `Save` | Speichern | |
| `Search the full text of Paperless-ngx from Nextcloud. Results open in Paperless; nothing is copied.` | Volltextsuche in Paperless-ngx aus Nextcloud heraus. Treffer öffnen sich in Paperless, nichts wird kopiert. | |
| `The server address changed. Please enter your token again.` | Die Serveradresse hat sich geändert. Bitte gib dein Token erneut ein. | Die Serveradresse hat sich geändert. Bitte geben Sie Ihr Token erneut ein. |
| `Warning: the internal URL uses plain HTTP, so API tokens cross the network unencrypted. Use HTTPS (recommended). A firewall that lets only the Nextcloud server reach Paperless limits who can use a leaked token, but does not stop eavesdropping.` | Warnung: Die interne URL nutzt unverschlüsseltes HTTP, API-Tokens gehen also im Klartext durchs Netz. Nutze HTTPS (empfohlen). Eine Firewall, die nur den Nextcloud-Server zu Paperless lässt, begrenzt, wer ein abgegriffenes Token nutzen kann, verhindert aber kein Mitlesen. | Warnung: Die interne URL nutzt unverschlüsseltes HTTP, API-Tokens gehen also im Klartext durchs Netz. Nutzen Sie HTTPS (empfohlen). Eine Firewall, die nur den Nextcloud-Server zu Paperless lässt, begrenzt, wer ein abgegriffenes Token nutzen kann, verhindert aber kein Mitlesen. |
| `Where do I create a token?` | Wo erstelle ich ein Token? | |
| `You are not allowed to use Paperless search.` | Du darfst die Paperless-Suche nicht verwenden. | Sie dürfen die Paperless-Suche nicht verwenden. |
| `Paperless` | Paperless | |
| `Invalid settings.` | Ungültige Einstellungen. | |
| `Paperless could not be reached.` | Paperless ist nicht erreichbar. | |
| `Please confirm your password: reload the page and try again.` | Bitte bestätige dein Passwort: Lade die Seite neu und versuche es noch einmal. | Bitte bestätigen Sie Ihr Passwort: Laden Sie die Seite neu und versuchen Sie es noch einmal. |
| `Removing failed.` | Entfernen fehlgeschlagen. | |
| `Saved.` | Gespeichert. | |
| `Saving failed.` | Speichern fehlgeschlagen. | |
| `The token was not accepted by Paperless.` | Paperless hat das Token nicht angenommen. | |
| `Token removed.` | Token entfernt. | |
| `You are not logged in.` | Du bist nicht angemeldet. | Sie sind nicht angemeldet. |
| `…` | … | |
| `Tag: %s` | Tag: %s | |
| `Correspondent: %s` | Korrespondent: %s | |
| `Document type: %s` | Dokumenttyp: %s | |
| `Open in Paperless` | In Paperless öffnen | |
| `All results for “%s” in Paperless` | Alle Treffer für „%s“ in Paperless | |
| `Open the full result list in Paperless` | Die vollständige Trefferliste in Paperless öffnen | |
| plural `%n document in Paperless` / `%n documents in Paperless` | %n Dokument in Paperless / %n Dokumente in Paperless | |

### A17 Layout (amends §1)
Add to the file list: `lib/Model/Facet.php`, `lib/Listener/LoadNewTabScript.php`, `js/newtab.js`,
`l10n/de.js`, `l10n/de.json`, `l10n/de_DE.js`, `l10n/de_DE.json`. Nothing else is added. No new routes, no new
controller, no change to templates, `admin.js`, `personal.js`, settings classes or controllers.

### A18 Tests (amends §14) — required coverage for 0.2.0
- PaperlessClient: `findFacets` for each type requests exactly `<internal>` + the mapped path with the exact query and
  the A1 options; unknown type (`'tags'`, `''`, `'TAG'`, `'documents'`) → `[]` and no request; item parsing table
  (string id, 0/negative id, missing/empty/HTML name, `document_count` missing/string/float/negative/0/7);
  `FACET_PAGE_SIZE` cap; status → reason as `search`; invalid token / not configured → no request; logger never sees
  token or term. Every URL ever requested by the client in the whole suite is one of the four paths.
- PaperlessSearchProvider: page 1 order (facets, hits, all-results); facet cap 5 across types; one type throwing does not
  drop the others; `search()` throwing → empty and **no** `findFacets` call; page ≥ 2 → no `findFacets`, no extras;
  no hits → no all-results entry but facets still shown; exact resourceUrls (incl. `rawurlencode` of a term with
  spaces, `&`, `#`, `ü`, `“`); titles/sublines go through `IL10N::t`/`n` with the exact source strings and parameters;
  term in the all-results title sanitized and cut to 60; rate limiter still called exactly once per search.
- LoadNewTabScript: each early return provides nothing and adds no script; happy path provides exactly
  `('link_base', <base>)` once even when `handle` runs twice; never anything token-related.
- Application registers the new listener for `BeforeTemplateRenderedEvent`.
- Static: lib/js/l10n file lists exactly as A17; client contains exactly the four `/api/...` paths and nothing else
  under `/api/`; `newtab.js` contains `navigate`, `preventDefault`, `opener = null`, an origin comparison, and none of
  the forbidden constructs, no `fetch`, no `XMLHttpRequest`, no `innerHTML`, no host names; l10n: each `.js` and
  `.json` pair parses and maps identically; key set == set of source strings found in lib/templates/js (plural key in
  the `_a_::_b_` form); every value non-empty and keeps the placeholders of its key; de and de_DE differ only in the
  rows the table marks; UTF-8, LF, no BOM; `REUSE.toml` covers `l10n/**`.
- Existing tests that encode 0.1.0 facts (single endpoint, file lists, version) are updated to 0.2.0, not deleted.

### A19 Fixes after the independent security review of 0.2.0 — binding, override §16 where they differ

**A19.1 (L1) New-tab script only for users who can use the search.** `LoadNewTabScript` constructor becomes
`(ConfigService $config, IInitialState $initialState, OCP\IUserSession $userSession, OCP\IGroupManager $groupManager)`.
`handle()` order: (1) event type, (2) `isLoggedIn()`, (3) `isConfigured()`, (4) `$user = $userSession->getUser()`;
null → return, (5) allowed groups non-empty and `$groupManager->isInGroup($uid, $gid)` false for all → return,
(6) `$config->hasToken($uid)` false → return, (7) link base `''` → return, (8) guard, (9) provide + addScript as A15.
Each early return provides nothing and adds no script. `getToken` is never called (no credential decryption per page).

**A19.2 (L2) Bounded facet time.** New constants in `PaperlessClient`: `FACET_TIMEOUT = 2`,
`FACET_CONNECT_TIMEOUT = 1`. `findFacets` requests use them as `timeout` / `connect_timeout`; `search` and
`testToken` keep `TIMEOUT` / `CONNECT_TIMEOUT`. Implement by giving `fetchEndpoint` two extra `int` parameters
(`$timeout`, `$connectTimeout`) passed by the callers — the options array keeps exactly the A1 keys.
In `PaperlessSearchProvider::collectFacets`: if `findFacets` throws a `PaperlessException` whose `reason()` is
`unreachable`, no further facet types are queried in this search (a slow or dead Paperless costs at most one facet
timeout). Any other `\Throwable` only drops that type, as before.

**A19.3 (H1) No form submissions.** `js/newtab.js`: additionally return early when `event.formData !== null`
(add `|| event.formData !== null` to the first guard condition, after `event.downloadRequest !== null`).

**A19.4 (H2)** The `$query` parameter of `PaperlessClient::fetchEndpoint` carries `#[\SensitiveParameter]`.

Tests: listener — not in any allowed group → nothing; no user → nothing; `hasToken` false → nothing; group list
empty + token → provided; `getToken` never called. Client — facet requests carry `timeout` 2 and `connect_timeout` 1,
document search and testToken still 8/3. Provider — first type throws `PaperlessException('unreachable')` → the other
types are not queried; throws `PaperlessException('http_error')` or `\RuntimeException` → the other types are still
queried. newtab.js contains `event.formData !== null`. `fetchEndpoint`'s `$query` is sensitive.

## 17. Amendments v2.1 (release 0.2.1) — binding, override earlier sections

Goal of 0.2.1, in the words of the user: the settings pages must look good — input fields are far too small; the
personal page needs an explanation (as a tooltip-like info) of *where* the token is, and that there is only one token
per person in Paperless and no way to create more; the admin page is reworked too; at least four more languages,
chosen by the Nextcloud UI/system language, English as fallback. No behaviour change of search, client, controllers,
storage or routes.

Facts this section relies on (verified by the orchestrator against the paperless-ngx source, do not re-derive):
- Paperless-ngx has **no** route `/profile`; unknown paths redirect to `/404`. The profile with the token is a dialog
  opened from the user menu (top right) → "My Profile". So the 0.2.0 hint link `linkBase . '/profile'` is a bug.
- In that dialog the field is labelled "API Auth Token", with a copy button and a "Regenerate auth token" confirm
  button; below it: "Warning: changing the token cannot be undone". One token per user; no way to create a second.
- Paperless' own labels per language (from its `messages.<lang>.xlf`, use them verbatim inside quotes):

| lang | "My Profile" | "API Auth Token" | "Regenerate auth token" |
|---|---|---|---|
| de | Mein Profil | API-Authentifizierungstoken | Authentifizierungstoken neu generieren |
| fr | Mon profil | Jeton d'authentification d'API | Régénérer le jeton d'authentification |
| es | Mi Perfil | Token de autenticación de la API | Volver a generar el token de autenticación |
| it | Il mio profilo | Token di autenticazione API | Rigenera token di autenticazione |
| nl | Mijn profiel | API authenticatie token | Authenticatie token opnieuw genereren |
| pl | Mój profil | Token autoryzacyjny interfejsu API | Wygeneruj ponownie token autoryzacyjny |

- Nextcloud picks `l10n/<lang>.json` from the user's language setting (which defaults to the instance default /
  browser language); a language without a file shows the English source strings. So "English fallback" needs no code.
- Nextcloud CSP allows same-origin stylesheets; inline `<script>` is forbidden; inline `<svg>` in templates is fine.

### A20 Version
`appinfo/info.xml` `<version>0.2.1</version>`. Nothing else in `info.xml` changes.

### A21 Stylesheet `css/settings.css` (new)
- Loaded by **both** `AdminSettings::getForm()` and `PersonalSettings::getForm()` via
  `Util::addStyle(Application::APP_ID, 'settings')`, called right before the existing `Util::addScript(...)`.
  In `PersonalSettings` it is added on every branch the script is added (i.e. unconditionally, like the script today).
- First lines: `/* SPDX-FileCopyrightText: 2026 s20hubby */` and `/* SPDX-License-Identifier: AGPL-3.0-or-later */`.
- Every selector is scoped under `.pds-settings` (the class on the section root, see A22/A23) — no bare element or
  global selectors, no `:root`, no `body`, no `!important`.
- Only Nextcloud CSS variables with literal fallbacks, e.g. `var(--color-border-dark, #949494)`. Forbidden anywhere in
  the file: `url(`, `@import`, `expression(`, `behavior`, `javascript:`, `http:`, `https:`, `@font-face`.
- Classes and their look (values are binding in spirit; exact pixel values may vary ±2px):
  - `.pds-group` (fieldset): 1px solid `--color-border`, radius `--border-radius-large` (10px), padding 16px 20px 6px,
    margin-bottom 20px, max-width 640px. `.pds-group legend`: bold, 16px, padding 0 6px.
  - `.pds-field`: margin-bottom 18px. `.pds-label-row`: flex, align center, gap 6px, margin-bottom 6px; its `label`
    bold.
  - `.pds-input`, `.pds-textarea`: `box-sizing: border-box; width: 100%; max-width: 600px;` min-height
    `--default-clickable-area` (34px), padding 6px 12px, 2px solid `--color-border-dark`, radius
    `--border-radius-element` (8px), `font: inherit`. Focus: border-color `--color-primary-element`.
    `.pds-textarea`: min-height 96px, `resize: vertical`, monospace font stack.
  - `.pds-help`: color `--color-text-maxcontrast`, font-size 13px, margin 6px 0 0, max-width 600px.
  - `.pds-secret`: `position: relative; max-width: 600px`; its `.pds-input` gets padding-right 46px and monospace;
    its `.pds-iconbtn` absolutely positioned right 2px, vertically centred.
  - `.pds-iconbtn`: no border, transparent, round, 34×34, inline-flex centred, color `--color-text-maxcontrast`;
    hover / `[aria-expanded="true"]` / `[aria-pressed="true"]`: background `--color-background-hover`, color
    `--color-main-text`; `:focus-visible` gets a 2px outline in `--color-primary-element`.
  - `.pds-info`: background `--color-primary-element-light`, radius 8px, padding 12px 16px, margin 0 0 12px,
    max-width 600px, font-size 14px, line-height 1.5; `ol` padding-left 20px, margin 6px 0 8px; `p` margin 0 0 6px.
    `.pds-info[hidden]` → `display: none`.
  - `.pds-badge`: inline-flex, gap 6px, padding 3px 10px, pill radius, 13px, bold, margin 0 0 18px; `::before` an 8px
    dot in `currentColor`. Modifiers `.pds-badge--ok` (color `--color-success`), `.pds-badge--none`
    (`--color-text-maxcontrast` on `--color-background-hover`), `.pds-badge--warn` (`--color-warning`).
  - `.pds-actions`: flex, wrap, align center, gap 10px. `.pds-status`: 14px.
  - `.pds-danger`: color `--color-error`.
  - `.pds-notice`: flex, gap 10px, border-left 4px solid `--color-warning`, light warning background
    (`--color-warning-light` with fallback `#fbf1dc`), radius 8px, padding 12px 16px, max-width 640px, 14px.
  - `.pds-optional`: normal weight, `--color-text-maxcontrast`.
  - `.pds-check`: flex, gap 10px, align flex-start, max-width 600px.
  - `.pds-settings .hidden-visually` is **not** defined here (Nextcloud core provides it).

### A22 Personal page (amends §12, A16)
`PersonalSettings` params unchanged (`allowed`, `configured`, `hasToken`, `needsRenewal`, `linkBase`). **Never the
token.** Template `templates/personal.php`, exact structure (ids/classes/attributes binding; whitespace free):

```
<div id="paperless-direct-search-personal" class="section pds-settings">
  <h2>{t:Paperless Direct Search}</h2>
  [not allowed]    <p class="settings-hint">{t:You are not allowed to use Paperless search.}</p>
  [not configured] <p class="settings-hint">{t:An administrator has not configured Paperless yet.}</p>
  [else]
  <p class="settings-hint">{t:Enter your personal Paperless API token to search your documents from Nextcloud.}</p>
  <p id="pds-token-state" class="pds-badge pds-badge--{warn|ok|none}" role="status">
      {needsRenewal: t:The server address changed. Please enter your token again. → warn
       hasToken:     t:A token is saved.                                            → ok
       else:         t:No token saved.                                              → none}</p>
  <form id="pds-personal-form" autocomplete="off">
    <div class="pds-field">
      <div class="pds-label-row">
        <label for="pds-token">{t:API token}</label>
        <button type="button" id="pds-help-toggle" class="pds-iconbtn" aria-expanded="false"
                aria-controls="pds-token-help" title="{t:Where do I find my token?}">
          <svg … aria-hidden="true" focusable="false">(info circle, see below)</svg>
          <span class="hidden-visually">{t:Where do I find my token?}</span>
        </button>
      </div>
      <div id="pds-token-help" class="pds-info" hidden>
        <p><strong>{t:How to find your token}</strong></p>
        <ol>
          <li>{t:Open Paperless and sign in.}</li>
          <li>{t:Click your name in the top right corner and choose “My Profile”.}</li>
          <li>{t:Next to “API Auth Token”, click the copy icon and paste the token here.}</li>
        </ol>
        <p>{t:Each person has exactly one token in Paperless; you cannot create more. Do not click “Regenerate auth token”: the old token stops working at once, also in other programs that already use it.}</p>
        [linkBase !== ''] <p><a href="{linkBase}/" target="_blank" rel="noopener noreferrer">{t:Open Paperless}</a></p>
      </div>
      <div class="pds-secret">
        <input type="password" id="pds-token" name="token" class="pds-input" autocomplete="off"
               maxlength="128" spellcheck="false" autocapitalize="off" autocorrect="off"
               placeholder="{t:Paste the token from Paperless}" aria-describedby="pds-token-note">
        <button type="button" id="pds-token-reveal" class="pds-iconbtn" aria-pressed="false"
                aria-controls="pds-token" aria-label="{t:Show token}" title="{t:Show token}">
          <svg … aria-hidden="true" focusable="false">(eye, see below)</svg>
        </button>
      </div>
      <p id="pds-token-note" class="pds-help">{t:For your safety the field stays empty even when a token is saved.}</p>
    </div>
    <div class="pds-actions">
      <button type="submit" class="primary">{t:Save token}</button>
      <button type="button" id="pds-delete" class="pds-danger">{t:Remove token}</button>
      <span id="pds-personal-status" class="pds-status" role="status"></span>
    </div>
  </form>
</div>
```
- The link is `linkBase . '/'` (Paperless start page), **not** `/profile`. The string `/profile` must not appear in the
  app anymore. The old string `Where do I create a token?` is removed.
- No `size=` attributes, no inline `style=` attributes anywhere in either template.
- SVGs are static literal markup, `width="20" height="20" viewBox="0 0 24 24"`, only `circle`/`path` elements with
  `fill`/`stroke="currentColor"` — no `<script>`, no `href`, no `xlink`, no `<use>`, no `on*` attributes, no `style`.
  Info: circle r=10 stroke + a vertical bar and a dot. Eye: almond `path` stroke + filled circle r=3. Optional
  "eye-off" variant is **not** used — the button state is conveyed by `aria-pressed` and the label.
- Every text through `p($l->t(...))`; `linkBase` through `p()`.

`js/personal.js` additions (same IIFE, same constraints as §12; still no `innerHTML` etc.):
- Help toggle: click on `#pds-help-toggle` toggles `hidden` on `#pds-token-help` and sets `aria-expanded` to
  `'true'`/`'false'` accordingly. `keydown` `Escape` on the toggle or inside the help box closes it (if open) and
  moves focus to the toggle. Missing elements → the feature is skipped silently, the rest still works.
- Reveal: click on `#pds-token-reveal` switches `#pds-token` `type` between `'password'` and `'text'`, sets
  `aria-pressed` `'true'`/`'false'`, and sets both `aria-label` and `title` to `t(…,'Hide token')` when shown,
  `t(…,'Show token')` when hidden.
- On submit (before the request, right where `input.value = ''` happens today) and after a successful delete: the
  input is reset to `type="password"` and the reveal button to the hidden state.
- Badge: after a successful save `#pds-token-state` gets class `pds-badge pds-badge--ok` and text
  `A token is saved.`; after a successful delete `pds-badge pds-badge--none` and `No token saved.`. Implemented with
  `classList.remove/add` or `setAttribute('class', <constant string>)`.
- Status line: unchanged messages.

### A23 Admin page (amends §12)
`AdminSettings` params unchanged. `templates/admin.php`, exact structure:

```
<div id="paperless-direct-search-admin" class="section pds-settings">
  <h2>{t:Paperless Direct Search}</h2>
  <p class="settings-hint">{t:Search the full text of Paperless-ngx from Nextcloud. Results open in Paperless; nothing is copied.}
     {t:Each person enters their own Paperless token in their personal settings.}</p>
  [insecureTransport]
  <div class="pds-notice" role="alert"><span aria-hidden="true">⚠</span>
    <p><strong>{t:Unencrypted connection.}</strong> {t:Warning: the internal URL uses plain HTTP, … (existing string, unchanged)}</p></div>
  <form id="pds-admin-form" autocomplete="off">
    <fieldset class="pds-group"><legend>{t:Connection}</legend>
      <div class="pds-field">
        <div class="pds-label-row"><label for="pds-internal-url">{t:Internal Paperless URL}</label></div>
        <input type="text" id="pds-internal-url" name="internalUrl" class="pds-input" maxlength="2048"
               placeholder="http://192.0.2.10:8000" value="{internalUrl}" aria-describedby="pds-internal-url-help"
               spellcheck="false" autocapitalize="off">
        <p id="pds-internal-url-help" class="pds-help">{t:The Nextcloud server queries Paperless at this address. It must be reachable from the server, not from the browser.}</p>
      </div>
      <div class="pds-field">
        <div class="pds-label-row"><label for="pds-public-url">{t:Public Paperless URL} <span class="pds-optional">{t:(optional)}</span></label></div>
        <input type="text" id="pds-public-url" name="publicUrl" class="pds-input" maxlength="2048"
               placeholder="https://paperless.example.org" value="{publicUrl}" aria-describedby="pds-public-url-help"
               spellcheck="false" autocapitalize="off">
        <p id="pds-public-url-help" class="pds-help">{t:Links to results are built with this address. Leave empty if it is the same as the internal one.}</p>
      </div>
      <div class="pds-field">
        <input type="checkbox" id="pds-allow-local" name="allowLocal" class="checkbox" [checked]
               aria-describedby="pds-allow-local-help">
        <label for="pds-allow-local">{t:Allow this server to contact a local network address}</label>
        <p id="pds-allow-local-help" class="pds-help">{t:Needed when Paperless runs in your local network (for example 192.168.x.x). Without it, Nextcloud blocks such addresses to prevent misuse.}</p>
      </div>
    </fieldset>
    <fieldset class="pds-group"><legend>{t:Access}</legend>
      <div class="pds-field">
        <div class="pds-label-row"><label for="pds-groups">{t:Allowed groups}</label></div>
        <textarea id="pds-groups" name="groups" class="pds-textarea" rows="4" spellcheck="false"
                  aria-describedby="pds-groups-help">{groups joined by "\n"}</textarea>
        <p id="pds-groups-help" class="pds-help">{t:One group ID per line, as shown under Accounts. Empty = everyone may search.}</p>
      </div>
    </fieldset>
    <div class="pds-actions">
      <button type="submit" class="primary">{t:Save}</button>
      <span id="pds-admin-status" class="pds-status" role="status"></span>
    </div>
  </form>
</div>
```
- The checkbox keeps Nextcloud's own `class="checkbox"` + following `<label>` pattern (core styles it); do not wrap
  the input in the label.
- Removed source strings: `Internal Paperless URL (used by the server)`, `Public Paperless URL (used for links, optional)`,
  `Allowed groups, one per line (empty = all users)`.
- `js/admin.js`: element ids unchanged, so only the status span keeps working; no functional change. It may stay
  byte-identical.

### A24 Translations (amends A16)
Languages after 0.2.1: `de`, `de_DE`, `fr`, `es`, `it`, `nl`, `pl` — each as `.js` + `.json` in the A16 format.
English is the source and needs no file. Key set of **every** language == set of source strings used in
lib/templates/js (as A16). Plural key unchanged: `_%n document in Paperless_::_%n documents in Paperless_`.

`pluralForm` per language (exact strings) and plural array length:
- de, de_DE, es, it, nl: `nplurals=2; plural=(n != 1);` → 2 entries
- fr: `nplurals=2; plural=(n > 1);` → 2 entries
- pl: `nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);` → 3 entries

Register: de informal ("du"), de_DE formal ("Sie") as before; fr "vous"; es "tú"; it "tu"; nl "je"; pl informal
second person (as Nextcloud's own Polish UI). Product names stay: "Paperless", "Paperless-ngx", "Nextcloud",
"Paperless Direct Search", "HTTP", "HTTPS", "URL", "API". The three Paperless UI labels inside quotes MUST be the
exact strings of the table above, in that language's quotation marks: de/de_DE „…“, fr « … » (with no-break spaces
U+00A0 inside), es «…», it «…», nl “…”, pl „…”.
Values may equal their English key only for: `Paperless`, `Paperless Direct Search`, `…`, `(optional)` (de/de_DE/
es/it/fr may keep "(optional)" if identical; nl "(optioneel)", pl "(opcjonalnie)" expected but not enforced).
`%s` / `%n` placeholders kept exactly, once each.

Binding German values for the **new** strings (one value = de and de_DE identical):

| Source | de | de_DE |
|---|---|---|
| `Where do I find my token?` | Wo finde ich mein Token? | Wo finde ich mein Token? |
| `How to find your token` | So findest du dein Token | So finden Sie Ihr Token |
| `Open Paperless and sign in.` | Öffne Paperless und melde dich an. | Öffnen Sie Paperless und melden Sie sich an. |
| `Click your name in the top right corner and choose “My Profile”.` | Klicke oben rechts auf deinen Namen und wähle „Mein Profil“. | Klicken Sie oben rechts auf Ihren Namen und wählen Sie „Mein Profil“. |
| `Next to “API Auth Token”, click the copy icon and paste the token here.` | Klicke beim Feld „API-Authentifizierungstoken“ auf das Kopieren-Symbol und füge das Token hier ein. | Klicken Sie beim Feld „API-Authentifizierungstoken“ auf das Kopieren-Symbol und fügen Sie das Token hier ein. |
| `Each person has exactly one token in Paperless; you cannot create more. Do not click “Regenerate auth token”: the old token stops working at once, also in other programs that already use it.` | Jede Person hat in Paperless genau ein Token, weitere lassen sich nicht anlegen. Klicke nicht auf „Authentifizierungstoken neu generieren“: Das alte Token wird sofort ungültig, auch in anderen Programmen, die es schon nutzen. | Jede Person hat in Paperless genau ein Token, weitere lassen sich nicht anlegen. Klicken Sie nicht auf „Authentifizierungstoken neu generieren“: Das alte Token wird sofort ungültig, auch in anderen Programmen, die es schon nutzen. |
| `Open Paperless` | Paperless öffnen | |
| `Paste the token from Paperless` | Token aus Paperless einfügen | |
| `Show token` | Token anzeigen | |
| `Hide token` | Token verbergen | |
| `For your safety the field stays empty even when a token is saved.` | Zu deiner Sicherheit bleibt das Feld leer, auch wenn ein Token gespeichert ist. | Zu Ihrer Sicherheit bleibt das Feld leer, auch wenn ein Token gespeichert ist. |
| `Each person enters their own Paperless token in their personal settings.` | Jede Person trägt ihr eigenes Paperless-Token in den persönlichen Einstellungen ein. | |
| `Unencrypted connection.` | Unverschlüsselte Verbindung. | |
| `Connection` | Verbindung | |
| `Internal Paperless URL` | Interne Paperless-URL | |
| `The Nextcloud server queries Paperless at this address. It must be reachable from the server, not from the browser.` | Über diese Adresse fragt der Nextcloud-Server Paperless ab. Sie muss vom Server aus erreichbar sein, nicht vom Browser. | |
| `Public Paperless URL` | Öffentliche Paperless-URL | |
| `(optional)` | (optional) | |
| `Links to results are built with this address. Leave empty if it is the same as the internal one.` | Mit dieser Adresse werden Links zu Treffern gebaut. Leer lassen, wenn sie mit der internen übereinstimmt. | |
| `Needed when Paperless runs in your local network (for example 192.168.x.x). Without it, Nextcloud blocks such addresses to prevent misuse.` | Nötig, wenn Paperless im lokalen Netz läuft (z. B. 192.168.x.x). Ohne diese Einstellung blockiert Nextcloud solche Adressen zum Schutz vor Missbrauch. | |
| `Access` | Zugriff | |
| `Allowed groups` | Erlaubte Gruppen | |
| `One group ID per line, as shown under Accounts. Empty = everyone may search.` | Eine Gruppen-ID pro Zeile, wie unter Konten angezeigt. Leer = alle dürfen suchen. | |

All other German rows of A16 stay as they are (minus the four removed source strings).
fr/es/it/nl/pl: complete, natural, idiomatic translations of every key written by the code builder, following the
register and quoting rules above.

### A25 Layout (amends A17)
Add `css/settings.css` and `l10n/{fr,es,it,nl,pl}.{js,json}`. Nothing else is added. No new routes, controllers or
PHP classes. Changed files: `appinfo/info.xml`, `lib/Settings/AdminSettings.php`, `lib/Settings/PersonalSettings.php`,
`templates/admin.php`, `templates/personal.php`, `js/personal.js`, all `l10n/*`, `docs/SPEC.md` (this section
appended), `README.md` (languages line + screenshot-free description of the settings), `REUSE.toml` (must cover
`css/**` only if the CSS header is not accepted by REUSE — it is, so no change expected).

### A26 Tests (amends §14, A18) — required coverage for 0.2.1
- Version 0.2.1 in `info.xml`.
- Settings classes: `Util::addStyle(APP_ID,'settings')` is called by both (Util is static: assert via a source scan
  that each `getForm()` body contains `Util::addStyle(Application::APP_ID, 'settings')` before `Util::addScript`),
  params unchanged, never a token key.
- Templates (render them with a minimal `p()`/`$l` stub and `$_` arrays, or scan the source): for personal, all
  branches (not allowed / not configured / renewal / has token / no token / linkBase empty vs set): the badge class
  per branch; `#pds-help-toggle` with `aria-expanded="false"` and `aria-controls="pds-token-help"`;
  `#pds-token-help` has `hidden`; link `href` is `<linkBase>/` with `target="_blank"` and
  `rel="noopener noreferrer"` and absent when linkBase is empty; `/profile` appears nowhere in the repo's
  lib/templates/js; `#pds-token` is `type="password"`, `autocomplete="off"`, `maxlength="128"`, has no `value`
  attribute; `#pds-token-reveal` has `aria-pressed="false"`. Admin: two fieldsets with legends Connection / Access;
  each input/textarea has `aria-describedby` pointing at an existing id; notice only when `insecureTransport`.
  Both templates: no `size=`, no `style=`, no `print_unescaped`, no `<script`, SVGs contain no `href`, `use`,
  `script`, `on…=`, `style`.
- A linkBase/value containing `"><script>` renders escaped (template uses `p()`).
- CSS: SPDX header; every rule's selector list starts with `.pds-settings`; none of the forbidden tokens of A21.
- personal.js (static): contains `pds-help-toggle`, `aria-expanded`, `Escape`, `pds-token-reveal`, `aria-pressed`,
  `'password'`, `'text'`, `pds-badge--ok`, `pds-badge--none`, the literal `t('paperless_direct_search', 'Show token')`
  and `'Hide token'`; still none of the forbidden constructs; `fetch` still only to the token route.
- l10n: language list exactly the seven of A24, each `.js`/`.json` pair identical; key set == source set for each;
  pluralForm string exact per language and plural array length matches nplurals; placeholders kept; the German
  binding table (A16 minus removed rows, plus A24) exact; de_DE "Sie" check as before; for fr/es/it/nl/pl:
  the Paperless label from the table appears in the value of the matching key (My Profile → the "Click your name…"
  key, API Auth Token → "Next to…", Regenerate → "Each person has…"); no value equals its key except the A24
  allow-list; no value contains `{`, `<`, `>` (no markup); UTF-8, LF, no BOM.
- Existing tests that encode 0.2.0 facts (version, file lists, `/profile` link, removed strings) are updated, not
  deleted.

### A27 Orchestrator decisions after the cross-check (0.2.1)
- `Tag: %s` may equal its key in every language: Paperless itself calls a tag "Tag" in de, fr, es, it, nl and pl.
- Dutch homographs are correct translations, not copies: `Correspondent: %s` (Paperless nl says "Correspondent"),
  `Hide token` = "Token verbergen" and `Internal Paperless URL` = "Interne Paperless-URL" equal the German values.
- `margin-bottom` in A21 may be given through the `margin` shorthand.
- Source string renamed: `One group ID per line, as shown under Accounts. Empty = everyone may search.` (Nextcloud
  28+ calls the user management "Accounts"; de/de_DE: `Eine Gruppen-ID pro Zeile, wie unter Konten angezeigt. Leer =
  alle dürfen suchen.`). Translations polished after an independent language review.

### A28 Hardening after the independent security review of 0.2.1
- `ConfigService::getLinkBaseUrl()` re-validates the chosen base with `UrlValidator::normalize()` on every read and
  returns `''` if it is rejected (a value written around `saveAdmin()`, e.g. `javascript:`, never becomes a link).
- `#pds-token` carries `data-gramm="false" data-gramm_editor="false" data-enable-grammarly="false"
  data-lt-active="false"`, so writing-assistant extensions do not read a revealed token.
- A successful delete also clears `#pds-token`.

### A29 Changes requested by the user after the preview (0.2.1)
- The help box has **no link** any more (the user's Paperless address is not reliably known to the app); the
  source string `Open Paperless` is removed. `linkBase` stays a template parameter but is not printed.
- The HTTP notice is plain language: `The connection to Paperless is not encrypted (HTTP). Anyone listening on the network can read the access tokens. Use an HTTPS address instead.` (heading
  `Unencrypted connection.` unchanged). de: `Die Verbindung zu Paperless ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann die Zugangs-Tokens lesen. Stelle besser auf eine HTTPS-Adresse um.`;
  de_DE: `Die Verbindung zu Paperless ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann die Zugangs-Tokens lesen. Stellen Sie besser auf eine HTTPS-Adresse um.`
- The "Access" fieldset starts with `<p class="pds-help pds-intro">` directly after the legend:
  `Only members of these groups can use the Paperless search and save a token.` — de/de_DE: `Nur Mitglieder dieser Gruppen können die Paperless-Suche nutzen und ein Token speichern.`
- The groups are **Nextcloud** groups (they gate this app only; Paperless keeps its own permissions per token).
  Label `Allowed Nextcloud groups` (replaces `Allowed groups`; de/de_DE `Erlaubte Nextcloud-Gruppen`); the intro gets a second
  sentence `What someone can see in Paperless is still decided by the permissions in Paperless.` (de/de_DE `Was jemand in Paperless sieht, bestimmen weiterhin die Rechte in Paperless.`).

### A30 Release 0.2.2 — readable status colours (after the live test)
Nextcloud 30+ has separate text variants of its status colours; the plain `--color-success`/`--color-error`/
`--color-warning` are meant for surfaces and are too light as text on white. `.pds-badge--ok`, `.pds-badge--warn`
and `.pds-danger` use `var(--color-<x>-text, <dark literal fallback>)`; `--ok` and `--warn` get the neutral
`--color-background-hover` background like `--none`. Version 0.2.2 so browsers fetch the new stylesheet.

## 18. Amendments v3.0 (release 0.3.0) — binding, override earlier sections

Goal of 0.3.0: close the findings of an external security report on 0.2.2. Six topics: token form without JavaScript,
visible target address, HTTPS as the default, user control over which searches reach Paperless, bounded total time and
load, complete documentation. No change to storage of tokens, link building, the new-tab script or the result entries.

Facts this section relies on (decided by the orchestrator, do not re-derive):
- `ICacheFactory::isAvailable()` / `isLocalCacheAvailable()` tell whether a real distributed / local memory cache is
  configured. The static `isAvailable()` of a cache object does not: Nextcloud's NullCache answers `true` there.
- Nextcloud's NullCache returns `true` from `add()`, `inc()` and `cad()`.
- Guzzle's `timeout` covers the whole transfer including connecting. DNS lookups Nextcloud makes itself are outside it.

### A31 Version
`appinfo/info.xml` `<version>0.3.0</version>`. Nothing else in `info.xml` changes.

### A32 Forms are safe without JavaScript (amends A22, A23)
- `#pds-personal-form` and `#pds-admin-form` carry `method="post"`. No `action` attribute.
- `#pds-token` has **no `name` attribute**, so a native submit can never carry the token.
- These elements are rendered with the `disabled` attribute and enabled by the script only after all handlers are
  attached (last step of `init()`): personal: `#pds-token`, `#pds-token-reveal`, the submit button (new id
  `pds-token-save`), `#pds-delete`, `#pds-auto-search`; admin: the submit button (new id `pds-admin-save`).
- Directly after the intro paragraph (`settings-hint`), both templates contain
  `<noscript><p class="pds-help">{t:This page needs JavaScript. Without it nothing can be saved.}</p></noscript>`
  (personal: only in the branch that shows the form).

### A33 Personal page: target address and rights (amends A22, A29, §11, §12)
- `PersonalSettings` provides two more params: `targetUrl` (string: `getInternalUrl()` if the user is allowed and the
  app is configured, else `''`) and `insecureTransport` (bool: `isInsecureTransport()` under the same condition, else
  `false`), and `autoSearch` (bool, A35; `true` when there is no user).
- Inside the form, before the token field:
  `<div class="pds-field"><p class="pds-help">{t:Your token and your searches are sent to this address:}</p><p><code id="pds-target" class="pds-target">{targetUrl}</code></p></div>`
- If `insecureTransport`, directly before the form:
  `<div class="pds-notice" role="alert"><span aria-hidden="true">⚠</span><p><strong>{t:Unencrypted connection.}</strong> {t:This connection is not encrypted (HTTP). Anyone listening on the network can read your token and your searches.}</p></div>`
- After `#pds-token-note`, in the same `.pds-field`:
  `<p id="pds-token-rights" class="pds-help">{t:The token has all rights of its Paperless account. Recommended: use an account that may only view documents.}</p>`;
  `#pds-token` gets `aria-describedby="pds-token-note pds-token-rights"`.
- The form carries `data-target="{targetUrl}"`. `js/personal.js` sends `{ token, target }`, `target` being
  `form.dataset.target || ''` read when the form is submitted.
- `PersonalController::saveToken(#[\SensitiveParameter] string $token, string $target): JSONResponse`. After the group check and
  before the token format check: `$target !== $config->getInternalUrl()` → 409 `code: address_changed`, no request. So
  a token only ever goes to the address the person saw. Message in `personal.js`:
  `The server address has changed. Reload the page and check it before you enter your token.`
- `css/settings.css`: `.pds-settings .pds-target { overflow-wrap: anywhere; }`.

### A34 HTTPS is the default (amends §7, §11, A3, A23)
- `ConfigService`: `public const KEY_ALLOW_HTTP = 'allow_http';` (IAppConfig bool, default false),
  `public function allowHttp(): bool`, and `public static function isInsecureUrl(string $url): bool` with exactly the
  rule of A3 (scheme `http` and host not `localhost`, `127.0.0.1`, `[::1]`). `isInsecureTransport()` =
  `self::isInsecureUrl($this->getInternalUrl())`.
- `saveAdmin(string $internalUrl, string $publicUrl, bool $allowLocal, array $groups, bool $allowHttp): void`:
  after all other validation, if `isInsecureUrl(<normalized internal URL>)` and `!$allowHttp` →
  `\InvalidArgumentException('http_not_confirmed')`; nothing is written. Otherwise additionally
  `setValueBool(APP_ID, KEY_ALLOW_HTTP, $allowHttp && isInsecureUrl(<normalized internal URL>))`, so a confirmation
  never outlives the HTTP address it was given for. The public URL is not checked (no token is sent to it).
- `AdminController::save(string $internalUrl, string $publicUrl, bool $allowLocal, array $groups, bool $allowHttp = false)`:
  exception message `http_not_confirmed` → 400 `code: http_not_confirmed`; any other → `invalid_settings` as before.
- An existing HTTP configuration keeps working after the update (searches do not look at `allowHttp`); the notice of
  A23 stays, and the next save needs the confirmation.
- `AdminSettings` param `allowHttp` (bool). Template: placeholder of `#pds-internal-url` is
  `https://paperless.example.org`. New `.pds-field` directly after the internal URL field:
  `<input type="checkbox" id="pds-allow-http" name="allowHttp" class="checkbox" [checked] aria-describedby="pds-allow-http-help">`
  `<label for="pds-allow-http">{t:Allow an unencrypted connection (HTTP)}</label>`
  `<p id="pds-allow-http-help" class="pds-help">{t:Only needed when the internal address starts with http://. Tokens, search terms and results then cross the network in readable form.}</p>`
- `js/admin.js`: payload gets `allowHttp`; a non-403 failure whose JSON body has `code === 'http_not_confirmed'` shows
  `Please confirm the unencrypted connection (HTTP) or use an HTTPS address.`; an unparsable body is treated as `{}`.

### A35 Which searches reach Paperless (amends §10, §11, §13)
- `ConfigService`: `public const USER_KEY_AUTO_SEARCH = 'auto_search';`
  `isAutoSearch(string $userId): bool` → `getUserValue($userId, APP_ID, USER_KEY_AUTO_SEARCH, '1') !== '0'` (default on, so
  the update changes nothing); `setAutoSearch(string $userId, bool $on): void` → `setUserValue(..., $on ? '1' : '0')`;
  `deleteAllUserValues(): void` → `$config->deleteAppFromAllUsers(APP_ID)`.
  `deleteToken` leaves the setting alone.
- `RemoveTokensOnUninstall::run`: after the loop and before `deleteApp`, call `$this->config->deleteAllUserValues()`.
- `PaperlessSearchProvider`: `public const PREFIX = 'pl:';`. In step 4, after control characters are replaced and the
  term is trimmed: if the term starts with `PREFIX` (ASCII case-insensitive), the search is *explicit* and the term
  becomes the trimmed rest. Only one prefix is removed. If it is not explicit and `isAutoSearch($uid)` is false →
  empty. Then the length check on the resulting term. The prefix works whether the switch is on or off and is never
  sent to Paperless nor shown in the all-results entry. All of this happens before the rate limiter.
- New route in `PersonalController`: `savePreferences(bool $autoSearch): JSONResponse`,
  `#[FrontpageRoute(verb: 'POST', url: '/personal/preferences')]`, `#[NoAdminRequired]`,
  `#[UserRateLimit(limit: 10, period: 60)]`, no password confirmation (it changes no credential). No user → 401
  `not_logged_in`; user not in an allowed group → 403 `not_allowed`; else `setAutoSearch`, 200
  `['status' => 'ok', 'autoSearch' => <bool>]`.
- Personal template, after the token form (same branch):
```
<fieldset class="pds-group"><legend>{t:Search}</legend>
  <div class="pds-field">
    <input type="checkbox" id="pds-auto-search" class="checkbox" [checked] disabled aria-describedby="pds-auto-search-help">
    <label for="pds-auto-search">{t:Ask Paperless on every search}</label>
    <p id="pds-auto-search-help" class="pds-help">{t:On: everything you type into the Nextcloud search is also sent to Paperless. Off: only searches that start with “pl:” are sent, for example “pl: invoice”.}</p>
    <span id="pds-search-status" class="pds-status" role="status"></span>
  </div>
</fieldset>
```
- `js/personal.js`: on `change` of `#pds-auto-search`: disable it, POST `{ autoSearch: <checked> }` to
  `OC.generateUrl('/apps/paperless_direct_search/personal/preferences')`, show `Saved.` in `#pds-search-status`; on
  any failure set the box back to its previous state and show `Saving failed.`; enable it again in every case.
  Missing `#pds-auto-search` or `#pds-search-status` → this feature is skipped, the rest still works.

### A36 One time budget per search (amends §10, A14, A19.2)
- New class `lib/Service/Clock.php`, deliberately **not** final (tests replace it):
  `class Clock { public function now(): float { return hrtime(true) / 1e9; } }` — monotonic seconds.
- `PaperlessSearchProvider`: `public const SEARCH_BUDGET = 8;` (seconds, equal to `PaperlessClient::TIMEOUT`).
  `$start = $clock->now()` immediately before `$client->search()`. Before **each** facet type: if
  `$clock->now() - $start > SEARCH_BUDGET - PaperlessClient::FACET_TIMEOUT`, no further facet types are queried.
  Because the document request is capped at 8 s and a facet request (2 s) only starts while it still fits, one search
  never waits longer than 8 s for Paperless. Client signatures and timeouts are unchanged.

### A37 Limit across all users (amends §9, §10)
New class `lib/Service/SearchSlots.php`:
```php
final class SearchSlots {
    public const SLOTS = 6;   // searches running at the same time, all users together
    public const TTL = 15;    // seconds; frees the slot of a crashed request, longer than SEARCH_BUDGET
    public function __construct(private ICacheFactory $cacheFactory) {}
    public function acquire(): ?string;             // handle, or null: all slots busy
    public function release(string $handle): void;
}
```
- Cache: `createDistributed('paperless_direct_search_slots')`; if not an `IMemcache` or its `isAvailable()` is false,
  `createLocal(...)` with the same prefix, used only if it is an `IMemcache`. Without an `IMemcache` → `acquire()` returns `''`
  (cannot limit, as in A5) and `release('')` does nothing.
- `acquire()`: `$id = bin2hex(random_bytes(8))`; for `$i` = 0..SLOTS-1: `$cache->add('slot' . $i, $id, TTL)` truthy →
  return `$i . ':' . $id`. None free → `null`. Any `\Throwable` from the cache → `null` (fail closed, S9).
- `release()`: only for a handle matching `/^([0-5]):([0-9a-f]{16})$/D`: `$cache->cad('slot' . $i, $id)`, so a slot taken over
  after the TTL is never freed by its former owner. Any `\Throwable` is swallowed.
- Provider: after `$rateLimiter->allow($uid)`: `$handle = $slots->acquire()`; `null` → empty, no request. Everything
  that calls the client runs inside `try { … } finally { $slots->release($handle); }`.
- `PaperlessSearchProvider` constructor:
  `(ConfigService $config, PaperlessClient $client, RateLimiter $rateLimiter, SearchSlots $slots, Clock $clock, IGroupManager $groupManager, IL10N $l10n, IURLGenerator $urlGenerator)`.
- `AdminSettings` constructor `(ConfigService $config, OCP\ICacheFactory $cacheFactory)`; param `cacheMissing` (bool) =
  `!$cacheFactory->isAvailable() && !$cacheFactory->isLocalCacheAvailable()`. If true the admin template shows, after
  the HTTP notice and before the form:
  `<div class="pds-notice" role="alert"><span aria-hidden="true">⚠</span><p><strong>{t:No memory cache.}</strong> {t:Nextcloud has no memory cache (APCu or Redis). Without one, the limits on the number of searches do not work.}</p></div>`

### A38 Translations (amends A16, A24)
Same seven languages, format, registers and quoting rules. The example word after `pl:` is translated; `pl:` itself never is.
Binding German values (one value = de and de_DE identical):

| Source | de | de_DE |
|---|---|---|
| `This page needs JavaScript. Without it nothing can be saved.` | Diese Seite braucht JavaScript. Ohne JavaScript lässt sich nichts speichern. | |
| `Your token and your searches are sent to this address:` | Dein Token und deine Suchbegriffe gehen an diese Adresse: | Ihr Token und Ihre Suchbegriffe gehen an diese Adresse: |
| `This connection is not encrypted (HTTP). Anyone listening on the network can read your token and your searches.` | Diese Verbindung ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann dein Token und deine Suchbegriffe lesen. | Diese Verbindung ist nicht verschlüsselt (HTTP). Wer im Netz mitlauscht, kann Ihr Token und Ihre Suchbegriffe lesen. |
| `The token has all rights of its Paperless account. Recommended: use an account that may only view documents.` | Das Token hat alle Rechte seines Paperless-Kontos. Empfohlen: ein Konto, das Dokumente nur ansehen darf. | |
| `The server address has changed. Reload the page and check it before you enter your token.` | Die Serveradresse hat sich geändert. Lade die Seite neu und prüfe die Adresse, bevor du dein Token eingibst. | Die Serveradresse hat sich geändert. Laden Sie die Seite neu und prüfen Sie die Adresse, bevor Sie Ihr Token eingeben. |
| `Search` | Suche | |
| `Ask Paperless on every search` | Paperless bei jeder Suche mitfragen | |
| `On: everything you type into the Nextcloud search is also sent to Paperless. Off: only searches that start with “pl:” are sent, for example “pl: invoice”.` | An: Alles, was du in die Nextcloud-Suche eingibst, geht auch an Paperless. Aus: Nur Suchen, die mit „pl:“ beginnen, gehen an Paperless, zum Beispiel „pl: Rechnung“. | An: Alles, was Sie in die Nextcloud-Suche eingeben, geht auch an Paperless. Aus: Nur Suchen, die mit „pl:“ beginnen, gehen an Paperless, zum Beispiel „pl: Rechnung“. |
| `Allow an unencrypted connection (HTTP)` | Unverschlüsselte Verbindung (HTTP) erlauben | |
| `Only needed when the internal address starts with http://. Tokens, search terms and results then cross the network in readable form.` | Nur nötig, wenn die interne Adresse mit http:// beginnt. Tokens, Suchbegriffe und Treffer gehen dann lesbar durchs Netz. | |
| `Please confirm the unencrypted connection (HTTP) or use an HTTPS address.` | Bitte bestätige die unverschlüsselte Verbindung (HTTP) oder nutze eine HTTPS-Adresse. | Bitte bestätigen Sie die unverschlüsselte Verbindung (HTTP) oder nutzen Sie eine HTTPS-Adresse. |
| `No memory cache.` | Kein Zwischenspeicher. | |
| `Nextcloud has no memory cache (APCu or Redis). Without one, the limits on the number of searches do not work.` | Nextcloud hat keinen Zwischenspeicher (APCu oder Redis). Ohne ihn wirken die Grenzen für die Zahl der Suchen nicht. | |

### A39 Documentation
- `docs/SECURITY.md`: section "Server-side requests" lists all four endpoints in a table (path, when, what is sent, what
  comes back, time limit): documents 8 s (also used with `page_size=1` to test a token), the three facet endpoints
  2 s each and only on result page 1; at most 8 s in total per search, DNS lookups not included. Says that every request
  carries the token in the `Authorization` header and the search term in the query string, so web servers and proxies in
  front of Nextcloud and Paperless may log search terms — check or shorten those logs. Describes: HTTPS default and the
  confirmation, displayed target address and its check on save (A33), the form without JavaScript, the switch and the
  `pl:` prefix (other Nextcloud search providers still receive the text typed, including the prefix), six slots across all
  users, no limits without a memory cache and the notice for it, token test not counted against the slots (its own limit: 5 per
  minute and user). Corrects every statement 0.3.0 makes wrong.
- `README.md`: HTTPS example for the internal URL; rows for the HTTP confirmation; the switch and prefix under "Each user";
  the recommendation of a view-only Paperless account; a sentence that documents are never stored in Nextcloud, while titles,
  dates and excerpts of up to 240 characters pass through the Nextcloud server and are shown there.

### A40 Layout (amends A17, A25)
Added files: `lib/Service/Clock.php`, `lib/Service/SearchSlots.php`. One new route (A35). No other additions.

### A41 Tests (amends §14) — required coverage for 0.3.0
- Forms: `method="post"` on both; `#pds-token` without `name` and `value`; every element of A32 rendered `disabled`; noscript
  text; scripts enable them (static scan) and only after the submit listener is registered.
- Personal page: target shown escaped, `data-target`, notice only when insecure, `targetUrl` `''` when not allowed or not
  configured. `saveToken`: wrong/empty/other-case target → 409, no request, nothing stored.
- `saveAdmin`: HTTP without confirmation → `http_not_confirmed` and **no** write; with → stored true; HTTPS or loopback with
  `allowHttp` true → stored false; existing HTTP config still searches; HTTP public URL needs no confirmation.
- Prefix table: `pl: rechnung`, `PL:rechnung`, `  pl:   rechnung `, `pl:ab` (empty), `pl:` (empty), `pl: pl: abc` → `pl: abc`,
  `plan` and `xpl: abc` are no prefix; each with the switch on and off; exact term sent; empty ones touch neither
  rate limiter, slots nor client.
- `savePreferences`: attributes, status codes, stored values. Uninstall removes all user values.
- Budget with a fake clock: 0 s → three facet types; exactly 6 s used → still queried; just above 6 s → none; time
  passing between types stops the later ones.
- `SearchSlots`: six acquired, seventh `null`; release frees; a foreign or malformed handle frees nothing; TTL passed to
  `add`; no memcache → `''`; NullCache-like cache never blocks; throwing cache → `null` / silent release. Provider: slot
  released on success, on client failure and when a facet throws; busy → no request.
- `AdminSettings` `cacheMissing` truth table; notice only when true.
- l10n and static scans extended to the new strings, files, constants and the second personal route.
- Existing tests that encode 0.2.x facts are updated, not deleted.

### A42 Fixes after the independent security review of 0.3.0 — binding, override A31–A41 where they differ

**A42.1 Share per user (A37).** `SearchSlots`: `public const USER_SLOTS = 3;`, `acquire(string $userId): ?string`. First a user
slot: `add('u' . hash('sha256', $userId) . ':' . $u, $id, TTL)` for `$u` = 0..USER_SLOTS-1; none free → `null` without
touching the shared slots. Then a shared slot as before; none free → free the user slot (`cad`) and return `null`. The handle
carries everything `release(string $handle)` needs to free both with `cad`; format `<shared>:<u>:<sha256>:<id>`, strictly
validated. `''` without a memory cache as before. Three, not fewer: while someone types, older searches still run and must
not block the newest one.

**A42.2 Confirmation belongs to one address (A34).** `js/admin.js`: an `input` event on `#pds-internal-url` unticks
`#pds-allow-http`. Server side unchanged.

**A42.3 The token is bound to the address that was checked (A33).** `ConfigService::saveToken(string $userId, string $token, string $url)`
stores `hash('sha256', $url)`; the controller passes `$target`. If the setting changed meanwhile, `getToken` returns null
(fail closed). `PersonalController::saveToken`: `string $target = ''`, so a missing value ends as `address_changed`.

**A42.4 No casting of the switch (A35).** `savePreferences(mixed $autoSearch = null)`; not `is_bool` → 400
`code: invalid_settings`, nothing stored (checked after user and group).

**A42.5 Displayed address (A33).** `targetUrl` is `''` if `UrlValidator::normalize(getInternalUrl())` throws. The template then
shows no address block, and saving ends as `address_changed`.

**A42.6 Small.** `#pds-auto-search` gets `autocomplete="off"`. `.pds-settings .pds-actions` gets `margin-bottom: 20px`.

**A42.7 Documentation.** `docs/SECURITY.md`: the admin page disables only its Save button; the per-user share (3 of 6)
replaces the "not a fair share" sentence. `README.md` and `docs/SECURITY.md`: Nextcloud runs an app's uninstall step also when the app
is **disabled** (`occ app:disable`, or automatically when a Nextcloud update finds it incompatible): all tokens and settings are
then deleted and must be entered again. Do not disable the app for troubleshooting.

**A42.8 Tests.** Cover A42.1–A42.6. The real-clock test sleeps 50 ms and asserts at least 0.03 s. `ScriptV3Test`: static checks
that fail when `preventDefault()` is missing from a submit handler, when anything is enabled before the last handler is attached,
when `target` is not taken from `form.dataset.target`, when the failure branches do not restore `!wanted`, or when the sent value
is not the box's `checked`.

### A43 The stored address is re-validated before every request (amends §8, A13, A28)

`PaperlessClient::fetchEndpoint()`: after the `not_configured` and token checks and before the URL is built,
`UrlValidator::normalize(getInternalUrl())` is called. If it throws → `PaperlessException('not_configured')` without a request
and without a log entry, exactly as for an empty address. A value written around `saveAdmin()` (occ, database) is therefore never
requested and no token is sent to it. The URL is still built from the stored value, not from the normalized one, so the address
the token is bound to (A42.3) and the address that is requested stay the same string. This applies to `search`, `testToken` and
`findFacets`.

Tests: `PaperlessClientTest::testInvalidStoredUrlMakesNoRequest` (other scheme, credentials, query, fragment, numeric host
shorthand, path traversal, no scheme) asserts the reason, no request and no log record for all three methods.

### A44 No search without a link base (amends §10, A14.5)

`PaperlessSearchProvider::search()`: after the limit is clamped and before the rate limiter, `$base = $config->getLinkBaseUrl()`;
`''` → the empty result, without a rate limit use, a slot or a request. This replaces A14.5 (hit entries with a link that has no
server part). It happens only when the public URL was written around `saveAdmin()` and is rejected by `UrlValidator`; an invalid
internal URL already ends without a request (A43). The condition for facet and all-results entries is `$pageNumber === 1` alone.

Tests: `PaperlessSearchProviderTest::testInvalidPublicUrlIsEmptyWithoutAnyRequestOrRateLimitUse`.

`docs/SECURITY.md` (Server-side requests): states A43 and A44 in one paragraph.

### A45 Release 0.3.1 (amends A31)

`appinfo/info.xml` `<version>0.3.1</version>`. Contains A43, A44 and A46. The summary says that no documents are copied, the
description says that AI tools are used in the development. The elements are in the order the App Store schema (`info.xsd`)
requires. `CHANGELOG.md` at the root is part of the app package; it has one
section per release, `## X.Y.Z - YYYY-MM-DD` with `### Added`, `### Changed`, `### Fixed` or `### Security` below it. The Nextcloud
App Store shows the section whose version equals the one in `info.xml`. The screenshots in `info.xml` link to `docs/screenshots/` on
`main`; they are not part of the app package and show invented data only.

Tests: `StaticScanTest::testInfoXml` (version), `DocsTest::testChangelogHasASectionForTheCurrentVersion`.

### A46 Documents first (replaces the entry order in A14.2)

Entry order on page 1: the first `HITS_BEFORE_FACETS = 2` hit entries, then the facet entries, then the remaining hit entries,
then the all-results entry. With fewer hits the facet entries follow the last one; without hits there are only facet entries.
Reason: Nextcloud 35 first shows three entries per provider. With the facets in front a search with a matching tag,
correspondent and document type showed no document until "More from Paperless" was opened. Everything else in A14 is unchanged:
which facets are asked, their own order, the cap and the pages from 2 on.

Tests: `PaperlessSearchProviderFacetsTest::testPageOneOrderPutsTwoHitsBeforeTheFacets`.
