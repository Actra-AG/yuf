<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\core\ContentType;
use actra\yuf\core\MimeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentTypeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function forceDownloadByDefaultProvider(): iterable
    {
        yield 'html' => ['html', false];
        yield 'json' => ['json', false];
        yield 'xml' => ['xml', false];
        yield 'txt' => ['txt', false];
        yield 'csv' => ['csv', true];
        yield 'js' => ['js', false];
        yield 'css' => ['css', false];
        yield 'jpg' => ['jpg', false];
        yield 'gif' => ['gif', false];
        yield 'png' => ['png', false];
        yield 'mov' => ['mov', false];
        yield 'uppercase png' => ['PNG', false];
        yield 'pdf' => ['pdf', true];
        yield 'zip' => ['zip', true];
    }

    #[DataProvider('forceDownloadByDefaultProvider')]
    public function testForceDownloadByDefault(string $extension, bool $expectedForceDownload): void
    {
        $contentType = ContentType::createFromFileExtension(extension: $extension);

        $this->assertSame($expectedForceDownload, $contentType->forceDownloadByDefault);
    }

    public function testHtmlHasCharsetAndNoLanguageByDefault(): void
    {
        $contentType = ContentType::createHtml();

        $this->assertTrue($contentType->isHtml());
        $this->assertSame('text/html; charset=utf-8', $contentType->getHttpHeaderString());
        $this->assertNull($contentType->languageCode);
    }

    /**
     * @return iterable<string, array{ContentType, bool, bool}>
     */
    public static function documentTypeProvider(): iterable
    {
        foreach (['html', 'htm', 'shtml', 'HTM'] as $extension) {
            yield $extension => [ContentType::createFromFileExtension(extension: $extension), true, false];
        }
        foreach (['xml', 'svg', 'svgz', 'xhtml', 'rss', 'atom', 'rdf', 'xsl'] as $extension) {
            yield $extension => [ContentType::createFromFileExtension(extension: $extension), false, true];
        }
        foreach (['json', 'txt', 'csv', 'js', 'pdf', 'png', 'docx'] as $extension) {
            yield $extension => [ContentType::createFromFileExtension(extension: $extension), false, false];
        }
        yield 'own HTML type' => [ContentTypeTest::createOwnType(mimeType: 'Text/HTML; charset=utf-8'), true, false];
        yield 'own XML type' => [ContentTypeTest::createOwnType(mimeType: 'text/XML ;charset=utf-8'), false, true];
    }

    private static function createOwnType(string $mimeType): ContentType
    {
        return new ContentType(
            type: 'own',
            mimeType: new MimeType(value: $mimeType),
            forceDownloadByDefault: false,
            charset: null,
            languageCode: null,
        );
    }

    #[DataProvider('documentTypeProvider')]
    public function testHtmlAndXmlAreRecognizedByTheMimeType(ContentType $contentType, bool $isHtml, bool $isXml): void
    {
        $this->assertSame($isHtml, $contentType->isHtml());
        $this->assertSame($isXml, $contentType->isXml());
    }

    public function testHtmlKeepsTheGivenLanguage(): void
    {
        $this->assertSame('fr', ContentType::createHtml(languageCode: 'fr')->languageCode);
    }

    public function testJsonTxtAndCsvAreRecognized(): void
    {
        $this->assertTrue(ContentType::createJson()->isJson());
        $this->assertTrue(ContentType::createTxt()->isTxt());
        $this->assertTrue(ContentType::createCsv()->isCsv());
        $this->assertFalse(ContentType::createJson()->isHtml());
    }

    public function testFileExtensionIsCaseInsensitiveAndTrimmed(): void
    {
        $this->assertSame(ContentType::JSON, ContentType::createFromFileExtension(extension: ' JSON ')->type);
    }

    public function testUnknownExtensionKeepsTheTypeAndHasNoCharset(): void
    {
        $contentType = ContentType::createFromFileExtension(extension: 'pdf');

        $this->assertSame('pdf', $contentType->type);
        $this->assertNull($contentType->charset);
        $this->assertSame('application/pdf', $contentType->getHttpHeaderString());
    }
}
