<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/stubs/OC.php';

// nextcloud/ocp (dev-stable35) ships no autoload section: map OCP\ and NCU\ ourselves.
$ocpRoot = dirname(__DIR__) . '/vendor/nextcloud/ocp';
spl_autoload_register(static function (string $class) use ($ocpRoot): void {
	foreach (['OCP\\' => 'OCP', 'NCU\\' => 'NCU'] as $prefix => $dir) {
		if (strncmp($class, $prefix, strlen($prefix)) === 0) {
			$file = $ocpRoot . '/' . $dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
			if (is_file($file)) {
				require $file;
			}
			return;
		}
	}
});

$root = getenv('APP_ROOT') ?: dirname(__DIR__);
$root = rtrim(str_replace('\\', '/', (string)$root), '/');
define('PDS_APP_ROOT', $root);

spl_autoload_register(static function (string $class) use ($root): void {
	$prefix = 'OCA\\PaperlessDirectSearch\\';
	if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
		return;
	}
	$relative = substr($class, strlen($prefix));
	if (str_starts_with($relative, 'Tests\\')) {
		return; // handled by composer autoload-dev
	}
	$file = $root . '/lib/' . str_replace('\\', '/', $relative) . '.php';
	if (is_file($file)) {
		require $file;
	}
});
require __DIR__ . '/unit/Support/FakeCaches.php';
