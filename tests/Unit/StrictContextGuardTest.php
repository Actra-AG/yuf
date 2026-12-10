<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit;

use actra\yuf\clock\FixedClock;
use actra\yuf\Core;
use actra\yuf\core\ContentType;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\HttpStatusCodeEnum;
use actra\yuf\core\RecordingResponseSender;
use actra\yuf\core\RequestMethodEnum;
use actra\yuf\core\Route;
use actra\yuf\core\RouteCollection;
use actra\yuf\exception\ExceptionHandler;
use actra\yuf\exception\NotFoundException;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\security\CrossSiteRequestRefusedException;
use actra\yuf\session\FileSessionHandler;
use actra\yuf\session\SameSiteModeEnum;
use actra\yuf\session\SessionSettings;
use actra\yuf\session\StrictContextRequiredException;
use actra\yuf\tests\Double\core\CoreWorkDirectory;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use actra\yuf\tests\Double\core\RecordingLogger;
use actra\yuf\tests\Double\session\RecordingStrictCompanionCookieWriter;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * A guarded route end to end: `Core`, a real `FileSessionHandler` in `LAX_WITH_STRICT_COMPANION` mode and the
 * exception handler.
 */
final class StrictContextGuardTest extends TestCase
{
    private const string SESSION_NAME = 'yufGuardSession';
    private const string COOKIE_NAME = '__Host-' . StrictContextGuardTest::SESSION_NAME;
    private const string COMPANION_NAME = '__Host-yufGuardSession-strict';
    private const string SESSION_ID = '0123456789abcdef0123456789abcdef';
    private const string COMPANION = 'companion-value-of-the-browser';
    private const int NOW = 1_790_000_200;
    private CoreWorkDirectory $workDirectory;
    private string $savePath = '';
    private bool $viewRan = false;

    #[Override]
    protected function setUp(): void
    {
        $this->workDirectory = new CoreWorkDirectory();
        $this->savePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yuf-guard-test-'
            . bin2hex(string: random_bytes(length: 8));
        mkdir(directory: $this->savePath);
        file_put_contents(
            filename: $this->savePath . DIRECTORY_SEPARATOR . 'sess_' . StrictContextGuardTest::SESSION_ID,
            data: 'yuf|' . serialize(value: ['handler' => [
                'sessionCreated' => StrictContextGuardTest::NOW - 100,
                'sessionStarted' => StrictContextGuardTest::NOW - 100,
                'trustedRemoteAddress' => '192.0.2.1',
                'trustedUserAgent' => 'Browser',
                'lastActivity' => StrictContextGuardTest::NOW - 100,
                'strictCompanionHash' => hash(algo: 'sha256', data: StrictContextGuardTest::COMPANION),
            ]]),
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        restore_exception_handler();
        $sessionFilePaths = glob(pattern: $this->savePath . DIRECTORY_SEPARATOR . 'sess_*');
        foreach ($sessionFilePaths === false ? [] : $sessionFilePaths as $sessionFilePath) {
            unlink(filename: $sessionFilePath);
        }
        rmdir(directory: $this->savePath);
        $this->workDirectory->cleanUp();
    }

    /**
     * The response of the request: the view, or what the exception handler makes of the exception.
     */
    private function request(RequestMethodEnum $method, bool $withCompanion, string $fetchSite): HttpResponse
    {
        $cookies = [StrictContextGuardTest::COOKIE_NAME => StrictContextGuardTest::SESSION_ID];
        if ($withCompanion) {
            $cookies[StrictContextGuardTest::COMPANION_NAME] = StrictContextGuardTest::COMPANION;
        }
        $_COOKIE[StrictContextGuardTest::COOKIE_NAME] = StrictContextGuardTest::SESSION_ID;
        $httpRequest = HttpRequestFactory::create(
            method: $method,
            uri: '/backend/',
            headers: ['User-Agent' => 'Browser', 'Sec-Fetch-Site' => $fetchSite],
            cookies: $cookies,
        );
        $core = new Core(
            settings: $this->workDirectory->createSettings(),
            httpRequest: $httpRequest,
            responseSender: new RecordingResponseSender(),
        );
        try {
            return $core->prepareHttpResponse(
                logger: new RecordingLogger(),
                routeCollection: new RouteCollection(routes: [
                    new Route(
                        path: '/backend/',
                        viewDirectory: $this->workDirectory->viewDirectory,
                        requiresLogin: false,
                        viewCallback: function (): string {
                            $this->viewRan = true;

                            return '<p>Backend</p>';
                        },
                        defaultContentType: ContentType::createHtml(),
                        requiresStrictContext: true,
                    ),
                ]),
                individualSessionHandler: new FileSessionHandler(
                    httpRequest: $httpRequest,
                    sessionSettings: new SessionSettings(
                        savePath: $this->savePath,
                        individualName: StrictContextGuardTest::SESSION_NAME,
                        sameSiteMode: SameSiteModeEnum::LAX_WITH_STRICT_COMPANION,
                    ),
                    defaultSavePath: '/not/used',
                    clock: new FixedClock(now: new DateTimeImmutable(datetime: '@' . StrictContextGuardTest::NOW)),
                    strictCompanionCookieWriter: new RecordingStrictCompanionCookieWriter(),
                ),
            );
        } catch (StrictContextRequiredException $exception) {
            $handler = set_exception_handler(callback: null);
            restore_exception_handler();
            $this->assertIsArray($handler);
            $this->assertInstanceOf(ExceptionHandler::class, $handler[0]);

            return $handler[0]->createResponse(throwable: $exception);
        }
    }

    /**
     * @return array<string, array{RequestMethodEnum}>
     */
    public static function pageMethodProvider(): array
    {
        return [
            'GET' => [RequestMethodEnum::GET],
            'HEAD' => [RequestMethodEnum::HEAD],
        ];
    }

    #[DataProvider('pageMethodProvider')]
    #[RunInSeparateProcess]
    public function testLinkFromAnotherSiteGetsTheContinuePage(RequestMethodEnum $method): void
    {
        $httpResponse = $this->request(method: $method, withCompanion: false, fetchSite: 'cross-site');

        $this->assertFalse($this->viewRan);
        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertStringContainsString(
            '<a href="/backend/">Continue</a>',
            (string) $httpResponse->getContentString(),
        );
        $this->assertSame('same-origin', $httpResponse->getHeader(key: 'Cross-Origin-Opener-Policy'));
    }

    #[RunInSeparateProcess]
    public function testOptionsFromAnotherSiteIsUnauthorized(): void
    {
        $httpResponse = $this->request(method: RequestMethodEnum::OPTIONS, withCompanion: false, fetchSite: 'cross-site');

        $this->assertFalse($this->viewRan);
        $this->assertSame(HttpStatusCodeEnum::HTTP_UNAUTHORIZED, $httpResponse->httpStatusCode);
    }

    /**
     * @return array<string, array{string, bool, HttpStatusCodeEnum}>
     */
    public static function crossSitePostProvider(): array
    {
        return [
            'route' => ['/backend/', false, HttpStatusCodeEnum::HTTP_UNAUTHORIZED],
            'route, debug page' => ['/backend/', true, HttpStatusCodeEnum::HTTP_UNAUTHORIZED],
            'unknown path' => ['/nothing/', false, HttpStatusCodeEnum::HTTP_NOT_FOUND],
            // The debug page exports the session
            'unknown path, debug page' => ['/nothing/', true, HttpStatusCodeEnum::HTTP_NOT_FOUND],
        ];
    }

    /**
     * A form post from another site has no session cookie: it is refused before the view, no session starts (also not
     * for the error page), so the session of the browser is not replaced.
     */
    #[DataProvider('crossSitePostProvider')]
    #[RunInSeparateProcess]
    public function testCrossSitePostDoesNotReplaceTheSessionOfTheBrowser(
        string $uri,
        bool $isDebug,
        HttpStatusCodeEnum $expectedStatus,
    ): void {
        $httpRequest = HttpRequestFactory::create(
            method: RequestMethodEnum::POST,
            uri: $uri,
            headers: ['User-Agent' => 'Browser', 'Sec-Fetch-Site' => 'cross-site'],
        );
        $core = new Core(
            settings: $this->workDirectory->createSettings(debug: $isDebug),
            httpRequest: $httpRequest,
            responseSender: new RecordingResponseSender(),
        );
        $cookieWriter = new RecordingStrictCompanionCookieWriter();
        try {
            $core->prepareHttpResponse(
                logger: new RecordingLogger(),
                routeCollection: new RouteCollection(routes: [
                    new Route(
                        path: '/backend/',
                        viewDirectory: $this->workDirectory->viewDirectory,
                        requiresLogin: false,
                        viewCallback: function (): string {
                            $this->viewRan = true;

                            return '<p>Backend</p>';
                        },
                        defaultContentType: ContentType::createHtml(),
                    ),
                ]),
                individualSessionHandler: new FileSessionHandler(
                    httpRequest: $httpRequest,
                    sessionSettings: new SessionSettings(
                        savePath: $this->savePath,
                        individualName: StrictContextGuardTest::SESSION_NAME,
                        sameSiteMode: SameSiteModeEnum::LAX_WITH_STRICT_COMPANION,
                    ),
                    defaultSavePath: '/not/used',
                    clock: new FixedClock(now: new DateTimeImmutable(datetime: '@' . StrictContextGuardTest::NOW)),
                    strictCompanionCookieWriter: $cookieWriter,
                ),
            );
            StrictContextGuardTest::fail('A cross-site POST must not reach a view.');
        } catch (CrossSiteRequestRefusedException|NotFoundException $exception) {
            $handler = set_exception_handler(callback: null);
            restore_exception_handler();
            $this->assertIsArray($handler);
            $this->assertInstanceOf(ExceptionHandler::class, $handler[0]);
            $httpResponse = $handler[0]->createResponse(throwable: $exception);
        }

        $this->assertFalse($this->viewRan);
        $this->assertSame($expectedStatus, $httpResponse->httpStatusCode);
        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame([], $cookieWriter->cookies);
        // Only the session file of the setup
        $sessionFilePaths = glob(pattern: $this->savePath . DIRECTORY_SEPARATOR . 'sess_*');
        $this->assertIsArray($sessionFilePaths);
        $this->assertCount(1, $sessionFilePaths);
        $this->expectException(UnauthorizedException::class);
        $core->session?->getString(key: 'any');
    }

    /**
     * The click on "Continue" is a same-origin navigation: the browser sends the `Strict` cookie.
     */
    #[RunInSeparateProcess]
    public function testClickOnContinueShowsThePage(): void
    {
        $httpResponse = $this->request(method: RequestMethodEnum::GET, withCompanion: true, fetchSite: 'same-origin');

        $this->assertTrue($this->viewRan);
        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertStringContainsString('<p>Backend</p>', (string) $httpResponse->getContentString());
    }
}
