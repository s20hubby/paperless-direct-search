<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Support;

/**
 * Stream wrapper that serves 20 MB of 'a' and counts how many bytes the
 * consumer actually pulled. Reports no size in stat() so a consumer cannot
 * take a shortcut. Used to prove the body cap is enforced while reading.
 */
final class CountingStream {
	public static int $bytesRead = 0;
	public static int $size = 20_000_000;
	/** @var resource|null */
	public $context;
	private int $pos = 0;

	public static function open(): mixed {
		if (!in_array('pdscount', stream_get_wrappers(), true)) {
			stream_wrapper_register('pdscount', self::class);
		}
		self::$bytesRead = 0;
		return fopen('pdscount://big', 'r');
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
		$this->pos = 0;
		return true;
	}

	public function stream_read(int $count): string|false {
		$n = min($count, self::$size - $this->pos);
		if ($n <= 0) {
			return '';
		}
		$this->pos += $n;
		self::$bytesRead += $n;
		return str_repeat('a', $n);
	}

	public function stream_eof(): bool {
		return $this->pos >= self::$size;
	}

	public function stream_stat(): array|false {
		return [];
	}

	public function stream_close(): void {
	}
}
