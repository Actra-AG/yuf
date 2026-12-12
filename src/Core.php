<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf;

use actra\yuf\auth\AuthSession;
use actra\yuf\auth\UnauthorizedAccessRightException;
use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\common\AcceptingMailDomainResolver;
use actra\yuf\common\Directory;
use actra\yuf\common\FileCache;
use actra\yuf\common\MailDomainResolver;
use actra\yuf\common\SystemMailDomainResolver;
use actra\yuf\core\ContentHandler;
use actra\yuf\core\ContentResponseFactory;
use actra\yuf\core\CoreSettings;
use actra\yuf\core\DirectoryPathResolver;
use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\ErrorHandler;
use actra\yuf\core\FileLogger;
use actra\yuf\core\HostPatterns;
use actra\yuf\core\HostPolicy;
use actra\yuf\core\HttpRequest;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\HttpStatusCodeEnum;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\LocaleHandler;
use actra\yuf\core\Logger;
use actra\yuf\core\NativeResponseSender;
use actra\yuf\core\ProtocolEnum;
use actra\yuf\core\RequestHandler;
use actra\yuf\core\RequestLanguageProvider;
use actra\yuf\core\RequestMethodEnum;
use actra\yuf\core\ResponseSender;
use actra\yuf\core\Route;
use actra\yuf\core\RouteCollection;
use actra\yuf\core\UnsupportedRequestMethodException;
use actra\yuf\core\ViewContext;
use actra\yuf\db\Repositories;
use actra\yuf\exception\ExceptionHandler;
use actra\yuf\exception\ExceptionHandlerContext;
use actra\yuf\form\FormContext;
use actra\yuf\layout\NavigationItemCollection;
use actra\yuf\mailer\AbstractMailer;
use actra\yuf\security\CrossSiteRequestRefusedException;
use actra\yuf\security\CspModeEnum;
use actra\yuf\security\CspNonce;
use actra\yuf\security\CspPolicySettings;
use actra\yuf\security\SecurityHeaderSettings;
use actra\yuf\security\SessionCsrfTokenSource;
use actra\yuf\session\AbstractSessionHandler;
use actra\yuf\session\FileSessionHandler;
use actra\yuf\session\NativeSessionStorage;
use actra\yuf\session\SameSiteModeEnum;
use actra\yuf\session\Session;
use actra\yuf\session\SessionSettings;
use actra\yuf\session\StrictContextRequiredException;
use actra\yuf\template\cache\DirectoryTemplateCache;
use actra\yuf\template\tag\TemplateTag;
use actra\yuf\template\tag\TemplateTagCollection;
use actra\yuf\template\TemplateEngine;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * The application of a request: its settings, the request and the response that is prepared from them.
 *
 * Production code creates it with `Core::fromEnvironment()`, which does everything that is global and happens once per
 * process: it registers the error handler, reads the environment file, sets `error_reporting()`
 * and the time zone, creates the directories and the request from the PHP globals. The constructor takes explicit
 * settings and a request and touches no globals, so tests build `Core` directly. `fromEnvironment()` is not unit
 * tested for the same reason (global state that can only be set once per process); the guard `$isInitialized` is the
 * only static state.
 */
final class Core
{
    public const string APP_CLASS_PREFIX = 'app';
    private static bool $isInitialized = false;
    private ?HttpResponse $httpResponse = null;
    private readonly string $logEmailRecipient;

    public readonly int $copyrightYear;
    public readonly string $documentRoot;
    /** The typed settings of Core and, through its getters, the own keys of the project in `.env.php`. */
    public readonly EnvironmentSettings $environmentSettings;
    /** The request of this process: create other requests only in tests. */
    public readonly HttpRequest $httpRequest;
    /**
     * The session handler of the request (`null` with `individualSessionHandler: false`); set by
     * `prepareHttpResponse()`.
     */
    public private(set) ?AbstractSessionHandler $sessionHandler = null;
    /** The session of the request (`null` without sessions); set by `prepareHttpResponse()`. */
    public private(set) ?Session $session = null;
    /**
     * The request and the CSRF token source (none without sessions, and before `prepareHttpResponse()`) for the forms
     * of the request.
     */
    public private(set) FormContext $formContext;
    public readonly string $frameworkDirectory;
    public readonly string $baseDirectory;
    public readonly string $appDirectory;
    public readonly string $cacheDirectory;
    /** Values that survive the request (e.g. an access token), in `<cache directory>values/` */
    public readonly FileCache $fileCache;
    public readonly string $errorDocsDirectory;
    public readonly string $logDirectory;
    public readonly string $settingsDirectory;
    public readonly string $snippetsDirectory;
    public readonly string $viewDirectory;
    /** The hosts of `allowedDomains`: check a host with `isAllowed()` */
    public readonly HostPatterns $allowedDomains;
    public readonly LanguageCollection $availableLanguages;
    public readonly bool $debug;
    public private(set) ?CspPolicySettings $cspPolicySettings = null;
    public readonly string $robots;
    /** @var list<TemplateTag> */
    private array $templateTags = [];
    private readonly MailDomainResolver $mailDomainResolver;

    /**
     * Touches no globals and no files: the settings and the request are given, so this is the constructor for tests.
     * Production code uses `fromEnvironment()`.
     *
     * @param ResponseSender $responseSender Sends the responses of the exception handler, the route "/" and the views
     */
    public function __construct(
        CoreSettings $settings,
        HttpRequest $httpRequest,
        public readonly ResponseSender $responseSender = new NativeResponseSender(),
    ) {
        $environment = $settings->environmentSettings;
        $this->environmentSettings = $environment;
        $this->copyrightYear = $settings->copyrightYear;
        $this->documentRoot = $settings->documentRoot;
        $this->frameworkDirectory = $settings->frameworkDirectory;
        $this->baseDirectory = $settings->baseDirectory;
        $this->appDirectory = $settings->appDirectory;
        $this->cacheDirectory = $settings->cacheDirectory;
        $this->fileCache = new FileCache(directory: $settings->cacheDirectory . 'values', clock: new SystemClock());
        $this->errorDocsDirectory = $settings->errorDocsDirectory;
        $this->logDirectory = $settings->logDirectory;
        $this->settingsDirectory = $settings->settingsDirectory;
        $this->snippetsDirectory = $settings->snippetsDirectory;
        $this->viewDirectory = $settings->viewDirectory;
        $this->httpRequest = $httpRequest;
        // Debug: all mail goes to a local mail catcher, test domains have no mail server
        $this->mailDomainResolver = $environment->debug
            ? new AcceptingMailDomainResolver()
            : new SystemMailDomainResolver();
        $this->formContext = new FormContext(
            httpRequest: $httpRequest,
            csrfTokenSource: null,
            mailDomainResolver: $this->mailDomainResolver,
        );
        $this->allowedDomains = $environment->allowedDomains;
        $this->availableLanguages = new LanguageCollection();
        $this->debug = $environment->debug;
        $this->robots = $environment->robots;
        $this->logEmailRecipient = $environment->logEmailRecipient;
    }

    /**
     * Creates the application of the request of this process: resolves and creates the directories, reads the
     * environment file, sets `error_reporting()` and the time zone, registers the error handler and creates the
     * request from the PHP globals. A request with an unsupported method is answered with a 405 response and ends the
     * script. Call it once in the front controller, after `require 'vendor/autoload.php'` (Composer loads the
     * classes); it is not unit tested (global, once per process).
     *
     * The directory arguments may contain the placeholders `{DOCUMENT_ROOT}`, `{BASE_DIRECTORY}` and
     * `{APP_DIRECTORY}`.
     *
     * @throws LogicException if called twice
     * @throws UnexpectedValueException if the environment file is invalid or `DOCUMENT_ROOT` is not set
     * @throws RuntimeException if a directory cannot be created
     */
    public static function fromEnvironment(
        string $envFilePath,
        int $copyrightYear,
        string $baseDirectory = '{DOCUMENT_ROOT}../',
        string $appDirectory = '{BASE_DIRECTORY}/app/',
        string $cacheDirectory = '{APP_DIRECTORY}cache/',
        string $errorDocsDirectory = '{APP_DIRECTORY}error_docs/',
        string $logsDirectory = '{APP_DIRECTORY}logs/',
        string $settingsDirectory = '{APP_DIRECTORY}settings/',
        string $snippetsDirectory = '{APP_DIRECTORY}snippets/',
        string $viewDirectory = '{APP_DIRECTORY}view/',
    ): Core {
        if (Core::$isInitialized) {
            throw new LogicException(message: 'Core is already initialized');
        }
        Core::$isInitialized = true;
        $documentRoot = Core::readDocumentRoot();
        $resolvedBaseDirectory = Core::createIfNotExists(
            path: $baseDirectory,
            documentRoot: $documentRoot,
            baseDirectory: '',
            appDirectory: '',
        );
        $resolvedAppDirectory = Core::createIfNotExists(
            path: $appDirectory,
            documentRoot: $documentRoot,
            baseDirectory: $resolvedBaseDirectory,
            appDirectory: '',
        );
        $resolve = static fn(string $path): string => Core::createIfNotExists(
            path: $path,
            documentRoot: $documentRoot,
            baseDirectory: $resolvedBaseDirectory,
            appDirectory: $resolvedAppDirectory,
        );
        $resolvedCacheDirectory = $resolve(path: $cacheDirectory);
        $environment = EnvironmentSettings::fromArray(values: Core::loadEnvironmentFile(path: $envFilePath));
        error_reporting(error_level: $environment->errorReporting);
        date_default_timezone_set(timezoneId: $environment->timeZone);
        $settings = new CoreSettings(
            environmentSettings: $environment,
            copyrightYear: $copyrightYear,
            documentRoot: $documentRoot,
            frameworkDirectory: __DIR__ . DIRECTORY_SEPARATOR,
            baseDirectory: $resolvedBaseDirectory,
            appDirectory: $resolvedAppDirectory,
            cacheDirectory: $resolvedCacheDirectory,
            errorDocsDirectory: $resolve(path: $errorDocsDirectory),
            logDirectory: $resolve(path: $logsDirectory),
            settingsDirectory: $resolve(path: $settingsDirectory),
            snippetsDirectory: $resolve(path: $snippetsDirectory),
            viewDirectory: $resolve(path: $viewDirectory),
        );
        new ErrorHandler()->register();
        try {
            $httpRequest = HttpRequest::fromGlobals();
        } catch (UnsupportedRequestMethodException) {
            HttpResponse::createStatusResponse(httpStatusCode: HttpStatusCodeEnum::HTTP_METHOD_NOT_ALLOWED)
                ->sendAndExit();
        }

        return new Core(settings: $settings, httpRequest: $httpRequest);
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws UnexpectedValueException if the file does not exist or does not return an array (or was included
     *     before)
     */
    private static function loadEnvironmentFile(string $path): array
    {
        if (!is_file(filename: $path)) {
            throw new UnexpectedValueException(
                message: 'The environment file ' . $path . ' does not exist: create it from .env.example.php of'
                    . ' actra/yuf (see docs/setup.md, "Environment settings").',
            );
        }
        $values = require_once $path;
        if (!is_array(value: $values)) {
            throw new UnexpectedValueException(
                message: 'The environment file ' . $path . ' must return an array of settings, and must not be'
                    . ' included before Core.',
            );
        }

        return $values;
    }

    private static function readDocumentRoot(): string
    {
        if (!array_key_exists(key: 'DOCUMENT_ROOT', array: $_SERVER) || !is_string(value: $_SERVER['DOCUMENT_ROOT'])) {
            throw new UnexpectedValueException(
                message: 'The server variable DOCUMENT_ROOT is not set: Core runs in a web request only.',
            );
        }

        return str_replace(
            search: DIRECTORY_SEPARATOR . DIRECTORY_SEPARATOR,
            replace: DIRECTORY_SEPARATOR,
            subject: $_SERVER['DOCUMENT_ROOT'] . DIRECTORY_SEPARATOR,
        );
    }

    /**
     * @throws RuntimeException if the directory cannot be created
     */
    private static function createIfNotExists(
        string $path,
        string $documentRoot,
        string $baseDirectory,
        string $appDirectory,
    ): string {
        $path = DirectoryPathResolver::resolve(
            path: $path,
            documentRoot: $documentRoot,
            baseDirectory: $baseDirectory,
            appDirectory: $appDirectory,
        );
        if (!is_dir(filename: $path) && !Directory::create(path: $path, permissions: 0o750, recursive: true)) {
            throw new RuntimeException(message: 'Cannot create the directory ' . $path);
        }

        return $path;
    }

    /**
     * Prepares the response of the request: a redirect to HTTPS for a request without SSL (303, nothing else is set
     * up for it; a host that the host policy does not allow gets a 404 without redirect), else the response of the
     * matching route. Registers the exception handler, so call it once, as the last statement of the front controller
     * before sending the response.
     *
     * The session is not started here, only when the route, the view or a form uses it. A session that was started is
     * written and closed after the view, before the response is built: later writes (destructors, shutdown functions)
     * throw a `LogicException`.
     *
     * @param list<TemplateTag> $templateTags The own tags of the project, known to views, snippets, tables and error
     *                                        pages; a name of a built-in or another own tag throws
     * @param ?Closure(ViewContext): NavigationItemCollection $navigationProvider Builds the navigation of each request
     *                                        from its `ViewContext` (route, language, login); views read it with
     *                                        `ViewContext::getNavigation()`. `null`: no navigation of the framework
     * @param ?RequestLanguageProvider $requestLanguageProvider Decides first about the language of the routes with
     *                                        `usesRequestLanguage` (e.g. the profile language of the logged-in user,
     *                                        see `RequestLanguageResolver`); `null`: the session, the browser and the
     *                                        first language decide
     * @param ?HostPolicy $hostPolicy Decides which hosts are served, e.g. one that looks up the domains of tenants
     *                                        (see `HostPolicy`); `null`: `allowedDomains`. The check cannot be
     *                                        switched off
     * @param ?Repositories $repositories The databases of the project; views read them with
     *                                        `BaseView::repositories()`. `null`: none
     * @param ?object $projectContext The services of the project for its views; views read it with
     *                                        `BaseView::projectContext()`. `null`: none
     *
     * @throws InvalidArgumentException for an invalid template tag name
     * @throws LogicException if called twice, without a route, for a route without default content type or for a
     *     guarded route with a session in `SameSiteModeEnum::LAX` mode
     */
    public function prepareHttpResponse(
        ?Logger $logger = null,
        RouteCollection $routeCollection = new RouteCollection(),
        ?ExceptionHandler $individualExceptionHandler = null,
        ?CspPolicySettings $cspPolicySettings = new CspPolicySettings(),
        false|AbstractSessionHandler|null $individualSessionHandler = null,
        array $templateTags = [],
        ?Closure $navigationProvider = null,
        ?RequestLanguageProvider $requestLanguageProvider = null,
        ?HostPolicy $hostPolicy = null,
        ?Repositories $repositories = null,
        ?object $projectContext = null,
        SecurityHeaderSettings $securityHeaderSettings = new SecurityHeaderSettings(),
    ): HttpResponse {
        if ($this->httpResponse !== null) {
            throw new LogicException(message: 'The HttpResponse is already prepared');
        }
        $hostPolicy ??= $this->allowedDomains;
        if (!$this->httpRequest->isSsl()) {
            // The Host header is only used for the redirect after it was checked: an unknown host gets a 404
            if (!$hostPolicy->isAllowed(host: $this->httpRequest->getHost())) {
                $this->httpResponse = HttpResponse::createStatusResponse(
                    httpStatusCode: HttpStatusCodeEnum::HTTP_NOT_FOUND,
                );

                return $this->httpResponse;
            }
            // Nothing else is needed for the redirect: no session, no exception handler
            $this->httpResponse = HttpResponse::createRedirectResponse(
                relativeOrAbsoluteUri: $this->httpRequest->getUrl(protocol: ProtocolEnum::HTTPS),
                httpRequest: $this->httpRequest,
            );

            return $this->httpResponse;
        }
        $logger ??= $this->createFileLogger();
        // The environment decides how the policy applies (e.g. only reported while developing)
        $this->cspPolicySettings = match ($this->environmentSettings->cspMode) {
            CspModeEnum::ENFORCE => $cspPolicySettings,
            CspModeEnum::REPORT_ONLY => $cspPolicySettings?->withReportOnly(),
            CspModeEnum::OFF => null,
        };
        // Checked before the exception handler exists: it needs the tags for the error pages, too
        $this->templateTags = $templateTags;
        $this->createTemplateTags(
            localeHandler: new LocaleHandler(language: null, availableLanguages: new LanguageCollection()),
        );
        $cspNonce = CspNonce::create();
        $exceptionHandler = ExceptionHandler::register(
            individualExceptionHandler: $individualExceptionHandler,
            context: new ExceptionHandlerContext(
                logger: $logger,
                cspNonce: $cspNonce,
                cspPolicySettings: $this->cspPolicySettings,
                isDebug: $this->debug,
                httpRequest: $this->httpRequest,
                errorDocsDirectory: $this->errorDocsDirectory,
                copyright: $this->renderCopyrightYear(),
                availableLanguages: $this->availableLanguages,
                createTemplateEngine: $this->createTemplateEngine(...),
                responseSender: $this->responseSender,
                securityHeaderSettings: $securityHeaderSettings,
            ),
        );
        if ($individualSessionHandler === null) {
            $individualSessionHandler = $this->createFileSessionHandler();
        }
        $this->sessionHandler = $individualSessionHandler === false ? null : $individualSessionHandler;
        $this->session = $this->sessionHandler === null
            ? null
            : new Session(storage: new NativeSessionStorage(sessionHandler: $this->sessionHandler));
        $csrfTokenSource = $this->session === null ? null : new SessionCsrfTokenSource(session: $this->session);
        $this->formContext = new FormContext(
            httpRequest: $this->httpRequest,
            csrfTokenSource: $csrfTokenSource,
            mailDomainResolver: $this->mailDomainResolver,
        );
        $exceptionHandler->setSession(session: $this->session, csrfTokenSource: $csrfTokenSource);
        if (!$routeCollection->hasRoutes()) {
            throw new LogicException(message: 'There must be at least one route');
        }
        $this->assertGuardedRoutesCanBeChecked(routeCollection: $routeCollection);
        $requestHandler = new RequestHandler(
            httpRequest: $this->httpRequest,
            routeCollection: $routeCollection,
            availableLanguages: $this->availableLanguages,
            hostPolicy: $hostPolicy,
            session: $this->session,
            responseSender: $this->responseSender,
            requestLanguageProvider: $requestLanguageProvider,
        );
        $exceptionHandler->setRequestHandler(requestHandler: $requestHandler);
        try {
            $resolvedRoute = $requestHandler->resolveRoute();
        } catch (Throwable $throwable) {
            // E.g. an unknown path: its error page must not start a session either (see assertNoCrossSiteChange())
            if ($this->isCrossSiteChange()) {
                $this->refuseSession(reason: 'A request from another site that changes data failed before its route.');
            }
            throw $throwable;
        }
        $localeHandler = new LocaleHandler(
            language: $resolvedRoute->language,
            availableLanguages: $this->availableLanguages,
        );
        $localeHandler->applySystemLocale();
        $templateEngine = $this->createTemplateEngine(localeHandler: $localeHandler);
        $defaultContentType = $resolvedRoute->route->defaultContentType;
        if ($defaultContentType === null) {
            throw new LogicException(
                message: 'The route "' . $resolvedRoute->route->path . '" has no default content type.',
            );
        }
        $contentHandler = new ContentHandler(contentType: $defaultContentType, cspNonce: $cspNonce);
        $exceptionHandler->setContentHandler(contentHandler: $contentHandler);
        if (!$resolvedRoute->route->acceptsCrossSitePost) {
            $this->assertNoCrossSiteChange(route: $resolvedRoute->route);
        }
        if ($resolvedRoute->route->requiresStrictContextFor(fileTitle: $resolvedRoute->fileTitle)) {
            $this->assertStrictContext(route: $resolvedRoute->route);
        }
        if (
            $resolvedRoute->route->requiresLoginFor(fileTitle: $resolvedRoute->fileTitle)
            && $requestHandler->loginTarget?->isLoginRequest(httpRequest: $this->httpRequest) !== true
        ) {
            $this->assertLoggedIn(route: $resolvedRoute->route);
        }
        $contentHandler->processRequest(
            resolvedRoute: $resolvedRoute,
            localeHandler: $localeHandler,
            templateEngine: $templateEngine,
            httpRequest: $this->httpRequest,
            session: $this->session,
            sessionHandler: $this->sessionHandler,
            formContext: $this->formContext,
            documentRoot: $this->documentRoot,
            copyright: $this->renderCopyrightYear(),
            robots: $this->robots,
            responseSender: $this->responseSender,
            navigationProvider: $navigationProvider,
            repositories: $repositories,
            projectContext: $projectContext,
            securityHeaderSettings: $securityHeaderSettings,
        );
        // Release the lock of the session before the response is built and sent: parallel requests of the user go on
        if ($this->sessionHandler !== null && $this->sessionHandler->isStarted()) {
            if (!$this->sessionHandler->isClosed()) {
                // Only a session the view started anyway: the language alone does not start one (no lock per page)
                $requestHandler->rememberPreferredLanguage(resolvedRoute: $resolvedRoute);
            }
            $this->sessionHandler->writeClose();
        }
        $this->httpResponse = new ContentResponseFactory(
            httpRequest: $this->httpRequest,
            cspPolicySettings: $this->cspPolicySettings,
            language: $resolvedRoute->language,
            isPersonal: $this->sessionHandler?->isStarted() ?? false,
            securityHeaderSettings: $securityHeaderSettings,
        )->create(contentHandler: $contentHandler);

        return $this->httpResponse;
    }

    /**
     * The guard of a route with `requiresStrictContext`, before its view runs: a read-only request whose session has not
     * its `Strict` cookie came from another site. A request without session has nothing to protect (the view runs and
     * e.g. redirects to the login page), a request that changes data is checked by the session itself.
     *
     * @throws LogicException if the session cannot tell (`SameSiteModeEnum::LAX`: every request would be refused)
     * @throws StrictContextRequiredException for a request from another site
     */
    /**
     * A configuration error shows on every request, not only on a request of the guarded route.
     *
     * @throws LogicException for a guarded route with a session in `SameSiteModeEnum::LAX` mode
     */
    private function assertGuardedRoutesCanBeChecked(RouteCollection $routeCollection): void
    {
        if ($this->sessionHandler?->getSameSiteMode() !== SameSiteModeEnum::LAX) {
            return;
        }
        foreach ($routeCollection->routes as $route) {
            if ($route->requiresStrictContext) {
                throw new LogicException(
                    message: 'The route "' . $route->path . '" requires the Strict context, which a session with'
                    . ' SameSiteModeEnum::LAX cannot tell: use LAX_WITH_STRICT_COMPANION.',
                );
            }
        }
    }

    /**
     * A request from another site that changes data never reaches the view of a route without `acceptsCrossSitePost`.
     * It has no session cookie (browsers send none on a cross-site `POST`), so it must not start a session: its cookie
     * would replace the one of the browser. The session is refused for the rest of the request (also for the error
     * page).
     *
     * @throws CrossSiteRequestRefusedException
     * @throws LogicException if the session was started before (e.g. by the `RequestLanguageProvider`)
     */
    private function assertNoCrossSiteChange(Route $route): void
    {
        if (!$this->isCrossSiteChange()) {
            return;
        }
        $reason = 'The route "' . $route->path . '" does not accept requests from other sites that change data'
            . ' (acceptsCrossSitePost).';
        $this->refuseSession(reason: $reason);
        throw new CrossSiteRequestRefusedException(message: $reason);
    }

    /**
     * @throws LogicException if the session was started already: its new cookie is sent anyway
     */
    private function refuseSession(string $reason): void
    {
        $sessionHandler = $this->sessionHandler;
        if ($sessionHandler === null) {
            return;
        }
        if ($sessionHandler->isStarted()) {
            throw new LogicException(
                message: 'The session was started before the route was checked (e.g. by the RequestLanguageProvider):'
                . ' a request from another site must not start a session. ' . $reason,
            );
        }
        $sessionHandler->refuseAccess(reason: $reason);
    }

    /**
     * A request that changes data and comes from another site: `Sec-Fetch-Site: cross-site` (Fetch Metadata). Browsers
     * without it: an `Origin` header of another host (or `null`). Requests of servers (webhooks) send neither.
     */
    private function isCrossSiteChange(): bool
    {
        if ($this->isReadOnlyRequest()) {
            return false;
        }
        $httpRequest = $this->httpRequest;
        $fetchSite = $httpRequest->getHeader(name: 'Sec-Fetch-Site');
        if ($fetchSite !== null) {
            return $fetchSite === 'cross-site';
        }
        $origin = $httpRequest->getHeader(name: 'Origin');
        if ($origin === null) {
            return false;
        }
        // Host and port only: the scheme can differ behind a proxy that terminates TLS
        $originHost = parse_url(url: $origin, component: PHP_URL_HOST);
        if (!is_string(value: $originHost)) {
            return true;
        }
        $originPort = parse_url(url: $origin, component: PHP_URL_PORT);

        return strtolower(string: $originHost . (is_int(value: $originPort) ? ':' . $originPort : ''))
            !== strtolower(string: $httpRequest->getHost());
    }

    private function isReadOnlyRequest(): bool
    {
        return match ($this->httpRequest->getMethod()) {
            RequestMethodEnum::GET, RequestMethodEnum::HEAD, RequestMethodEnum::OPTIONS => true,
            RequestMethodEnum::POST,
            RequestMethodEnum::PUT,
            RequestMethodEnum::PATCH,
            RequestMethodEnum::DELETE => false,
        };
    }

    /**
     * A route with `requiresLogin`: without a logged-in user the view does not run. A visitor without session cookie
     * starts no session.
     *
     * @throws UnauthorizedAccessRightException answered with the login page (`LoginTarget`) or 401
     */
    private function assertLoggedIn(Route $route): void
    {
        $sessionHandler = $this->sessionHandler;
        $isLoggedIn = $this->session !== null
            && $sessionHandler !== null
            && $sessionHandler->isActive()
            && new AuthSession(session: $this->session)->isLoggedIn();
        if (!$isLoggedIn) {
            throw new UnauthorizedAccessRightException(
                message: 'The route "' . $route->path . '" requires a login.',
                isNotLoggedIn: true,
            );
        }
    }

    private function assertStrictContext(Route $route): void
    {
        $sessionHandler = $this->sessionHandler;
        if ($sessionHandler === null) {
            return;
        }
        if (!$this->isReadOnlyRequest() || !$sessionHandler->isActive() || $sessionHandler->isStrictContext()) {
            return;
        }
        throw new StrictContextRequiredException(
            message: 'The route "' . $route->path . '" was requested without the Strict cookie of the session (e.g. by'
            . ' a link from another site).',
        );
    }

    /**
     * The default logger of `prepareHttpResponse()`: tickets in the log directory, new issues mailed to
     * `logEmailRecipient`. Create it yourself to pass a mailer, or to use the same logger elsewhere (e.g. a rate
     * limit) and as `prepareHttpResponse(logger: …)`.
     *
     * @param ?AbstractMailer $mailer Sends the mails of new issues instead of `mail()` (see `FileLogger`)
     * @param string $mailSenderAddress Sender of the mails, required with a mailer
     *
     * @throws InvalidArgumentException for a mailer without a valid sender address
     */
    public function createFileLogger(
        ?AbstractMailer $mailer = null,
        string $mailSenderAddress = '',
        Clock $clock = new SystemClock(),
    ): FileLogger {
        return new FileLogger(
            logEmailRecipient: $this->logEmailRecipient,
            logDirectory: $this->logDirectory,
            httpRequest: $this->httpRequest,
            mailer: $mailer,
            clock: $clock,
            mailSenderAddress: $mailSenderAddress,
            responseSender: $this->responseSender,
        );
    }

    /**
     * The default session handler of `prepareHttpResponse()`: session files in `<cache directory>sessions`, unless the
     * settings name a `savePath`.
     */
    public function createFileSessionHandler(
        SessionSettings $sessionSettings = new SessionSettings(),
        Clock $clock = new SystemClock(),
    ): FileSessionHandler {
        return new FileSessionHandler(
            httpRequest: $this->httpRequest,
            sessionSettings: $sessionSettings,
            defaultSavePath: $this->cacheDirectory . 'sessions',
            clock: $clock,
        );
    }

    /**
     * Creates the template engine of a request: the compiled templates are cached in the cache directory, `snippet`
     * tags read from the snippets directory and `lang` tags from the given locale handler. Create one per request;
     * the exception handler creates its own for the error pages. The own tags given to `prepareHttpResponse()` are
     * included.
     */
    public function createTemplateEngine(LocaleHandler $localeHandler): TemplateEngine
    {
        return new TemplateEngine(
            cache: new DirectoryTemplateCache(
                cacheDirectory: $this->cacheDirectory,
                templateBaseDirectory: $this->baseDirectory,
                checkTemplateChanges: $this->environmentSettings->checkTemplateChanges,
            ),
            tags: $this->createTemplateTags(localeHandler: $localeHandler),
        );
    }

    private function createTemplateTags(LocaleHandler $localeHandler): TemplateTagCollection
    {
        return TemplateTagCollection::createDefault(
            localeHandler: $localeHandler,
            templateBaseDirectory: $this->baseDirectory,
            snippetsDirectory: $this->snippetsDirectory,
            clock: new SystemClock(),
            ownTags: $this->templateTags,
        );
    }

    public function renderCopyrightYear(): string
    {
        $copyrightYear = $this->copyrightYear;
        if ($copyrightYear < (int) date(format: 'Y')) {
            return $copyrightYear . '-' . date(format: 'Y');
        }
        return (string) $copyrightYear;
    }
}
