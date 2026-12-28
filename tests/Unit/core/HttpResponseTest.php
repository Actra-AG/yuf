<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\clock\FixedClock;
use actra\yuf\core\ContentType;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\HttpStatusCodeEnum;
use actra\yuf\core\RecordingResponseSender;
use actra\yuf\core\ResponseSender;
use actra\yuf\security\CspPolicySettings;
use actra\yuf\security\SecurityHeaderSettings;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use actra\yuf\tests\Double\session\NonStartingSessionHandler;
use DateTimeImmutable;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sending goes through the recording double; `NativeResponseSender::send()` (it calls `header()` and `exit`) is not
 * covered, its output is (`NativeResponseSenderTest`).
 */
final class HttpResponseTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private FixedClock $clock;
    private string $file;

    #[Override]
    protected function setUp(): void
    {
        $this->clock = new FixedClock(now: new DateTimeImmutable(datetime: '@' . HttpResponseTest::NOW));
        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yuf-response-'
            . bin2hex(string: random_bytes(length: 8)) . '.csv';
        file_put_contents(filename: $this->file, data: "a;b\n");
        touch(filename: $this->file, mtime: 1_700_000_000);
    }

    #[Override]
    protected function tearDown(): void
    {
        unlink(filename: $this->file);
    }

    public function testHtmlResponseHasContentTypeValidatorsAndSecurityHeaders(): void
    {
        $httpResponse = HttpResponse::createHtmlResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_NOT_FOUND,
            htmlContent: '<p>Test</p>',
            cspPolicySettings: null,
            nonce: null,
            httpRequest: HttpRequestFactory::create(),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_FOUND, $httpResponse->httpStatusCode);
        $this->assertSame('text/html; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
        $this->assertSame('private, no-store', $httpResponse->getHeader(key: 'Cache-Control'));
        $this->assertArrayNotHasKey('Etag', $headers);
        $this->assertArrayNotHasKey('Last-Modified', $headers);
        $this->assertArrayNotHasKey('Content-Security-Policy', $headers);
    }

    public function testHtmlResponseWithPolicyButWithoutNonceThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('A Content-Security-Policy needs the nonce of the request.');

        HttpResponse::createHtmlResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            htmlContent: '<p>Test</p>',
            cspPolicySettings: new CspPolicySettings(),
            nonce: null,
            httpRequest: HttpRequestFactory::create(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function htmlExtensionProvider(): iterable
    {
        yield 'html' => ['html'];
        yield 'htm' => ['htm'];
        yield 'shtml' => ['shtml'];
    }

    #[DataProvider('htmlExtensionProvider')]
    public function testHtmlContentTypeIsRejectedByTheStringFactory(string $extension): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Use HttpResponse::createHtmlResponse() instead');

        HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            contentString: '<p>Test</p>',
            contentType: ContentType::createFromFileExtension(extension: $extension),
            httpRequest: HttpRequestFactory::create(),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function stringResponsePolicyProvider(): iterable
    {
        foreach (['xml', 'svg', 'xhtml', 'rss', 'atom'] as $extension) {
            yield $extension => [$extension, "default-src 'none'; sandbox"];
        }
        // A policy of a script would restrict a web worker
        foreach (['json', 'txt', 'csv', 'js', 'pdf'] as $extension) {
            yield $extension => [$extension, null];
        }
    }

    #[DataProvider('stringResponsePolicyProvider')]
    public function testOnlyXmlStringsHaveAContentSecurityPolicy(string $extension, ?string $expectedPolicy): void
    {
        $httpResponse = HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            contentString: 'x',
            contentType: ContentType::createFromFileExtension(extension: $extension),
            httpRequest: HttpRequestFactory::create(),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $this->assertSame($expectedPolicy, $httpResponse->getHeader(key: 'Content-Security-Policy'));
    }

    public function testStringResponseHasTheContentType(): void
    {
        $httpResponse = HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_BAD_REQUEST,
            contentString: '{"a":1}',
            contentType: ContentType::createJson(),
            httpRequest: HttpRequestFactory::create(),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertSame(HttpStatusCodeEnum::HTTP_BAD_REQUEST, $httpResponse->httpStatusCode);
        $this->assertSame('application/json; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
        $this->assertArrayNotHasKey('Content-Language', $headers);
        $this->assertSame('max-age=31536000', $httpResponse->getHeader(key: 'Strict-Transport-Security'));
        $this->assertSame('private, no-store', $httpResponse->getHeader(key: 'Cache-Control'));
        $this->assertArrayNotHasKey('Etag', $headers);
    }

    public function testGeneratedContentIsNeverAnsweredWithNotModified(): void
    {
        $httpResponse = HttpResponse::createHtmlResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            htmlContent: '<p>Test</p>',
            cspPolicySettings: null,
            nonce: null,
            httpRequest: HttpRequestFactory::create(headers: [
                'If-None-Match' => '*',
                'If-Modified-Since' => gmdate(format: 'D, d M Y H:i:s', timestamp: HttpResponseTest::NOW) . ' GMT',
            ]),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertSame('<p>Test</p>', $httpResponse->getContentString());
    }

    public function testMatchingETagOfAFileIsAnsweredWithNotModifiedWithoutContentHeaders(): void
    {
        $eTag = (string) HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: true,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        )->getHeader(key: 'Etag');

        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: true,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(headers: ['If-None-Match' => $eTag]),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{64}"$/', $eTag);
        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_MODIFIED, $httpResponse->httpStatusCode);
        $this->assertSame($eTag, $httpResponse->getHeader(key: 'Etag'));
        $this->assertArrayNotHasKey('Connection', $headers);
        $this->assertArrayNotHasKey('Content-Type', $headers);
        $this->assertArrayNotHasKey('Content-Length', $headers);
        $this->assertArrayNotHasKey('Content-Disposition', $headers);
    }

    public function testFileResponseSendsTheFileAsDownloadByDefaultForCsv(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: null,
            individualFileName: 'export.csv',
            maxAge: 3600,
            httpRequest: HttpRequestFactory::create(),
            clock: $this->clock,
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertSame('text/csv; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
        $this->assertSame(
            'attachment; filename="export.csv"; filename*=UTF-8\'\'export.csv',
            $httpResponse->getHeader(key: 'Content-Disposition'),
        );
        $this->assertSame('File Transfer', $httpResponse->getHeader(key: 'Content-Description'));
        $this->assertSame('4', $httpResponse->getHeader(key: 'Content-Length'));
        $this->assertSame('Tue, 14 Nov 2023 22:13:20 GMT', $httpResponse->getHeader(key: 'Last-Modified'));
        $this->assertSame(
            gmdate(format: 'D, d M Y H:i:s', timestamp: HttpResponseTest::NOW + 3600) . ' GMT',
            $httpResponse->getHeader(key: 'Expires'),
        );
        $this->assertSame('private, max-age=3600', $httpResponse->getHeader(key: 'Cache-Control'));
    }

    public function testVersionedPublicFileMayBeStoredBySharedCachesForever(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: false,
            individualFileName: null,
            maxAge: 31536000,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
            isPublic: true,
            isImmutable: true,
        );

        $this->assertSame('public, max-age=31536000, immutable', $httpResponse->getHeader(key: 'Cache-Control'));
    }

    public function testShownFileWithoutIndividualNameHasNoDisposition(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: false,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: $this->clock,
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertArrayNotHasKey('Content-Disposition', $headers);
        $this->assertSame('private, no-cache', $httpResponse->getHeader(key: 'Cache-Control'));
        $this->assertSame(
            gmdate(format: 'D, d M Y H:i:s', timestamp: HttpResponseTest::NOW) . ' GMT',
            $httpResponse->getHeader(key: 'Expires'),
        );
    }

    private function createFileResponse(string $fileName, ?bool $forceDownload = false): HttpResponse
    {
        return HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: $forceDownload,
            individualFileName: $fileName,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function activeContentFileNameProvider(): iterable
    {
        foreach (['html', 'htm', 'xhtml', 'shtml', 'xml', 'svg', 'js', 'HTML', 'Svg'] as $extension) {
            yield $extension => ['file.' . $extension];
        }
    }

    #[DataProvider('activeContentFileNameProvider')]
    public function testFileThatABrowserCouldRunIsAlwaysADownload(string $fileName): void
    {
        foreach ([false, null] as $forceDownload) {
            $httpResponse = $this->createFileResponse(fileName: $fileName, forceDownload: $forceDownload);

            $this->assertStringStartsWith(
                'attachment; filename="' . $fileName . '"',
                (string) $httpResponse->getHeader(key: 'Content-Disposition'),
            );
        }
    }

    public function testShownFileIsSentInlineWithItsIndividualName(): void
    {
        foreach (['photo.png' => null, 'note.pdf' => false] as $fileName => $forceDownload) {
            $httpResponse = $this->createFileResponse(fileName: $fileName, forceDownload: $forceDownload);

            $this->assertSame(
                'inline; filename="' . $fileName . '"; filename*=UTF-8\'\'' . $fileName,
                $httpResponse->getHeader(key: 'Content-Disposition'),
            );
            $this->assertNull($httpResponse->getHeader(key: 'Content-Description'));
        }
    }

    public function testFileResponseHasAContentSecurityPolicyThatForbidsEverything(): void
    {
        $this->assertSame(
            "default-src 'none'; sandbox",
            $this->createFileResponse(fileName: 'photo.png')->getHeader(key: 'Content-Security-Policy'),
        );
        $this->assertSame(
            "default-src 'none'; sandbox",
            $this->createFileResponse(fileName: 'x.html')->getHeader(key: 'Content-Security-Policy'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dispositionProvider(): iterable
    {
        yield 'quote and backslash' => [
            'a"b\\c.txt',
            'filename="a\\"b\\\\c.txt"; filename*=UTF-8\'\'a%22b%5Cc.txt',
        ];
        yield 'control characters' => [
            "a\r\nSet-Cookie: x\x00.txt",
            'filename="aSet-Cookie: x.txt"; filename*=UTF-8\'\'aSet-Cookie%3A%20x.txt',
        ];
        yield 'non-ASCII' => [
            'Übersicht €.txt',
            'filename="_bersicht _.txt"; filename*=UTF-8\'\'%C3%9Cbersicht%20%E2%82%AC.txt',
        ];
    }

    #[DataProvider('dispositionProvider')]
    public function testContentDispositionOfAFileNameIsEscaped(string $fileName, string $expected): void
    {
        $download = $this->createFileResponse(fileName: $fileName, forceDownload: true);
        $shownFile = $this->createFileResponse(fileName: $fileName);
        $shownString = $this->createPdfStringResponse(inlineFileName: $fileName);

        $this->assertSame('attachment; ' . $expected, $download->getHeader(key: 'Content-Disposition'));
        $this->assertSame('inline; ' . $expected, $shownFile->getHeader(key: 'Content-Disposition'));
        $this->assertSame('inline; ' . $expected, $shownString->getHeader(key: 'Content-Disposition'));
    }

    private function createPdfStringResponse(?string $inlineFileName): HttpResponse
    {
        return HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            contentString: '%PDF-1.7',
            contentType: ContentType::createFromFileExtension(extension: 'pdf'),
            httpRequest: HttpRequestFactory::create(),
            securityHeaderSettings: new SecurityHeaderSettings(),
            inlineFileName: $inlineFileName,
        );
    }

    public function testInlineFileNameOfAStringResponseOnlyAddsTheDisposition(): void
    {
        $headersWithoutName = $this->createPdfStringResponse(inlineFileName: null)->listHeaders();
        $headersWithName = $this->createPdfStringResponse(inlineFileName: 'report.pdf')->listHeaders();

        $this->assertArrayNotHasKey('Content-Disposition', $headersWithoutName);
        $this->assertSame(
            'inline; filename="report.pdf"; filename*=UTF-8\'\'report.pdf',
            $headersWithName['Content-Disposition'] ?? null,
        );
        unset($headersWithName['Content-Disposition']);
        $this->assertSame($headersWithoutName, $headersWithName);
    }

    public function testFileResponseIsNotModifiedForTheSameModificationTime(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: false,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(
                headers: ['If-Modified-Since' => gmdate(format: 'r', timestamp: 1_700_000_000)],
            ),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_MODIFIED, $httpResponse->httpStatusCode);
    }

    public function testHeadersCanBeSetAndRemoved(): void
    {
        $httpResponse = HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            contentString: 'x',
            contentType: ContentType::createTxt(),
            httpRequest: HttpRequestFactory::create(),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $httpResponse->setHeader(key: 'X-Own', val: 'one');

        $this->assertSame('one', $httpResponse->getHeader(key: 'X-Own'));
        $this->assertTrue($httpResponse->removeHeader(key: 'X-Own'));
        $this->assertFalse($httpResponse->removeHeader(key: 'X-Own'));
        $this->assertArrayNotHasKey('X-Own', $httpResponse->listHeaders());
    }

    public function testSendAndExitHandsTheResponseToTheSender(): void
    {
        $httpResponse = HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            contentString: 'x',
            contentType: ContentType::createTxt(),
            httpRequest: HttpRequestFactory::create(),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $sentResponse = RecordingResponseSender::capture(
            action: static fn(ResponseSender $sender) => $httpResponse->sendAndExit(responseSender: $sender),
        );

        $this->assertSame($httpResponse, $sentResponse);
    }

    public function testRedirectResponseHasTheStatusAndTheAbsoluteLocationOnly(): void
    {
        $httpResponse = HttpResponse::createRedirectResponse(
            relativeOrAbsoluteUri: '/login',
            httpRequest: HttpRequestFactory::create(),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_SEE_OTHER, $httpResponse->httpStatusCode);
        $this->assertSame(['Location' => 'https://example.com/login'], $httpResponse->listHeaders());
        $this->assertNull($httpResponse->getContentString());
        $this->assertNull($httpResponse->getContentFilePath());
    }

    public function testRedirectResponseKeepsAnAbsoluteUriAndTheGivenStatus(): void
    {
        $httpResponse = HttpResponse::createRedirectResponse(
            relativeOrAbsoluteUri: 'https://other.example/path',
            httpRequest: HttpRequestFactory::create(),
            httpStatusCode: HttpStatusCodeEnum::HTTP_MOVED_PERMANENTLY,
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_MOVED_PERMANENTLY, $httpResponse->httpStatusCode);
        $this->assertSame('https://other.example/path', $httpResponse->getHeader(key: 'Location'));
    }

    public function testRedirectAndExitSendsTheRedirectResponse(): void
    {
        $sentResponse = RecordingResponseSender::capture(
            action: static fn(ResponseSender $sender) => HttpResponse::redirectAndExit(
                relativeOrAbsoluteUri: '/login',
                httpRequest: HttpRequestFactory::create(),
                responseSender: $sender,
            ),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_SEE_OTHER, $sentResponse->httpStatusCode);
        $this->assertSame('https://example.com/login', $sentResponse->getHeader(key: 'Location'));
    }

    public function testRedirectAndExitChangesTheSessionCookieToLax(): void
    {
        $sessionHandler = new NonStartingSessionHandler();

        RecordingResponseSender::capture(
            action: static fn(ResponseSender $sender) => HttpResponse::redirectAndExit(
                relativeOrAbsoluteUri: '/login',
                httpRequest: HttpRequestFactory::create(),
                sameSiteLaxSessionHandler: $sessionHandler,
                responseSender: $sender,
            ),
        );

        $this->assertSame(1, $sessionHandler->sameSiteLaxChanges);
    }

    public function testStatusResponseHasOnlyTheStatus(): void
    {
        $httpResponse = HttpResponse::createStatusResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_METHOD_NOT_ALLOWED,
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_METHOD_NOT_ALLOWED, $httpResponse->httpStatusCode);
        $this->assertSame([], $httpResponse->listHeaders());
        $this->assertNull($httpResponse->getContentString());
        $this->assertNull($httpResponse->getContentFilePath());
    }

    public function testFileResponseOfAMissingFileIsA404WithoutHeadersAndContent(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file . '.missing',
            forceDownload: null,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_FOUND, $httpResponse->httpStatusCode);
        $this->assertSame([], $httpResponse->listHeaders());
        $this->assertNull($httpResponse->getContentString());
        $this->assertNull($httpResponse->getContentFilePath());
    }

    public function testFileResponseOfADirectoryIsA404(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: sys_get_temp_dir(),
            forceDownload: null,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_FOUND, $httpResponse->httpStatusCode);
    }

    public function testFileResponseOfAnUnreadableFileIsA403WithoutHeadersAndContent(): void
    {
        if (function_exists(function: 'posix_geteuid') && posix_geteuid() === 0) {
            HttpResponseTest::markTestSkipped('The root user can read every file.');
        }
        chmod(filename: $this->file, permissions: 0o000);

        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: null,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_FORBIDDEN, $httpResponse->httpStatusCode);
        $this->assertSame([], $httpResponse->listHeaders());
        $this->assertNull($httpResponse->getContentFilePath());
    }

    public function testFileResponseOfAReadableFileIsA200WithThePathOfTheFile(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: $this->file,
            forceDownload: null,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertSame(realpath(path: $this->file), $httpResponse->getContentFilePath());
        $this->assertNull($httpResponse->getContentString());
    }
}
