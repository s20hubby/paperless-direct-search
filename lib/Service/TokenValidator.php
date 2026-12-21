<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

final class TokenValidator {
	public static function isValid(#[\SensitiveParameter] string $token): bool {
		return preg_match('/^[A-Za-z0-9]{20,128}$/D', $token) === 1;
	}
}
