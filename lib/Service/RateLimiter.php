<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use OCP\IMemcache;

final class RateLimiter {
	public const LIMIT = 30;
	public const PERIOD = 60;

	public function __construct(
		private ICacheFactory $cacheFactory,
		private ITimeFactory $time,
	) {
	}

	public function allow(string $userId): bool {
		$prefix = 'paperless_direct_search_rl';
		$key = $userId . ':' . intdiv($this->time->getTime(), self::PERIOD);
		$cache = $this->cacheFactory->createDistributed($prefix);
		if (!$cache instanceof IMemcache || !$cache::isAvailable()) {
			$local = $this->cacheFactory->createLocal($prefix);
			if ($local instanceof IMemcache) {
				$cache = $local;
			}
		}
		if ($cache instanceof IMemcache) {
			$cache->add($key, 0, self::PERIOD);
			$n = $cache->inc($key);
			// A cache without real counters (e.g. Nextcloud's NullCache returns true) cannot limit: allow.
			return !is_int($n) || $n <= self::LIMIT;
		}
		$count = $cache->get($key);
		$count = is_int($count) ? $count : 0;
		if ($count >= self::LIMIT) {
			return false;
		}
		$cache->set($key, $count + 1, self::PERIOD);
		return true;
	}
}
