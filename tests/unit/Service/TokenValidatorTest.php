<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Service\TokenValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec section 5 / S6: token charset, header-injection resistance. */
final class TokenValidatorTest extends TestCase {
	public static function valid(): array {
		return [
			'40 hex' => [str_repeat('0123456789abcdef', 2) . '01234567'],
			'20 lower' => [str_repeat('a', 20)],
			'20 upper' => [str_repeat('Z', 20)],
			'mixed alnum' => ['aB3dE6gH9jK2mN5pQ8sT'],
			'128' => [str_repeat('a1', 64)],
		];
	}

	#[DataProvider('valid')]
	public function testValid(string $t): void {
		$this->assertTrue(TokenValidator::isValid($t));
	}

	public static function invalid(): array {
		$ok = str_repeat('a', 40);
		return [
			'empty' => [''],
			'19 chars' => [str_repeat('a', 19)],
			'129 chars' => [str_repeat('a', 129)],
			'trailing LF' => [$ok . "\n"],
			'trailing CRLF' => [$ok . "\r\n"],
			'leading LF' => ["\n" . $ok],
			'header injection' => [$ok . "\r\nX-Evil: 1"],
			'header injection no CR' => [$ok . "\nX-Evil: 1"],
			'embedded space' => [str_repeat('a', 20) . ' ' . str_repeat('b', 20)],
			'leading space' => [' ' . $ok],
			'trailing space' => [$ok . ' '],
			'Token prefix' => ['Token ' . $ok],
			'nul byte' => [$ok . "\0"],
			'nul inside' => [str_repeat('a', 20) . "\0" . str_repeat('a', 20)],
			'dash' => [str_repeat('a', 20) . '-' . str_repeat('a', 5)],
			'underscore' => [str_repeat('a', 20) . '_' . str_repeat('a', 5)],
			'slash' => [str_repeat('a', 20) . '/'],
			'quote' => [str_repeat('a', 20) . '"'],
			'colon' => [str_repeat('a', 20) . ':'],
			'semicolon' => [str_repeat('a', 20) . ';'],
			'arabic-indic digits' => [str_repeat("\u{0660}", 30)],
			'fullwidth letters' => [str_repeat("\u{FF21}", 30)],
			'non-ascii letter' => [str_repeat('a', 30) . "\u{00E4}"],
			'zero width' => [str_repeat('a', 30) . "\u{200B}"],
			'255 chars' => [str_repeat('a', 255)],
		];
	}

	#[DataProvider('invalid')]
	public function testInvalid(string $t): void {
		$this->assertFalse(TokenValidator::isValid($t));
	}

	public function testLengthBoundaries(): void {
		$this->assertFalse(TokenValidator::isValid(str_repeat('a', 19)));
		$this->assertTrue(TokenValidator::isValid(str_repeat('a', 20)));
		$this->assertTrue(TokenValidator::isValid(str_repeat('a', 128)));
		$this->assertFalse(TokenValidator::isValid(str_repeat('a', 129)));
	}

	public function testClassShape(): void {
		$rc = new \ReflectionClass(TokenValidator::class);
		$this->assertTrue($rc->isFinal());
		$this->assertTrue($rc->getMethod('isValid')->isStatic());
	}
}
