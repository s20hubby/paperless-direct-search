<?php
// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

// Minimal stand-ins for Nextcloud server internals that OCP\Util::addScript() touches,
// so the settings classes can be unit-tested without a Nextcloud server.

namespace {
	if (!class_exists('OC', false)) {
		final class OC {
			public static object $server;
		}
		OC::$server = new class {
			public function get(string $id): object {
				// Only the l10n factory's findLanguage() is used by addScript().
				return new class {
					public function findLanguage(?string $app = null): string {
						return 'en';
					}
				};
			}
		};
	}
}

namespace {
	// Util::addStyle() delegates to \OC_Util::addStyle() (0.2.1, A21). The stand-in records the calls
	// so tests can assert which stylesheets a settings page requests.
	if (!class_exists('OC_Util', false)) {
		final class OC_Util {
			/** @var list<array{0: string, 1: ?string, 2: bool}> */
			public static array $styles = [];

			public static function addStyle(string $application, ?string $file = null, bool $prepend = false): void {
				self::$styles[] = [$application, $file, $prepend];
			}
		}
	}
}

namespace OC {
	if (!class_exists(AppScriptDependency::class, false)) {
		final class AppScriptDependency {
			/** @param list<string|null> $deps */
			public function __construct(public string $id, public array $deps = []) {
			}

			public function addDep(?string $dep): void {
				$this->deps[] = $dep;
			}
		}
	}
}
