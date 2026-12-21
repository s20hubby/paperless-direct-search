<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Model;

final class Hit {
	public function __construct(
		public readonly int $id,
		public readonly string $title,
		public readonly ?string $created,
		public readonly string $excerpt,
	) {
	}
}
