<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\PaperlessDirectSearch\Tests\Service;

use OCA\PaperlessDirectSearch\Service\TextSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Spec section 6 / S5: only plain text reaches clients. */
final class TextSanitizerTest extends TestCase {
	public static function exact(): array {
		return [
			'plain' => ['Rechnung 2024', 'Rechnung 2024'],
			'empty' => ['', ''],
			'bold' => ['Hello <b>World</b>', 'Hello World'],
			'highlight span' => ['<span class="match">Rechnung</span> von &amp; Co', 'Rechnung von & Co'],
			'entity-encoded script' => ['&lt;script&gt;alert(1)&lt;/script&gt;', 'alert(1)'],
			'numeric-entity script' => ['&#60;script&#62;y&#60;/script&#62;', 'y'],
			'entity-encoded img onerror' => ['&lt;img src=x onerror=alert(1)&gt;', ''],
			'double encoded stays text after a single decode' => [
				'&amp;lt;script&amp;gt;x&amp;lt;/script&amp;gt;',
				'&lt;script&gt;x&lt;/script&gt;',
			],
			'quotes entities' => ['Tom &amp; Jerry &quot;q&quot; &#39;s&#39;', "Tom & Jerry \"q\" 's'"],
			'attribute with gt' => ['<a href="x>y">link</a>', 'link'],
			'comment' => ['a<!-- c -->b', 'ab'],
			'php tag' => ['<?php echo 1; ?>z', 'z'],
			'lone lt/gt are neutralised' => ['1 < 2 and 3 > 2', "1 \u{2039} 2 and 3 \u{203A} 2"],
			'decoded lt as text' => ['a &lt; b', "a \u{2039} b"],
			'decoded gt as text' => ['5 &gt; 3', "5 \u{203A} 3"],
			'bidi override removed' => ["abc\u{202E}def", 'abcdef'],
			'bidi override inside tag' => ["<b>\u{202E}x</b>", 'x'],
			'bidi isolates removed' => ["a\u{2066}b\u{2067}c\u{2068}d\u{2069}e", 'abcde'],
			'bidi embeddings removed' => ["a\u{202A}b\u{202B}c\u{202C}d\u{202D}e", 'abcde'],
			'zero width space' => ["a\u{200B}b", 'ab'],
			'zwnj zwj lrm rlm' => ["a\u{200C}b\u{200D}c\u{200E}d\u{200F}e", 'abcde'],
			'bom' => ["\u{FEFF}abc", 'abc'],
			'crlf tab become one space' => ["a\r\n\tb", 'a b'],
			'separate controls' => ["a\nb\rc\td", 'a b c d'],
			'nul and bell removed' => ["a\x00b\x07c", 'abc'],
			'del removed' => ["a\x7Fb", 'ab'],
			'whitespace collapsed' => ["  a    b  \n ", 'a b'],
			'only markup' => ['<b></b>', ''],
			'only whitespace' => ["  \n\t ", ''],
		];
	}

	#[DataProvider('exact')]
	public function testToPlain(string $in, string $expected): void {
		$this->assertSame($expected, TextSanitizer::toPlain($in, 1000));
	}

	public static function hostile(): array {
		return [
			['<script>alert(1)</script>'],
			['<scr<script>ipt>alert(1)</scr</script>ipt>'],
			['<<b>script>alert(1)<</b>/script>'],
			['&lt;scr&lt;script&gt;ipt&gt;alert(1)&lt;/scr&lt;/script&gt;ipt&gt;'],
			['&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;'],
			['&#x3C;script&#x3E;alert(1)&#x3C;/script&#x3E;'],
			['&lt;&lt;b&gt;script&gt;'],
			['x <b'],
			['<img src=x onerror=alert(1)//'],
			['<svg/onload=alert(1)>'],
			['<iframe src="javascript:alert(1)"></iframe>'],
			['&lt;iframe src=javascript:alert(1)&gt;'],
			["<a href=\"java\tscript:alert(1)\">x</a>"],
			['"><script>alert(1)</script>'],
			['</title><script>alert(1)</script>'],
			["<b\u{200B}>x</b\u{200B}>"],
			["<\u{202E}script>alert(1)"],
			['<![CDATA[<script>alert(1)</script>]]>'],
		];
	}

	#[DataProvider('hostile')]
	public function testNeverEmitsAngleBrackets(string $in): void {
		$out = TextSanitizer::toPlain($in, 500);
		$this->assertStringNotContainsString('<', $out);
		$this->assertStringNotContainsString('>', $out);
		$this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}]/u', $out);
	}

	public function testInvalidUtf8IsReplacedNotKept(): void {
		$out = TextSanitizer::toPlain("abc\xFF\xFEdef\xC3", 100);
		$this->assertTrue(mb_check_encoding($out, 'UTF-8'));
		$this->assertStringStartsWith('abc', $out);
		$this->assertStringContainsString('def', $out);
		$this->assertNotFalse(json_encode($out), 'output must be JSON-encodable');
	}

	public function testInvalidUtf8CannotHideATag(): void {
		$out = TextSanitizer::toPlain("<scr\xFFipt>alert(1)</script>", 100);
		$this->assertTrue(mb_check_encoding($out, 'UTF-8'));
		$this->assertStringNotContainsString('<', $out);
		$this->assertStringNotContainsString('>', $out);
	}

	public function testLengthIsCutWithEllipsisToExactlyMax(): void {
		$out = TextSanitizer::toPlain(str_repeat('a', 300), 200);
		$this->assertSame(200, mb_strlen($out));
		$this->assertSame(str_repeat('a', 199) . "\u{2026}", $out);
	}

	public function testExactlyMaxIsNotCut(): void {
		$in = str_repeat('a', 200);
		$this->assertSame($in, TextSanitizer::toPlain($in, 200));
	}

	public function testOneOverMaxIsCut(): void {
		$out = TextSanitizer::toPlain(str_repeat('a', 201), 200);
		$this->assertSame(200, mb_strlen($out));
		$this->assertStringEndsWith("\u{2026}", $out);
	}

	public function testMultibyteLengthCountsCharacters(): void {
		$out = TextSanitizer::toPlain(str_repeat("\u{00E4}", 250), 10);
		$this->assertSame(str_repeat("\u{00E4}", 9) . "\u{2026}", $out);
		$this->assertSame(10, mb_strlen($out));
		$this->assertTrue(mb_check_encoding($out, 'UTF-8'));
	}

	public function testEmojiNotSplit(): void {
		$out = TextSanitizer::toPlain(str_repeat("\u{1F600}", 30), 10);
		$this->assertSame(10, mb_strlen($out));
		$this->assertTrue(mb_check_encoding($out, 'UTF-8'));
	}

	public function testMaxLengthAppliesAfterMarkupRemoval(): void {
		$out = TextSanitizer::toPlain('<b>' . str_repeat('x', 5) . '</b>', 5);
		$this->assertSame('xxxxx', $out);
	}

	public function testMaxLengthAppliesAfterAngleReplacement(): void {
		// every '<' becomes one char, so length stays exactly the cap
		$out = TextSanitizer::toPlain(str_repeat('a &lt; ', 100), 50);
		$this->assertSame(50, mb_strlen($out));
		$this->assertStringNotContainsString('<', $out);
	}

	public function testHugeInputIsHandled(): void {
		$out = TextSanitizer::toPlain(str_repeat('<b>x</b> ', 200_000), 240);
		$this->assertSame(240, mb_strlen($out));
	}

	public function testClassShape(): void {
		$rc = new \ReflectionClass(TextSanitizer::class);
		$this->assertTrue($rc->isFinal());
		$this->assertTrue($rc->getMethod('toPlain')->isStatic());
	}
}
