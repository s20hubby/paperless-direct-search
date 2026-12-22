<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

use OCP\ICacheFactory;
use OCP\IMemcache;

/**
 * Limits how many searches run at the same time: per user and all users together.
 */
final class SearchSlots {
	public const SLOTS = 6;
	public const USER_SLOTS = 3;
	public const TTL = 15;

	private const PREFIX = 'paperless_direct_search_slots';

	public function __construct(private ICacheFactory $cacheFactory) {
	}

	/**
	 * @return ?string handle for release(), '' when there is no memory cache to limit with, null when the user's share or all slots are busy
	 */
	public function acquire(string $userId): ?string {
		try {
			$cache = $this->cache();
			if ($cache === null) {
				return '';
			}
			$id = bin2hex(random_bytes(8));
			// The user's share comes first: a user who has used it up never touches the shared slots.
			$hash = hash('sha256', $userId);
			$u = $this->take($cache, 'u' . $hash . ':', self::USER_SLOTS, $id);
			if ($u === null) {
				return null;
			}
			$shared = $this->take($cache, 'slot', self::SLOTS, $id);
			if ($shared === null) {
				$cache->cad('u' . $hash . ':' . $u, $id);
				return null;
			}
			return $shared . ':' . $u . ':' . $hash . ':' . $id;
		} catch (\Throwable) {
			return null;
		}
	}

	public function release(string $handle): void {
		if (preg_match('/^([0-5]):([0-2]):([0-9a-f]{64}):([0-9a-f]{16})$/D', $handle, $m) !== 1) {
			return;
		}
		try {
			// Compare-and-delete: a slot taken over after the TTL is never freed by its former owner.
			$cache = $this->cache();
			$cache?->cad('slot' . $m[1], $m[4]);
			$cache?->cad('u' . $m[3] . ':' . $m[2], $m[4]);
		} catch (\Throwable) {
			// The TTL frees the slots.
		}
	}

	private function take(IMemcache $cache, string $key, int $count, string $id): ?int {
		for ($i = 0; $i < $count; $i++) {
			if ($cache->add($key . $i, $id, self::TTL)) {
				return $i;
			}
		}
		return null;
	}

	private function cache(): ?IMemcache {
		$cache = $this->cacheFactory->createDistributed(self::PREFIX);
		if ($cache instanceof IMemcache && $cache::isAvailable()) {
			return $cache;
		}
		$local = $this->cacheFactory->createLocal(self::PREFIX);
		return $local instanceof IMemcache ? $local : null;
	}
}
