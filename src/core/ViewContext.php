<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\auth\AuthSession;
use actra\yuf\db\Repositories;
use actra\yuf\form\FormContext;
use actra\yuf\html\HtmlDocument;
use actra\yuf\layout\NavigationItemCollection;
use actra\yuf\request\JsonRequestBody;
use actra\yuf\security\SecurityHeaderSettings;
use actra\yuf\session\AbstractSessionHandler;
use actra\yuf\session\Session;
use actra\yuf\template\TemplateEngine;
use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * The request data of a view and what a view factory needs to choose and create it. One instance per request.
 * `session`, `sessionHandler` (for the SameSite change of a login redirect) and `authSession` are `null` without
 * sessions (`individualSessionHandler: false`); `formContext` is what every form needs (the request and, with a
 * session, the CSRF token source). `responseSender` sends the responses a view ends the script with. `documentRoot` is
 * the document root of the web server, with a trailing slash (e.g. for files that a view writes below it).
 *
 * The navigation of the page is built per request: with a `navigationProvider` (see
 * `Core::prepareHttpResponse()`), `getNavigation()` calls it once with this context, so the items can depend on the
 * route, the language and the login of this request.
 *
 * The repositories (databases) of the project are set once for all requests (`App::withRepositories()`); views read
 * them with `BaseView::repositories()`. The same holds for the project context (`App::withProjectContext()`,
 * `BaseView::projectContext()`): the services of the project for its views.
 */
final class ViewContext
{
    private ?JsonRequestBody $jsonRequestBody = null;
    private ?NavigationItemCollection $navigation = null;

    /**
     * @param ?Closure(ViewContext): NavigationItemCollection $navigationProvider Builds the navigation of the request
     */
    public function __construct(
        public readonly HttpRequest $httpRequest,
        public readonly ?Session $session,
        public readonly ?AbstractSessionHandler $sessionHandler,
        public readonly ?AuthSession $authSession,
        public readonly FormContext $formContext,
        public readonly Route $route,
        public readonly ?string $fileGroup,
        public readonly string $fileTitle,
        public readonly PathVars $pathVars,
        public readonly ContentHandler $content,
        public readonly LocaleHandler $locale,
        public readonly TemplateEngine $templateEngine,
        public readonly string $documentRoot,
        public readonly ResponseSender $responseSender = new NativeResponseSender(),
        private readonly ?Closure $navigationProvider = null,
        private readonly ?Repositories $repositories = null,
        private readonly ?object $projectContext = null,
        public readonly SecurityHeaderSettings $securityHeaderSettings = new SecurityHeaderSettings(),
    ) {}

    /**
     * The project context of `App::withProjectContext()` (`Core::prepareHttpResponse()`)
     *
     * @throws LogicException if none is set
     */
    public function getProjectContext(): object
    {
        return $this->projectContext ?? throw new LogicException(
            message: 'No project context is set: add it with App::withProjectContext().',
        );
    }

    /**
     * The repositories of `App::withRepositories()` (`Core::prepareHttpResponse()`)
     *
     * @throws LogicException if none are set
     */
    public function getRepositories(): Repositories
    {
        return $this->repositories ?? throw new LogicException(
            message: 'No repositories are set: add them with App::withRepositories().',
        );
    }

    /**
     * The navigation of this request, built by the navigation provider on the first call; `null` without provider.
     */
    public function getNavigation(): ?NavigationItemCollection
    {
        if ($this->navigationProvider === null) {
            return null;
        }
        if ($this->navigation === null) {
            $this->navigation = ($this->navigationProvider)($this);
        }

        return $this->navigation;
    }

    public function getHtmlDocument(): HtmlDocument
    {
        return $this->content->getHtmlDocument();
    }

    /**
     * @throws InvalidArgumentException if the request body is not valid JSON
     */
    public function getJsonRequestBody(): JsonRequestBody
    {
        if ($this->jsonRequestBody === null) {
            $this->jsonRequestBody = JsonRequestBody::fromString(json: $this->httpRequest->getBody());
        }

        return $this->jsonRequestBody;
    }
}
