<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Search;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCA\PaperlessDirectSearch\Model\Facet;
use OCA\PaperlessDirectSearch\Service\Clock;
use OCA\PaperlessDirectSearch\Service\ConfigService;
use OCA\PaperlessDirectSearch\Service\PaperlessClient;
use OCA\PaperlessDirectSearch\Service\PaperlessException;
use OCA\PaperlessDirectSearch\Service\RateLimiter;
use OCA\PaperlessDirectSearch\Service\SearchSlots;
use OCA\PaperlessDirectSearch\Service\TextSanitizer;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

final class PaperlessSearchProvider implements IProvider {
	public const PROVIDER_ID = 'paperless_direct_search';
	public const MIN_TERM_LENGTH = 3;
	public const MAX_TERM_LENGTH = 200;
	public const MAX_PAGE = 50;
	public const TITLE_MAX = 200;
	public const EXCERPT_MAX = 240;
	public const NAME_MAX = 100;
	public const MAX_FACETS = 5;
	public const HITS_BEFORE_FACETS = 2;
	public const TERM_DISPLAY_MAX = 60;
	public const PREFIX = 'pl:';
	public const SEARCH_BUDGET = 8;

	public function __construct(
		private ConfigService $config,
		private PaperlessClient $client,
		private RateLimiter $rateLimiter,
		private SearchSlots $slots,
		private Clock $clock,
		private IGroupManager $groupManager,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getId(): string {
		return self::PROVIDER_ID;
	}

	public function getName(): string {
		return $this->l10n->t('Paperless');
	}

	public function getOrder(string $route, array $routeParameters): int {
		return 60;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult {
		$empty = SearchResult::complete($this->getName(), []);

		if (!$this->config->isConfigured()) {
			return $empty;
		}
		$uid = $user->getUID();

		$groups = $this->config->getAllowedGroups();
		if ($groups !== []) {
			$member = false;
			foreach ($groups as $gid) {
				if ($this->groupManager->isInGroup($uid, $gid)) {
					$member = true;
					break;
				}
			}
			if (!$member) {
				return $empty;
			}
		}

		$token = $this->config->getToken($uid);
		if ($token === null) {
			return $empty;
		}

		$term = preg_replace('/[\x00-\x1F\x7F]/u', ' ', trim($query->getTerm()));
		if ($term === null) {
			return $empty;
		}
		$term = trim($term);
		if (strncasecmp($term, self::PREFIX, strlen(self::PREFIX)) === 0) {
			// Explicit search: the prefix is removed once and never leaves this server.
			$term = trim(substr($term, strlen(self::PREFIX)));
		} elseif (!$this->config->isAutoSearch($uid)) {
			return $empty;
		}
		$length = mb_strlen($term, 'UTF-8');
		if ($length < self::MIN_TERM_LENGTH || $length > self::MAX_TERM_LENGTH) {
			return $empty;
		}

		$cursor = $query->getCursor();
		if ($cursor === null) {
			$pageNumber = 1;
		} elseif (is_int($cursor)) {
			$pageNumber = $cursor;
		} elseif (is_string($cursor) && preg_match('/^[0-9]{1,3}$/D', $cursor) === 1) {
			$pageNumber = (int)$cursor;
		} else {
			return $empty;
		}
		if ($pageNumber < 1 || $pageNumber > self::MAX_PAGE) {
			return $empty;
		}

		$limit = max(1, min(PaperlessClient::MAX_PAGE_SIZE, $query->getLimit()));

		// Without a valid link base no hit could be opened: nothing is requested.
		$base = $this->config->getLinkBaseUrl();
		if ($base === '') {
			return $empty;
		}

		if (!$this->rateLimiter->allow($uid)) {
			return $empty;
		}

		$handle = $this->slots->acquire($uid);
		if ($handle === null) {
			return $empty;
		}
		try {
			$start = $this->clock->now();
			try {
				$page = $this->client->search($token, $term, $pageNumber, $limit);
			} catch (\Throwable) {
				return $empty;
			}

			$icon = $this->urlGenerator->imagePath(Application::APP_ID, 'app.svg');
			$entries = [];
			foreach ($page->hits as $hit) {
				if ($hit->excerpt !== '' && $hit->created !== null) {
					$subline = $hit->created . ' · ' . $hit->excerpt;
				} elseif ($hit->excerpt !== '') {
					$subline = $hit->excerpt;
				} else {
					$subline = $hit->created ?? '';
				}
				$entries[] = new SearchResultEntry(
					'',
					$hit->title,
					$subline,
					$base . '/documents/' . $hit->id . '/details',
					$icon,
					false,
				);
			}

			if ($pageNumber === 1) {
				$facetEntries = [];
				foreach ($this->collectFacets($token, $term, $start) as $facet) {
					$facetEntries[] = $this->facetEntry($facet, $base, $icon);
				}
				if ($page->hits !== []) {
					$entries[] = new SearchResultEntry(
						'',
						$this->l10n->t('All results for “%s” in Paperless', [TextSanitizer::toPlain($term, self::TERM_DISPLAY_MAX)]),
						$this->l10n->t('Open the full result list in Paperless'),
						$base . '/documents?query=' . rawurlencode($term),
						$icon,
						false,
					);
				}
				// Nextcloud first shows only three entries per provider: documents have to be among them.
				array_splice($entries, min(self::HITS_BEFORE_FACETS, count($page->hits)), 0, $facetEntries);
			}

			if ($page->hasMore && $pageNumber < self::MAX_PAGE) {
				return SearchResult::paginated($this->getName(), $entries, $pageNumber + 1);
			}
			return SearchResult::complete($this->getName(), $entries);
		} finally {
			$this->slots->release($handle);
		}
	}

	/**
	 * @return list<Facet>
	 */
	private function collectFacets(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $term, float $start): array {
		$facets = [];
		foreach (Facet::TYPES as $type) {
			// A facet request only starts while its timeout still fits into the budget.
			if ($this->clock->now() - $start > self::SEARCH_BUDGET - PaperlessClient::FACET_TIMEOUT) {
				break;
			}
			try {
				foreach ($this->client->findFacets($token, $term, $type) as $facet) {
					$facets[] = $facet;
				}
			} catch (PaperlessException $e) {
				if ($e->reason() === 'unreachable') {
					// A slow or dead Paperless costs at most one facet timeout.
					break;
				}
			} catch (\Throwable) {
				// A failure of one type only drops that type.
			}
		}
		return array_slice($facets, 0, self::MAX_FACETS);
	}

	private function facetEntry(Facet $facet, string $base, string $icon): SearchResultEntry {
		switch ($facet->type) {
			case Facet::TYPE_TAG:
				$title = $this->l10n->t('Tag: %s', [$facet->name]);
				$path = '/documents?tags__id__all=';
				break;
			case Facet::TYPE_CORRESPONDENT:
				$title = $this->l10n->t('Correspondent: %s', [$facet->name]);
				$path = '/documents?correspondent__id__in=';
				break;
			default:
				$title = $this->l10n->t('Document type: %s', [$facet->name]);
				$path = '/documents?document_type__id__in=';
				break;
		}
		if ($facet->count !== null) {
			$subline = $this->l10n->n('%n document in Paperless', '%n documents in Paperless', $facet->count);
		} else {
			$subline = $this->l10n->t('Open in Paperless');
		}
		return new SearchResultEntry('', $title, $subline, $base . $path . $facet->id, $icon, false);
	}
}
