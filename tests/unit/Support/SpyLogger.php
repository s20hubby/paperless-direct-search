<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Support;

use Psr\Log\AbstractLogger;

/** Collects every log record of every level. */
final class SpyLogger extends AbstractLogger {
	/** @var list<array{level: string, message: string, context: array}> */
	public array $records = [];

	public function log($level, string|\Stringable $message, array $context = []): void {
		$this->records[] = ['level' => (string)$level, 'message' => (string)$message, 'context' => $context];
	}

	/** Everything that was logged, serialised for substring searches. */
	public function dump(): string {
		return (string)json_encode($this->records, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
	}
}
