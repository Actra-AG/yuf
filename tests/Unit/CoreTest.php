<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit;

use actra\yuf\auth\UnauthorizedAccessRightException;
use actra\yuf\common\AcceptingMailDomainResolver;
use actra\yuf\common\SystemMailDomainResolver;
use actra\yuf\Core;
use actra\yuf\core\BaseView;
use actra\yuf\core\ContentType;
use actra\yuf\core\HttpRequest;
use actra\yuf\core\HttpStatusCodeEnum;
use actra\yuf\core\Language;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\LocaleHandler;
use actra\yuf\core\LoginTarget;
use actra\yuf\core\ProtocolEnum;
use actra\yuf\core\RecordingResponseSender;
use actra\yuf\core\RequestMethodEnum;
use actra\yuf\core\Route;
use actra\yuf\core\RouteCollection;
use actra\yuf\core\ViewContext;
use actra\yuf\core\ViewMap;
use actra\yuf\exception\ExceptionHandler;
use actra\yuf\exception\NotFoundException;
use actra\yuf\html\HtmlReplacementCollection;
use actra\yuf\layout\NavigationItemCollection;
use actra\yuf\security\CrossSiteRequestRefusedException;
use actra\yuf\security\CspModeEnum;
use actra\yuf\security\CspPolicySettings;
use actra\yuf\session\SameSiteModeEnum;
use actra\yuf\session\SessionPreferredLanguage;
use actra\yuf\session\SessionSettings;
use actra\yuf\session\StrictContextRequiredException;
use actra\yuf\template\TemplateData;
use actra\yuf\tests\Double\core\CoreWorkDirectory;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use actra\yuf\tests\Double\core\RecordingHostPolicy;
use actra\yuf\tests\Double\core\RecordingLogger;
use actra\yuf\tests\Double\core\TestView;
use actra\yuf\tests\Double\session\NonStartingSessionHandler;
use actra\yuf\tests\Double\template\NamedTag;
use InvalidArgumentException;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Builds `Core` with the constructor, from temporary directories and a request without globals. Not covered:
 * `Core::fromEnvironment()` (it registers the error handler, reads `$_SERVER` and can only be called
 * once per process); `prepareHttpResponse()` registers the global exception handler, which each test removes.
 */
final class CoreTest extends TestCase
{
    private CoreWorkDirectory $workDirectory;
    private ?Core $preparedCore = null;

    #[Override]
    protected function setUp(): void
    {
        $this->workDirectory = new CoreWorkDirectory();
    }

    #[Override]
    protected function tearDown(): void
    {
        // The handler of a test that prepared a response must not stay for the next test
        if ($this->isExceptionHandlerRegistered()) {
            restore_exception_handler();
        }
        $this->workDirectory->cleanUp();
        unset($_SESSION); // Sessions are disabled in the CLI
    }

    private function isExceptionHandlerRegistered(): bool
    {
        $handler = set_exception_handler(callback: null);
        restore_exception_handler();

        return is_array(value: $handler) && $handler[0] instanceof ExceptionHandler;
    }

    /**
     * @param list<string> $allowedDomains
     */
    private function createCore(
        ?HttpRequest $httpRequest = null,
        int $copyrightYear = 2020,
        bool $debug = false,
        array $allowedDomains = ['example.com'],
        CspModeEnum $cspMode = CspModeEnum::ENFORCE,
    ): Core {
        return new Core(
            settings: $this->workDirectory->createSettings(
                copyrightYear: $copyrightYear,
                allowedDomains: $allowedDomains,
                debug: $debug,
                cspMode: $cspMode,
            ),
            httpRequest: $httpRequest ?? HttpRequestFactory::create(),
            responseSender: new RecordingResponseSender(),
        );
    }

    private function createViewRoute(string $path = '/'): Route
    {
        return new Route(
            path: $path,
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewClassPrefix: 'actra\yuf\tests\Double',
            viewGroup: 'frontend',
            defaultFileName: 'sample.html',
            defaultContentType: ContentType::createHtml(),
        );
    }

    private function createTextRoute(string $content = 'Hello World!'): Route
    {
        return new Route(
            path: '/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewCallback: fn(): string => $content,
            defaultContentType: ContentType::createTxt(),
        );
    }

    public function testConstructorTakesTheSettingsAndTheRequest(): void
    {
        $settings = $this->workDirectory->createSettings(copyrightYear: 2019);
        $httpRequest = HttpRequestFactory::create();

        $core = new Core(settings: $settings, httpRequest: $httpRequest);

        $this->assertSame($httpRequest, $core->httpRequest);
        $this->assertSame($settings->environmentSettings, $core->environmentSettings);
        $this->assertSame('mail.example.com', $core->environmentSettings->getString(key: 'mailer.hostname'));
        $this->assertSame(2019, $core->copyrightYear);
        $this->assertSame($settings->documentRoot, $core->documentRoot);
        $this->assertSame($settings->frameworkDirectory, $core->frameworkDirectory);
        $this->assertSame($settings->baseDirectory, $core->baseDirectory);
        $this->assertSame($settings->appDirectory, $core->appDirectory);
        $this->assertSame($settings->cacheDirectory, $core->cacheDirectory);
        $this->assertSame($settings->errorDocsDirectory, $core->errorDocsDirectory);
        $this->assertSame($settings->logDirectory, $core->logDirectory);
        $this->assertSame($settings->settingsDirectory, $core->settingsDirectory);
        $this->assertSame($settings->snippetsDirectory, $core->snippetsDirectory);
        $this->assertSame($settings->viewDirectory, $core->viewDirectory);
        $this->assertSame(['example.com'], $core->allowedDomains->getPatterns());
        $this->assertFalse($core->debug);
        $this->assertSame('noindex', $core->robots);
        $this->assertTrue($core->availableLanguages->isEmpty());
        $this->assertNull($core->session);
        $this->assertNull($core->sessionHandler);
        $this->assertNull($core->cspPolicySettings);
        $this->assertSame($httpRequest, $core->formContext->httpRequest);
        $this->assertNull($core->formContext->csrfTokenSource);
        $this->assertInstanceOf(SystemMailDomainResolver::class, $core->formContext->mailDomainResolver);
    }

    public function testFormContextAcceptsEveryMailDomainInDebugMode(): void
    {
        $core = $this->createCore(debug: true);

        $this->assertInstanceOf(AcceptingMailDomainResolver::class, $core->formContext->mailDomainResolver);
    }

    public function testFormContextOfTheSessionKeepsTheMailDomainResolver(): void
    {
        $core = $this->createCore(debug: true);
        $resolver = $core->formContext->mailDomainResolver;

        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createTextRoute()]),
            individualSessionHandler: new NonStartingSessionHandler(),
        );

        $this->assertSame($resolver, $core->formContext->mailDomainResolver);
    }

    public function testFileCacheKeepsItsValuesInTheCacheDirectory(): void
    {
        $settings = $this->workDirectory->createSettings();
        $core = new Core(settings: $settings, httpRequest: HttpRequestFactory::create());

        $core->fileCache->set(key: 'core-test', value: 'kept', lifetimeInSeconds: 60);

        $this->assertSame('kept', $core->fileCache->get(key: 'core-test'));
        $fileName = hash(algo: 'sha256', data: 'core-test') . '.json';
        $this->assertFileExists($settings->cacheDirectory . 'values' . DIRECTORY_SEPARATOR . $fileName);
        $core->fileCache->delete(key: 'core-test');
    }

    public function testConstructorTouchesNoGlobals(): void
    {
        $this->createCore();

        $this->assertFalse($this->isExceptionHandlerRegistered());
    }

    public function testRenderCopyrightYear(): void
    {
        $currentYear = (int) date(format: 'Y');

        $this->assertSame('2020-' . $currentYear, $this->createCore(copyrightYear: 2020)->renderCopyrightYear());
        $this->assertSame((string) $currentYear, $this->createCore(copyrightYear: $currentYear)->renderCopyrightYear());
    }

    public function testPrepareHttpResponseRendersTheViewOfTheRoute(): void
    {
        $core = $this->createCore();

        $httpResponse = $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createViewRoute()]),
            individualSessionHandler: false,
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
        $this->assertSame('text/html; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
        $this->assertNotNull($httpResponse->getHeader(key: 'Content-Security-Policy'));
        $this->assertNull($core->session);
        $this->assertNull($core->sessionHandler);
        $this->assertNotNull($core->cspPolicySettings);
        $this->assertTrue($this->isExceptionHandlerRegistered());
    }

    public function testPrepareHttpResponseGivesTheNavigationProviderToTheViews(): void
    {
        $navigation = null;
        $route = new Route(
            path: '/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewClassPrefix: 'actra\\yuf\\tests\\Double',
            viewGroup: 'frontend',
            defaultFileName: 'sample.html',
            defaultContentType: ContentType::createHtml(),
            viewFactory: new ViewMap()->add(
                fileTitle: 'sample',
                create: static function (ViewContext $context) use (&$navigation): BaseView {
                    $navigation = $context->getNavigation();

                    return new TestView(context: $context);
                },
            ),
        );

        $this->createCore()->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$route]),
            individualSessionHandler: false,
            navigationProvider: static fn(ViewContext $context): NavigationItemCollection
                => new NavigationItemCollection(),
        );

        $this->assertInstanceOf(NavigationItemCollection::class, $navigation);
    }

    public function testPrepareHttpResponseGivesTheDocumentRootToTheViews(): void
    {
        $documentRoot = null;
        $route = new Route(
            path: '/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewClassPrefix: 'actra\\yuf\\tests\\Double',
            viewGroup: 'frontend',
            defaultFileName: 'sample.html',
            defaultContentType: ContentType::createHtml(),
            viewFactory: new ViewMap()->add(
                fileTitle: 'sample',
                create: static function (ViewContext $context) use (&$documentRoot): BaseView {
                    $documentRoot = $context->documentRoot;

                    return new TestView(context: $context);
                },
            ),
        );
        $core = $this->createCore();

        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$route]),
            individualSessionHandler: false,
        );

        $this->assertSame($core->documentRoot, $documentRoot);
    }

    public function testPrepareHttpResponseWithoutCspPolicy(): void
    {
        $httpResponse = $this->createCore()->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createViewRoute()]),
            cspPolicySettings: null,
            individualSessionHandler: false,
        );

        $this->assertNull($httpResponse->getHeader(key: 'Content-Security-Policy'));
    }

    public function testPrepareHttpResponseReportsTheCspOnlyInReportOnlyMode(): void
    {
        $core = $this->createCore(cspMode: CspModeEnum::REPORT_ONLY);

        $httpResponse = $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createViewRoute()]),
            individualSessionHandler: false,
        );

        $this->assertNull($httpResponse->getHeader(key: 'Content-Security-Policy'));
        $this->assertStringContainsString(
            "default-src 'self'",
            (string) $httpResponse->getHeader(key: 'Content-Security-Policy-Report-Only'),
        );
        // frame-ancestors is not enforced in report-only mode, X-Frame-Options still is
        $this->assertSame('DENY', $httpResponse->getHeader(key: 'X-Frame-Options'));
        $this->assertTrue($core->cspPolicySettings?->reportOnly);
    }

    public function testPrepareHttpResponseSendsNoCspInOffMode(): void
    {
        $core = $this->createCore(debug: true, cspMode: CspModeEnum::OFF);

        $httpResponse = $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createViewRoute()]),
            individualSessionHandler: false,
        );

        $this->assertNull($httpResponse->getHeader(key: 'Content-Security-Policy'));
        $this->assertNull($httpResponse->getHeader(key: 'Content-Security-Policy-Report-Only'));
        $this->assertNull($core->cspPolicySettings);
    }

    public function testPrepareHttpResponseWithRouteCallback(): void
    {
        $httpResponse = $this->createCore()->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createTextRoute(content: 'Hi there')]),
            cspPolicySettings: new CspPolicySettings(),
            individualSessionHandler: false,
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertSame('Hi there', $httpResponse->getContentString());
        $this->assertSame('text/plain; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
    }

    public function testPrepareHttpResponseWithSessionHandlerCreatesTheSession(): void
    {
        $sessionHandler = new NonStartingSessionHandler();
        $core = $this->createCore();

        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createTextRoute()]),
            individualSessionHandler: $sessionHandler,
        );

        $this->assertSame($sessionHandler, $core->sessionHandler);
        $this->assertNotNull($core->session);
        $this->assertNotNull($core->formContext->csrfTokenSource);
    }

    public function testSessionIsNotStartedIfNothingUsesIt(): void
    {
        $sessionHandler = new NonStartingSessionHandler();
        $core = $this->createCore();

        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createTextRoute()]),
            individualSessionHandler: $sessionHandler,
        );

        $this->assertSame(0, $sessionHandler->starts);
        $this->assertSame(0, $sessionHandler->closes);
        $this->assertFalse($sessionHandler->isClosed());
    }

    public function testStartedSessionIsClosedAfterTheViewAndBeforeTheResponse(): void
    {
        $_SESSION = [];
        $sessionHandler = new NonStartingSessionHandler();
        $core = $this->createCore();
        $closesDuringView = -1;
        $route = new Route(
            path: '/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewCallback: function () use ($core, $sessionHandler, &$closesDuringView): string {
                $core->session?->set(key: 'cart', value: 'full');
                $closesDuringView = $sessionHandler->closes;

                return 'Hello World!';
            },
            defaultContentType: ContentType::createTxt(),
        );

        $httpResponse = $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$route]),
            individualSessionHandler: $sessionHandler,
        );

        $this->assertSame('Hello World!', $httpResponse->getContentString());
        $this->assertSame(0, $closesDuringView);
        $this->assertSame(1, $sessionHandler->starts);
        $this->assertSame(1, $sessionHandler->closes);
        $this->assertTrue($sessionHandler->isClosed());
        $this->assertSame('full', $core->session?->getString(key: 'cart'));
    }

    /**
     * A route with `requiresStrictContext`: returns whether the view ran; throws what the guard throws.
     *
     * @param array<string, string> $cookies
     */
    private function prepareGuardedRoute(
        bool $strictContext,
        array $cookies = ['__Host-PHPSESSID' => '0123456789abcdef0123456789abcdef'],
        RequestMethodEnum $method = RequestMethodEnum::GET,
        SameSiteModeEnum $sameSiteMode = SameSiteModeEnum::LAX_WITH_STRICT_COMPANION,
        bool $requiresStrictContext = true,
        string $fetchSite = '',
        bool $acceptsCrossSitePost = false,
        string $origin = '',
        bool $startSessionBefore = false,
    ): bool {
        $_SESSION = [];
        $headers = [];
        if ($fetchSite !== '') {
            $headers['Sec-Fetch-Site'] = $fetchSite;
        }
        if ($origin !== '') {
            $headers['Origin'] = $origin;
        }
        $httpRequest = HttpRequestFactory::create(method: $method, headers: $headers, cookies: $cookies);
        $core = $this->createCore(httpRequest: $httpRequest);
        $viewRan = false;
        $route = new Route(
            path: '/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewCallback: function () use (&$viewRan): string {
                $viewRan = true;

                return 'Backend';
            },
            defaultContentType: ContentType::createTxt(),
            requiresStrictContext: $requiresStrictContext,
            acceptsCrossSitePost: $acceptsCrossSitePost,
        );
        $this->preparedCore = $core;
        $sessionHandler = new NonStartingSessionHandler(
            httpRequest: $httpRequest,
            sessionSettings: new SessionSettings(sameSiteMode: $sameSiteMode),
            strictContext: $strictContext,
        );
        if ($startSessionBefore) {
            // Like a RequestLanguageProvider that reads the session
            $sessionHandler->ensureStarted();
        }
        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$route]),
            individualSessionHandler: $sessionHandler,
        );

        return $viewRan;
    }

    /**
     * A route with `requiresLogin` and a text view: returns whether the view ran; throws what the check throws.
     *
     * @param array<string, string> $cookies
     */
    private function prepareLoginRoute(
        bool $isLoggedIn,
        array $cookies = ['__Host-PHPSESSID' => '0123456789abcdef0123456789abcdef'],
        string $uri = '/index.html',
        ?LoginTarget $loginTarget = null,
    ): bool {
        $_SESSION = $isLoggedIn ? ['yuf' => ['auth' => ['isLoggedIn' => true, 'authSessionId' => 5]]] : [];
        $httpRequest = HttpRequestFactory::create(uri: $uri, cookies: $cookies);
        $core = $this->createCore(httpRequest: $httpRequest);
        $viewRan = false;
        $route = new Route(
            path: '/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: true,
            viewCallback: function () use (&$viewRan): string {
                $viewRan = true;

                return 'Backend';
            },
            defaultContentType: ContentType::createTxt(),
        );
        $this->preparedCore = $core;
        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$route], loginTarget: $loginTarget),
            individualSessionHandler: new NonStartingSessionHandler(httpRequest: $httpRequest),
        );

        return $viewRan;
    }

    public function testLoginRouteRunsTheViewForALoggedInUser(): void
    {
        $this->assertTrue($this->prepareLoginRoute(isLoggedIn: true));
    }

    public function testLoginRouteRefusesAVisitorWithoutLogin(): void
    {
        $this->expectException(UnauthorizedAccessRightException::class);

        $this->prepareLoginRoute(isLoggedIn: false);
    }

    public function testLoginRouteRefusesAVisitorWithoutSessionCookie(): void
    {
        $this->expectException(UnauthorizedAccessRightException::class);

        $this->prepareLoginRoute(isLoggedIn: true, cookies: []);
    }

    public function testLoginPageOfALoginRouteNeedsNoLogin(): void
    {
        $this->assertTrue($this->prepareLoginRoute(
            isLoggedIn: false,
            uri: '/login.html',
            loginTarget: LoginTarget::local(path: '/login.html'),
        ));
    }

    public function testGuardedRouteWithoutStrictContextDoesNotRunTheView(): void
    {
        $this->expectException(StrictContextRequiredException::class);

        $this->prepareGuardedRoute(strictContext: false);
    }

    public function testGuardedRouteInStrictContextRunsTheView(): void
    {
        $this->assertTrue($this->prepareGuardedRoute(strictContext: true));
    }

    /**
     * Without session there is nothing to protect: the view runs (e.g. and redirects to the login page).
     */
    public function testGuardedRouteWithoutSessionRunsTheView(): void
    {
        $this->assertTrue($this->prepareGuardedRoute(strictContext: false, cookies: []));
    }

    /**
     * A request that changes data is checked by the session itself.
     */
    public function testGuardedRouteDoesNotCheckARequestThatChangesData(): void
    {
        $this->assertTrue($this->prepareGuardedRoute(strictContext: false, method: RequestMethodEnum::POST));
    }

    /**
     * @return array<string, array{RequestMethodEnum, string, string}>
     */
    public static function refusedCrossSiteProvider(): array
    {
        return [
            'post' => [RequestMethodEnum::POST, 'cross-site', ''],
            'put' => [RequestMethodEnum::PUT, 'cross-site', ''],
            'patch' => [RequestMethodEnum::PATCH, 'cross-site', ''],
            'delete' => [RequestMethodEnum::DELETE, 'cross-site', ''],
            'browser without fetch metadata, other origin' => [RequestMethodEnum::POST, '', 'https://evil.example'],
            'browser without fetch metadata, other port' => [RequestMethodEnum::POST, '', 'https://example.com:8443'],
            'browser without fetch metadata, opaque origin' => [RequestMethodEnum::POST, '', 'null'],
        ];
    }

    /**
     * A form post from another site has no session cookie: a new session would replace the one of the browser.
     */
    #[DataProvider('refusedCrossSiteProvider')]
    public function testCrossSitePostIsRefusedBeforeTheView(
        RequestMethodEnum $method,
        string $fetchSite,
        string $origin,
    ): void {
        try {
            $this->prepareGuardedRoute(
                strictContext: true,
                cookies: [],
                method: $method,
                requiresStrictContext: false,
                fetchSite: $fetchSite,
                origin: $origin,
            );
            CoreTest::fail('A cross-site POST must be refused.');
        } catch (CrossSiteRequestRefusedException) {
        }

        $sessionHandler = $this->preparedCore?->sessionHandler;
        $this->assertInstanceOf(NonStartingSessionHandler::class, $sessionHandler);
        $this->assertSame(0, $sessionHandler->starts);
    }

    /**
     * @return array<string, array{RequestMethodEnum, string, bool}>
     */
    public static function acceptedCrossSiteProvider(): array
    {
        return [
            'route accepts cross-site posts' => [RequestMethodEnum::POST, 'cross-site', true],
            'same-origin post' => [RequestMethodEnum::POST, 'same-origin', false],
            'same-site post (subdomain)' => [RequestMethodEnum::POST, 'same-site', false],
            'post without fetch metadata (server, old browser)' => [RequestMethodEnum::POST, '', false],
            'cross-site link' => [RequestMethodEnum::GET, 'cross-site', false],
        ];
    }

    /**
     * Browsers without Fetch Metadata: the origin of a form of the site itself, also behind a proxy that terminates TLS.
     *
     * @return array<string, array{string}>
     */
    public static function ownOriginProvider(): array
    {
        return [
            'same origin' => ['https://example.com'],
            'other scheme' => ['http://example.com'],
            'host in upper case' => ['https://EXAMPLE.com'],
        ];
    }

    #[DataProvider('ownOriginProvider')]
    public function testPostWithTheOriginOfTheSiteRunsTheView(string $origin): void
    {
        $this->assertTrue(
            $this->prepareGuardedRoute(
                strictContext: true,
                method: RequestMethodEnum::POST,
                requiresStrictContext: false,
                origin: $origin,
            ),
        );
    }

    public function testCrossSitePostIsRefusedWithoutSessions(): void
    {
        $httpRequest = HttpRequestFactory::create(
            method: RequestMethodEnum::POST,
            uri: '/sample.html',
            headers: ['Sec-Fetch-Site' => 'cross-site'],
        );

        $this->expectException(CrossSiteRequestRefusedException::class);
        $this->createCore(httpRequest: $httpRequest)->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createViewRoute()]),
            individualSessionHandler: false,
        );
    }

    /**
     * Its cookie is queued already: the refusal could not keep the session of the browser.
     */
    public function testSessionStartedBeforeTheCheckOfACrossSitePostIsAConfigurationError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The session was started before the route was checked');

        $this->prepareGuardedRoute(
            strictContext: true,
            cookies: [],
            method: RequestMethodEnum::POST,
            requiresStrictContext: false,
            fetchSite: 'cross-site',
            startSessionBefore: true,
        );
    }

    #[DataProvider('acceptedCrossSiteProvider')]
    public function testRequestsThatAreNotRefusedAsCrossSiteRunTheView(
        RequestMethodEnum $method,
        string $fetchSite,
        bool $acceptsCrossSitePost,
    ): void {
        $this->assertTrue(
            $this->prepareGuardedRoute(
                strictContext: true,
                method: $method,
                requiresStrictContext: false,
                fetchSite: $fetchSite,
                acceptsCrossSitePost: $acceptsCrossSitePost,
            ),
        );
    }

    public function testRouteWithoutGuardRunsTheViewWithoutStrictContext(): void
    {
        $this->assertTrue($this->prepareGuardedRoute(strictContext: false, requiresStrictContext: false));
    }

    public function testGuardedRouteWithLaxSessionIsAConfigurationError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'The route "/" requires the Strict context, which a session with SameSiteModeEnum::LAX cannot tell: use'
            . ' LAX_WITH_STRICT_COMPANION.',
        );

        $this->prepareGuardedRoute(strictContext: false, sameSiteMode: SameSiteModeEnum::LAX);
    }

    /**
     * The configuration error shows on every request, also of another route and without session cookie.
     */
    public function testGuardedRouteWithLaxSessionFailsOnARequestOfAnotherRoute(): void
    {
        $httpRequest = HttpRequestFactory::create(uri: '/sample.html');
        $core = $this->createCore(httpRequest: $httpRequest);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The route "/backend/" requires the Strict context');
        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [
                $this->createViewRoute(),
                new Route(
                    path: '/backend/',
                    viewDirectory: $this->workDirectory->viewDirectory,
                    requiresLogin: false,
                    viewCallback: static fn(): string => 'Backend',
                    defaultContentType: ContentType::createTxt(),
                    requiresStrictContext: true,
                ),
            ]),
            individualSessionHandler: new NonStartingSessionHandler(
                httpRequest: $httpRequest,
                sessionSettings: new SessionSettings(sameSiteMode: SameSiteModeEnum::LAX),
            ),
        );
    }

    /**
     * @param callable(Core): void $view
     */
    private function prepareLanguageRoute(NonStartingSessionHandler $sessionHandler, callable $view): Core
    {
        $english = new Language(code: 'en', locale: 'en_US.UTF-8');
        $core = $this->createCore(httpRequest: HttpRequestFactory::create(uri: '/en/'));
        $core->availableLanguages->add(language: $english);
        $route = new Route(
            path: '/en/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewCallback: function () use ($core, $view): string {
                $view($core);

                return 'Hello World!';
            },
            defaultContentType: ContentType::createTxt(),
            language: $english,
        );
        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$route]),
            individualSessionHandler: $sessionHandler,
        );

        return $core;
    }

    public function testLanguageOfTheRouteDoesNotStartTheSessionOfAVisitorWithASessionCookie(): void
    {
        $sessionHandler = new NonStartingSessionHandler(
            httpRequest: HttpRequestFactory::create(cookies: ['__Host-PHPSESSID' => 'abc123']),
        );
        $this->assertTrue($sessionHandler->isActive());

        $this->prepareLanguageRoute(sessionHandler: $sessionHandler, view: static function (): void {});

        $this->assertSame(0, $sessionHandler->starts);
    }

    public function testLanguageOfTheRouteIsRememberedInASessionTheViewStarted(): void
    {
        $_SESSION = [];
        $sessionHandler = new NonStartingSessionHandler();

        $core = $this->prepareLanguageRoute(
            sessionHandler: $sessionHandler,
            view: static function (Core $core): void {
                $core->session?->set(key: 'cart', value: 'full');
            },
        );

        $this->assertSame(1, $sessionHandler->starts);
        $this->assertSame(1, $sessionHandler->closes);
        $this->assertNotNull($core->session);
        $this->assertSame('en', new SessionPreferredLanguage(session: $core->session)->getCode());
    }

    public function testSessionCannotBeWrittenAfterTheResponseIsPrepared(): void
    {
        $_SESSION = [];
        $sessionHandler = new NonStartingSessionHandler();
        $core = $this->createCore();
        $route = new Route(
            path: '/',
            viewDirectory: $this->workDirectory->viewDirectory,
            requiresLogin: false,
            viewCallback: function () use ($core): string {
                $core->session?->getString(key: 'cart');

                return 'Hello World!';
            },
            defaultContentType: ContentType::createTxt(),
        );
        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$route]),
            individualSessionHandler: $sessionHandler,
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The session is closed: it cannot be changed any more.');

        $core->session?->set(key: 'cart', value: 'late');
    }

    public function testPrepareHttpResponseRedirectsAnInsecureRequestToHttps(): void
    {
        $core = $this->createCore(
            httpRequest: HttpRequestFactory::create(
                uri: '/page.html?a=1',
                protocol: ProtocolEnum::HTTP,
                port: 80,
            ),
        );

        $httpResponse = $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createTextRoute()]),
            individualSessionHandler: false,
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_SEE_OTHER, $httpResponse->httpStatusCode);
        $this->assertSame('https://example.com/page.html?a=1', $httpResponse->getHeader(key: 'Location'));
        $this->assertNull($httpResponse->getContentString());
        // The redirect needs no exception handler, no session and no route
        $this->assertFalse($this->isExceptionHandlerRegistered());
    }

    public function testPrepareHttpResponseDoesNotRedirectAnInsecureRequestOfAnUnknownHost(): void
    {
        $core = $this->createCore(
            httpRequest: HttpRequestFactory::create(
                host: 'evil.example',
                uri: '/page.html',
                protocol: ProtocolEnum::HTTP,
                port: 80,
            ),
        );

        $httpResponse = $core->prepareHttpResponse();

        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_FOUND, $httpResponse->httpStatusCode);
        $this->assertNull($httpResponse->getHeader(key: 'Location'));
        $this->assertNull($httpResponse->getContentString());
    }

    public function testPrepareHttpResponseRedirectsAnInsecureRequestOfAWildcardHost(): void
    {
        $core = $this->createCore(
            httpRequest: HttpRequestFactory::create(
                host: 'dubach.example.ch',
                uri: '/page.html',
                protocol: ProtocolEnum::HTTP,
                port: 80,
            ),
            allowedDomains: ['example.ch', '*.example.ch'],
        );

        $httpResponse = $core->prepareHttpResponse();

        $this->assertSame(HttpStatusCodeEnum::HTTP_SEE_OTHER, $httpResponse->httpStatusCode);
        $this->assertSame('https://dubach.example.ch/page.html', $httpResponse->getHeader(key: 'Location'));
    }

    public function testPrepareHttpResponseDoesNotRedirectTwoLabelsInFrontOfAWildcard(): void
    {
        $core = $this->createCore(
            httpRequest: HttpRequestFactory::create(
                host: 'a.b.example.ch',
                uri: '/page.html',
                protocol: ProtocolEnum::HTTP,
                port: 80,
            ),
            allowedDomains: ['example.ch', '*.example.ch'],
        );

        $httpResponse = $core->prepareHttpResponse();

        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_FOUND, $httpResponse->httpStatusCode);
        $this->assertNull($httpResponse->getHeader(key: 'Location'));
    }

    public function testPrepareHttpResponseRedirectsAnInsecureRequestOfAHostTheHostPolicyAllows(): void
    {
        $core = $this->createCore(
            httpRequest: HttpRequestFactory::create(
                host: 'termin.tenant.ch',
                uri: '/page.html',
                protocol: ProtocolEnum::HTTP,
                port: 80,
            ),
        );

        $httpResponse = $core->prepareHttpResponse(
            hostPolicy: new RecordingHostPolicy(allowedHosts: ['termin.tenant.ch']),
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_SEE_OTHER, $httpResponse->httpStatusCode);
        $this->assertSame('https://termin.tenant.ch/page.html', $httpResponse->getHeader(key: 'Location'));
    }

    public function testPrepareHttpResponseDoesNotRedirectAnInsecureRequestOfAHostTheHostPolicyDenies(): void
    {
        // example.com is in allowedDomains, but the host policy replaces them
        $core = $this->createCore(
            httpRequest: HttpRequestFactory::create(uri: '/page.html', protocol: ProtocolEnum::HTTP, port: 80),
        );

        $httpResponse = $core->prepareHttpResponse(hostPolicy: new RecordingHostPolicy(allowedHosts: []));

        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_FOUND, $httpResponse->httpStatusCode);
        $this->assertNull($httpResponse->getHeader(key: 'Location'));
    }

    public function testPrepareHttpResponseServesAHostTheHostPolicyAllows(): void
    {
        $hostPolicy = new RecordingHostPolicy(allowedHosts: ['termin.tenant.ch']);
        $core = $this->createCore(httpRequest: HttpRequestFactory::create(host: 'termin.tenant.ch'));

        $httpResponse = $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createTextRoute()]),
            individualSessionHandler: false,
            hostPolicy: $hostPolicy,
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertSame(['termin.tenant.ch'], $hostPolicy->askedHosts);
    }

    public function testPrepareHttpResponseThrowsForAHostTheHostPolicyDenies(): void
    {
        $core = $this->createCore();

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessageIs('example.com is not set as allowed domain in your environment settings.');
        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: new RouteCollection(routes: [$this->createTextRoute()]),
            individualSessionHandler: false,
            hostPolicy: new RecordingHostPolicy(allowedHosts: []),
        );
    }

    public function testPrepareHttpResponseRedirectsWithoutAnyRoute(): void
    {
        $httpResponse = $this->createCore(
            httpRequest: HttpRequestFactory::create(protocol: ProtocolEnum::HTTP, port: 80),
        )->prepareHttpResponse();

        $this->assertSame(HttpStatusCodeEnum::HTTP_SEE_OTHER, $httpResponse->httpStatusCode);
    }

    public function testPrepareHttpResponseTwiceThrows(): void
    {
        $core = $this->createCore();
        $routeCollection = new RouteCollection(routes: [$this->createTextRoute()]);
        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: $routeCollection,
            individualSessionHandler: false,
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The HttpResponse is already prepared');

        $core->prepareHttpResponse(
            logger: new RecordingLogger(),
            routeCollection: $routeCollection,
            individualSessionHandler: false,
        );
    }

    public function testPrepareHttpResponseTwiceThrowsForTheRedirectToo(): void
    {
        $core = $this->createCore(
            httpRequest: HttpRequestFactory::create(protocol: ProtocolEnum::HTTP, port: 80),
        );
        $core->prepareHttpResponse();

        $this->expectException(LogicException::class);

        $core->prepareHttpResponse();
    }

    public function testPrepareHttpResponseWithoutRoutesThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('There must be at least one route');

        $this->createCore()->prepareHttpResponse(logger: new RecordingLogger(), individualSessionHandler: false);
    }

    public function testPrepareHttpResponseWithInvalidTemplateTagNameThrowsBeforeTheExceptionHandlerExists(): void
    {
        $core = $this->createCore();

        try {
            $core->prepareHttpResponse(
                logger: new RecordingLogger(),
                routeCollection: new RouteCollection(routes: [$this->createTextRoute()]),
                individualSessionHandler: false,
                templateTags: [new NamedTag(name: 'text')],
            );
            CoreTest::fail('An own tag with the name of a built-in tag must throw.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('"text"', $exception->getMessage());
        }
        $this->assertFalse($this->isExceptionHandlerRegistered());
    }

    public function testPrepareHttpResponseOfAnUnknownRouteThrowsAndTheExceptionHandlerAnswers404(): void
    {
        $core = $this->createCore(httpRequest: HttpRequestFactory::create(uri: '/nothing-here.html'));

        try {
            $core->prepareHttpResponse(
                logger: new RecordingLogger(),
                routeCollection: new RouteCollection(routes: [$this->createViewRoute(path: '/known/')]),
                individualSessionHandler: false,
            );
            CoreTest::fail('An unknown route must throw a NotFoundException.');
        } catch (NotFoundException $exception) {
            $handler = set_exception_handler(callback: null);
            restore_exception_handler();
            $this->assertIsArray($handler);
            $this->assertInstanceOf(ExceptionHandler::class, $handler[0]);
            $httpResponse = $handler[0]->createResponse(throwable: $exception);
        }

        $this->assertSame(HttpStatusCodeEnum::HTTP_NOT_FOUND, $httpResponse->httpStatusCode);
        $this->assertStringContainsString('Error page notFound.html', (string) $httpResponse->getContentString());
    }

    public function testCreateTemplateEngineUsesTheCacheDirectory(): void
    {
        $core = $this->createCore();
        $templateFile = $this->workDirectory->viewDirectory . 'frontend/html/sample.html';

        $engine = $core->createTemplateEngine(
            localeHandler: new LocaleHandler(
                language: null,
                availableLanguages: new LanguageCollection(),
            ),
        );
        $output = $engine->render(
            templateFile: $templateFile,
            data: TemplateData::fromReplacements(
                replacements: new HtmlReplacementCollection(),
            ),
        );

        $this->assertSame('<p>Hello</p>', $output);
        $this->assertNotSame([], glob(pattern: $core->cacheDirectory . '*'));
    }
}
