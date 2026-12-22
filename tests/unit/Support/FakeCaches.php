<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Support;

use OCP\ICache;
use OCP\IMemcache;

/** Plain in-memory cache that records every call. isAvailable() is static in OCP, so availability is per class. */
class FakePlainCache implements ICache {
	/** @var array<string, mixed> */
	public array $store = [];
	/** @var list<string> */
	public array $calls = [];

	public function get(string $key) {
		$this->calls[] = 'get';
		return $this->store[$key] ?? null;
	}

	public function set(string $key, $value, int $ttl = 0) {
		$this->calls[] = 'set';
		$this->store[$key] = $value;
		return true;
	}

	public function hasKey(string $key) {
		return array_key_exists($key, $this->store);
	}

	public function remove(string $key) {
		unset($this->store[$key]);
		return true;
	}

	public function clear(string $prefix = '') {
		$this->store = [];
		return true;
	}

	public static function isAvailable(): bool {
		return true;
	}
}

/** Atomic cache (IMemcache), available. */
class FakeMemcache extends FakePlainCache implements IMemcache {
	/** @var list<array{0: string, 1: mixed, 2: int}> */
	public array $adds = [];
	/** @var list<string> */
	public array $incs = [];
	/** When not null, inc() returns this instead of the real counter. */
	public mixed $incOverride = null;
	public bool $useOverride = false;
	/** @var list<array{0: string, 1: mixed}> every compare-and-delete */
	public array $cads = [];
	/** Called before every add(). */
	public ?\Closure $onAdd = null;

	public function add($key, $value, $ttl = 0) {
		$this->calls[] = 'add';
		$this->adds[] = [$key, $value, (int)$ttl];
		if ($this->onAdd !== null) {
			($this->onAdd)();
		}
		if (array_key_exists($key, $this->store)) {
			return false;
		}
		$this->store[$key] = $value;
		return true;
	}

	public function inc($key, $step = 1) {
		$this->calls[] = 'inc';
		$this->incs[] = $key;
		if ($this->useOverride) {
			return $this->incOverride;
		}
		if (!array_key_exists($key, $this->store)) {
			return false;
		}
		$this->store[$key] += $step;
		return $this->store[$key];
	}

	public function dec($key, $step = 1) {
		return false;
	}

	public function cas($key, $old, $new) {
		return false;
	}

	public function cad($key, $old) {
		$this->calls[] = 'cad';
		$this->cads[] = [$key, $old];
		if (array_key_exists($key, $this->store) && $this->store[$key] === $old) {
			unset($this->store[$key]);
			return true;
		}
		return false;
	}

	public function ncad(string $key, mixed $old): bool {
		return false;
	}
}

/** Atomic cache whose backend is not available (isAvailable() === false). */
final class FakeUnavailableMemcache extends FakeMemcache {
	public static function isAvailable(): bool {
		return false;
	}
}

/** Non-atomic cache that reports itself unavailable. */
final class FakeUnavailablePlainCache extends FakePlainCache {
	public static function isAvailable(): bool {
		return false;
	}
}

/** Behaves like Nextcloud's NullCache: add(), inc() and cad() answer true and store nothing. */
final class FakeNullMemcache extends FakeMemcache {
	public function add($key, $value, $ttl = 0) {
		$this->calls[] = 'add';
		$this->adds[] = [$key, $value, (int)$ttl];
		return true;
	}

	public function inc($key, $step = 1) {
		return true;
	}

	public function cad($key, $old) {
		$this->calls[] = 'cad';
		return true;
	}
}

/** A memcache whose operations fail (lost connection, ...). */
final class FakeThrowingMemcache extends FakeMemcache {
	public ?\Throwable $addThrows = null;
	public ?\Throwable $cadThrows = null;

	public function add($key, $value, $ttl = 0) {
		if ($this->addThrows !== null) {
			$this->calls[] = 'add';
			throw $this->addThrows;
		}
		return parent::add($key, $value, $ttl);
	}

	public function cad($key, $old) {
		if ($this->cadThrows !== null) {
			$this->calls[] = 'cad';
			throw $this->cadThrows;
		}
		return parent::cad($key, $old);
	}
}
