<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Model\Facet;
use OCA\PaperlessDirectSearch\Model\Hit;
use OCA\PaperlessDirectSearch\Model\SearchPage;
use OCA\PaperlessDirectSearch\Search\PaperlessSearchProvider;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

final class PaperlessClient {
	public const CONNECT_TIMEOUT = 3;
	public const TIMEOUT = 8;
	public const FACET_TIMEOUT = 2;
	public const FACET_CONNECT_TIMEOUT = 1;
	public const MAX_BODY_BYTES = 2_000_000;
	public const MAX_PAGE_SIZE = 10;
	public const FACET_PAGE_SIZE = 3;

	private const ENDPOINTS = ['documents' => '/api/documents/', Facet::TYPE_TAG => '/api/tags/', Facet::TYPE_CORRESPONDENT => '/api/correspondents/', Facet::TYPE_DOCUMENT_TYPE => '/api/document_types/'];

	public function __construct(
		private IClientService $clientService,
		private ConfigService $config,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws PaperlessException
	 */
	public function search(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $term, int $page, int $pageSize): SearchPage {
		$page = max(1, min(PaperlessSearchProvider::MAX_PAGE, $page));
		$pageSize = max(1, min(self::MAX_PAGE_SIZE, $pageSize));
		$response = $this->fetchEndpoint('documents', $token, [
			'query' => $term,
			'page' => $page,
			'page_size' => $pageSize,
			'fields' => 'id,title,created,__search_hit__',
		], self::TIMEOUT, self::CONNECT_TIMEOUT);
		$status = $response->getStatusCode();
		$this->failOnStatus($status, true);
		$body = $this->readBody($response, $status);

		try {
			$data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
		} catch (\Throwable) {
			throw $this->fail('invalid_response', $status);
		}
		if (!is_array($data) || !isset($data['results']) || !is_array($data['results']) || !array_is_list($data['results'])) {
			throw $this->fail('invalid_response', $status);
		}
		// Only tested, never requested (S1).
		$hasMore = isset($data['next']) && is_string($data['next']) && $data['next'] !== '';

		$hits = [];
		foreach ($data['results'] as $item) {
			if (count($hits) >= self::MAX_PAGE_SIZE) {
				break;
			}
			$hit = $this->toHit($item);
			if ($hit !== null) {
				$hits[] = $hit;
			}
		}
		return new SearchPage($hits, $hasMore);
	}

	/**
	 * @return list<Facet>
	 * @throws PaperlessException
	 */
	public function findFacets(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $term, string $type): array {
		if (!in_array($type, Facet::TYPES, true)) {
			return [];
		}
		$response = $this->fetchEndpoint($type, $token, [
			'name__icontains' => $term,
			'ordering' => '-document_count',
			'page_size' => self::FACET_PAGE_SIZE,
		], self::FACET_TIMEOUT, self::FACET_CONNECT_TIMEOUT);
		$status = $response->getStatusCode();
		$this->failOnStatus($status, true);
		$body = $this->readBody($response, $status);

		try {
			$data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
		} catch (\Throwable) {
			throw $this->fail('invalid_response', $status);
		}
		if (!is_array($data) || !isset($data['results']) || !is_array($data['results']) || !array_is_list($data['results'])) {
			throw $this->fail('invalid_response', $status);
		}

		$facets = [];
		foreach ($data['results'] as $item) {
			if (count($facets) >= self::FACET_PAGE_SIZE) {
				break;
			}
			$facet = $this->toFacet($type, $item);
			if ($facet !== null) {
				$facets[] = $facet;
			}
		}
		return $facets;
	}

	private function toFacet(string $type, mixed $item): ?Facet {
		if (!is_array($item)) {
			return null;
		}
		$id = $item['id'] ?? null;
		if (!is_int($id) || $id <= 0) {
			return null;
		}
		$name = $item['name'] ?? null;
		if (!is_string($name)) {
			return null;
		}
		$name = TextSanitizer::toPlain($name, PaperlessSearchProvider::NAME_MAX);
		if ($name === '') {
			return null;
		}
		$count = $item['document_count'] ?? null;
		if (!is_int($count) || $count < 0) {
			$count = null;
		} elseif ($count === 0) {
			return null;
		}
		return new Facet($type, $id, $name, $count);
	}

	/**
	 * @return bool true: accepted, false: 401/403
	 * @throws PaperlessException
	 */
	public function testToken(#[\SensitiveParameter] string $token): bool {
		$response = $this->fetchEndpoint('documents', $token, ['page_size' => 1, 'fields' => 'id'], self::TIMEOUT, self::CONNECT_TIMEOUT);
		$status = $response->getStatusCode();
		if ($status === 401 || $status === 403) {
			return false;
		}
		$this->failOnStatus($status, false);
		$this->readBody($response, $status);
		return true;
	}

	/**
	 * @param array<string, int|string> $query
	 * @throws PaperlessException
	 */
	private function fetchEndpoint(string $endpoint, #[\SensitiveParameter] string $token, #[\SensitiveParameter] array $query, int $timeout, int $connectTimeout): IResponse {
		if (!$this->config->isConfigured()) {
			throw new PaperlessException('not_configured');
		}
		if (!TokenValidator::isValid($token)) {
			throw new PaperlessException('unauthorized');
		}
		$base = $this->config->getInternalUrl();
		// Re-validate on read, so a value written around saveAdmin() (occ, database) is never requested.
		try {
			UrlValidator::normalize($base);
		} catch (\InvalidArgumentException) {
			throw new PaperlessException('not_configured');
		}
		$url = $base . self::ENDPOINTS[$endpoint];
		$tooLarge = false;
		$options = [
			'headers' => [
				'Authorization' => 'Token ' . $token,
				'Accept' => 'application/json',
				'Accept-Encoding' => 'identity',
			],
			'query' => $query,
			'timeout' => $timeout,
			'connect_timeout' => $connectTimeout,
			'allow_redirects' => false,
			'http_errors' => false,
			'nextcloud' => ['allow_local_address' => $this->config->allowLocal()],
			'decode_content' => false,
			'on_headers' => function (ResponseInterface $r) use (&$tooLarge): void {
				$length = $r->getHeaderLine('Content-Length');
				if ($r->hasHeader('Content-Length')
					&& (preg_match('/^[0-9]+$/D', $length) !== 1 || (int)$length > self::MAX_BODY_BYTES)) {
					$tooLarge = true;
					throw new \RuntimeException('too_large');
				}
				$encoding = strtolower(trim($r->getHeaderLine('Content-Encoding')));
				if ($encoding !== '' && $encoding !== 'identity') {
					$tooLarge = true;
					throw new \RuntimeException('too_large');
				}
			},
			'progress' => function (int $downloadTotal, int $downloaded, int $uploadTotal, int $uploaded) use (&$tooLarge): void {
				if ($downloaded > self::MAX_BODY_BYTES || $downloadTotal > self::MAX_BODY_BYTES) {
					$tooLarge = true;
					throw new \RuntimeException('too_large');
				}
			},
		];
		try {
			return $this->clientService->newClient()->get($url, $options);
		} catch (\Throwable) {
			throw $this->fail($tooLarge ? 'too_large' : 'unreachable', 0);
		}
	}

	/**
	 * @throws PaperlessException
	 */
	private function failOnStatus(int $status, bool $unauthorizedIsError): void {
		if (in_array($status, [301, 302, 303, 307, 308], true)) {
			throw $this->fail('redirect', $status);
		}
		if (($status === 401 || $status === 403) && $unauthorizedIsError) {
			throw $this->fail('unauthorized', $status);
		}
		if ($status !== 200) {
			throw $this->fail('http_error', $status);
		}
	}

	/**
	 * @throws PaperlessException
	 */
	private function readBody(IResponse $response, int $status): string {
		try {
			$body = $response->getBody();
			if (is_resource($body)) {
				$data = stream_get_contents($body, self::MAX_BODY_BYTES + 1);
				$body = $data === false ? '' : $data;
			}
		} catch (\Throwable) {
			throw $this->fail('unreachable', $status);
		}
		if (!is_string($body)) {
			throw $this->fail('invalid_response', $status);
		}
		if (strlen($body) > self::MAX_BODY_BYTES) {
			throw $this->fail('too_large', $status);
		}
		return $body;
	}

	private function toHit(mixed $item): ?Hit {
		if (!is_array($item)) {
			return null;
		}
		$id = $item['id'] ?? null;
		if (!is_int($id) || $id <= 0) {
			return null;
		}
		$title = '';
		if (isset($item['title']) && is_string($item['title'])) {
			$title = TextSanitizer::toPlain($item['title'], PaperlessSearchProvider::TITLE_MAX);
		}
		if ($title === '') {
			$title = '#' . $id;
		}
		$created = null;
		if (isset($item['created']) && is_string($item['created'])
			&& preg_match('/^(\d{4}-\d{2}-\d{2})/', $item['created'], $m) === 1) {
			$created = $m[1];
		}
		$excerpt = '';
		$searchHit = $item['__search_hit__'] ?? null;
		if (is_array($searchHit) && isset($searchHit['highlights']) && is_string($searchHit['highlights'])) {
			$excerpt = TextSanitizer::toPlain($searchHit['highlights'], PaperlessSearchProvider::EXCERPT_MAX);
		}
		return new Hit($id, $title, $created, $excerpt);
	}

	/**
	 * Logs only the reason code and HTTP status (S9).
	 */
	private function fail(string $reason, int $status): PaperlessException {
		$this->logger->warning('Paperless request failed: ' . $reason, [
			'app' => Application::APP_ID,
			'status' => $status,
		]);
		return new PaperlessException($reason);
	}
}
