<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit;

use actra\yuf\App;
use actra\yuf\clock\FixedClock;
use actra\yuf\Core;
use actra\yuf\core\BaseView;
use actra\yuf\core\ContentType;
use actra\yuf\core\ExistingContentFiles;
use actra\yuf\core\FileLogger;
use actra\yuf\core\HtmlFileExtensionEnum;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\HttpStatusCodeEnum;
use actra\yuf\core\Language;
use actra\yuf\core\LocaleHandler;
use actra\yuf\core\PathVarSeparatorEnum;
use actra\yuf\core\RecordingResponseSender;
use actra\yuf\core\RequestMethodEnum;
use actra\yuf\core\ResponseSender;
use actra\yuf\core\Route;
use actra\yuf\core\ViewContext;
use actra\yuf\core\ViewFactory;
use actra\yuf\core\ViewMap;
use actra\yuf\db\Repositories;
use actra\yuf\exception\ExceptionHandler;
use actra\yuf\exception\NotFoundException;
use actra\yuf\layout\NavigationItemCollection;
use actra\yuf\security\CrossSiteRequestRefusedException;
use actra\yuf\security\RateLimit;
use actra\yuf\session\FileSessionHandler;
use actra\yuf\session\SameSiteModeEnum;
use actra\yuf\session\SessionPreferredLanguage;
use actra\yuf\session\SessionSettings;
use actra\yuf\session\StrictContextRequiredException;
use actra\yuf\tests\Double\core\ConfigurableTestView;
use actra\yuf\tests\Double\core\CoreWorkDirectory;
use actra\yuf\tests\Double\core\FixedRequestLanguageProvider;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use actra\yuf\tests\Double\core\RecordingHostPolicy;
use actra\yuf\tests\Double\core\RecordingLogger;
use actra\yuf\tests\Double\core\TestView;
use actra\yuf\tests\Double\db\SqliteRepositories;
use actra\yuf\tests\Double\session\NonStartingSessionHandler;
use actra\yuf\tests\Double\template\NamedTag;
use actra\yuf\tests\Double\view\frontend\php\sample;
use ArrayObject;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Builds `App` with `fromCore()` around a `Core` of temporary directories. Not covered: `App::fromEnvironment()`
 * and `run()` (globals, once per process; `run()` is `prepare()->sendAndExit()`).
 */
final class AppTest extends TestCase
{
    private CoreWorkDirectory $workDirectory;

    #[Override]
    protected function setUp(): void
    {
        $this->workDirectory = new CoreWorkDirectory();
    }

    #[Override]
    protected function tearDown(): void
    {
        // The handler of a test that prepared a response must not stay for the next test
        $handler = set_exception_handler(callback: null);
        restore_exception_handler();
        if (is_array(value: $handler) && $handler[0] instanceof ExceptionHandler) {
            restore_exception_handler();
        }
        $this->workDirectory->cleanUp();
        unset($_SESSION); // Sessions are disabled in the CLI
    }

    /**
     * Without session and with a recording logger, so the tests write no files; `CoreWorkDirectory` has the view
     * `frontend/html/sample.html` without view class.
     */
    private function createApp(
        string $uri = '/sample.html',
        string $acceptLanguage = '',
        ResponseSender $responseSender = new RecordingResponseSender(),
    ): App {
        return App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(),
                httpRequest: HttpRequestFactory::create(
                    uri: $uri,
                    headers: $acceptLanguage === '' ? [] : ['Accept-Language' => $acceptLanguage],
                ),
                responseSender: $responseSender,
            ),
            viewClassPrefix: 'actra\yuf\tests\Double',
        )->withoutSession()->withLogger(logger: new RecordingLogger());
    }

    /**
     * The redirects are sent by the request handler, before `prepare()` returns.
     *
     * @param Closure(App): App $configure
     */
    private function prepareRedirect(Closure $configure, string $uri = '/', string $acceptLanguage = ''): HttpResponse
    {
        return RecordingResponseSender::capture(
            action: function (ResponseSender $responseSender) use ($configure, $uri, $acceptLanguage): void {
                $configure(
                    $this->createApp(uri: $uri, acceptLanguage: $acceptLanguage, responseSender: $responseSender),
                )->prepare();
            },
        );
    }

    public function testWithoutRoutesServesTheFrontendViewGroupAtTheRoot(): void
    {
        $httpResponse = $this->createApp()->prepare();

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
        $this->assertSame('text/html; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
        $this->assertNotNull($httpResponse->getHeader(key: 'Content-Security-Policy'));
    }

    public function testWithoutRoutesServesAlsoAPageWithoutView(): void
    {
        $app = $this->createApp(uri: '/terms.html');
        file_put_contents(filename: $app->core->viewDirectory . 'frontend/html/terms.html', data: '<p>Terms</p>');

        $this->assertSame('<p>Terms</p>', $app->prepare()->getContentString());
    }

    /**
     * @return iterable<string, array{string, Closure(App): App}>
     */
    public static function routeRequiringAViewProvider(): iterable
    {
        yield 'html' => ['/terms.html', static fn(App $app): App => $app->withHtmlRoute(
            path: '/',
            viewGroup: 'frontend',
            requiresLogin: false,
        )];
        yield 'file' => ['/terms.csv', static fn(App $app): App => $app->withFileRoute(
            path: '/',
            viewGroup: 'frontend',
            requiresLogin: false,
            contentType: ContentType::createCsv(),
        )];
        yield 'json' => ['/terms', static fn(App $app): App => $app->withJsonRoute(
            path: '/',
            viewGroup: 'frontend',
            requiresLogin: false,
        )];
    }

    /**
     * @param Closure(App): App $configure
     */
    #[DataProvider('routeRequiringAViewProvider')]
    public function testAPageWithoutViewIsNotFoundByDefault(string $uri, Closure $configure): void
    {
        $app = $this->createApp(uri: $uri);
        file_put_contents(filename: $app->core->viewDirectory . 'frontend/html/terms.html', data: '<p>Terms</p>');

        $this->expectException(NotFoundException::class);

        $configure($app)->prepare();
    }

    public function testHtmlRouteServesItsViewGroup(): void
    {
        $httpResponse = $this->createApp(uri: '/pages/sample.html')
            ->withHtmlRoute(path: '/pages/', viewGroup: 'frontend', requiresLogin: false)
            ->prepare();

        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
    }

    public function testViewsGetTheDefaultRepositories(): void
    {
        $httpResponse = $this->createApp(uri: '/repositoriesclass.html')
            ->withRepositories()
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)
            ->prepare();

        $this->assertSame(Repositories::class, $httpResponse->getContentString());
    }

    public function testViewsGetTheRepositoriesOfTheProject(): void
    {
        $httpResponse = $this->createApp(uri: '/repositoriesclass.html')
            ->withRepositories(class: SqliteRepositories::class)
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)
            ->prepare();

        $this->assertSame(SqliteRepositories::class, $httpResponse->getContentString());
    }

    public function testViewTakesThePathVarsOfItsConstant(): void
    {
        $httpResponse = $this->createApp(uri: '/pathvarsone-5.html')
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)
            ->prepare();

        $this->assertSame('5', $httpResponse->getContentString());
    }

    public function testMorePathVarsThanTheConstantAllowsAreNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->createApp(uri: '/pathvarsone-5-6.html')
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)
            ->prepare();
    }

    public function testViewsGetTheProjectContext(): void
    {
        $httpResponse = $this->createApp(uri: '/projectcontextclass.html')
            ->withProjectContext(projectContext: new ArrayObject())
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)
            ->prepare();

        $this->assertSame(ArrayObject::class, $httpResponse->getContentString());
    }

    public function testRepositoriesAreTheSameForTheProjectAndTheViews(): void
    {
        $app = $this->createApp(uri: '/repositoriesclass.html')->withRepositories(class: SqliteRepositories::class);

        $this->assertInstanceOf(SqliteRepositories::class, $app->getRepositories());
        $this->assertSame($app->getRepositories(), $app->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)->getRepositories());
    }

    public function testRepositoriesWithoutWithRepositoriesThrow(): void
    {
        $this->expectException(LogicException::class);
        $this->createApp()->getRepositories();
    }

    public function testHtmlRouteServesAContentFileWithHyphensInItsName(): void
    {
        $app = $this->createApp(uri: '/about-us.html');
        file_put_contents(filename: $app->core->viewDirectory . 'frontend/html/about-us.html', data: '<p>About us</p>');

        $httpResponse = $app->withHtmlRoute(
            path: '/',
            viewGroup: 'frontend',
            requiresLogin: false,
            hyphenatedFileTitles: new ExistingContentFiles(),
            requiresView: false,
        )->prepare();

        $this->assertSame('<p>About us</p>', $httpResponse->getContentString());
    }

    private function prepareMemberPage(
        string $uri,
        PathVarSeparatorEnum $separator = PathVarSeparatorEnum::TILDE,
        bool $requiresView = false,
        ?ViewFactory $viewFactory = null,
    ): HttpResponse {
        $app = $this->createApp(uri: $uri);
        foreach (['report-detail', 'report_detail', 'member-area', 'sample__x'] as $fileTitle) {
            file_put_contents(
                filename: $app->core->viewDirectory . 'frontend/html/' . $fileTitle . '.html',
                data: '<p>Template</p>',
            );
        }

        return $app->withHtmlRoute(
            path: '/',
            viewGroup: 'frontend',
            requiresLogin: false,
            viewFactory: $viewFactory,
            pathVarSeparator: $separator,
            requiresView: $requiresView,
        )->prepare();
    }

    /**
     * @return iterable<string, array{string, string, PathVarSeparatorEnum, bool}>
     */
    public static function shownPageProvider(): iterable
    {
        $tilde = PathVarSeparatorEnum::TILDE;
        $hyphen = PathVarSeparatorEnum::HYPHEN;
        yield 'class of a hyphen' => ['/member-area.html', 'member__area', $tilde, false];
        yield 'class of an underscore' => ['/member_area.html', 'member_area', $tilde, false];
        yield 'view with requiresView' => ['/member_area.html', 'member_area', $tilde, true];
        yield 'template without view' => ['/report-detail.html', '<p>Template</p>', $tilde, false];
        yield 'two underscores by default' => ['/member__area.html', 'member__area', $hyphen, false];
        yield 'two underscores without view by default' => ['/sample__x.html', '<p>Template</p>', $hyphen, false];
    }

    #[DataProvider('shownPageProvider')]
    public function testAPageIsShownWithItsOwnViewOrItsTemplate(
        string $uri,
        string $content,
        PathVarSeparatorEnum $separator,
        bool $requiresView,
    ): void {
        $httpResponse = $this->prepareMemberPage(uri: $uri, separator: $separator, requiresView: $requiresView);

        $this->assertSame($content, $httpResponse->getContentString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ambiguousTitleProvider(): iterable
    {
        yield 'the class of member-area' => ['/member__area.html'];
        yield 'underscore before a hyphen' => ['/member_-area.html'];
        yield 'underscore after a hyphen' => ['/member-_area.html'];
    }

    #[DataProvider('ambiguousTitleProvider')]
    public function testATitleThatSharesAViewClassIsNotFound(string $uri): void
    {
        $this->expectException(NotFoundException::class);

        $this->prepareMemberPage(uri: $uri);
    }

    #[DataProvider('pageWithoutViewProvider')]
    public function testAPageWithoutViewIsNotFoundWithRequiresView(string $uri): void
    {
        $this->expectException(NotFoundException::class);

        $this->prepareMemberPage(uri: $uri, requiresView: true);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageWithoutViewProvider(): iterable
    {
        yield 'hyphen' => ['/report-detail.html'];
        yield 'underscore' => ['/report_detail.html'];
    }

    public function testAWrongKeyOfAViewMapIsNotFoundWithRequiresView(): void
    {
        $viewMap = new ViewMap()->add(
            fileTitle: 'report_detail',
            create: static fn(ViewContext $context): BaseView => new sample(context: $context),
        );

        $this->expectException(NotFoundException::class);

        $this->prepareMemberPage(uri: '/report-detail.html', requiresView: true, viewFactory: $viewMap);
    }

    public function testHtmlRouteDoesNotServeAContentFileWithHyphensByDefault(): void
    {
        $app = $this->createApp(uri: '/about-us.html');
        file_put_contents(filename: $app->core->viewDirectory . 'frontend/html/about-us.html', data: '<p>About us</p>');

        $this->expectException(NotFoundException::class);

        $app->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)->prepare();
    }

    public function testHtmlRouteAcceptsHtmlFilesOnly(): void
    {
        $app = $this->createApp(uri: '/sample.txt')->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false);

        $this->expectException(NotFoundException::class);

        $app->prepare();
    }

    public function testHtmlRouteWithoutExtensionServesPathsWithoutExtension(): void
    {
        $httpResponse = $this->createApp(uri: '/sample')
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, fileExtension: HtmlFileExtensionEnum::NONE)
            ->prepare();

        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
        $this->assertSame('text/html; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
    }

    public function testHtmlRouteWithoutExtensionServesTheDefaultFileTitleAtItsPath(): void
    {
        $httpResponse = $this->createApp(uri: '/pages/')
            ->withHtmlRoute(
                path: '/pages/',
                viewGroup: 'frontend',
                requiresLogin: false,
                defaultFileTitle: 'sample',
                fileExtension: HtmlFileExtensionEnum::NONE,
            )
            ->prepare();

        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
    }

    public function testHtmlRouteWithoutExtensionRejectsHtmlFiles(): void
    {
        $app = $this->createApp()
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, fileExtension: HtmlFileExtensionEnum::NONE);

        $this->expectException(NotFoundException::class);

        $app->prepare();
    }

    public function testHtmlRouteRejectsPathsWithoutExtension(): void
    {
        $app = $this->createApp(uri: '/sample')->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false);

        $this->expectException(NotFoundException::class);

        $app->prepare();
    }

    public function testHtmlRouteServesTheDefaultFileTitleAtItsPath(): void
    {
        $httpResponse = $this->createApp(uri: '/pages/')
            ->withHtmlRoute(path: '/pages/', viewGroup: 'frontend', requiresLogin: false, defaultFileTitle: 'sample')
            ->prepare();

        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
    }

    public function testDefaultFileNameIsRedirectedToThePathOfTheRoute(): void
    {
        $redirect = $this->prepareRedirect(
            configure: static fn(App $app): App => $app
                ->withHtmlRoute(path: '/pages/', viewGroup: 'frontend', requiresLogin: false, defaultFileTitle: 'sample'),
            uri: '/pages/sample.html',
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_MOVED_PERMANENTLY, $redirect->httpStatusCode);
        $this->assertSame('https://example.com/pages/', $redirect->getHeader(key: 'Location'));
    }

    public function testDefaultFileTitleWithoutExtensionIsRedirectedToThePathOfTheRoute(): void
    {
        $redirect = $this->prepareRedirect(
            configure: static fn(App $app): App => $app->withHtmlRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                defaultFileTitle: 'sample',
                fileExtension: HtmlFileExtensionEnum::NONE,
            ),
            uri: '/sample',
        );

        $this->assertSame('https://example.com/', $redirect->getHeader(key: 'Location'));
    }

    public function testDefaultFileNameIsServedWithoutRedirectIfDisabled(): void
    {
        $httpResponse = $this->createApp(uri: '/pages/sample.html')
            ->withHtmlRoute(
                path: '/pages/',
                viewGroup: 'frontend',
                requiresLogin: false,
                defaultFileTitle: 'sample',
                redirectDefaultFileName: false,
            )
            ->prepare();

        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
    }

    /**
     * @return array<string, array{Closure(App): App, string}>
     */
    public static function guardedRouteProvider(): array
    {
        return [
            'html' => [static fn(App $app): App => $app->withHtmlRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                requiresStrictContext: true,
            ), '/sample.html'],
            'file' => [static fn(App $app): App => $app->withFileRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                contentType: ContentType::createTxt(),
                requiresStrictContext: true,
            ), '/sample.txt'],
            'json' => [static fn(App $app): App => $app->withJsonRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                requiresStrictContext: true,
            ), '/sample'],
        ];
    }

    /**
     * @param Closure(App): App $addRoute
     */
    #[DataProvider('guardedRouteProvider')]
    public function testRoutesCanRequireTheStrictContext(Closure $addRoute, string $uri): void
    {
        $app = $this->createAppWithoutStrictContext(uri: $uri);

        $this->expectException(StrictContextRequiredException::class);
        $addRoute($app)->prepare();
    }

    /**
     * @return array<string, array{Closure(App): App, string}>
     */
    public static function defaultGuardedRouteProvider(): array
    {
        return [
            'html' => [static fn(App $app): App => $app->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false), '/sample.html'],
            'file' => [static fn(App $app): App => $app->withFileRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                contentType: ContentType::createTxt(),
            ), '/sample.txt'],
            'json' => [static fn(App $app): App => $app->withJsonRoute(path: '/', viewGroup: 'frontend', requiresLogin: false), '/sample'],
            'language switch' => [
                static fn(App $app): App => $app->withLanguageSwitchRoute(path: '/language/'),
                '/language/',
            ],
        ];
    }

    /**
     * @param Closure(App): App $addRoute
     */
    #[DataProvider('defaultGuardedRouteProvider')]
    public function testStrictContextByDefaultGuardsTheRoutes(Closure $addRoute, string $uri): void
    {
        $app = $this->createAppWithoutStrictContext(uri: $uri)->withStrictContextByDefault();

        $this->expectException(StrictContextRequiredException::class);
        $addRoute($app)->prepare();
    }

    public function testRouteCanOptOutOfTheStrictContextByDefault(): void
    {
        $app = $this->createAppWithoutStrictContext(uri: '/sample.html')
            ->withStrictContextByDefault()
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, requiresStrictContext: false);

        $httpResponse = $app->prepare();

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
    }

    /**
     * @return array<string, array{Closure(App): App, string}>
     */
    public static function crossSitePostRouteProvider(): array
    {
        return [
            'html' => [static fn(App $app): App => $app->withHtmlRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                acceptsCrossSitePost: true,
            ), '/sample.html'],
            'file' => [static fn(App $app): App => $app->withFileRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                contentType: ContentType::createTxt(),
                acceptsCrossSitePost: true,
            ), '/sample.txt'],
            'json' => [static fn(App $app): App => $app->withJsonRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                acceptsCrossSitePost: true,
            ), '/sample'],
        ];
    }

    /**
     * @param Closure(App): App $addRoute
     */
    #[DataProvider('crossSitePostRouteProvider')]
    public function testRoutesCanAcceptCrossSitePosts(Closure $addRoute, string $uri): void
    {
        $httpRequest = HttpRequestFactory::create(
            method: RequestMethodEnum::POST,
            uri: $uri,
            headers: ['Sec-Fetch-Site' => 'cross-site'],
        );
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(),
                httpRequest: $httpRequest,
                responseSender: new RecordingResponseSender(),
            ),
            viewClassPrefix: 'actra\yuf\tests\Double',
        )->withoutSession()->withLogger(logger: new RecordingLogger());

        $isRefused = false;
        try {
            $addRoute($app)->prepare();
        } catch (CrossSiteRequestRefusedException) {
            $isRefused = true;
        } catch (NotFoundException) {
            // The view ran: the test view has no content for files and JSON
        }

        $this->assertFalse($isRefused);
    }

    /**
     * The hand-over page of a shared login is reached through redirects from another site.
     */
    public function testUnguardedPageOfAGuardedRouteRunsItsView(): void
    {
        $app = $this->createAppWithoutStrictContext(uri: '/sample.html')
            ->withStrictContextByDefault()
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, unguardedFileTitles: ['sample']);

        $httpResponse = $app->prepare();

        $this->assertSame(HttpStatusCodeEnum::HTTP_OK, $httpResponse->httpStatusCode);
    }

    public function testOtherPageOfARouteWithAnUnguardedPageIsGuarded(): void
    {
        $app = $this->createAppWithoutStrictContext(uri: '/other.html')
            ->withHtmlRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                requiresStrictContext: true,
                unguardedFileTitles: ['sample'],
            );

        $this->expectException(StrictContextRequiredException::class);
        $app->prepare();
    }

    public function testUnguardedPageStillRefusesCrossSitePosts(): void
    {
        $app = $this->createAppWithoutStrictContext(
            uri: '/sample.html',
            method: RequestMethodEnum::POST,
            headers: ['Sec-Fetch-Site' => 'cross-site'],
        )->withHtmlRoute(
            path: '/',
            viewGroup: 'frontend',
            requiresLogin: false,
            requiresStrictContext: true,
            unguardedFileTitles: ['sample'],
        );

        $this->expectException(CrossSiteRequestRefusedException::class);
        $app->prepare();
    }

    public function testStrictContextByDefaultAfterTheRoutesThrows(): void
    {
        $app = $this->createApp()->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('call it before them');
        $app->withStrictContextByDefault();
    }

    /**
     * A resumed session in `LAX_WITH_STRICT_COMPANION` mode whose request has not the `Strict` cookie.
     */
    /**
     * @param array<string, string> $headers
     */
    private function createAppWithoutStrictContext(
        string $uri,
        RequestMethodEnum $method = RequestMethodEnum::GET,
        array $headers = [],
    ): App {
        $httpRequest = HttpRequestFactory::create(
            method: $method,
            uri: $uri,
            headers: $headers,
            cookies: ['__Host-PHPSESSID' => '0123456789abcdef0123456789abcdef'],
        );

        return App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(),
                httpRequest: $httpRequest,
                responseSender: new RecordingResponseSender(),
            ),
            viewClassPrefix: 'actra\yuf\tests\Double',
        )->withSessionHandler(
            sessionHandler: new NonStartingSessionHandler(
                httpRequest: $httpRequest,
                sessionSettings: new SessionSettings(sameSiteMode: SameSiteModeEnum::LAX_WITH_STRICT_COMPANION),
                strictContext: false,
            ),
        )->withLogger(logger: new RecordingLogger());
    }

    public function testHtmlRouteUsesTheViewFactory(): void
    {
        $created = false;
        $app = $this->createApp()->withHtmlRoute(
            path: '/',
            viewGroup: 'frontend',
            requiresLogin: false,
            viewFactory: new ViewMap()->add(
                fileTitle: 'sample',
                create: static function (ViewContext $context) use (&$created): BaseView {
                    $created = true;

                    return new TestView(context: $context);
                },
            ),
        );

        $app->prepare();

        $this->assertTrue($created);
    }

    public function testFileRouteAcceptsTheExtensionOfItsContentTypeOnly(): void
    {
        $app = $this->createApp(uri: '/export/sample.html')
            ->withFileRoute(path: '/export/', viewGroup: 'frontend', requiresLogin: false, contentType: ContentType::createCsv());

        $this->expectException(NotFoundException::class);

        $app->prepare();
    }

    public function testJsonRouteServesPathsWithoutExtensionAsJsonInTheFirstLanguage(): void
    {
        $route = null;
        $app = $this->createApp(uri: '/api/status')
            ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
            ->withJsonRoute(
                path: '/api/',
                viewGroup: 'frontend',
                requiresLogin: false,
                viewFactory: new ViewMap()->add(
                    fileTitle: 'status',
                    create: static function (ViewContext $context) use (&$route): BaseView {
                        $route = $context->route;
                        $view = new ConfigurableTestView(context: $context);
                        $view->callSetContent(contentString: '{"ok":true}');

                        return $view;
                    },
                ),
            );

        $httpResponse = $app->prepare();

        $this->assertSame('{"ok":true}', $httpResponse->getContentString());
        $this->assertSame('application/json; charset=utf-8', $httpResponse->getHeader(key: 'Content-Type'));
        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame($app->getLanguage(code: 'de'), $route->language);
        $this->assertFalse($route->isDefaultForLanguage);
    }

    public function testViewSendsRetryAfterWithTooManyRequests(): void
    {
        $app = $this->createApp(uri: '/api/status')->withJsonRoute(
            path: '/api/',
            viewGroup: 'frontend',
            requiresLogin: false,
            viewFactory: new ViewMap()->add(
                fileTitle: 'status',
                create: static function (ViewContext $context): BaseView {
                    $context->content->httpStatusCode = HttpStatusCodeEnum::HTTP_TOO_MANY_REQUESTS;
                    $context->content->setRetryAfter(seconds: 42);
                    $view = new ConfigurableTestView(context: $context);
                    $view->callSetContent(contentString: '{"retryAfterSeconds":42}');

                    return $view;
                },
            ),
        );
        $httpResponse = $app->prepare();

        $sentResponse = RecordingResponseSender::capture(
            action: static function (ResponseSender $responseSender) use ($httpResponse): void {
                $httpResponse->sendAndExit(responseSender: $responseSender);
            },
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_TOO_MANY_REQUESTS, $sentResponse->httpStatusCode);
        $this->assertSame('42', $sentResponse->getHeader(key: 'Retry-After'));
    }

    public function testJsonRouteRejectsPathsWithExtension(): void
    {
        $app = $this->createApp(uri: '/api/status.json')->withJsonRoute(path: '/api/', viewGroup: 'frontend', requiresLogin: false);

        $this->expectException(NotFoundException::class);

        $app->prepare();
    }

    public function testServicesOfTheProviderAreThoseOfCore(): void
    {
        $app = $this->createApp();

        $this->assertSame($app->core->environmentSettings, $app->getEnvironmentSettings());
        $this->assertSame($app->core->availableLanguages, $app->getLanguages());
    }

    public function testLanguagesAreAddedToCore(): void
    {
        $app = $this->createApp()
            ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
            ->withLanguage(code: 'en', locale: 'en_US.UTF-8');

        $app->prepare();

        $this->assertSame($app->getLanguage(code: 'de'), $app->core->availableLanguages->getLanguageByCode(
            languageCode: 'de',
        ));
        $this->assertSame($app->getLanguage(code: 'en'), $app->core->availableLanguages->getLanguageByCode(
            languageCode: 'en',
        ));
    }

    public function testRootIsRedirectedToTheFirstHtmlRouteOfTheFirstLanguage(): void
    {
        $redirect = $this->prepareRedirect(
            configure: static fn(App $app): App => $app
                ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
                ->withFileRoute(path: '/export/', viewGroup: 'frontend', requiresLogin: false, contentType: ContentType::createCsv())
                ->withHtmlRoute(path: '/de/', viewGroup: 'frontend', requiresLogin: false)
                ->withHtmlRoute(path: '/backend/', viewGroup: 'frontend', requiresLogin: false),
        );

        $this->assertSame('https://example.com/de/', $redirect->getHeader(key: 'Location'));
    }

    public function testRootIsRedirectedToTheHtmlRouteOfTheBrowserLanguage(): void
    {
        $redirect = $this->prepareRedirect(
            configure: static fn(App $app): App => $app
                ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
                ->withLanguage(code: 'en', locale: 'en_US.UTF-8')
                ->withHtmlRoute(path: '/de/', viewGroup: 'frontend', requiresLogin: false)
                ->withHtmlRoute(path: '/en/', viewGroup: 'frontend', requiresLogin: false, languageCode: 'en'),
            acceptLanguage: 'en',
        );

        $this->assertSame('https://example.com/en/', $redirect->getHeader(key: 'Location'));
    }

    public function testOwnRouteWithTheLanguageOfTheApp(): void
    {
        $app = $this->createApp(uri: '/hello.txt')->withLanguage(code: 'de', locale: 'de_CH.UTF-8');
        $app = $app->withRoute(
            route: new Route(
                path: '/',
                viewDirectory: $app->core->viewDirectory,
                requiresLogin: false,
                viewCallback: static fn(): string => 'Hallo',
                defaultContentType: ContentType::createTxt(),
                language: $app->getLanguage(code: 'de'),
            ),
        );

        $this->assertSame('Hallo', $app->prepare()->getContentString());
    }

    public function testLanguageAfterARouteThrows(): void
    {
        $app = $this->createApp()->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'Add the language "de" with withLanguage() before the routes: the routes take the first language as'
            . ' their language.',
        );

        $app->withLanguage(code: 'de', locale: 'de_CH.UTF-8');
    }

    public function testLanguageTwiceThrows(): void
    {
        $app = $this->createApp()->withLanguage(code: 'de', locale: 'de_CH.UTF-8');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The language "de" is already added.');

        $app->withLanguage(code: 'de', locale: 'de_DE.UTF-8');
    }

    public function testRouteOfAnUnknownLanguageThrows(): void
    {
        $app = $this->createApp()->withLanguage(code: 'de', locale: 'de_CH.UTF-8');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'The language "fr" is not added: call withLanguage(code: \'fr\', locale: …) first.',
        );

        $app->withHtmlRoute(path: '/fr/', viewGroup: 'frontend', requiresLogin: false, languageCode: 'fr');
    }

    public function testOwnRouteWithAnotherLanguageObjectThrows(): void
    {
        $app = $this->createApp()->withLanguage(code: 'de', locale: 'de_CH.UTF-8');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'The language "de" of the route "/" is not added: call withLanguage() first and give the route'
            . ' $app->getLanguage(code: \'de\').',
        );

        $app->withRoute(
            route: new Route(
                path: '/',
                viewDirectory: $app->core->viewDirectory,
                requiresLogin: false,
                language: new Language(code: 'de', locale: 'de_CH.UTF-8'),
            ),
        );
    }

    public function testSecondDefaultRouteOfALanguageThrows(): void
    {
        $app = $this->createApp()
            ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'The language "de" has a default route already, the route "/de/" cannot be the default too.',
        );

        $app->withRoute(
            route: new Route(
                path: '/de/',
                viewDirectory: $app->core->viewDirectory,
                requiresLogin: false,
                isDefaultForLanguage: true,
                language: $app->getLanguage(code: 'de'),
            ),
        );
    }

    public function testSamePathTwiceThrows(): void
    {
        $app = $this->createApp()->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('There is already a route with the path "/".');

        $app->withHtmlRoute(path: '/', viewGroup: 'backend', requiresLogin: false);
    }

    public function testWithCspNullSendsNoCspHeader(): void
    {
        $httpResponse = $this->createApp()->withCsp(cspPolicySettings: null)->prepare();

        $this->assertNull($httpResponse->getHeader(key: 'Content-Security-Policy'));
    }

    public function testWithHostPolicyDecidesAboutTheHost(): void
    {
        // example.com is in allowedDomains, but the host policy replaces them
        $hostPolicy = new RecordingHostPolicy(allowedHosts: []);

        try {
            $this->createApp()->withHostPolicy(hostPolicy: $hostPolicy)->prepare();
            AppTest::fail('A denied host must throw a NotFoundException.');
        } catch (NotFoundException) {
        }

        $this->assertSame(['example.com'], $hostPolicy->askedHosts);
    }

    public function testWithoutSessionHasNoSession(): void
    {
        $app = $this->createApp();

        $app->prepare();

        $this->assertNull($app->core->sessionHandler);
        $this->assertNull($app->core->session);
    }

    public function testWithSessionHandlerUsesTheHandler(): void
    {
        $sessionHandler = new NonStartingSessionHandler();
        $app = $this->createApp()->withSessionHandler(sessionHandler: $sessionHandler);

        $app->prepare();

        $this->assertSame($sessionHandler, $app->core->sessionHandler);
        $this->assertNotNull($app->core->session);
    }

    public function testWithFileSessionsUsesAFileSessionHandler(): void
    {
        $app = $this->createApp()->withFileSessions(sessionSettings: new SessionSettings(maxLifeTime: 43200));

        $app->prepare();

        $this->assertInstanceOf(FileSessionHandler::class, $app->core->sessionHandler);
        $this->assertNotNull($app->core->session);
    }

    public function testRateLimiterCountsInTheCacheDirectoryWithTheSecretOfTheEnvironment(): void
    {
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(
                    values: ['rateLimit.secret' => str_repeat(string: 's', times: 32)],
                ),
                httpRequest: HttpRequestFactory::create(uri: '/'),
            ),
        );
        $limit = new RateLimit(maxHits: 1, windowSeconds: 60);

        $this->assertTrue($app->getRateLimiter()->consume('login:1', $limit)->isAllowed);
        $this->assertFalse($app->getRateLimiter()->consume('login:1', $limit)->isAllowed);
        // One limiter for the App and its copies
        $this->assertSame($app->getRateLimiter(), $app->withoutSession()->getRateLimiter());
        $this->assertDirectoryExists($app->core->cacheDirectory . 'rateLimit');
    }

    public function testSmtpMailerIsCreatedFromTheEnvironment(): void
    {
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(values: [
                    'mailer.hostname' => 'mail.example.com',
                    'mailer.username' => 'user',
                    'mailer.password' => 'secret',
                    'mailer.encryption' => 'implicit_tls',
                    'mailer.port' => 465,
                ]),
                httpRequest: HttpRequestFactory::create(uri: '/'),
            ),
        );

        $mailer = $app->getSmtpMailer();

        // One mailer for the App and its copies, so listeners (e.g. a log of sent emails) see every mail
        $this->assertSame($mailer, $app->getSmtpMailer());
        $this->assertSame($mailer, $app->withoutSession()->getSmtpMailer());
        $this->assertSame($mailer, $app->getSmtpMailer(clock: $app->clock));
        $this->assertNotSame($mailer, $app->getSmtpMailer(clock: new FixedClock(now: new DateTimeImmutable())));
    }

    public function testSmtpMailerRefusesAnUnknownEncryption(): void
    {
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(values: [
                    'mailer.hostname' => 'mail.example.com',
                    'mailer.username' => 'user',
                    'mailer.password' => 'secret',
                    'mailer.encryption' => 'tls',
                    'mailer.port' => 465,
                ]),
                httpRequest: HttpRequestFactory::create(uri: '/'),
            ),
        );

        $this->expectException(UnexpectedValueException::class);
        $app->getSmtpMailer();
    }

    public function testSmtpMailerNeedsTheSettingsOfTheEnvironment(): void
    {
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(values: ['mailer.hostname' => 'mail.example.com']),
                httpRequest: HttpRequestFactory::create(uri: '/'),
            ),
        );

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs('The environment settings miss "mailer.username" (string).');
        $app->getSmtpMailer();
    }

    public function testRateLimiterNeedsTheSecretOfTheEnvironment(): void
    {
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(values: []),
                httpRequest: HttpRequestFactory::create(uri: '/'),
            ),
        );

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs('The environment settings miss "rateLimit.secret" (string).');
        $app->getRateLimiter();
    }

    public function testGetLoggerIsTheLoggerOfWithLogger(): void
    {
        $logger = new RecordingLogger();

        $this->assertSame($logger, $this->createApp()->withLogger(logger: $logger)->getLogger());
    }

    public function testGetLoggerIsTheLoggerOfWithFileLogger(): void
    {
        $app = $this->createApp()->withFileLogger(clock: new FixedClock(now: new DateTimeImmutable()));

        $logger = $app->getLogger();

        $this->assertInstanceOf(FileLogger::class, $logger);
        $this->assertSame($logger, $app->getLogger());
    }

    public function testGetLoggerWithoutLoggerIsTheDefaultFileLogger(): void
    {
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(),
                httpRequest: HttpRequestFactory::create(uri: '/'),
            ),
        );

        $this->assertInstanceOf(FileLogger::class, $app->getLogger());
        // Created once: the project and Core log into the same tickets
        $this->assertSame($app->getLogger(), $app->withoutSession()->getLogger());
    }

    public function testClockOfTheAppIsTheDefaultOfItsServices(): void
    {
        $clock = new FixedClock(now: new DateTimeImmutable(datetime: '2026-12-12 10:00:00'));
        $app = App::fromCore(
            core: new Core(
                settings: $this->workDirectory->createSettings(
                    values: ['rateLimit.secret' => str_repeat(string: 's', times: 32)],
                ),
                httpRequest: HttpRequestFactory::create(uri: '/'),
            ),
            clock: $clock,
        );
        $limit = new RateLimit(maxHits: 1, windowSeconds: 60);

        $this->assertSame($clock, $app->clock);
        $app->getRateLimiter()->consume('login:1', $limit);
        // A clock 61 s after the App's clock sees the window as expired: the App's limiter counted with $clock
        $later = new FixedClock(now: new DateTimeImmutable(datetime: '2026-12-12 10:01:01'));
        $this->assertTrue($app->getRateLimiter(clock: $later)->consume('login:1', $limit)->isAllowed);
    }

    public function testWithMethodsReturnACopy(): void
    {
        $sessionHandler = new NonStartingSessionHandler();
        $app = $this->createApp()->withSessionHandler(sessionHandler: $sessionHandler);

        $app->withoutSession();
        $app->withHtmlRoute(path: '/other/', viewGroup: 'frontend', requiresLogin: false);
        $app->prepare();

        $this->assertSame($sessionHandler, $app->core->sessionHandler);
    }

    public function testTemplateTagsArePassedToCore(): void
    {
        $app = $this->createApp()->withTemplateTags(templateTags: [new NamedTag(name: 'text')]);

        $this->expectException(InvalidArgumentException::class);

        $app->prepare();
    }

    public function testNavigationIsPassedToTheViews(): void
    {
        $navigation = null;
        $app = $this->createApp()
            ->withNavigation(
                navigationProvider: static fn(ViewContext $context): NavigationItemCollection
                    => new NavigationItemCollection(),
            )
            ->withHtmlRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                viewFactory: new ViewMap()->add(
                    fileTitle: 'sample',
                    create: static function (ViewContext $context) use (&$navigation): BaseView {
                        $navigation = $context->getNavigation();

                        return new TestView(context: $context);
                    },
                ),
            );

        $app->prepare();

        $this->assertInstanceOf(NavigationItemCollection::class, $navigation);
    }

    public function testPrepareTwiceThrows(): void
    {
        $app = $this->createApp();
        $app->prepare();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('The HttpResponse is already prepared');

        $app->prepare();
    }

    private function writeLanguageFile(string $languageCode, string $fileName, string $text): void
    {
        $directory = $this->workDirectory->viewDirectory . 'frontend/language/' . $languageCode . '/';
        if (!is_dir(filename: $directory)) {
            mkdir(directory: $directory, recursive: true);
        }
        file_put_contents(
            filename: $directory . $fileName,
            data: "<?php\n\$txt = ['" . $fileName . "' => '" . $text . "'];\n",
        );
    }

    public function testHtmlRouteWithRequestLanguageUsesTheLanguageOfTheProvider(): void
    {
        $this->writeLanguageFile(languageCode: 'de', fileName: 'global.lang.php', text: 'Hallo');
        $this->writeLanguageFile(languageCode: 'en', fileName: 'global.lang.php', text: 'Hello');
        $this->writeLanguageFile(languageCode: 'en', fileName: 'status.lang.php', text: 'Status');
        $locale = null;
        $route = null;
        $app = $this->createApp(uri: '/status.html', acceptLanguage: 'de')
            ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
            ->withLanguage(code: 'en', locale: 'en_US.UTF-8')
            ->withRequestLanguageProvider(requestLanguageProvider: new FixedRequestLanguageProvider(languageCode: 'en'))
            ->withHtmlRoute(
                path: '/',
                viewGroup: 'frontend',
                requiresLogin: false,
                viewFactory: new ViewMap()->add(
                    fileTitle: 'status',
                    create: static function (ViewContext $context) use (&$locale, &$route): BaseView {
                        $locale = $context->locale;
                        $route = $context->route;
                        $view = new ConfigurableTestView(context: $context);
                        $view->callSetContent(contentString: '<p>' . $context->locale->getText(key: 'global.lang.php')
                            . '</p>');

                        return $view;
                    },
                ),
                usesRequestLanguage: true,
            );

        $httpResponse = $app->prepare();

        $this->assertSame('<p>Hello</p>', $httpResponse->getContentString());
        $this->assertSame('en', $httpResponse->getHeader(key: 'Content-Language'));
        $this->assertInstanceOf(LocaleHandler::class, $locale);
        $this->assertSame($app->getLanguage(code: 'en'), $locale->language);
        $this->assertSame(['global.lang.php' => 'Hello', 'status.lang.php' => 'Status'], $locale->getAllText());
        $this->assertInstanceOf(Route::class, $route);
        $this->assertNull($route->language);
        $this->assertTrue($route->isDefaultForLanguage);
    }

    public function testHtmlRouteWithRequestLanguageUsesTheBrowserLanguage(): void
    {
        $httpResponse = $this->createApp(uri: '/sample.html', acceptLanguage: 'en')
            ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
            ->withLanguage(code: 'en', locale: 'en_US.UTF-8')
            ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, usesRequestLanguage: true)
            ->prepare();

        $this->assertSame('en', $httpResponse->getHeader(key: 'Content-Language'));
    }

    public function testRouteWithRequestLanguageAndALanguageCodeThrows(): void
    {
        $app = $this->createApp()->withLanguage(code: 'de', locale: 'de_CH.UTF-8');

        $this->expectException(LogicException::class);

        $app->withJsonRoute(path: '/api/', viewGroup: 'frontend', requiresLogin: false, languageCode: 'de', usesRequestLanguage: true);
    }

    public function testSecondDefaultRouteWithRequestLanguageThrows(): void
    {
        $app = $this->createApp()->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, usesRequestLanguage: true);

        $this->expectException(LogicException::class);

        $app->withRoute(route: new Route(
            path: '/other/',
            viewDirectory: $app->core->viewDirectory,
            requiresLogin: false,
            isDefaultForLanguage: true,
            usesRequestLanguage: true,
        ));
    }

    public function testOnlyTheFirstHtmlRouteWithRequestLanguageIsTheDefault(): void
    {
        $redirect = $this->prepareRedirect(
            configure: static fn(App $app): App => $app
                ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
                ->withHtmlRoute(path: '/backend/', viewGroup: 'frontend', requiresLogin: false, usesRequestLanguage: true)
                ->withHtmlRoute(path: '/other/', viewGroup: 'frontend', requiresLogin: false, usesRequestLanguage: true),
        );

        $this->assertSame('https://example.com/backend/', $redirect->getHeader(key: 'Location'));
    }

    public function testLanguageSwitchRouteSetsTheLanguageOfTheSessionAndRedirectsBack(): void
    {
        $_SESSION = [];
        $sessionHandler = new NonStartingSessionHandler();
        $app = null;
        $redirect = RecordingResponseSender::capture(
            action: function (ResponseSender $responseSender) use ($sessionHandler, &$app): void {
                $app = App::fromCore(
                    core: new Core(
                        settings: $this->workDirectory->createSettings(),
                        httpRequest: HttpRequestFactory::create(
                            uri: '/language/?language=en&returnTo=%2Fdomains.html',
                            queryParameters: ['language' => 'en', 'returnTo' => '/domains.html'],
                        ),
                        responseSender: $responseSender,
                    ),
                )
                    ->withLogger(logger: new RecordingLogger())
                    ->withSessionHandler(sessionHandler: $sessionHandler)
                    ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
                    ->withLanguage(code: 'en', locale: 'en_US.UTF-8')
                    ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, usesRequestLanguage: true)
                    ->withLanguageSwitchRoute(path: '/language/');
                $app->prepare();
            },
        );

        $this->assertSame(HttpStatusCodeEnum::HTTP_SEE_OTHER, $redirect->httpStatusCode);
        $this->assertSame('https://example.com/domains.html', $redirect->getHeader(key: 'Location'));
        $this->assertInstanceOf(App::class, $app);
        $this->assertNotNull($app->core->session);
        $this->assertSame('en', new SessionPreferredLanguage(session: $app->core->session)->getCode());
        $this->assertSame(1, $sessionHandler->closes);
    }

    public function testLanguageSwitchRouteNeedsALocalDefaultPath(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createApp()->withLanguageSwitchRoute(path: '/language/', defaultPath: 'https://example.org/');
    }
}
