<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Model;

final class SearchPage {
	/** @param list<Hit> $hits */
	public function __construct(
		public readonly array $hits,
		public readonly bool $hasMore,
	) {
	}
}
