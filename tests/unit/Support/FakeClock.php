<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Support;

use OCA\PaperlessDirectSearch\Service\Clock;

/** Controllable monotonic clock. Loaded lazily, only once Service\Clock exists. */
final class FakeClock extends Clock {
	public float $t = 5000.0;

	public function now(): float {
		return $this->t;
	}
}
