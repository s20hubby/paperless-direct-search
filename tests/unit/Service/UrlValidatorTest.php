<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Service\UrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec section 4 (and S1/S3: the URL is the only thing ever requested). */
final class UrlValidatorTest extends TestCase {
	public static function accepted(): array {
		return [
			'spec example, padded, upper scheme' => [" HTTP://192.0.2.10:8000/ ", 'http://192.0.2.10:8000'],
			'subpath trailing slash' => ['https://paperless.example.org/sub/', 'https://paperless.example.org/sub'],
			'host is lowercased' => ['HTTPS://Paperless.Example.ORG', 'https://paperless.example.org'],
			'path case is kept' => ['https://x.example/Sub/Dir/', 'https://x.example/Sub/Dir'],
			'many trailing slashes' => ['http://x.example/a/b///', 'http://x.example/a/b'],
			'only slashes path' => ['http://x.example//', 'http://x.example'],
			'ipv6 keeps brackets' => ['http://[::1]:8000/', 'http://[::1]:8000'],
			'ipv6 no port' => ['https://[2001:db8::1]', 'https://[2001:db8::1]'],
			'explicit default port is kept' => ['http://x.example:80/', 'http://x.example:80'],
			'plain ip' => ['http://127.0.0.1:8000', 'http://127.0.0.1:8000'],
			'trailing newline is trimmed' => ["http://x.example\n", 'http://x.example'],
			'leading tab/newline trimmed' => ["\t\nhttp://x.example", 'http://x.example'],
		];
	}

	#[DataProvider('accepted')]
	public function testNormalizeAccepts(string $in, string $expected): void {
		$this->assertSame($expected, UrlValidator::normalize($in));
	}

	public function testExactly2048CharsAccepted(): void {
		$url = 'http://x/' . str_repeat('a', 2048 - 9);
		$this->assertSame(2048, strlen($url));
		$this->assertSame($url, UrlValidator::normalize($url));
	}

	public static function rejected(): array {
		return [
			'empty' => [''],
			'blank' => ['   '],
			'only newline' => ["\n"],
			'ftp' => ['ftp://x'],
			'file' => ['file:///etc/passwd'],
			'gopher' => ['gopher://x.example'],
			'ldap' => ['ldap://x.example'],
			'data' => ['data:text/html,<script>alert(1)</script>'],
			'javascript' => ['javascript:alert(1)'],
			'scheme relative' => ['//x'],
			'no scheme' => ['paperless.example.org'],
			'no host triple slash' => ['http:///path'],
			'no host single slash' => ['http:/x'],
			'scheme only' => ['http://'],
			'userinfo' => ['http://user:pw@x'],
			'user only' => ['http://user@x'],
			'empty userinfo' => ['http://@x'],
			'empty password' => ['http://user:@x'],
			'userinfo confusion' => ['http://good.example@evil.example/'],
			'query' => ['http://x/?a=1'],
			'empty query' => ['http://x/?'],
			'empty query no path' => ['http://x?'],
			'fragment' => ['http://x/#f'],
			'empty fragment' => ['http://x/#'],
			'space in path' => ['http://x/a b'],
			'space in host' => ['http://x y/'],
			'tab inside' => ["http://x/\tfoo"],
			'newline inside' => ["http://x/a\nb"],
			'crlf header injection' => ["http://x/\r\nHost: evil"],
			'nul inside' => ["http://x/\x00a"],
			'del char' => ["http://x/\x7F"],
			'port out of range' => ['http://x:99999'],
			'too long' => ['http://x/' . str_repeat('a', 2049 - 9)],
		];
	}

	#[DataProvider('rejected')]
	public function testNormalizeRejects(string $in): void {
		$this->expectException(\InvalidArgumentException::class);
		UrlValidator::normalize($in);
	}

	public function testRejectsWithoutLeakingToCaller(): void {
		// a rejected URL must throw InvalidArgumentException, never another type
		foreach (['http://u:p@x', 'ftp://x', ''] as $bad) {
			try {
				UrlValidator::normalize($bad);
				$this->fail('not rejected: ' . $bad);
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	// ------------------------------------------------------------- A6

	public static function strictAccepted(): array {
		$l63 = str_repeat('a', 63);
		return [
			'ipv4' => ['http://192.0.2.10:8000', 'http://192.0.2.10:8000'],
			'ipv6 with port' => ['https://[2001:db8::1]:8443/', 'https://[2001:db8::1]:8443'],
			'ipv6 loopback' => ['http://[::1]', 'http://[::1]'],
			'single label host' => ['http://localhost', 'http://localhost'],
			'hyphen in host' => ['http://my-host.example', 'http://my-host.example'],
			'punycode host' => ['http://xn--bcher-kva.example', 'http://xn--bcher-kva.example'],
			'digits host label' => ['http://paperless2.example.org', 'http://paperless2.example.org'],
			'uppercase host' => ['HTTP://EXAMPLE.ORG', 'http://example.org'],
			'63 char label' => ['http://' . $l63 . '.example', 'http://' . $l63 . '.example'],
			'port 1' => ['http://x:1', 'http://x:1'],
			'port 65535' => ['http://x:65535', 'http://x:65535'],
			'path with underscore dot tilde dash' => ['https://x.example/sub_dir/a.b-c~d/', 'https://x.example/sub_dir/a.b-c~d'],
			'dotted segments that are not . or ..' => ['http://x/..b/...', 'http://x/..b/...'],
			'hidden dir' => ['http://x/.hidden', 'http://x/.hidden'],
		];
	}

	#[DataProvider('strictAccepted')]
	public function testStrictAccepted(string $in, string $expected): void {
		$this->assertSame($expected, UrlValidator::normalize($in));
	}

	public static function strictRejected(): array {
		return [
			'double port' => ['http://h:8000:9000'],
			'decimal shorthand host (A9)' => ['http://2130706433'],
			'hex shorthand host (A9)' => ['http://0x7f.1'],
			'numeric last label (A9)' => ['http://paperless.123'],
			'underscore in host' => ['http://exa_mple.org'],
			'unicode host' => ["http://b\u{00FC}cher.example"],
			'unicode host cjk' => ["http://\u{4F8B}\u{3048}.jp"],
			'port zero' => ['http://x:0'],
			'port 65536' => ['http://x:65536'],
			'port negative' => ['http://x:-1'],
			'port letters' => ['http://x:abc'],
			'leading hyphen label' => ['http://-x.example'],
			'trailing hyphen label' => ['http://x-.example'],
			'empty label' => ['http://x..example'],
			'leading dot' => ['http://.example'],
			'64 char label' => ['http://' . str_repeat('a', 64) . '.example'],
			'host over 253' => ['http://' . implode('.', array_fill(0, 30, str_repeat('a', 9))) . '.example'],
			'bad ipv6' => ['http://[zz::1]'],
			'unterminated ipv6' => ['http://[::1'],
			'ipv4 inside brackets' => ['http://[192.0.2.10]'],
			'percent in path' => ['http://x/a%20b'],
			'encoded dot dot' => ['http://x/%2e%2e/'],
			'encoded dot dot mid' => ['http://x/a/%2E%2E/b'],
			'dot segment' => ['http://x/./a'],
			'dot segment mid' => ['http://x/a/./b'],
			'dot dot segment' => ['http://x/../a'],
			'dot dot mid' => ['http://x/a/../b'],
			'dot dot trailing' => ['http://x/a/..'],
			'dot trailing' => ['http://x/.'],
			'double quote' => ['http://x/a"b'],
			'single quote' => ["http://x/a'b"],
			'backslash' => ['http://x/a\\b'],
			'lt' => ['http://x/a<b'],
			'gt' => ['http://x/a>b'],
			'semicolon' => ['http://x/a;b'],
			'colon in path' => ['http://x/a:b'],
			'at in path' => ['http://x/a@b'],
			'comma' => ['http://x/a,b'],
			'asterisk' => ['http://x/a*b'],
			'unicode path' => ["http://x/\u{00E4}"],
			'backtick' => ['http://x/a`b'],
			'pipe' => ['http://x/a|b'],
			'braces' => ['http://x/{a}'],
		];
	}

	#[DataProvider('strictRejected')]
	public function testStrictRejected(string $in): void {
		$this->expectException(\InvalidArgumentException::class);
		UrlValidator::normalize($in);
	}

	public function testClassIsFinal(): void {
		$this->assertTrue((new \ReflectionClass(UrlValidator::class))->isFinal());
		$this->assertTrue((new \ReflectionMethod(UrlValidator::class, 'normalize'))->isStatic());
	}
}
