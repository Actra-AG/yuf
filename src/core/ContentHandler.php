<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\auth\AuthSession;
use actra\yuf\db\Repositories;
use actra\yuf\exception\NotFoundException;
use actra\yuf\form\FormContext;
use actra\yuf\html\HtmlDocument;
use actra\yuf\html\HtmlDocumentSettings;
use actra\yuf\layout\NavigationItemCollection;
use actra\yuf\security\CspNonce;
use actra\yuf\security\SecurityHeaderSettings;
use actra\yuf\session\AbstractSessionHandler;
use actra\yuf\session\Session;
use actra\yuf\template\TemplateEngine;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class ContentHandler
{
    /** RFC 9110, section 5.6.2 */
    private const string HEADER_NAME_PATTERN = "/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D";
    /** Control characters except the horizontal tab (header injection) */
    private const string HEADER_VALUE_FORBIDDEN_PATTERN = '/[\x00-\x08\x0A-\x1F\x7F]/';
    /**
     * Set by yuf itself (content, caching, security, session, redirects), in lower case: use the existing methods
     */
    private const array RESERVED_HEADERS = [
        'cache-control',
        'content-disposition',
        'content-language',
        'content-length',
        'content-security-policy',
        'content-type',
        'etag',
        'location',
        'referrer-policy',
        'set-cookie',
        'strict-transport-security',
        'transfer-encoding',
        'x-content-type-options',
    ];

    public HttpStatusCodeEnum $httpStatusCode = HttpStatusCodeEnum::HTTP_OK;
    public private(set) bool $suppressCspHeader = false;
    /** The version of a page without personal data (`BaseView::respondNotModifiedIfUnchanged()`), else `null` */
    public private(set) ?string $eTag = null;
    private string $content = '';
    private ContentType $contentType;
    private ?HtmlDocument $htmlDocument = null;
    private bool $isProcessed = false;
    /** @var array<string, array{name: string, value: string}> by lower case name */
    private array $headers = [];
    // Set by processRequest()
    private ?HtmlDocumentSettings $htmlDocumentSettings = null;
    private ?TemplateEngine $templateEngine = null;
    private ?FormContext $formContext = null;

    public function __construct(
        ContentType $contentType,
        public readonly CspNonce $cspNonce,
    ) {
        $this->contentType = $contentType;
    }

    /**
     * The HTML document of the request, created on first access.
     *
     * @throws LogicException if the request is not processed yet
     */
    public function getHtmlDocument(): HtmlDocument
    {
        if ($this->htmlDocument === null) {
            if (
                $this->htmlDocumentSettings === null
                || $this->templateEngine === null
                || $this->formContext === null
            ) {
                throw new LogicException(
                    message: 'The HTML document is only available while the request is processed.',
                );
            }
            $this->htmlDocument = new HtmlDocument(
                settings: $this->htmlDocumentSettings,
                cspNonce: $this->cspNonce,
                templateEngine: $this->templateEngine,
                csrfTokenSource: $this->formContext->csrfTokenSource,
            );
        }

        return $this->htmlDocument;
    }

    /**
     * Runs the view of the resolved route and sets the content of the response.
     *
     * @param ?Session $session `null` without sessions
     * @param ?AbstractSessionHandler $sessionHandler `null` without sessions
     * @param string $documentRoot Document root of the web server, with a trailing slash
     * @param string $copyright Years of the copyright notice of the HTML document
     * @param string $robots Content of the robots meta tag of the HTML document
     * @param ?Closure(ViewContext): NavigationItemCollection $navigationProvider Builds the navigation of the request
     *                                                                            (`ViewContext::getNavigation()`)
     * @param ?Repositories $repositories The databases of the project (`ViewContext::getRepositories()`)
     * @param ?object $projectContext The services of the project (`ViewContext::getProjectContext()`)
     * @param SecurityHeaderSettings $securityHeaderSettings The headers of the responses a view sends itself
     *
     * @throws LogicException if called twice
     */
    public function processRequest(
        ResolvedRoute $resolvedRoute,
        LocaleHandler $localeHandler,
        TemplateEngine $templateEngine,
        HttpRequest $httpRequest,
        ?Session $session,
        ?AbstractSessionHandler $sessionHandler,
        FormContext $formContext,
        string $documentRoot,
        string $copyright,
        string $robots,
        ResponseSender $responseSender,
        ?Closure $navigationProvider = null,
        ?Repositories $repositories = null,
        ?object $projectContext = null,
        SecurityHeaderSettings $securityHeaderSettings = new SecurityHeaderSettings(),
    ): void {
        if ($this->isProcessed) {
            throw new LogicException(message: 'The request is already processed.');
        }
        $this->isProcessed = true;
        $language = $resolvedRoute->language;
        $this->htmlDocumentSettings = new HtmlDocumentSettings(
            viewDirectory: $resolvedRoute->route->viewDirectory,
            fileGroup: $resolvedRoute->fileGroup,
            fileTitle: $resolvedRoute->fileTitle,
            fileName: $resolvedRoute->fileName,
            languageCode: $language === null ? '' : $language->code,
            copyright: $copyright,
            robots: $robots,
        );
        $this->templateEngine = $templateEngine;
        $this->formContext = $formContext;
        $route = $resolvedRoute->route;
        if ($route->viewCallback !== null) {
            $this->setContent(contentString: ($route->viewCallback)());
            return;
        }
        $outputBufferLevel = ob_get_level();
        ob_start();
        ob_implicit_flush(enable: false);
        try {
            $route->loadLocalizedText(
                fileTitle: $resolvedRoute->fileTitle,
                localeHandler: $localeHandler,
            );
            $context = new ViewContext(
                httpRequest: $httpRequest,
                session: $session,
                sessionHandler: $sessionHandler,
                authSession: $session === null ? null : new AuthSession(session: $session),
                formContext: $formContext,
                route: $route,
                fileGroup: $resolvedRoute->fileGroup,
                fileTitle: $resolvedRoute->fileTitle,
                pathVars: new PathVars(values: $resolvedRoute->pathVars),
                content: $this,
                locale: $localeHandler,
                templateEngine: $templateEngine,
                documentRoot: $documentRoot,
                responseSender: $responseSender,
                navigationProvider: $navigationProvider,
                repositories: $repositories,
                projectContext: $projectContext,
                securityHeaderSettings: $securityHeaderSettings,
            );
            $view = ($route->viewFactory ?? new ClassNameViewFactory())->createView(context: $context);
            if ($view === null) {
                if ($route->requiresView || $context->pathVars->get(nr: 1) !== null) {
                    throw new NotFoundException();
                }
            } else {
                if ($context->pathVars->get(nr: ($view->getMaxAllowedPathVars() + 1)) !== null) {
                    throw new NotFoundException();
                }
                if (!$this->hasContent()) {
                    $view->execute();
                }
            }
            if (
                !$this->hasContent()
                && $this->contentType->isHtml()
            ) {
                $this->setContent(contentString: $this->getHtmlDocument()->render());
            }
        } catch (Throwable $throwable) {
            // Partial output of the failed view must not be sent with the error page
            while (ob_get_level() > $outputBufferLevel) {
                ob_end_clean();
            }

            throw $throwable;
        }
        $outputBuffer = ob_get_clean();
        if ($outputBuffer === false) {
            throw new LogicException(message: 'The output buffer of the view was closed by the view.');
        }
        $outputBufferContents = trim(string: $outputBuffer);
        if ($outputBufferContents !== '') {
            $this->setContent(contentString: $outputBufferContents);
        }
    }

    /**
     * Whether the content has other characters than the white space `trim()` removes (without copying the content).
     */
    public function hasContent(): bool
    {
        return strspn(string: $this->content, characters: " \t\n\r\0\x0B") < strlen(string: $this->content);
    }

    public function getContentType(): ContentType
    {
        return $this->contentType;
    }

    /**
     * @throws InvalidArgumentException if the content type has no charset (only text types can be the content type of
     *                                  a response of a view)
     */
    public function setContentType(ContentType $contentType): void
    {
        if ($contentType->charset === null) {
            throw new InvalidArgumentException(
                message: 'The content type "' . $contentType->type . '" has no charset and cannot be set as content'
                    . ' type of the response; use a content type with a charset, e.g. ContentType::createJson().',
            );
        }
        $this->contentType = $contentType;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $contentString): void
    {
        if ($this->hasContent()) {
            throw new LogicException(message: 'Content is already set. You are not allowed to overwrite it.');
        }
        $this->content = $contentString;
    }

    /**
     * The response may be stored by the browser and is revalidated with this ETag (without quotes).
     */
    public function setETag(string $eTag): void
    {
        $this->eTag = $eTag;
    }

    /**
     * Sends the page without the policy of the site, or XML without the policy of files (e.g. a sitemap with a
     * stylesheet). Only for content without user input.
     */
    public function suppressCspHeader(): void
    {
        $this->suppressCspHeader = true;
    }

    /**
     * Adds a header to the response (e.g. `Link`); a header of the same name (in any case) is replaced. The headers
     * that yuf sets itself (`Content-Type`, `Cache-Control`, `ETag`, `Content-Security-Policy`, the security headers,
     * `Location`, `Set-Cookie`, …) cannot be set: use the methods of the content handler, the response or the session.
     *
     * @throws InvalidArgumentException for an invalid name, a value with control characters (header injection) or a
     *                                  header that yuf sets itself
     */
    public function setHeader(string $name, string $value): void
    {
        if (preg_match(pattern: ContentHandler::HEADER_NAME_PATTERN, subject: $name) !== 1) {
            throw new InvalidArgumentException(message: 'The response header name "' . $name . '" is invalid.');
        }
        $key = strtolower(string: $name);
        if (in_array(needle: $key, haystack: ContentHandler::RESERVED_HEADERS, strict: true)) {
            throw new InvalidArgumentException(
                message: 'The response header "' . $name . '" is set by yuf and cannot be set by a view.',
            );
        }
        if (preg_match(pattern: ContentHandler::HEADER_VALUE_FORBIDDEN_PATTERN, subject: $value) === 1) {
            throw new InvalidArgumentException(
                message: 'The value of the response header "' . $name . '" must not contain control characters.',
            );
        }
        $this->headers[$key] = ['name' => $name, 'value' => $value];
    }

    /**
     * Sets `Retry-After` for a `429 Too Many Requests` or `503 Service Unavailable` answer, e.g. with
     * `RateLimitResult::$retryAfterSeconds` or `$form->retryAfterSeconds`.
     *
     * @param int $seconds Values below 1 are sent as 1
     */
    public function setRetryAfter(int $seconds): void
    {
        $this->setHeader(name: 'Retry-After', value: (string) max(1, $seconds));
    }

    /**
     * @return array<string, string> The headers of `setHeader()` by name, as set
     */
    public function listHeaders(): array
    {
        $headers = [];
        foreach ($this->headers as $header) {
            $headers[$header['name']] = $header['value'];
        }

        return $headers;
    }
}
