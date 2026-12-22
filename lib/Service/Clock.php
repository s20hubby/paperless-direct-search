<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

/**
 * Monotonic time in seconds. Not final: tests replace it.
 */
class Clock {
	public function now(): float {
		return hrtime(true) / 1e9;
	}
}
