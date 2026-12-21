<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

/**
 * The message is always exactly the reason code, never a URL, token or body.
 */
class PaperlessException extends \RuntimeException {
	public function __construct(string $reason) {
		parent::__construct($reason);
	}

	public function reason(): string {
		return $this->getMessage();
	}
}
