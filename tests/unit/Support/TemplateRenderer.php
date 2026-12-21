<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Support {
	use PHPUnit\Framework\Assert;

	/**
	 * Renders a settings template of the app with a minimal stand-in for Nextcloud's template scope:
	 * a global p() that HTML-escapes (like the real one), an $l whose t() returns the English source
	 * string (sprintf for parameters) and records every call, and the $_ parameter array.
	 */
	final class TemplateRenderer {
		/**
		 * @param array<string, mixed> $params the $_ array of the template
		 * @param list<string> $translated receives every source string passed to $l->t() / $l->n()
		 */
		public static function render(string $templateRel, array $params, array &$translated = []): string {
			$file = PDS_APP_ROOT . '/' . $templateRel;
			if (!is_file($file)) {
				Assert::fail('missing template file: ' . $templateRel);
			}
			$l = new class {
				/** @var list<string> */
				public array $calls = [];

				public function t(string $text, array $parameters = []): string {
					$this->calls[] = $text;
					return $parameters === [] ? $text : vsprintf($text, $parameters);
				}

				public function n(string $singular, string $plural, int $count, array $parameters = []): string {
					$this->calls[] = '_' . $singular . '_::_' . $plural . '_';
					$text = $count === 1 ? $singular : $plural;
					return vsprintf(str_replace('%n', (string)$count, $text), $parameters);
				}
			};
			$render = static function () use ($file, $l, $params): void {
				$_ = $params; // the variable name Nextcloud templates use
				include $file;
			};
			ob_start();
			try {
				$render();
				$html = (string)ob_get_clean();
			} catch (\Throwable $e) {
				ob_end_clean();
				throw $e;
			}
			$translated = $l->calls;
			return $html;
		}

		public static function xpath(string $html): \DOMXPath {
			$doc = new \DOMDocument();
			$previous = libxml_use_internal_errors(true);
			$doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET);
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
			return new \DOMXPath($doc);
		}

		/** @return list<\DOMElement> */
		public static function find(\DOMXPath $xp, string $query, ?\DOMNode $context = null): array {
			$out = [];
			$list = $context === null ? $xp->query($query) : $xp->query($query, $context);
			foreach ($list ?: [] as $n) {
				if ($n instanceof \DOMElement) {
					$out[] = $n;
				}
			}
			return $out;
		}

		public static function one(\DOMXPath $xp, string $query, ?\DOMNode $context = null): ?\DOMElement {
			$all = self::find($xp, $query, $context);
			return $all[0] ?? null;
		}

		/** XPath fragment: element carries the class token. */
		public static function cls(string $class): string {
			return "contains(concat(' ', normalize-space(@class), ' '), ' " . $class . " ')";
		}

		/** @return list<string> class tokens */
		public static function classes(\DOMElement $e): array {
			return array_values(array_filter(preg_split('/\s+/', trim($e->getAttribute('class'))) ?: []));
		}

		public static function text(\DOMNode $n): string {
			return trim((string)preg_replace('/\s+/u', ' ', $n->textContent));
		}
	}
}

namespace {
	if (!function_exists('p')) {
		/** Stand-in for Nextcloud's p(): print HTML-escaped. */
		function p($string): void {
			print(htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8'));
		}
	}
}
