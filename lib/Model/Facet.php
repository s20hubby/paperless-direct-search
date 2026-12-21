<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Model;

final class Facet {
	public const TYPE_TAG = 'tag';
	public const TYPE_CORRESPONDENT = 'correspondent';
	public const TYPE_DOCUMENT_TYPE = 'document_type';
	public const TYPES = [self::TYPE_TAG, self::TYPE_CORRESPONDENT, self::TYPE_DOCUMENT_TYPE];

	public function __construct(
		public readonly string $type,
		public readonly int $id,
		public readonly string $name,
		public readonly ?int $count,
	) {
	}
}
