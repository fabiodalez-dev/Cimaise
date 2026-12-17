<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Extensions\SecurityTwigExtension;
use App\Support\Sanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SanitizerTest extends TestCase
{
    public function testKeepsUnicodeAcrossRepeatedSaves(): void
    {
        $html = '<p>perché è così 日本 “x” 😀</p>';
        $once = Sanitizer::html($html);
        self::assertSame($html, $once);
        self::assertSame($html, Sanitizer::html($once));
    }

    /** @return iterable<string, array{string, string}> */
    public static function content(): iterable
    {
        yield 'plain text' => ['ciao & addio', 'ciao &amp; addio'];
        yield 'strikethrough' => ['<p>a <s>b</s> <u>c</u></p>', '<p>a <s>b</s> <u>c</u></p>'];
        yield 'unknown wrappers keep text' => ['<div><section>uno</section> <font>due</font></div>', 'uno due'];
        yield 'h1 becomes h2' => ['<h1 class="x">Titolo</h1>', '<h2>Titolo</h2>'];
        yield 'table' => ['<table border="1"><tbody><tr><td colspan="2" onclick="x()">1</td></tr></tbody></table>', '<table><tbody><tr><td colspan="2">1</td></tr></tbody></table>'];
        yield 'editor underline' => ['<span style="text-decoration: underline;">x</span>', '<span style="text-decoration: underline;">x</span>'];
        yield 'other styles go' => ['<span style="position:fixed">x</span>', '<span>x</span>'];
        yield 'blank target' => ['<a href="https://e.it" target="_blank">x</a>', '<a href="https://e.it" target="_blank" rel="noopener noreferrer">x</a>'];
    }

    #[DataProvider('content')]
    public function testKeepsEditorContent(string $input, string $expected): void
    {
        self::assertSame($expected, Sanitizer::html($input));
    }

    /** @return iterable<string, array{string}> */
    public static function attacks(): iterable
    {
        yield ['<script>alert(1)</script>'];
        yield ['<div><img src=x onerror=alert(1)></div>'];
        yield ['<div><div><script>alert(1)</script></div></div>'];
        yield ['<unknown><a href="javascript:alert(1)">x</a></unknown>'];
        yield ["<a href=\"java\tscript:alert(1)\">x</a>"];
        yield ['<a href="&#106;avascript:alert(1)">x</a>'];
        yield ['<svg onload=alert(1)><g/></svg>'];
        yield ['<math><mi><style><img src=x onerror=alert(1)></style></mi></math>'];
        yield ['</body></html><script>alert(1)</script>'];
        yield ['<h1 onclick="alert(1)">x</h1>'];
        yield ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>'];
        yield ["<scr\0ipt>alert(1)</scr\0ipt>"];
        yield ['<!--><img src=x onerror=alert(1)>-->'];
    }

    #[DataProvider('attacks')]
    public function testRemovesActiveContentOnSaveAndOnRender(string $input): void
    {
        foreach ([Sanitizer::html($input), (new SecurityTwigExtension())->sanitizeHtml($input)] as $output) {
            self::assertDoesNotMatchRegularExpression('~<(script|img|svg|math|style)|\son\w+\s*=[^<]*>|href="[^"]*script:~i', $output);
        }
    }

    public function testRepairsTextSavedWithTheWrongCharset(): void
    {
        $good = '<p>perché è così 日本 😀 Ñandú NÃO 20°</p>';
        $broken = mb_convert_encoding($good, 'UTF-8', 'ISO-8859-1');
        self::assertNotSame($good, $broken);
        self::assertSame($good, Sanitizer::repairEncoding($broken));
        self::assertSame($good, Sanitizer::repairEncoding(mb_convert_encoding($broken, 'UTF-8', 'ISO-8859-1')));
        self::assertSame($good, Sanitizer::repairEncoding($good));
    }

    /** @return iterable<array{string}> */
    public static function correctTexts(): iterable
    {
        // Each of these reads as one valid UTF-8 sequence when taken as Latin-1.
        yield ["<p>café\u{A0}» dit-il</p>"];
        yield ["<p>été\u{A0}» dit-il</p>"];
        yield ["<p>CAFÉ\u{A0}!</p>"];
        yield ["<p>groß\u{A0}und</p>"];
        yield ['<p>»Viel Spaß«</p>'];
        yield ['<p>«COSÌ»</p>'];
        yield ['<p>Ñ®</p>'];
        yield ['<p>Привет мир</p>'];
        yield ["<p>中文 頻度 café\u{A0}»</p>"];
    }

    #[DataProvider('correctTexts')]
    public function testLeavesCorrectTextAloneAndRepairsItWhenDamaged(string $good): void
    {
        self::assertSame($good, Sanitizer::repairEncoding($good));
        $once = mb_convert_encoding($good, 'UTF-8', 'ISO-8859-1');
        self::assertSame($good, Sanitizer::repairEncoding($once));
        self::assertSame($good, Sanitizer::repairEncoding(mb_convert_encoding($once, 'UTF-8', 'ISO-8859-1')));
    }
}
