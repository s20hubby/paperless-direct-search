<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

use OCA\PaperlessDirectSearch\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Security\ICredentialsManager;

final class ConfigService {
	public const KEY_INTERNAL_URL = 'internal_url';
	public const KEY_PUBLIC_URL = 'public_url';
	public const KEY_ALLOW_LOCAL = 'allow_local';
	public const KEY_GROUPS = 'allowed_groups';
	public const KEY_ALLOW_HTTP = 'allow_http';
	public const USER_KEY_URL_HASH = 'token_url_hash';
	public const USER_KEY_AUTO_SEARCH = 'auto_search';
	public const CREDENTIAL_ID = 'paperless_direct_search.token';

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
		private ICredentialsManager $credentials,
	) {
	}

	public function getInternalUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::KEY_INTERNAL_URL, '');
	}

	public function getPublicUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::KEY_PUBLIC_URL, '');
	}

	public function getLinkBaseUrl(): string {
		$public = $this->getPublicUrl();
		$base = $public !== '' ? $public : $this->getInternalUrl();
		if ($base === '') {
			return '';
		}
		// A20/A28: re-validate on read, so a value written around saveAdmin() (occ, database) never becomes a link.
		try {
			UrlValidator::normalize($base);
		} catch (\InvalidArgumentException) {
			return '';
		}
		return $base;
	}

	public function allowLocal(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::KEY_ALLOW_LOCAL, false);
	}

	public function allowHttp(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::KEY_ALLOW_HTTP, false);
	}

	/**
	 * Plain HTTP to anything but the own machine.
	 */
	public static function isInsecureUrl(string $url): bool {
		$parts = parse_url($url);
		if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'http') {
			return false;
		}
		return !in_array(strtolower($parts['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]'], true);
	}

	/**
	 * @return list<string>
	 */
	public function getAllowedGroups(): array {
		$groups = $this->appConfig->getValueArray(Application::APP_ID, self::KEY_GROUPS, []);
		$out = [];
		foreach ($groups as $group) {
			if (is_string($group) && $group !== '') {
				$out[] = $group;
			}
		}
		return $out;
	}

	public function isConfigured(): bool {
		return $this->getInternalUrl() !== '';
	}

	/**
	 * @param list<string> $groups
	 * @throws \InvalidArgumentException
	 */
	public function saveAdmin(string $internalUrl, string $publicUrl, bool $allowLocal, array $groups, bool $allowHttp): void {
		if (trim($internalUrl) === '') {
			throw new \InvalidArgumentException('invalid_url');
		}
		$internal = UrlValidator::normalize($internalUrl);
		$public = trim($publicUrl) === '' ? '' : UrlValidator::normalize($publicUrl);

		$clean = [];
		foreach ($groups as $group) {
			if (!is_string($group) || preg_match('/^[^\x00-\x1F\x7F]{1,64}$/uD', $group) !== 1) {
				throw new \InvalidArgumentException('invalid_group');
			}
			if (!in_array($group, $clean, true)) {
				$clean[] = $group;
			}
		}
		if (count($clean) > 20) {
			throw new \InvalidArgumentException('invalid_group');
		}
		$insecure = self::isInsecureUrl($internal);
		if ($insecure && !$allowHttp) {
			throw new \InvalidArgumentException('http_not_confirmed');
		}

		$this->appConfig->setValueString(Application::APP_ID, self::KEY_INTERNAL_URL, $internal);
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_PUBLIC_URL, $public);
		$this->appConfig->setValueBool(Application::APP_ID, self::KEY_ALLOW_LOCAL, $allowLocal);
		$this->appConfig->setValueArray(Application::APP_ID, self::KEY_GROUPS, $clean);
		// A confirmation never outlives the HTTP address it was given for.
		$this->appConfig->setValueBool(Application::APP_ID, self::KEY_ALLOW_HTTP, $allowHttp && $insecure);
	}

	/**
	 * @param string $url the address the token was checked against; the token is bound to it
	 * @throws \InvalidArgumentException
	 */
	public function saveToken(string $userId, #[\SensitiveParameter] string $token, string $url): void {
		if (!$this->isConfigured()) {
			throw new \InvalidArgumentException('not_configured');
		}
		if (!TokenValidator::isValid($token)) {
			throw new \InvalidArgumentException('invalid_token');
		}
		$this->credentials->store($userId, self::CREDENTIAL_ID, $token);
		$this->config->setUserValue(
			$userId,
			Application::APP_ID,
			self::USER_KEY_URL_HASH,
			hash('sha256', $url),
		);
	}

	public function deleteToken(string $userId): void {
		$this->credentials->delete($userId, self::CREDENTIAL_ID);
		$this->config->deleteUserValue($userId, Application::APP_ID, self::USER_KEY_URL_HASH);
	}

	public function getToken(string $userId): ?string {
		if (!$this->isConfigured()) {
			return null;
		}
		$token = $this->retrieve($userId);
		if (!is_string($token) || !TokenValidator::isValid($token)) {
			return null;
		}
		$stored = $this->config->getUserValue($userId, Application::APP_ID, self::USER_KEY_URL_HASH, '');
		if (!is_string($stored) || $stored === '') {
			return null;
		}
		if (!hash_equals(hash('sha256', $this->getInternalUrl()), $stored)) {
			return null;
		}
		return $token;
	}

	public function hasToken(string $userId): bool {
		$token = $this->retrieve($userId);
		return is_string($token) && $token !== '';
	}

	public function isInsecureTransport(): bool {
		return self::isInsecureUrl($this->getInternalUrl());
	}

	/**
	 * Whether every search goes to Paperless (default) or only those with the prefix.
	 */
	public function isAutoSearch(string $userId): bool {
		return $this->config->getUserValue($userId, Application::APP_ID, self::USER_KEY_AUTO_SEARCH, '1') !== '0';
	}

	public function setAutoSearch(string $userId, bool $on): void {
		$this->config->setUserValue($userId, Application::APP_ID, self::USER_KEY_AUTO_SEARCH, $on ? '1' : '0');
	}

	public function deleteAllUserValues(): void {
		$this->config->deleteAppFromAllUsers(Application::APP_ID);
	}

	public function tokenNeedsRenewal(string $userId): bool {
		return $this->hasToken($userId) && $this->getToken($userId) === null;
	}

	/**
	 * Credentials manager failures never propagate and nothing is logged.
	 */
	private function retrieve(string $userId): mixed {
		try {
			return $this->credentials->retrieve($userId, self::CREDENTIAL_ID);
		} catch (\Throwable) {
			return null;
		}
	}
}
