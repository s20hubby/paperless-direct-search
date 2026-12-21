<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

final class UrlValidator {
	/**
	 * @throws \InvalidArgumentException
	 */
	public static function normalize(string $url): string {
		$url = trim($url);
		if ($url === '' || strlen($url) > 2048) {
			throw new \InvalidArgumentException('invalid_url');
		}
		if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
			throw new \InvalidArgumentException('invalid_url');
		}
		$parts = parse_url($url);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
			throw new \InvalidArgumentException('invalid_url');
		}
		$scheme = strtolower((string)$parts['scheme']);
		if ($scheme !== 'http' && $scheme !== 'https') {
			throw new \InvalidArgumentException('invalid_url');
		}
		// array_key_exists: a literal empty "?", "#" or "@" must be rejected as well.
		foreach (['user', 'pass', 'query', 'fragment'] as $forbidden) {
			if (array_key_exists($forbidden, $parts)) {
				throw new \InvalidArgumentException('invalid_url');
			}
		}
		// Belt and braces for parse_url versions that drop empty components.
		$afterScheme = substr($url, strpos($url, '://') + 3);
		$authority = explode('/', $afterScheme, 2)[0];
		if (str_contains($authority, '@') || str_contains($url, '?') || str_contains($url, '#')) {
			throw new \InvalidArgumentException('invalid_url');
		}
		$host = strtolower((string)$parts['host']);
		if (!self::isValidHost($host)) {
			throw new \InvalidArgumentException('invalid_url');
		}
		$result = $scheme . '://' . $host;
		if (isset($parts['port'])) {
			$port = (int)$parts['port'];
			if ($port < 1 || $port > 65535) {
				throw new \InvalidArgumentException('invalid_url');
			}
			$result .= ':' . $port;
		}
		if (isset($parts['path'])) {
			$path = (string)$parts['path'];
			if (preg_match('/^(\/[A-Za-z0-9._~-]*)*$/D', $path) !== 1) {
				throw new \InvalidArgumentException('invalid_url');
			}
			foreach (explode('/', $path) as $segment) {
				if ($segment === '.' || $segment === '..') {
					throw new \InvalidArgumentException('invalid_url');
				}
			}
			$result .= rtrim($path, '/');
		}
		return $result;
	}

	private static function isValidHost(string $host): bool {
		if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
			return true;
		}
		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}
		// A hostname's last label must start with a letter, so numeric or hex shorthands such as
		// 2130706433 or 0x7f.1 (both 127.0.0.1 for curl) cannot pose as hostnames (spec A9).
		return preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host) === 1
			&& preg_match('/(?:^|\.)[a-z][a-z0-9-]*$/D', $host) === 1;
	}
}
