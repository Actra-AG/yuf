<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\html;

use actra\yuf\html\HtmlSanitizer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function defaultAllowlistProvider(): array
    {
        return [
            'empty' => ['', ''],
            'plain text' => ['Tom & Jerry', 'Tom &amp; Jerry'],
            'allowed tags kept' => [
                '<p>a<br><strong>b</strong> <b>c</b> <em>d</em> <i>e</i> H<sub>2</sub>O m<sup>2</sup></p>',
                '<p>a<br><strong>b</strong> <b>c</b> <em>d</em> <i>e</i> H<sub>2</sub>O m<sup>2</sup></p>',
            ],
            'lists' => ['<ul><li>a</li></ul><ol><li>b</li></ol>', '<ul><li>a</li></ul><ol><li>b</li></ol>'],
            'table with colspan and rowspan' => [
                '<table><thead><tr><th colspan="2" class="x">a</th></tr></thead>'
                . '<tbody><tr><td rowspan="2" width="10">b</td></tr></tbody></table>',
                '<table><thead><tr><th colspan="2">a</th></tr></thead>'
                . '<tbody><tr><td rowspan="2">b</td></tr></tbody></table>',
            ],
            'table without tbody gets one' => ['<table><tr><td>a</td></tr></table>', '<table><tbody><tr><td>a</td></tr></tbody></table>'],
            'disallowed element unwrapped' => ['<div><span>a</span> <u>b</u></div>', 'a b'],
            'nested disallowed element unwrapped' => [
                '<p><span><font><strong>a</strong></font></span></p>',
                '<p><strong>a</strong></p>',
            ],
            'attributes dropped' => [
                '<p class="x" id="y" title="z" data-a="1" style="color:red">a</p>',
                '<p>a</p>',
            ],
            'comment removed' => ['a<!-- <script>alert(1)</script> -->b', 'ab'],
            'entities decoded and escaped' => ['&lt;b&gt;&quot;&#39;&amp;&eacute;', '&lt;b&gt;"\'&amp;é'],
            'unclosed tags closed' => ['<p><strong>a<p>b', '<p><strong>a</strong></p><p><strong>b</strong></p>'],
            'stray end tags ignored' => ['a</p></div>b', 'a<p></p>b'],
            'misnested tags repaired' => ['<b><i>a</b>c</i>', '<b><i>a</i></b><i>c</i>'],
            'unwrapped li in li parsed as siblings' => [
                '<ul><li>a<section><li>b</li></section></li></ul>',
                '<ul><li>a</li><li>b</li></ul>',
            ],
            'unclosed tag swallowing text' => ['<p>a<div x="', '<p>a</p>'],
            'text of raw text element kept escaped' => ['<title><img src=x onerror=alert(1)></title>', '&lt;img src=x onerror=alert(1)&gt;'],
            'textarea content kept as text' => [
                '<textarea><script>alert(1)</script></textarea>',
                '&lt;script&gt;alert(1)&lt;/script&gt;',
            ],
        ];
    }

    #[DataProvider('defaultAllowlistProvider')]
    public function testDefaultAllowlist(string $html, string $expected): void
    {
        $this->assertSame(
            $expected,
            HtmlSanitizer::sanitize(html: $html, allowedTags: HtmlSanitizer::DEFAULT_ALLOWED_TAGS),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function xssProvider(): array
    {
        return [
            'script removed with content' => ['a<script>alert(1)</script>b', 'ab'],
            'script with attributes' => ['<script src="https://evil.example/x.js"></script>a', 'a'],
            'uppercase script' => ['<SCRIPT>alert(1)</SCRIPT>a', 'a'],
            'unclosed script' => ['a<script>alert(1)', 'a'],
            'style removed with content' => ['<style>body{display:none}</style>a', 'a'],
            'template removed with content' => ['<template><img src=x onerror=alert(1)></template>a', 'a'],
            // The browser reads the content of noscript as text: the title would end the element there (mXSS)
            'noscript removed with content' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></p></noscript>', ''],
            'noembed removed with content' => ['<noembed><img src=x onerror=alert(1)></noembed>a', 'a'],
            'xmp removed with content' => ['<xmp><img src=x onerror=alert(1)></xmp>a', 'a'],
            'iframe removed with content' => ['<iframe src="https://evil.example/"></iframe>a', 'a'],
            'onerror' => ['<img src=x onerror=alert(1)>a', 'a'],
            'onclick on allowed tag' => ['<p onclick="alert(1)">a</p>', '<p>a</p>'],
            'event handler on td' => ['<table><tr><td onmouseover="alert(1)" colspan="2">a</td></tr></table>', '<table><tbody><tr><td colspan="2">a</td></tr></tbody></table>'],
            'javascript URL' => ['<a href="javascript:alert(1)">a</a>', 'a'],
            'iframe' => ['<iframe src="javascript:alert(1)"></iframe>a', 'a'],
            'svg with onload' => ['<svg onload=alert(1)><circle r="1"/></svg>a', 'a'],
            'svg script' => ['<svg><script>alert(1)</script></svg>a', 'a'],
            'svg style' => ['<svg><style>*{color:red}</style>b</svg>', 'b'],
            'allowed name in svg unwrapped' => ['<svg><p>a</p></svg>', '<p>a</p>'],
            'math with mglyph' => [
                '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>',
                '<table></table>',
            ],
            'encoded script stays text' => ['&lt;script&gt;alert(1)&lt;/script&gt;', '&lt;script&gt;alert(1)&lt;/script&gt;'],
            'nested to rebuild script' => ['<scr<script>x</script>ipt>alert(1)</script>', 'xipt&gt;alert(1)'],
            'object and embed' => ['<object data="x.swf"><embed src="x.swf"></object>a', 'a'],
            'form with action' => ['<form action="javascript:alert(1)"><button formaction="javascript:alert(1)">a</button></form>', 'a'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=javascript:alert(1)">a', 'a'],
            'base' => ['<base href="https://evil.example/">a', 'a'],
            'null byte in tag' => ["<scr\0ipt>alert(1)</scr\0ipt>", 'alert(1)'],
            'attribute breaking out' => ['<p title="a&quot;onclick=alert(1)//">b</p>', '<p>b</p>'],
        ];
    }

    #[DataProvider('xssProvider')]
    public function testXssVectorsAreRemoved(string $html, string $expected): void
    {
        $this->assertSame(
            $expected,
            HtmlSanitizer::sanitize(html: $html, allowedTags: HtmlSanitizer::DEFAULT_ALLOWED_TAGS),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function urlProvider(): array
    {
        return [
            'https' => ['<a href="https://example.com/?a=1&amp;b=2">x</a>', '<a href="https://example.com/?a=1&amp;b=2">x</a>'],
            'http' => ['<a href="http://example.com">x</a>', '<a href="http://example.com">x</a>'],
            'mailto' => ['<a href="mailto:info@example.com">x</a>', '<a href="mailto:info@example.com">x</a>'],
            'tel' => ['<a href="tel:+41441234567">x</a>', '<a href="tel:+41441234567">x</a>'],
            'relative' => ['<a href="/products/1?x=a:b#c">x</a>', '<a href="/products/1?x=a:b#c">x</a>'],
            'javascript' => ['<a href="javascript:alert(1)">x</a>', '<a>x</a>'],
            'javascript uppercase' => ['<a href="JaVaScRiPt:alert(1)">x</a>', '<a>x</a>'],
            'javascript with entities' => ['<a href="&#106;avascript&#58;alert(1)">x</a>', '<a>x</a>'],
            'javascript with tab' => ["<a href=\"java\tscript:alert(1)\">x</a>", '<a>x</a>'],
            'javascript with leading space' => ['<a href=" &#14; javascript:alert(1)">x</a>', '<a>x</a>'],
            'data' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>', '<a>x</a>'],
            'vbscript' => ['<a href="vbscript:msgbox(1)">x</a>', '<a>x</a>'],
            'invalid scheme' => ['<a href="1x:alert(1)">x</a>', '<a>x</a>'],
            'title kept' => ['<a href="javascript:alert(1)" title="t">x</a>', '<a title="t">x</a>'],
        ];
    }

    #[DataProvider('urlProvider')]
    public function testUrlsAreKeptOnlyForAllowedSchemes(string $html, string $expected): void
    {
        $this->assertSame(
            $expected,
            HtmlSanitizer::sanitize(html: $html, allowedTags: ['a' => ['href', 'title']]),
        );
    }

    /**
     * @return array<string, array{string, array<string, list<string>>, string}>
     */
    public static function otherUrlAttributeProvider(): array
    {
        return [
            'object data' => [
                '<object data="javascript:alert(1)"></object><object data="/a.pdf"></object>',
                ['object' => ['data']],
                '<object></object><object data="/a.pdf"></object>',
            ],
            'object codebase and classid' => [
                '<object codebase="javascript:alert(1)" classid="clsid:1234"></object>',
                ['object' => ['codebase', 'classid']],
                '<object></object>',
            ],
            'img longdesc, lowsrc and dynsrc' => [
                '<img longdesc="javascript:alert(1)" lowsrc="data:image/gif;base64,R0lGODlh" dynsrc="vbscript:x" alt="a">',
                ['img' => ['longdesc', 'lowsrc', 'dynsrc', 'alt']],
                '<img alt="a">',
            ],
            'html manifest' => ['<div manifest="javascript:alert(1)">a</div>', ['div' => ['manifest']], '<div>a</div>'],
            'menuitem icon' => ['<p icon="javascript:alert(1)">a</p>', ['p' => ['icon']], '<p>a</p>'],
            'head profile' => ['<p profile="javascript:alert(1)">a</p>', ['p' => ['profile']], '<p>a</p>'],
            'ping normalized' => [
                '<a href="/a" ping=" /p1 	https://example.com/p2 ">x</a>',
                ['a' => ['href', 'ping']],
                '<a href="/a" ping="/p1 https://example.com/p2">x</a>',
            ],
            'ping with javascript URL' => [
                '<a ping="/p1 javascript:alert(1)">x</a>',
                ['a' => ['ping']],
                '<a>x</a>',
            ],
            'ping empty' => ['<a ping=" ">x</a>', ['a' => ['ping']], '<a>x</a>'],
            'link imagesrcset normalized' => [
                '<p><link imagesrcset="/a.jpg 1x,/a@2x.jpg 2x"></p>',
                ['p' => [], 'link' => ['imagesrcset']],
                '<p><link imagesrcset="/a.jpg 1x, /a@2x.jpg 2x"></p>',
            ],
            'link imagesrcset with javascript URL' => [
                '<p><link imagesrcset="/a.jpg 1x, javascript:alert(1) 2x"></p>',
                ['p' => [], 'link' => ['imagesrcset']],
                '<p><link></p>',
            ],
            'source srcset' => [
                '<picture><source srcset="javascript:alert(1) 2x"><source srcset="/a.webp"></picture>',
                ['picture' => [], 'source' => ['srcset']],
                '<picture><source><source srcset="/a.webp"></picture>',
            ],
        ];
    }

    /**
     * @param array<string, list<string>> $allowedTags
     */
    #[DataProvider('otherUrlAttributeProvider')]
    public function testOtherUrlAttributes(string $html, array $allowedTags, string $expected): void
    {
        $once = HtmlSanitizer::sanitize(html: $html, allowedTags: $allowedTags);

        $this->assertSame($expected, $once);
        $this->assertSame($once, HtmlSanitizer::sanitize(html: $once, allowedTags: $allowedTags));
    }

    public function testUrlPrefixAppliesToOtherUrlAttributes(): void
    {
        $this->assertSame(
            '<a href="/files/a.pdf" ping="/files/p">x</a><a>y</a><object data="/files/a.pdf"></object><object></object>',
            HtmlSanitizer::sanitize(
                html: '<a href="/files/a.pdf" ping="/files/p">x</a><a ping="/files/p https://evil.example/p">y</a>'
                    . '<object data="/files/a.pdf"></object><object data="//evil.example/files/a.pdf"></object>',
                allowedTags: ['a' => ['href', 'ping'], 'object' => ['data']],
                allowedUrlPrefixes: ['a' => ['/files/'], 'object' => ['/files/']],
            ),
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function isAllowedUrlProvider(): array
    {
        return [
            'https' => ['https://example.com/?a=1&b=2', true],
            'http' => ['http://example.com', true],
            'mailto' => ['mailto:info@example.com', true],
            'tel' => ['tel:+41441234567', true],
            'https uppercase' => ['HTTPS://example.com', true],
            'mailto uppercase' => ['MAILTO:info@example.com', true],
            'relative path' => ['/products/1?x=a:b#c', true],
            'relative without slash' => ['products/1', true],
            'anchor' => ['#top', true],
            'query' => ['?page=2', true],
            'empty' => ['', true],
            'colon after slash' => ['/a:b', true],
            'javascript' => ['javascript:alert(1)', false],
            'javascript mixed case' => ['JaVaScRiPt:alert(1)', false],
            'javascript with tab' => ["java\tscript:alert(1)", false],
            'javascript with newline' => ["java\nscript:alert(1)", false],
            'javascript with leading spaces' => ['  javascript:alert(1)', false],
            'javascript with leading control character' => ["\x0E javascript:alert(1)", false],
            'data' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==', false],
            'vbscript' => ['vbscript:msgbox(1)', false],
            'ftp' => ['ftp://example.com', false],
            'invalid scheme' => ['1x:alert(1)', false],
            'leading colon' => [':alert(1)', false],
            'colon after invalid scheme character' => ['a_b:c/d', false],
        ];
    }

    #[DataProvider('isAllowedUrlProvider')]
    public function testIsAllowedUrl(string $url, bool $expected): void
    {
        $this->assertSame($expected, HtmlSanitizer::isAllowedUrl(url: $url));
    }

    public function testDefaultAllowlistDropsLinks(): void
    {
        $this->assertSame(
            'a',
            HtmlSanitizer::sanitize(html: '<a href="https://example.com">a</a>', allowedTags: HtmlSanitizer::DEFAULT_ALLOWED_TAGS),
        );
    }

    public function testEmptyAllowlistKeepsTextOnly(): void
    {
        $this->assertSame(
            'a b &lt;c&gt;',
            HtmlSanitizer::sanitize(html: '<p>a <strong>b</strong> &lt;c&gt;</p><script>x</script>', allowedTags: []),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function idempotentProvider(): array
    {
        $cases = [];
        foreach ([...self::defaultAllowlistProvider(), ...self::xssProvider()] as $name => [$html]) {
            $cases[$name] = [$html];
        }

        return $cases;
    }

    #[DataProvider('idempotentProvider')]
    public function testSanitizingIsIdempotent(string $html): void
    {
        $once = HtmlSanitizer::sanitize(html: $html, allowedTags: HtmlSanitizer::DEFAULT_ALLOWED_TAGS);

        $this->assertSame($once, HtmlSanitizer::sanitize(html: $once, allowedTags: HtmlSanitizer::DEFAULT_ALLOWED_TAGS));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function srcsetProvider(): array
    {
        return [
            'density descriptors normalized' => [
                '<img src="/a.jpg" srcset="  /a.jpg   1x ,/a@2x.jpg 2x,/a@3x.jpg	1.5x ">',
                '<img src="/a.jpg" srcset="/a.jpg 1x, /a@2x.jpg 2x, /a@3x.jpg 1.5x">',
            ],
            'width descriptors' => [
                '<img srcset="/s.jpg 320w, https://example.com/l.jpg 1280w">',
                '<img srcset="/s.jpg 320w, https://example.com/l.jpg 1280w">',
            ],
            'without descriptor' => ['<img srcset="/a.jpg">', '<img srcset="/a.jpg">'],
            'trailing comma of a URL ends the candidate' => [
                '<img srcset="/a.jpg,/b.jpg 2x">',
                '<img srcset="/a.jpg,/b.jpg 2x">',
            ],
            'comma after URL without descriptor' => ['<img srcset="/a.jpg, /b.jpg 2x">', '<img srcset="/a.jpg, /b.jpg 2x">'],
            'entities decoded and escaped' => ['<img srcset="/a.jpg?x=1&amp;y=2 2x">', '<img srcset="/a.jpg?x=1&amp;y=2 2x">'],
            'javascript candidate' => ['<img srcset="/a.jpg 1x, javascript:alert(1) 2x">', '<img>'],
            'data candidate' => ['<img srcset="data:image/gif;base64,R0lGODlhAQABAAAAACw= 2x">', '<img>'],
            'javascript with entities' => ['<img srcset="&#106;avascript&#58;alert(1) 2x">', '<img>'],
            'invalid descriptor' => ['<img srcset="/a.jpg 2">', '<img>'],
            'two descriptors' => ['<img srcset="/a.jpg 2x 100w">', '<img>'],
            'zero width' => ['<img srcset="/a.jpg 0w">', '<img>'],
            'zero density' => ['<img srcset="/a.jpg 0x">', '<img>'],
            'negative density' => ['<img srcset="/a.jpg -1x">', '<img>'],
            'height descriptor' => ['<img srcset="/a.jpg 100h">', '<img>'],
            'descriptor with parentheses' => ['<img srcset="/a.jpg (2x)">', '<img>'],
            'empty candidate' => ['<img srcset="/a.jpg 1x, , /b.jpg 2x">', '<img>'],
            'leading comma' => ['<img srcset=", /a.jpg 1x">', '<img>'],
            'trailing comma' => ['<img srcset="/a.jpg 1x,">', '<img>'],
            'double comma after URL' => ['<img srcset="/a.jpg,, /b.jpg 2x">', '<img>'],
            'empty' => ['<img srcset="">', '<img>'],
            'whitespace only' => ['<img srcset=" ">', '<img>'],
        ];
    }

    #[DataProvider('srcsetProvider')]
    public function testSrcset(string $html, string $expected): void
    {
        $once = HtmlSanitizer::sanitize(html: $html, allowedTags: ['img' => ['src', 'srcset']]);

        $this->assertSame($expected, $once);
        $this->assertSame($once, HtmlSanitizer::sanitize(html: $once, allowedTags: ['img' => ['src', 'srcset']]));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function urlPrefixProvider(): array
    {
        return [
            'own upload path' => ['/images/a.jpg', true],
            'subdirectory and query' => ['/images/2026/a.jpg?v=2#x', true],
            'surrounding whitespace' => ["\t /images/a.jpg \n", true],
            'dots in a file name' => ['/images/a..b.jpg', true],
            'absolute prefix' => ['https://cdn.example.com/media/a.jpg', true],
            'external' => ['https://evil.example/x.gif', false],
            'protocol-relative' => ['//evil.example/images/x.gif', false],
            'protocol-relative with whitespace' => [' //evil.example/images/x.gif', false],
            'data' => ['data:image/gif;base64,R0lGODlhAQABAAAAACw=', false],
            'javascript' => ['javascript:alert(1)', false],
            'path relative' => ['images/x.jpg', false],
            'similar directory' => ['/images-evil/x.gif', false],
            'directory without slash' => ['/images', false],
            'leading control character' => ["\x0E/images/x.jpg", false],
            'backslash' => ['/\\evil.example/images/x.gif', false],
            'backslash after prefix' => ['/images/..\\x.gif', false],
            'dot segments' => ['/images/../admin/x.gif', false],
            'single dot segment' => ['/images/./x.gif', false],
            'encoded dot segments' => ['/images/%2e%2E/x.gif', false],
            'dot segments with tab' => ["/images/.\t./x.gif", false],
            'encoded slashes' => ['%2F%2Fevil.example/images/x.gif', false],
            'entity encoded slashes' => ['&#47;&#47;evil.example/images/x.gif', false],
            'uppercase' => ['/IMAGES/a.jpg', false],
            'absolute prefix with other host' => ['https://cdn.example.com.evil.example/media/a.jpg', false],
            'absolute prefix over http' => ['http://cdn.example.com/media/a.jpg', false],
        ];
    }

    #[DataProvider('urlPrefixProvider')]
    public function testUrlPrefixForSrc(string $url, bool $isKept): void
    {
        $html = '<img src="' . str_replace(search: '"', replace: '&quot;', subject: $url) . '">';
        $sanitized = HtmlSanitizer::sanitize(
            html: $html,
            allowedTags: ['img' => ['src']],
            allowedUrlPrefixes: ['img' => ['/images/', 'https://cdn.example.com/media/']],
        );

        $this->assertSame($isKept, $sanitized !== '<img>', $sanitized);
    }

    #[DataProvider('urlPrefixProvider')]
    public function testUrlPrefixForEachSrcsetCandidate(string $url, bool $isKept): void
    {
        $srcset = '/images/a.jpg 1x, ' . trim(string: $url, characters: "\t\n ") . ' 2x';
        $html = '<img srcset="' . str_replace(search: '"', replace: '&quot;', subject: $srcset) . '">';
        $sanitized = HtmlSanitizer::sanitize(
            html: $html,
            allowedTags: ['img' => ['srcset']],
            allowedUrlPrefixes: ['img' => ['/images/', 'https://cdn.example.com/media/']],
        );

        $this->assertSame($isKept, $sanitized !== '<img>', $sanitized);
    }

    public function testUrlPrefixKeepsAttributeUnchanged(): void
    {
        $this->assertSame(
            '<p><img src=" /images/a.jpg" srcset="/images/a.jpg 1x, /images/a@2x.jpg 2x" alt="A"></p>',
            HtmlSanitizer::sanitize(
                html: '<p><img src=" /images/a.jpg" srcset="/images/a.jpg 1x,/images/a@2x.jpg 2x" alt="A"></p>',
                allowedTags: ['p' => [], 'img' => ['src', 'srcset', 'alt']],
                allowedUrlPrefixes: ['img' => ['/images/']],
            ),
        );
    }

    public function testUrlPrefixAppliesOnlyToTagsInMap(): void
    {
        $this->assertSame(
            '<a href="https://example.com/">x</a><img>',
            HtmlSanitizer::sanitize(
                html: '<a href="https://example.com/">x</a><img src="https://example.com/x.gif">',
                allowedTags: ['a' => ['href'], 'img' => ['src']],
                allowedUrlPrefixes: ['img' => ['/images/']],
            ),
        );
    }

    public function testUrlPrefixAppliesToHref(): void
    {
        $this->assertSame(
            '<a href="/images/a.pdf">x</a><a>y</a>',
            HtmlSanitizer::sanitize(
                html: '<a href="/images/a.pdf">x</a><a href="https://example.com/">y</a>',
                allowedTags: ['a' => ['href']],
                allowedUrlPrefixes: ['a' => ['/images/']],
            ),
        );
    }

    /**
     * @return array<string, array{array<string, list<string>>}>
     */
    public static function invalidUrlPrefixProvider(): array
    {
        return [
            'tag not in allowlist' => [['a' => ['/images/']]],
            'uppercase tag' => [['IMG' => ['/images/']]],
            'no prefixes' => [['img' => []]],
            'empty prefix' => [['img' => ['']]],
            'root' => [['img' => ['/']]],
            'protocol-relative' => [['img' => ['//cdn.example.com/']]],
            'without trailing slash' => [['img' => ['/images']]],
            'path relative' => [['img' => ['images/']]],
            'whitespace' => [['img' => [' /images/']]],
            'control character' => [['img' => ["/ima\x0Eges/"]]],
            'backslash' => [['img' => ['/images\\']]],
            'query' => [['img' => ['/images/?a=/']]],
            'http' => [['img' => ['http://cdn.example.com/']]],
            'https without path' => [['img' => ['https://cdn.example.com']]],
            'https without host' => [['img' => ['https:///images/']]],
            'https with user' => [['img' => ['https://user@cdn.example.com/']]],
            'javascript' => [['img' => ['javascript:alert(1)//']]],
        ];
    }

    /**
     * @param array<string, list<string>> $allowedUrlPrefixes
     */
    #[DataProvider('invalidUrlPrefixProvider')]
    public function testInvalidUrlPrefixThrows(array $allowedUrlPrefixes): void
    {
        $this->expectException(InvalidArgumentException::class);

        HtmlSanitizer::sanitize(html: 'a', allowedTags: ['img' => ['src']], allowedUrlPrefixes: $allowedUrlPrefixes);
    }

    /**
     * @return array<string, array{array<string, list<string>>}>
     */
    public static function invalidAllowlistProvider(): array
    {
        return [
            'script' => [['script' => []]],
            'style tag' => [['style' => []]],
            'template' => [['template' => []]],
            'base' => [['base' => ['href']]],
            'meta' => [['meta' => ['name', 'content']]],
            'noscript' => [['noscript' => []]],
            'noembed' => [['noembed' => []]],
            'noframes' => [['noframes' => []]],
            'xmp' => [['xmp' => []]],
            'plaintext' => [['plaintext' => []]],
            'iframe' => [['iframe' => ['src']]],
            'style attribute' => [['p' => ['style']]],
            'srcdoc' => [['iframe' => ['srcdoc']]],
            'http-equiv' => [['p' => ['http-equiv', 'content']]],
            'archive' => [['object' => ['archive']]],
            'event handler' => [['img' => ['onerror']]],
            'uppercase tag' => [['P' => []]],
            'uppercase attribute' => [['td' => ['COLSPAN']]],
            'namespaced attribute' => [['a' => ['xlink:href']]],
        ];
    }

    /**
     * @param array<string, list<string>> $allowedTags
     */
    #[DataProvider('invalidAllowlistProvider')]
    public function testInvalidAllowlistThrows(array $allowedTags): void
    {
        $this->expectException(InvalidArgumentException::class);

        HtmlSanitizer::sanitize(html: 'a', allowedTags: $allowedTags);
    }
}
