<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\Core;
use Closure;
use LogicException;

final readonly class Route
{
    public string $viewDirectory;

    /**
     * @param bool $requiresLogin Every page of the route needs a logged-in user (`AuthSession::isLoggedIn()`), checked
     *     before the view: a visitor without login gets the login page (`LoginTarget`) or 401, a route of a backend
     *     cannot be forgotten in a view. The login page itself and `publicFileTitles` are exempt. `false`: public (the
     *     views still check their `requiredAccessRights`)
     * @param ?Closure(): string $viewCallback Returns the content of the response instead of a view class
     * @param bool $redirectDefaultFileName A request of the default file name (`/home.html`) is redirected permanently
     *     (301) to the path of the route (`/`): one URL per page, no duplicate content. Not for routes with path
     *     variables or `forceFileName`
     * @param bool $usesRequestLanguage The language is resolved per request (`RequestLanguageResolver`: the
     *     `RequestLanguageProvider` of the application, the session, the browser, the first language) instead of the
     *     fixed `language`: one path for all languages, e.g. in a backend. With `isDefaultForLanguage`, the route is
     *     the target of "/" if no route with a fixed language is a default route
     * @param bool $requiresStrictContext A guarded route: a read-only request whose session has not its `Strict` cookie
     *     (`AbstractSessionHandler::isStrictContext()`, a link from another site) does not reach the view; an HTML page
     *     view gets the "Continue" page (`StrictContextRequiredException`). Needs
     *     `SameSiteModeEnum::LAX_WITH_STRICT_COMPANION` or `STRICT`
     * @param bool $acceptsCrossSitePost The route accepts requests from other sites that change data (a form post of an
     *     identity provider, a payment provider or a form on another site). Otherwise such a request (`POST`, `PUT`,
     *     `PATCH`, `DELETE` marked `Sec-Fetch-Site: cross-site`) is refused before the view (401) without touching the
     *     session: it has no session cookie, a new session would replace the one of the browser. Requests of
     *     servers (webhooks) send no `Sec-Fetch-Site` and are not affected
     * @param list<string> $unguardedFileTitles Pages of a guarded route that a link from another site reaches directly
     *     (file title, e.g. `loginShared` for the hand-over page of a shared login); compared exactly. Only with
     *     `requiresStrictContext`
     * @param list<string> $publicFileTitles Pages of a route with `requiresLogin` that need no login (file title, e.g.
     *     `passwordReset`, the hand-over page of a shared login); compared exactly. Only with `requiresLogin`
     * @param ?FileTitleLookup $hyphenatedFileTitles The pages whose file title has a hyphen: `/about-us.html` is the
     *     page `about-us` if it knows it, the longest title wins and the rest are path variables.
     *     `ExistingContentFiles`, `FileTitleList` or an own one; `null`: the first `-` always starts the path variables
     * @param PathVarSeparatorEnum $pathVarSeparator The character between the file title and the path variables. With
     *     another one than `HYPHEN`, every file title may contain hyphens (`/about-us_2.html`), without
     *     `hyphenatedFileTitles`
     * @param bool $requiresView A page without view is not found (404) instead of showing its content file without view:
     *     for routes whose views check access, so no template is reachable without its view. Not with `viewCallback`
     *
     * @throws LogicException for a route with both a fixed language and `usesRequestLanguage`, or invalid
     *     `unguardedFileTitles` or `publicFileTitles` (without their option, empty or duplicate titles), or
     *     `hyphenatedFileTitles` with another separator than `HYPHEN`, or `requiresView` with `viewCallback`
     */
    public function __construct(
        public string $path,
        string $viewDirectory,
        public bool $requiresLogin,
        public ?Closure $viewCallback = null,
        public string $viewClassPrefix = Core::APP_CLASS_PREFIX,
        public string $viewGroup = '',
        public string $defaultFileName = '',
        public bool $isDefaultForLanguage = false,
        public ?ContentType $defaultContentType = null,
        public ?Language $language = null,
        public ?string $acceptedExtension = null,
        public ?string $forceFileGroup = null,
        public ?string $forceFileName = null,
        public ?ViewFactory $viewFactory = null,
        public bool $redirectDefaultFileName = false,
        public bool $usesRequestLanguage = false,
        public bool $requiresStrictContext = false,
        public bool $acceptsCrossSitePost = false,
        public array $unguardedFileTitles = [],
        public array $publicFileTitles = [],
        public ?FileTitleLookup $hyphenatedFileTitles = null,
        public PathVarSeparatorEnum $pathVarSeparator = PathVarSeparatorEnum::HYPHEN,
        public bool $requiresView = false,
    ) {
        if ($requiresView && $viewCallback !== null) {
            throw new LogicException(
                message: 'The route "' . $path . '" has requiresView and a viewCallback, which replaces the views.',
            );
        }
        if ($hyphenatedFileTitles !== null && $pathVarSeparator !== PathVarSeparatorEnum::HYPHEN) {
            throw new LogicException(
                message: 'The route "' . $path . '" needs no hyphenatedFileTitles: with its pathVarSeparator, every file'
                    . ' title may contain hyphens.',
            );
        }
        if ($usesRequestLanguage && $language !== null) {
            throw new LogicException(
                message: 'The route "' . $path . '" has a fixed language and usesRequestLanguage: set only one.',
            );
        }
        if ($unguardedFileTitles !== []) {
            Route::assertValidFileTitles(
                path: $path,
                option: 'requiresStrictContext',
                isOptionSet: $requiresStrictContext,
                listName: 'unguardedFileTitles',
                fileTitles: $unguardedFileTitles,
            );
        }
        if ($publicFileTitles !== []) {
            Route::assertValidFileTitles(
                path: $path,
                option: 'requiresLogin',
                isOptionSet: $requiresLogin,
                listName: 'publicFileTitles',
                fileTitles: $publicFileTitles,
            );
        }
        $this->viewDirectory = $viewDirectory . $viewGroup . '/';
    }

    /**
     * @param list<string> $fileTitles
     *
     * @throws LogicException
     */
    private static function assertValidFileTitles(
        string $path,
        string $option,
        bool $isOptionSet,
        string $listName,
        array $fileTitles,
    ): void {
        if (!$isOptionSet) {
            throw new LogicException(
                message: 'The route "' . $path . '" has ' . $listName . ' but not ' . $option . '.',
            );
        }
        if (in_array(needle: '', haystack: $fileTitles, strict: true)) {
            throw new LogicException(message: 'The route "' . $path . '" has an empty title in ' . $listName . '.');
        }
        if (count(value: array_unique(array: $fileTitles)) !== count(value: $fileTitles)) {
            throw new LogicException(message: 'The route "' . $path . '" has duplicate titles in ' . $listName . '.');
        }
    }

    /**
     * Whether file titles of the route may contain hyphens (`hyphenatedFileTitles` or another separator).
     */
    public function allowsHyphenatedFileTitles(): bool
    {
        return $this->hyphenatedFileTitles !== null || $this->pathVarSeparator !== PathVarSeparatorEnum::HYPHEN;
    }

    /**
     * Whether a request of the page needs a logged-in user (`requiresLogin` without the page in `publicFileTitles`).
     */
    public function requiresLoginFor(string $fileTitle): bool
    {
        return $this->requiresLogin
            && !in_array(needle: $fileTitle, haystack: $this->publicFileTitles, strict: true);
    }

    /**
     * Whether a request of the page needs the strict context (`requiresStrictContext` without the page in
     * `unguardedFileTitles`).
     */
    public function requiresStrictContextFor(string $fileTitle): bool
    {
        return $this->requiresStrictContext
            && !in_array(needle: $fileTitle, haystack: $this->unguardedFileTitles, strict: true);
    }

    /**
     * Loads the language files of the view directory for the language of the route, with `usesRequestLanguage` for
     * the language of the locale handler (`global.lang.php` and the file of the requested file title). A route
     * without language has no texts.
     */
    public function loadLocalizedText(string $fileTitle, LocaleHandler $localeHandler): void
    {
        $language = $this->usesRequestLanguage ? $localeHandler->language : $this->language;
        if ($language === null) {
            return;
        }
        $dir = $this->viewDirectory . 'language' . DIRECTORY_SEPARATOR . $language->code . DIRECTORY_SEPARATOR;
        if (!is_dir(filename: $dir)) {
            return;
        }
        $langGlobal = $dir . 'global.lang.php';
        if (file_exists(filename: $langGlobal)) {
            $localeHandler->loadLanguageFile(filePath: $langGlobal, languageDirectory: $dir);
        }
        if ($fileTitle === '') {
            return;
        }
        $langFile = $dir . $fileTitle . '.lang.php';
        if (file_exists(filename: $langFile)) {
            $localeHandler->loadLanguageFile(filePath: $langFile, languageDirectory: $dir);
        }
    }
}
