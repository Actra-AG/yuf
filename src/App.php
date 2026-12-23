<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf;

use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\core\AppServices;
use actra\yuf\core\ContentType;
use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\FileTitleLookup;
use actra\yuf\core\HostPolicy;
use actra\yuf\core\HtmlFileExtensionEnum;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\Language;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\LanguageSwitch;
use actra\yuf\core\Logger;
use actra\yuf\core\LoginRedirect;
use actra\yuf\core\LoginTarget;
use actra\yuf\core\PathVarSeparatorEnum;
use actra\yuf\core\RequestLanguageProvider;
use actra\yuf\core\Route;
use actra\yuf\core\RouteCollection;
use actra\yuf\core\ViewContext;
use actra\yuf\core\ViewFactory;
use actra\yuf\db\Repositories;
use actra\yuf\exception\ExceptionHandler;
use actra\yuf\layout\NavigationItemCollection;
use actra\yuf\mailer\AbstractMailer;
use actra\yuf\mailer\SmtpMailer;
use actra\yuf\security\CspPolicySettings;
use actra\yuf\security\RateLimiter;
use actra\yuf\security\SecurityHeaderSettings;
use actra\yuf\session\AbstractSessionHandler;
use actra\yuf\session\SessionSettings;
use actra\yuf\template\tag\TemplateTag;
use Closure;
use InvalidArgumentException;
use LogicException;
use Override;
use RuntimeException;
use UnexpectedValueException;

/**
 * The short way to set up the front controller: languages and routes in one line each, everything else from
 * `.env.php`. Builds `Language`, `Route` and `RouteCollection` and calls `Core::prepareHttpResponse()`; it adds no
 * behaviour, so `$app->core` and `withRoute()` cover every special case.
 *
 * ```php
 * App::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2026)
 *     ->withLanguage(code: 'de', locale: 'de_CH.UTF-8')
 *     ->withHtmlRoute(path: '/', viewGroup: 'frontend')
 *     ->run();
 * ```
 *
 * Every `with…` method returns a changed copy. All copies share the same `Core`, so prepare only one of them.
 */
final readonly class App implements AppServiceProvider
{
    /**
     * @param list<Language> $languages
     * @param list<Route> $routes
     * @param list<TemplateTag> $templateTags
     * @param ?Closure(ViewContext): NavigationItemCollection $navigationProvider
     */
    private function __construct(
        public Core $core,
        private string $viewClassPrefix,
        #[Override]
        public Clock $clock,
        private AppServices $services,
        private array $languages = [],
        private array $routes = [],
        private ?CspPolicySettings $cspPolicySettings = new CspPolicySettings(),
        private SecurityHeaderSettings $securityHeaderSettings = new SecurityHeaderSettings(),
        private bool $hasSession = true,
        private ?AbstractSessionHandler $sessionHandler = null,
        private ?Logger $logger = null,
        private ?ExceptionHandler $exceptionHandler = null,
        private ?LoginTarget $loginTarget = null,
        private array $templateTags = [],
        private ?Closure $navigationProvider = null,
        private ?RequestLanguageProvider $requestLanguageProvider = null,
        private ?HostPolicy $hostPolicy = null,
        private bool $requiresStrictContextByDefault = false,
        private ?Repositories $repositories = null,
        private ?object $projectContext = null,
    ) {}

    /**
     * Touches no globals: the factory for tests. Production code uses `fromEnvironment()`.
     *
     * @param string $viewClassPrefix The namespace of the view classes of all routes (`app\view\<viewGroup>\php\…`)
     * @param Clock $clock The clock of the logger, the sessions, the mailer, the rate limiter and the repositories
     *     (`$app->clock`, also for the project's own classes)
     */
    public static function fromCore(
        Core $core,
        string $viewClassPrefix = Core::APP_CLASS_PREFIX,
        Clock $clock = new SystemClock(),
    ): App {
        return new App(core: $core, viewClassPrefix: $viewClassPrefix, clock: $clock, services: new AppServices());
    }

    /**
     * Creates the application of this request with `Core::fromEnvironment()`: call it once in the front controller,
     * after `require 'vendor/autoload.php'`. The directory arguments are those of `Core::fromEnvironment()`.
     *
     * @param string $viewClassPrefix The namespace of the view classes of all routes (`'site'` keeps the namespace of
     *     an old project during a migration)
     * @param Clock $clock See `fromCore()`
     *
     * @throws LogicException if called twice
     * @throws UnexpectedValueException if the environment file is invalid or `DOCUMENT_ROOT` is not set
     * @throws RuntimeException if a directory cannot be created
     */
    public static function fromEnvironment(
        string $envFilePath,
        int $copyrightYear,
        string $viewClassPrefix = Core::APP_CLASS_PREFIX,
        string $baseDirectory = '{DOCUMENT_ROOT}../',
        string $appDirectory = '{BASE_DIRECTORY}/app/',
        string $cacheDirectory = '{APP_DIRECTORY}cache/',
        string $errorDocsDirectory = '{APP_DIRECTORY}error_docs/',
        string $logsDirectory = '{APP_DIRECTORY}logs/',
        string $settingsDirectory = '{APP_DIRECTORY}settings/',
        string $snippetsDirectory = '{APP_DIRECTORY}snippets/',
        string $viewDirectory = '{APP_DIRECTORY}view/',
        Clock $clock = new SystemClock(),
    ): App {
        return App::fromCore(
            core: Core::fromEnvironment(
                envFilePath: $envFilePath,
                copyrightYear: $copyrightYear,
                baseDirectory: $baseDirectory,
                appDirectory: $appDirectory,
                cacheDirectory: $cacheDirectory,
                errorDocsDirectory: $errorDocsDirectory,
                logsDirectory: $logsDirectory,
                settingsDirectory: $settingsDirectory,
                snippetsDirectory: $snippetsDirectory,
                viewDirectory: $viewDirectory,
            ),
            viewClassPrefix: $viewClassPrefix,
            clock: $clock,
        );
    }

    /**
     * Adds a language of the project. The first language is the language of every route that names none.
     *
     * @throws LogicException if a route was added before or the code is already added
     */
    public function withLanguage(string $code, string $locale): App
    {
        if ($this->routes !== []) {
            throw new LogicException(
                message: 'Add the language "' . $code . '" with withLanguage() before the routes: the routes take'
                    . ' the first language as their language.',
            );
        }
        if ($this->findLanguage(code: $code) !== null) {
            throw new LogicException(message: 'The language "' . $code . '" is already added.');
        }

        return clone($this, ['languages' => [...$this->languages, new Language(code: $code, locale: $locale)]]);
    }

    /** `$core->environmentSettings` */
    #[Override]
    public function getEnvironmentSettings(): EnvironmentSettings
    {
        return $this->core->environmentSettings;
    }

    /**
     * The languages of `Core` (`$core->availableLanguages`): `prepare()` adds those of `withLanguage()`, so a service
     * created before (e.g. `ActraBackend::fromApp()`) sees them when the request runs.
     */
    #[Override]
    public function getLanguages(): LanguageCollection
    {
        return $this->core->availableLanguages;
    }

    /**
     * The language added with `withLanguage()`, for an own `Route` of `withRoute()`.
     *
     * @throws LogicException if the language is not added
     */
    public function getLanguage(string $code): Language
    {
        return $this->findLanguage(code: $code) ?? throw new LogicException(
            message: 'The language "' . $code . '" is not added: call withLanguage(code: \'' . $code . '\', locale:'
                . ' …) first.',
        );
    }

    /**
     * Adds a route of HTML pages: `<path><file title>.html` renders
     * `<view directory>/<viewGroup>/html/<file title>.html` with the view class
     * `<viewClassPrefix>\view\<viewGroup>\php\<file title>`; without this class, the page is a 404 (see
     * `requiresView`). The first HTML route of each language is the one that "/" redirects to; without one, the first
     * HTML route with `usesRequestLanguage`.
     *
     * @param bool $requiresLogin Every page needs a logged-in user, checked before the view (login page or 401; the
     *     login page itself and `publicFileTitles` are exempt); `false`: a public route (see `Route`)
     * @param string $defaultFileTitle The page of a request of the path itself (`/news/`), without extension
     * @param ?string $languageCode A language added with `withLanguage()`; `null`: the first language (if any)
     * @param ?ViewFactory $viewFactory Creates the views instead of the class name convention (e.g. a `ViewMap`)
     * @param HtmlFileExtensionEnum $fileExtension The only extension the paths of the route may have: `.html` by
     *     default, `NONE` for paths without extension (`/about`); the other one is a 404
     * @param bool $redirectDefaultFileName The default page has one URL: a request of its file name (`/home.html`) is
     *     redirected permanently to the path of the route (`/`); `false`: both URLs show the page
     * @param bool $usesRequestLanguage One path for all languages: the language is resolved per request (see
     *     `withRequestLanguageProvider()`) instead of `languageCode`
     * @param ?bool $requiresStrictContext A guarded route (`SameSiteModeEnum::LAX_WITH_STRICT_COMPANION`): a request
     *     with session but without its `Strict` cookie (a link from another site) gets the "Continue" page instead of
     *     the view (see `docs/session-and-login.md`); `null`: see `withStrictContextByDefault()`
     * @param bool $acceptsCrossSitePost Accept form posts from other sites (identity provider, payment provider);
     *     otherwise they are refused before the view (see `Route`)
     * @param list<string> $unguardedFileTitles Pages of a guarded route that a link from another site reaches
     *     directly, e.g. `['loginShared']` (see `Route`)
     * @param list<string> $publicFileTitles Pages of a route with `requiresLogin` that need no login, e.g.
     *     `['passwordReset']` (see `Route`)
     * @param ?FileTitleLookup $hyphenatedFileTitles Pages with a hyphen in their name (`about-us`), e.g.
     *     `new ExistingContentFiles()` (see `Route`); `null`: a `-` always starts the path variables
     * @param PathVarSeparatorEnum $pathVarSeparator The character between the file title and the path variables (see
     *     `Route`)
     * @param bool $requiresView A page without view is a 404; `false`: its content file is shown without view, only for
     *     routes whose content files are all public (see `Route`)
     *
     * @throws LogicException if the language is not added, the path is already used or `languageCode` is given with
     *     `usesRequestLanguage`
     */
    public function withHtmlRoute(
        string $path,
        string $viewGroup,
        bool $requiresLogin,
        string $defaultFileTitle = 'index',
        ?string $languageCode = null,
        ?ViewFactory $viewFactory = null,
        HtmlFileExtensionEnum $fileExtension = HtmlFileExtensionEnum::HTML,
        bool $redirectDefaultFileName = true,
        bool $usesRequestLanguage = false,
        ?bool $requiresStrictContext = null,
        bool $acceptsCrossSitePost = false,
        array $unguardedFileTitles = [],
        array $publicFileTitles = [],
        ?FileTitleLookup $hyphenatedFileTitles = null,
        PathVarSeparatorEnum $pathVarSeparator = PathVarSeparatorEnum::HYPHEN,
        bool $requiresView = true,
    ): App {
        $language = $this->resolveRouteLanguage(languageCode: $languageCode, usesRequestLanguage: $usesRequestLanguage);
        $isDefaultRoute = $usesRequestLanguage
            ? $this->findDefaultRequestLanguageRoute() === null
            : $language !== null && $this->findDefaultRoute(language: $language) === null;

        return $this->withRoute(
            route: new Route(
                path: $path,
                viewDirectory: $this->core->viewDirectory,
                requiresLogin: $requiresLogin,
                viewClassPrefix: $this->viewClassPrefix,
                viewGroup: $viewGroup,
                defaultFileName: $fileExtension->createFileName(fileTitle: $defaultFileTitle),
                isDefaultForLanguage: $isDefaultRoute,
                defaultContentType: ContentType::createHtml(),
                language: $language,
                acceptedExtension: $fileExtension->value,
                viewFactory: $viewFactory,
                redirectDefaultFileName: $redirectDefaultFileName,
                usesRequestLanguage: $usesRequestLanguage,
                requiresStrictContext: $requiresStrictContext ?? $this->requiresStrictContextByDefault,
                acceptsCrossSitePost: $acceptsCrossSitePost,
                unguardedFileTitles: $unguardedFileTitles,
                publicFileTitles: $publicFileTitles,
                hyphenatedFileTitles: $hyphenatedFileTitles,
                pathVarSeparator: $pathVarSeparator,
                requiresView: $requiresView,
            ),
        );
    }

    /**
     * Adds a route of other files (CSV export, PDF, JSON): only requests with the extension of the content type are
     * accepted. Never the target of "/".
     *
     * @param bool $requiresLogin Every page needs a logged-in user, checked before the view (login page or 401; the
     *     login page itself and `publicFileTitles` are exempt); `false`: a public route (see `Route`)
     * @param ?string $languageCode A language added with `withLanguage()`; `null`: the first language (if any)
     * @param bool $usesRequestLanguage The language is resolved per request (see `withRequestLanguageProvider()`)
     *     instead of `languageCode`
     * @param ?bool $requiresStrictContext A guarded route (`SameSiteModeEnum::LAX_WITH_STRICT_COMPANION`): a request
     *     with session but without its `Strict` cookie (a link from another site) gets the "Continue" page instead of
     *     the view (see `docs/session-and-login.md`); `null`: see `withStrictContextByDefault()`
     * @param bool $acceptsCrossSitePost Accept form posts from other sites (identity provider, payment provider);
     *     otherwise they are refused before the view (see `Route`)
     * @param list<string> $unguardedFileTitles Pages of a guarded route that a link from another site reaches
     *     directly, e.g. `['loginShared']` (see `Route`)
     * @param list<string> $publicFileTitles Pages of a route with `requiresLogin` that need no login, e.g.
     *     `['passwordReset']` (see `Route`)
     * @param PathVarSeparatorEnum $pathVarSeparator The character between the file title and the path variables (see
     *     `Route`)
     *
     * @throws LogicException if the language is not added, the path is already used or `languageCode` is given with
     *     `usesRequestLanguage`
     */
    public function withFileRoute(
        string $path,
        string $viewGroup,
        bool $requiresLogin,
        ContentType $contentType,
        string $defaultFileName = '',
        ?string $languageCode = null,
        ?ViewFactory $viewFactory = null,
        bool $usesRequestLanguage = false,
        ?bool $requiresStrictContext = null,
        bool $acceptsCrossSitePost = false,
        array $unguardedFileTitles = [],
        array $publicFileTitles = [],
        PathVarSeparatorEnum $pathVarSeparator = PathVarSeparatorEnum::HYPHEN,
    ): App {
        return $this->withRoute(
            route: new Route(
                path: $path,
                viewDirectory: $this->core->viewDirectory,
                requiresLogin: $requiresLogin,
                viewClassPrefix: $this->viewClassPrefix,
                viewGroup: $viewGroup,
                defaultFileName: $defaultFileName,
                defaultContentType: $contentType,
                language: $this->resolveRouteLanguage(
                    languageCode: $languageCode,
                    usesRequestLanguage: $usesRequestLanguage,
                ),
                acceptedExtension: $contentType->type,
                viewFactory: $viewFactory,
                usesRequestLanguage: $usesRequestLanguage,
                requiresStrictContext: $requiresStrictContext ?? $this->requiresStrictContextByDefault,
                acceptsCrossSitePost: $acceptsCrossSitePost,
                unguardedFileTitles: $unguardedFileTitles,
                publicFileTitles: $publicFileTitles,
                pathVarSeparator: $pathVarSeparator,
            ),
        );
    }

    /**
     * Adds a route of JSON responses whose paths have no extension (`/api/v1/domains`, a webhook, a cron call): a path
     * with an extension (`.json`, `.html`) is a 404. Never the target of "/".
     *
     * @param bool $requiresLogin Every page needs a logged-in user, checked before the view (login page or 401; the
     *     login page itself and `publicFileTitles` are exempt); `false`: a public route (see `Route`)
     * @param ?string $languageCode A language added with `withLanguage()`; `null`: the first language (if any)
     * @param bool $usesRequestLanguage The language is resolved per request (see `withRequestLanguageProvider()`)
     *     instead of `languageCode`
     * @param ?bool $requiresStrictContext A guarded route (`SameSiteModeEnum::LAX_WITH_STRICT_COMPANION`): a request
     *     with session but without its `Strict` cookie (a link from another site) gets the "Continue" page instead of
     *     the view (see `docs/session-and-login.md`); `null`: see `withStrictContextByDefault()`
     * @param bool $acceptsCrossSitePost Accept form posts from other sites (identity provider, payment provider);
     *     otherwise they are refused before the view (see `Route`)
     * @param list<string> $unguardedFileTitles Pages of a guarded route that a link from another site reaches
     *     directly, e.g. `['loginShared']` (see `Route`)
     * @param list<string> $publicFileTitles Pages of a route with `requiresLogin` that need no login, e.g.
     *     `['passwordReset']` (see `Route`)
     * @param PathVarSeparatorEnum $pathVarSeparator The character between the file title and the path variables (see
     *     `Route`)
     *
     * @throws LogicException if the language is not added, the path is already used or `languageCode` is given with
     *     `usesRequestLanguage`
     */
    public function withJsonRoute(
        string $path,
        string $viewGroup,
        bool $requiresLogin,
        string $defaultFileName = '',
        ?string $languageCode = null,
        ?ViewFactory $viewFactory = null,
        bool $usesRequestLanguage = false,
        ?bool $requiresStrictContext = null,
        bool $acceptsCrossSitePost = false,
        array $unguardedFileTitles = [],
        array $publicFileTitles = [],
        PathVarSeparatorEnum $pathVarSeparator = PathVarSeparatorEnum::HYPHEN,
    ): App {
        return $this->withRoute(
            route: new Route(
                path: $path,
                viewDirectory: $this->core->viewDirectory,
                requiresLogin: $requiresLogin,
                viewClassPrefix: $this->viewClassPrefix,
                viewGroup: $viewGroup,
                defaultFileName: $defaultFileName,
                defaultContentType: ContentType::createJson(),
                language: $this->resolveRouteLanguage(
                    languageCode: $languageCode,
                    usesRequestLanguage: $usesRequestLanguage,
                ),
                acceptedExtension: '',
                viewFactory: $viewFactory,
                usesRequestLanguage: $usesRequestLanguage,
                requiresStrictContext: $requiresStrictContext ?? $this->requiresStrictContextByDefault,
                acceptsCrossSitePost: $acceptsCrossSitePost,
                unguardedFileTitles: $unguardedFileTitles,
                publicFileTitles: $publicFileTitles,
                pathVarSeparator: $pathVarSeparator,
            ),
        );
    }

    /**
     * Adds a fully configured route (`viewCallback`, `forceFileName`, path variables, …). Its language must be the
     * object of `getLanguage()`.
     *
     * @throws LogicException if the language is not added, the language (or the language of the request) has a
     *     default route already or the path is already used
     */
    public function withRoute(Route $route): App
    {
        if (array_any(
            array: $this->routes,
            callback: static fn(Route $existingRoute): bool => $existingRoute->path === $route->path,
        )) {
            throw new LogicException(message: 'There is already a route with the path "' . $route->path . '".');
        }
        $language = $route->language;
        if ($language !== null) {
            if ($this->findLanguage(code: $language->code) !== $language) {
                throw new LogicException(
                    message: 'The language "' . $language->code . '" of the route "' . $route->path . '" is not'
                        . ' added: call withLanguage() first and give the route $app->getLanguage(code: \''
                        . $language->code . '\').',
                );
            }
            if ($route->isDefaultForLanguage && $this->findDefaultRoute(language: $language) !== null) {
                throw new LogicException(
                    message: 'The language "' . $language->code . '" has a default route already, the route "'
                        . $route->path . '" cannot be the default too.',
                );
            }
        }

        if (
            $route->usesRequestLanguage
            && $route->isDefaultForLanguage
            && $this->findDefaultRequestLanguageRoute() !== null
        ) {
            throw new LogicException(
                message: 'There is a default route with the language of the request already, the route "'
                    . $route->path . '" cannot be the default too.',
            );
        }

        return clone($this, ['routes' => [...$this->routes, $route]]);
    }

    /**
     * Adds the language switcher of the routes with `usesRequestLanguage` (`LanguageSwitch`): a request of the path
     * with `language` and `returnTo` (query or POST) sets the language of the session and redirects (303) back to
     * `returnTo`, else to `defaultPath`. Links: `LanguageSwitch::createUri(switchPath: '/language/', languageCode:
     * 'en', returnUri: $httpRequest->getUri())`.
     *
     * @throws LogicException if the path is already used
     * @throws InvalidArgumentException if the default path is no local path
     */
    public function withLanguageSwitchRoute(string $path, string $defaultPath = '/'): App
    {
        if (!LoginRedirect::isLocalPath(uri: $defaultPath)) {
            throw new InvalidArgumentException(message: 'The default path must be a local path starting with "/"');
        }
        $core = $this->core;

        return $this->withRoute(
            route: new Route(
                path: $path,
                viewDirectory: $core->viewDirectory,
                // Also before a login (the language of the login page)
                requiresLogin: false,
                viewCallback: static function () use ($core, $defaultPath): never {
                    $session = $core->session ?? throw new LogicException(
                        message: 'The language switcher needs a session: remove withoutSession().',
                    );
                    $returnPath = new LanguageSwitch(
                        httpRequest: $core->httpRequest,
                        session: $session,
                        availableLanguages: $core->availableLanguages,
                    )->apply(defaultPath: $defaultPath);
                    $session->close();
                    HttpResponse::redirectAndExit(
                        relativeOrAbsoluteUri: $returnPath,
                        httpRequest: $core->httpRequest,
                        responseSender: $core->responseSender,
                    );
                },
                defaultContentType: ContentType::createHtml(),
                acceptedExtension: '',
                // It writes the session on GET: guarded like the other routes
                requiresStrictContext: $this->requiresStrictContextByDefault,
            ),
        );
    }

    /**
     * Decides first about the language of the routes with `usesRequestLanguage`, e.g. the profile language of the
     * logged-in user. Without it (or if it returns `null`): the language chosen in the session
     * (`SessionPreferredLanguage`), then the browser language, then the first language (`RequestLanguageResolver`).
     */
    public function withRequestLanguageProvider(RequestLanguageProvider $requestLanguageProvider): App
    {
        return clone($this, ['requestLanguageProvider' => $requestLanguageProvider]);
    }

    /**
     * Decides which hosts are served instead of `allowedDomains`, e.g. hosts of tenants from a database (see
     * `HostPolicy`).
     */
    public function withHostPolicy(HostPolicy $hostPolicy): App
    {
        return clone($this, ['hostPolicy' => $hostPolicy]);
    }

    /**
     * Guards the routes added after this call (`requiresStrictContext`), e.g. in a backend-only project; a route that
     * a link from another site must reach directly (login, hand-over of a shared login) sets
     * `requiresStrictContext: false`. Needs `SameSiteModeEnum::LAX_WITH_STRICT_COMPANION` (see
     * `docs/session-and-login.md`).
     *
     * @throws LogicException if routes were added already: call it before them
     */
    public function withStrictContextByDefault(): App
    {
        if ($this->routes !== []) {
            throw new LogicException(
                message: 'withStrictContextByDefault() applies to the routes added after it: call it before them.',
            );
        }

        return clone($this, ['requiresStrictContextByDefault' => true]);
    }

    /**
     * @param ?CspPolicySettings $cspPolicySettings `null`: no `Content-Security-Policy` header
     */
    public function withCsp(?CspPolicySettings $cspPolicySettings): App
    {
        return clone($this, ['cspPolicySettings' => $cspPolicySettings]);
    }

    /**
     * The security headers of the pages next to the CSP (default: COOP `same-origin`, a restrictive Permissions-Policy,
     * HSTS without `includeSubDomains`).
     */
    public function withSecurityHeaders(SecurityHeaderSettings $securityHeaderSettings): App
    {
        return clone($this, ['securityHeaderSettings' => $securityHeaderSettings]);
    }

    /** No PHP session (and therefore no CSRF tokens and no login) */
    public function withoutSession(): App
    {
        return clone($this, ['hasSession' => false, 'sessionHandler' => null]);
    }

    /** Another session handler than the default `FileSessionHandler` (e.g. sessions in the database) */
    public function withSessionHandler(AbstractSessionHandler $sessionHandler): App
    {
        return clone($this, ['hasSession' => true, 'sessionHandler' => $sessionHandler]);
    }

    /**
     * The default `FileSessionHandler` with own session settings, e.g. a longer lifetime:
     * `withFileSessions(sessionSettings: new SessionSettings(maxLifeTime: 43200))`. See
     * `Core::createFileSessionHandler()`.
     *
     * @param ?Clock $clock `null`: the clock of the App
     */
    public function withFileSessions(SessionSettings $sessionSettings, ?Clock $clock = null): App
    {
        return $this->withSessionHandler(
            sessionHandler: $this->core->createFileSessionHandler(
                sessionSettings: $sessionSettings,
                clock: $clock ?? $this->clock,
            ),
        );
    }

    /** Another logger than the default `FileLogger` */
    public function withLogger(Logger $logger): App
    {
        return clone($this, ['logger' => $logger]);
    }

    /**
     * The default `FileLogger` with a mailer for the new issues (e.g. `SmtpMailer`, see `docs/setup.md`) or a clock.
     * See `Core::createFileLogger()`.
     *
     * @param ?Clock $clock `null`: the clock of the App
     *
     * @throws InvalidArgumentException for a mailer without a valid sender address
     */
    public function withFileLogger(
        ?AbstractMailer $mailer = null,
        string $mailSenderAddress = '',
        ?Clock $clock = null,
    ): App {
        return $this->withLogger(
            logger: $this->core->createFileLogger(
                mailer: $mailer,
                mailSenderAddress: $mailSenderAddress,
                clock: $clock ?? $this->clock,
            ),
        );
    }

    /**
     * The logger of `withLogger()` or `withFileLogger()`, for the project's own classes (e.g. a `LoginRateLimit`),
     * so they log into the same tickets. Without one, the default `FileLogger` with the clock of the App, created on
     * the first call and the same for all copies of this App.
     */
    #[Override]
    public function getLogger(): Logger
    {
        return $this->logger ?? ($this->services->defaultLogger ??= $this->core->createFileLogger(clock: $this->clock));
    }

    /**
     * The services of the project for its views (an own class, e.g. `ProjectContext` with the mailer, the settings,
     * …); views read it with `BaseView::projectContext()`, narrowed once in the base view of the project:
     *
     * ```php
     * #[Override]
     * protected function projectContext(): ProjectContext
     * {
     *     $projectContext = parent::projectContext();
     *     if (!$projectContext instanceof ProjectContext) {
     *         throw new LogicException(message: 'Set App::withProjectContext(projectContext: new ProjectContext(…)).');
     *     }
     *
     *     return $projectContext;
     * }
     * ```
     *
     * Views need no constructor argument and the view factories no `create` closure for it.
     */
    public function withProjectContext(object $projectContext): App
    {
        return clone($this, ['projectContext' => $projectContext]);
    }

    /**
     * An `SmtpMailer` with the keys `mailer.hostname`, `mailer.username`, `mailer.password`, `mailer.encryption`
     * (`starttls`, `implicit_tls` or `none`, see `SmtpEncryptionEnum`) and `mailer.port` (int) of `.env.php`. Created
     * on the first call and the same for all copies of this App, so the project, `withFileLogger()` and libraries (e.g.
     * `ActraBackend::fromApp()` with its log of sent emails) share one mailer.
     *
     * @param ?Clock $clock `null`: the clock of the App; another clock creates a new mailer that is not shared
     *
     * @throws UnexpectedValueException if a key is missing, has the wrong type or an unknown encryption
     * @throws InvalidArgumentException for `none` with a user name and a server on another host
     */
    #[Override]
    public function getSmtpMailer(?Clock $clock = null): SmtpMailer
    {
        if ($clock === null || $clock === $this->clock) {
            return $this->services->smtpMailer ??= $this->createSmtpMailer(clock: $this->clock);
        }

        return $this->createSmtpMailer(clock: $clock);
    }

    private function createSmtpMailer(Clock $clock): SmtpMailer
    {
        return AppServices::createSmtpMailer(
            environmentSettings: $this->core->environmentSettings,
            serverAddress: $this->core->httpRequest->getServerAddress(),
            serverNameCache: $this->core->fileCache,
            clock: $clock,
        );
    }

    /**
     * The rate limiter of the project: files in `<cacheDirectory>rateLimit/` (not served; deployments must keep it),
     * keys signed with `rateLimit.secret` of `.env.php` (at least 32 bytes). For the
     * login of a backend (`LoginRateLimit`), public forms (`FormRateLimit`) and own limits (see
     * `docs/rate-limiting.md`). One limiter serves all of them: their keys have different prefixes. Created on the first
     * call and the same for all copies of this App.
     *
     * @param ?Clock $clock `null`: the clock of the App; another clock creates a new limiter that is not shared (it
     *     still counts in the same files)
     *
     * @throws UnexpectedValueException if `rateLimit.secret` is missing or no string
     * @throws InvalidArgumentException if the secret is shorter than 32 bytes
     */
    #[Override]
    public function getRateLimiter(?Clock $clock = null): RateLimiter
    {
        if ($clock === null || $clock === $this->clock) {
            return $this->services->rateLimiter ??= $this->createRateLimiter(clock: $this->clock);
        }

        return $this->createRateLimiter(clock: $clock);
    }

    private function createRateLimiter(Clock $clock): RateLimiter
    {
        return AppServices::createRateLimiter(
            environmentSettings: $this->core->environmentSettings,
            cacheDirectory: $this->core->cacheDirectory,
            clock: $clock,
        );
    }

    /**
     * The repositories of `withRepositories()`, for the project's own setup that needs the same connections (e.g. the
     * `connectDb` of a backend), so a database is opened once per request.
     *
     * @throws LogicException if `withRepositories()` was not called
     */
    #[Override]
    public function getRepositories(): Repositories
    {
        return $this->repositories ?? throw new LogicException(
            message: 'No repositories are set: call withRepositories() first.',
        );
    }

    /** @see Core::prepareHttpResponse() */
    public function withExceptionHandler(ExceptionHandler $exceptionHandler): App
    {
        return clone($this, ['exceptionHandler' => $exceptionHandler]);
    }

    /**
     * @param LoginTarget $loginTarget The login page (`LoginTarget::local()`, `remote()` or `shared()`): a view with
     *     required access rights redirects a request without user there
     */
    public function withLoginTarget(LoginTarget $loginTarget): App
    {
        return clone($this, ['loginTarget' => $loginTarget]);
    }

    /**
     * @param list<TemplateTag> $templateTags The own tags of the project
     */
    public function withTemplateTags(array $templateTags): App
    {
        return clone($this, ['templateTags' => $templateTags]);
    }

    /**
     * @param Closure(ViewContext): NavigationItemCollection $navigationProvider
     */
    public function withNavigation(Closure $navigationProvider): App
    {
        return clone($this, ['navigationProvider' => $navigationProvider]);
    }

    /**
     * The databases of the project from `.env.php` (`db.<name>.hostName`, …, see `Repositories`), opened on the first
     * use; views read them with `BaseView::repositories()`.
     *
     * ```php
     * ->withRepositories()                                   // $this->repositories()->db(name: 'main')
     * ->withRepositories(class: ProjectRepositories::class)  // a project class that extends Repositories
     * ```
     *
     * @param class-string<Repositories> $class `Repositories` or a project class that extends it
     */
    public function withRepositories(string $class = Repositories::class): App
    {
        return clone($this, [
            'repositories' => new $class(environmentSettings: $this->core->environmentSettings, clock: $this->clock),
        ]);
    }

    /**
     * Adds the languages to `Core` and prepares the response with `Core::prepareHttpResponse()`. Without any route,
     * `app/view/frontend/` is served at "/", also its pages without view (`withHtmlRoute(path: '/', viewGroup:
     * 'frontend', requiresLogin: false, requiresView: false)`).
     *
     * @throws LogicException if called twice (also on another copy of this `App`)
     * @throws InvalidArgumentException for an invalid template tag name
     */
    public function prepare(): HttpResponse
    {
        $app = $this->routes === []
            ? $this->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false, requiresView: false)
            : $this;
        foreach ($app->languages as $language) {
            if (!$app->core->availableLanguages->hasLanguage(languageCode: $language->code)) {
                $app->core->availableLanguages->add(language: $language);
            }
        }

        return $app->core->prepareHttpResponse(
            // The logger the project got from getLogger(), so all entries go into the same tickets
            logger: $app->getLogger(),
            routeCollection: new RouteCollection(routes: $app->routes, loginTarget: $app->loginTarget),
            individualExceptionHandler: $app->exceptionHandler,
            cspPolicySettings: $app->cspPolicySettings,
            individualSessionHandler: $app->hasSession ? $app->sessionHandler : false,
            templateTags: $app->templateTags,
            navigationProvider: $app->navigationProvider,
            requestLanguageProvider: $app->requestLanguageProvider,
            hostPolicy: $app->hostPolicy,
            repositories: $app->repositories,
            projectContext: $app->projectContext,
            securityHeaderSettings: $app->securityHeaderSettings,
        );
    }

    /**
     * Prepares and sends the response, the last statement of the front controller.
     */
    public function run(): never
    {
        $this->prepare()->sendAndExit();
    }

    private function findLanguage(string $code): ?Language
    {
        return array_find(
            array: $this->languages,
            callback: static fn(Language $language): bool => $language->code === $code,
        );
    }

    /**
     * @throws LogicException if the language is not added
     */
    private function resolveLanguage(?string $languageCode): ?Language
    {
        if ($languageCode === null) {
            return array_first(array: $this->languages);
        }

        return $this->getLanguage(code: $languageCode);
    }

    /**
     * @throws LogicException if the language is not added or given with `usesRequestLanguage`
     */
    private function resolveRouteLanguage(?string $languageCode, bool $usesRequestLanguage): ?Language
    {
        if (!$usesRequestLanguage) {
            return $this->resolveLanguage(languageCode: $languageCode);
        }
        if ($languageCode !== null) {
            throw new LogicException(
                message: 'A route with usesRequestLanguage has no fixed language: remove languageCode: \''
                    . $languageCode . '\'.',
            );
        }

        return null;
    }

    private function findDefaultRequestLanguageRoute(): ?Route
    {
        return array_find(
            array: $this->routes,
            callback: static fn(Route $route): bool => $route->isDefaultForLanguage && $route->usesRequestLanguage,
        );
    }

    private function findDefaultRoute(Language $language): ?Route
    {
        return array_find(
            array: $this->routes,
            callback: static fn(Route $route): bool => $route->isDefaultForLanguage && $route->language === $language,
        );
    }
}
