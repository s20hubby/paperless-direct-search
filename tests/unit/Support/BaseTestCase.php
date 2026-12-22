<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Support;

use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCA\PaperlessDirectSearch\Service\Clock;
use OCA\PaperlessDirectSearch\Service\SearchSlots;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Service\RateLimiter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Security\ICredentialsManager;
use PHPUnit\Framework\TestCase;

/**
 * In-memory fakes for every OCP collaborator. System config access
 * (allow_local_remote_servers etc.) throws, so an implementation that touches
 * it fails loudly (S2).
 */
abstract class BaseTestCase extends TestCase {
	public const APP = 'paperless_direct_search';
	/** 29 chars; the marker sits after char 15 so PHP's truncated exception-trace args cannot reveal it. */
	public const TOKEN = 'abcdefghij0123456789LEAKTOKEN';
	public const OTHER_TOKEN = 'zyxwvutsrq9876543210OTHERTOKEN';
	public const INTERNAL = 'http://192.0.2.10:8000';
	public const PUBLIC_URL = 'https://paperless.example.org';
	public const CRED_ID = 'paperless_direct_search.token';

	/** @var array<string, array<string, mixed>> app => key => value */
	public array $appValues = [];
	/** @var list<array{0: string, 1: string, 2: string, 3: mixed}> */
	public array $appWrites = [];
	/** @var array<string, array<string, array<string, mixed>>> uid => app => key => value */
	public array $userValues = [];
	/** @var array<string, array<string, mixed>> uid => identifier => credential */
	public array $creds = [];
	/** @var list<array{0: string, 1: string, 2: string}> */
	public array $credCalls = [];
	/** @var list<string> every IConfig::getUserValue key read (getToken reads token_url_hash, hasToken does not) */
	public array $userValueReads = [];
	public ?\Throwable $retrieveThrows = null;
	public ?\Throwable $storeThrows = null;

	/** @var list<array{uri: string, options: array}> */
	public array $requests = [];
	public int $newClientCalls = 0;
	/** @var callable|null fn(string $uri, array $options): IResponse */
	public $responder = null;

	public SpyLogger $logger;

	/** @var array<string, list<string>> uid => groups */
	public array $userGroups = [];
	/** @var list<array{0: string, 1: string}> */
	public array $groupChecks = [];

	public int $now = 1_800_000_000;
	/** @var array<string, mixed> */
	public array $cacheStore = [];
	/** @var list<array{0: string, 1: mixed, 2: int}> */
	public array $cacheSets = [];
	/** @var list<string> */
	public array $cacheFactoryPrefixes = [];

	/** IConfig::deleteAppFromAllUsers calls (app ids). @var list<string> */
	public array $userWipes = [];
	public ?\Closure $onUserWipe = null;

	/** Caches handed to SearchSlots (0.3.0, A37). */
	public ?ICache $slotCache = null;
	public ?ICache $slotLocalCache = null;
	/** @var list<array{0: string, 1: string}> [factory method, prefix] used by SearchSlots */
	public array $slotFactoryCalls = [];
	/** Instance of FakeClock once Service\Clock exists. */
	public ?object $clock = null;

	protected IAppConfig $appConfigMock;
	protected IConfig $iConfigMock;
	protected ICredentialsManager $credManagerMock;

	protected function setUp(): void {
		parent::setUp();
		$this->appValues = [];
		$this->appWrites = [];
		$this->userValues = [];
		$this->creds = [];
		$this->credCalls = [];
		$this->userValueReads = [];
		$this->retrieveThrows = null;
		$this->storeThrows = null;
		$this->requests = [];
		$this->newClientCalls = 0;
		$this->responder = null;
		$this->logger = new SpyLogger();
		$this->userGroups = [];
		$this->groupChecks = [];
		$this->cacheStore = [];
		$this->cacheSets = [];
		$this->cacheFactoryPrefixes = [];
		$this->l10nCalls = [];
		$this->userWipes = [];
		$this->onUserWipe = null;
		$this->slotCache = new FakeMemcache();
		$this->slotLocalCache = new FakeMemcache();
		$this->slotFactoryCalls = [];
		$this->clock = null;
		$this->buildConfigMocks();
	}

	// ---------------------------------------------------------------- config

	private function buildConfigMocks(): void {
		$app = $this->createMock(IAppConfig::class);
		$app->method('getValueString')->willReturnCallback(
			fn (string $a, string $k, string $d = '') => $this->appValues[$a][$k] ?? $d
		);
		$app->method('getValueBool')->willReturnCallback(
			fn (string $a, string $k, bool $d = false) => (bool)($this->appValues[$a][$k] ?? $d)
		);
		$app->method('getValueArray')->willReturnCallback(
			fn (string $a, string $k, array $d = []) => $this->appValues[$a][$k] ?? $d
		);
		$app->method('hasKey')->willReturnCallback(
			fn (string $a, string $k) => array_key_exists($k, $this->appValues[$a] ?? [])
		);
		foreach (['setValueString', 'setValueBool', 'setValueArray'] as $m) {
			$app->method($m)->willReturnCallback(function (string $a, string $k, $v) use ($m): bool {
				$this->appWrites[] = [$m, $a, $k, $v];
				$this->appValues[$a][$k] = $v;
				return true;
			});
		}
		$this->appConfigMock = $app;

		$cfg = $this->createMock(IConfig::class);
		$cfg->method('getUserValue')->willReturnCallback(function ($u, $a, $k, $d = '') {
			$this->userValueReads[] = $k;
			return $this->userValues[$u][$a][$k] ?? $d;
		});
		$cfg->method('setUserValue')->willReturnCallback(function ($u, $a, $k, $v) {
			$this->userValues[$u][$a][$k] = $v;
		});
		$cfg->method('deleteUserValue')->willReturnCallback(function ($u, $a, $k) {
			unset($this->userValues[$u][$a][$k]);
		});
		$cfg->method('deleteAppFromAllUsers')->willReturnCallback(function ($app): void {
			$this->userWipes[] = $app;
			foreach (array_keys($this->userValues) as $u) {
				unset($this->userValues[$u][$app]);
			}
			if ($this->onUserWipe !== null) {
				($this->onUserWipe)();
			}
		});
		foreach (['getSystemValue', 'getSystemValueBool', 'getSystemValueString', 'getSystemValueInt',
			'setSystemValue', 'setSystemValues', 'deleteSystemValue', 'getAppValue', 'setAppValue'] as $m) {
			$cfg->method($m)->willReturnCallback(function () use ($m): never {
				throw new \LogicException('IConfig::' . $m . ' must not be used (S2: no system/app config via IConfig)');
			});
		}
		$this->iConfigMock = $cfg;

		$cm = $this->createMock(ICredentialsManager::class);
		$cm->method('store')->willReturnCallback(function (string $u, string $id, $c): void {
			if ($this->storeThrows !== null) {
				throw $this->storeThrows;
			}
			$this->credCalls[] = ['store', $u, $id];
			$this->creds[$u][$id] = $c;
		});
		$cm->method('retrieve')->willReturnCallback(function (string $u, string $id) {
			$this->credCalls[] = ['retrieve', $u, $id];
			if ($this->retrieveThrows !== null) {
				throw $this->retrieveThrows;
			}
			return $this->creds[$u][$id] ?? null;
		});
		$cm->method('delete')->willReturnCallback(function (string $u, string $id): int {
			$this->credCalls[] = ['delete', $u, $id];
			$existed = isset($this->creds[$u][$id]);
			unset($this->creds[$u][$id]);
			return $existed ? 1 : 0;
		});
		$this->credManagerMock = $cm;
	}

	protected function config(): ConfigService {
		return new ConfigService($this->appConfigMock, $this->iConfigMock, $this->credManagerMock);
	}

	protected function configure(
		string $internal = self::INTERNAL,
		string $public = '',
		bool $allowLocal = false,
		array $groups = [],
	): void {
		$this->appValues[self::APP]['internal_url'] = $internal;
		$this->appValues[self::APP]['public_url'] = $public;
		$this->appValues[self::APP]['allow_local'] = $allowLocal;
		$this->appValues[self::APP]['allowed_groups'] = $groups;
	}

	/** Seeds a token bound to $boundTo (default: the configured internal URL) without using ConfigService. */
	protected function seedToken(string $uid = 'alice', string $token = self::TOKEN, ?string $boundTo = self::INTERNAL): void {
		$this->creds[$uid][self::CRED_ID] = $token;
		if ($boundTo !== null) {
			$this->userValues[$uid][self::APP]['token_url_hash'] = hash('sha256', $boundTo);
		}
	}

	// ----------------------------------------------------------------- http

	protected function response(int $status, mixed $body = '', array $headers = []): IResponse {
		$r = $this->createMock(IResponse::class);
		$r->method('getStatusCode')->willReturn($status);
		$r->method('getBody')->willReturn($body);
		$r->method('getHeader')->willReturnCallback(fn (string $k) => $headers[$k] ?? '');
		$r->method('getHeaders')->willReturn(array_map(static fn ($v) => [$v], $headers));
		return $r;
	}

	protected function respond(int $status, mixed $body = '', array $headers = []): void {
		$this->responder = fn () => $this->response($status, $body, $headers);
	}

	protected function respondJson(array $data, int $status = 200): void {
		$this->respond($status, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
	}

	protected function respondThrows(\Throwable $e): void {
		$this->responder = static function () use ($e): never {
			throw $e;
		};
	}

	protected function clientService(): IClientService {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(function (string $uri, array $options = []): IResponse {
			$this->requests[] = ['uri' => $uri, 'options' => $options];
			if ($this->responder === null) {
				throw new \LogicException('no responder configured');
			}
			return ($this->responder)($uri, $options);
		});
		foreach (['request', 'post', 'head', 'put', 'patch', 'delete', 'options', 'sendRequest'] as $m) {
			$client->expects($this->never())->method($m);
		}
		$svc = $this->createMock(IClientService::class);
		$svc->method('newClient')->willReturnCallback(function () use ($client): IClient {
			$this->newClientCalls++;
			return $client;
		});
		return $svc;
	}

	protected function client(): PaperlessClient {
		return new PaperlessClient($this->clientService(), $this->config(), $this->logger);
	}

	// -------------------------------------------------------------- limiter

	protected function limiter(): RateLimiter {
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $k) => $this->cacheStore[$k] ?? null);
		$cache->method('set')->willReturnCallback(function (string $k, $v, int $ttl = 0): bool {
			$this->cacheSets[] = [$k, $v, $ttl];
			$this->cacheStore[$k] = $v;
			return true;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturnCallback(function (string $p = '') use ($cache): ICache {
			$this->cacheFactoryPrefixes[] = $p;
			return $cache;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->now);
		return new RateLimiter($factory, $time);
	}

	/** @var list<string> */
	public array $localPrefixes = [];

	protected function limiterWith(\OCP\ICache $distributed, ?\OCP\ICache $local = null): RateLimiter {
		$local ??= new \OCA\PaperlessDirectSearch\Tests\Support\FakePlainCache();
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturnCallback(function (string $p = '') use ($distributed): ICache {
			$this->cacheFactoryPrefixes[] = $p;
			return $distributed;
		});
		$factory->method('createLocal')->willReturnCallback(function (string $p = '') use ($local): ICache {
			$this->localPrefixes[] = $p;
			return $local;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->now);
		return new RateLimiter($factory, $time);
	}

	/** PSR-7 response mock carrying only headers (case-insensitive lookup). */
	protected function psrResponse(array $headers): \Psr\Http\Message\ResponseInterface {
		$lc = [];
		foreach ($headers as $k => $v) {
			$lc[strtolower((string)$k)] = (string)$v;
		}
		$r = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
		$r->method('hasHeader')->willReturnCallback(fn ($n) => isset($lc[strtolower((string)$n)]));
		$r->method('getHeader')->willReturnCallback(fn ($n) => isset($lc[strtolower((string)$n)]) ? [$lc[strtolower((string)$n)]] : []);
		$r->method('getHeaderLine')->willReturnCallback(fn ($n) => $lc[strtolower((string)$n)] ?? '');
		$r->method('getHeaders')->willReturn(array_map(static fn ($v) => [$v], $lc));
		return $r;
	}

	// ------------------------------------------------------------- provider

	protected function groupManager(): IGroupManager {
		$gm = $this->createMock(IGroupManager::class);
		$gm->method('isInGroup')->willReturnCallback(function ($uid, $gid): bool {
			$this->groupChecks[] = [$uid, $gid];
			return in_array($gid, $this->userGroups[$uid] ?? [], true);
		});
		return $gm;
	}

	/** @var list<array{0: string, 1: list<mixed>}> every IL10N::t / IL10N::n call: ['t'|'n', args] */
	public array $l10nCalls = [];

	/**
	 * IL10N fake that records every call and renders like Nextcloud does for English:
	 * t(): %s placeholders are filled from $parameters; n(): singular for 1, plural otherwise, %n = count.
	 */
	protected function l10n(): IL10N {
		$fill = static function (string $text, array $params): string {
			foreach (array_values($params) as $p) {
				$pos = strpos($text, '%s');
				if ($pos !== false) {
					$text = substr_replace($text, (string)$p, $pos, 2);
				}
			}
			return $text;
		};
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(function (string $text, $params = []) use ($fill): string {
			$this->l10nCalls[] = ['t', [$text, $params]];
			return $fill($text, (array)$params);
		});
		$l10n->method('n')->willReturnCallback(function (string $s, string $p, int $count, array $params = []) use ($fill): string {
			$this->l10nCalls[] = ['n', [$s, $p, $count, $params]];
			return $fill(str_replace('%n', (string)$count, $count === 1 ? $s : $p), $params);
		});
		return $l10n;
	}

	protected function provider(): PaperlessSearchProvider {
		$gm = $this->groupManager();
		$url = $this->createMock(IURLGenerator::class);
		$url->method('imagePath')->willReturnCallback(fn (string $a, string $f) => 'IMG:' . $a . ':' . $f);
		if (!class_exists(SearchSlots::class) || !class_exists(Clock::class)) {
			// Pre-0.3.0 constructor. Only reached when the new classes are missing: then the 0.3.0 tests
			// (slots, budget, signature) fail on their own assertions, and the older behaviour stays testable.
			return new PaperlessSearchProvider($this->config(), $this->client(), $this->limiter(), $gm, $this->l10n(), $url);
		}
		return new PaperlessSearchProvider($this->config(), $this->client(), $this->limiter(), $this->slots(), $this->clock(), $gm, $this->l10n(), $url);
	}

	// ---------------------------------------------------------------- 0.3.0

	/** Fails (instead of erroring) when a 0.3.0 class or method does not exist. */
	protected function needs(string $class, ?string $method = null): void {
		if (!class_exists($class)) {
			$this->fail('0.3.0: class missing: ' . $class);
		}
		if ($method !== null && !method_exists($class, $method)) {
			$this->fail('0.3.0: method missing: ' . $class . '::' . $method);
		}
	}

	protected function slots(): SearchSlots {
		$this->needs(SearchSlots::class);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturnCallback(function (string $p = ''): ICache {
			$this->slotFactoryCalls[] = ['createDistributed', $p];
			return $this->slotCache;
		});
		$factory->method('createLocal')->willReturnCallback(function (string $p = ''): ICache {
			$this->slotFactoryCalls[] = ['createLocal', $p];
			return $this->slotLocalCache;
		});
		return new SearchSlots($factory);
	}

	/** One fake clock per test; its public $t is the current monotonic time in seconds. */
	protected function clock(): object {
		$this->needs(Clock::class);
		require_once __DIR__ . '/FakeClock.php';
		return $this->clock ??= new FakeClock();
	}

	protected function user(string $uid = 'alice'): IUser {
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		return $u;
	}

	protected function query(string $term, mixed $cursor = null, int $limit = 5): ISearchQuery {
		$q = $this->createMock(ISearchQuery::class);
		$q->method('getTerm')->willReturn($term);
		$q->method('getCursor')->willReturn($cursor);
		$q->method('getLimit')->willReturn($limit);
		$q->method('getRoute')->willReturn('files.View.index');
		$q->method('getRouteParameters')->willReturn([]);
		return $q;
	}

	/** @return array{name: string, isPaginated: bool, entries: list<array>, cursor: mixed} */
	protected function json(SearchResult $r): array {
		/** @var array{name: string, isPaginated: bool, entries: list<array>, cursor: mixed} $a */
		$a = $r->jsonSerialize();
		foreach ($a['entries'] as $i => $e) {
			if ($e instanceof \JsonSerializable) {
				$a['entries'][$i] = $e->jsonSerialize();
			}
		}
		return $a;
	}

	/**
	 * A standard 200 response with $n hits for /api/documents/; the facet endpoints (0.2.0) answer
	 * with an empty result list so that tests of hit behaviour are not disturbed by facets.
	 */
	protected function respondHits(int $n = 1, bool $next = false): void {
		$results = [];
		for ($i = 1; $i <= $n; $i++) {
			$results[] = [
				'id' => $i,
				'title' => 'Doc ' . $i,
				'created' => '2024-05-17',
				'__search_hit__' => ['highlights' => '<span class="match">Hit</span> ' . $i],
			];
		}
		$docs = json_encode(['count' => $n, 'next' => $next ? 'http://evil.example/api/documents/?page=2' : null, 'results' => $results], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
		$this->responder = fn (string $uri) => $this->response(200, str_ends_with($uri, '/api/documents/') ? $docs : '{"results":[]}');
	}

	/**
	 * Routes by API path. $routes: '/api/tags/' => [status, body (array is json-encoded)] | \Throwable (thrown by get())
	 * | callable(string $uri, array $options): IResponse. A path without route throws (shows up as "unreachable"
	 * and stays visible in $this->requests).
	 *
	 * @param array<string, array|\Throwable|callable> $routes
	 */
	protected function respondByPath(array $routes): void {
		$this->responder = function (string $uri, array $options) use ($routes): IResponse {
			if (preg_match('#(/api/[a-z_]+/)$#', $uri, $m) !== 1 || !array_key_exists($m[1], $routes)) {
				throw new \LogicException('unrouted ' . $uri);
			}
			$r = $routes[$m[1]];
			if ($r instanceof \Throwable) {
				throw $r;
			}
			if (is_callable($r)) {
				return $r($uri, $options);
			}
			[$status, $body] = $r;
			return $this->response($status, is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) : $body);
		};
	}

	/** Requests that went to /api/documents/ only. @return list<array{uri: string, options: array}> */
	protected function docRequests(): array {
		return array_values(array_filter($this->requests, static fn (array $r) => str_ends_with($r['uri'], '/api/documents/')));
	}

	/** Requests to anything but /api/documents/. @return list<array{uri: string, options: array}> */
	protected function facetRequests(): array {
		return array_values(array_filter($this->requests, static fn (array $r) => !str_ends_with($r['uri'], '/api/documents/')));
	}

	/**
	 * Spec A18: every URL the client ever requests, in the whole suite, is the admin-set base plus exactly one
	 * of the four fixed API paths; never a query string, never anything from input.
	 */
	protected function assertPostConditions(): void {
		parent::assertPostConditions();
		foreach ($this->requests as $r) {
			$this->assertMatchesRegularExpression(
				'#^https?://[A-Za-z0-9.\[\]:-]+(/[A-Za-z0-9._~-]+)*/api/(documents|tags|correspondents|document_types)/$#D',
				$r['uri'],
				'requested URL is not <base> + one of the four fixed paths',
			);
		}
	}
}
