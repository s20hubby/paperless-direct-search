<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Service;

final class TextSanitizer {
	public static function toPlain(string $input, int $maxLength): string {
		if ($maxLength < 1) {
			return '';
		}
		$s = $input;
		if (!mb_check_encoding($s, 'UTF-8')) {
			$s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
		}
		$s = strip_tags($s);
		$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$s = strip_tags($s);
		$s = preg_replace('/[\r\n\t]+/u', ' ', $s) ?? '';
		$s = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $s) ?? '';
		$s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
		$s = str_replace(['<', '>'], ["\u{2039}", "\u{203A}"], $s);
		if (mb_strlen($s, 'UTF-8') > $maxLength) {
			$s = mb_substr($s, 0, $maxLength - 1, 'UTF-8') . "\u{2026}";
		}
		return $s;
	}
}
