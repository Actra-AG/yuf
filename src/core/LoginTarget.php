<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\auth\LoginHandOver;
use actra\yuf\auth\SharedLogin;
use actra\yuf\auth\SharedLoginSite;
use actra\yuf\common\StringUtils;
use actra\yuf\security\RateLimit;
use actra\yuf\security\RateLimiter;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * The login page that a request of a view with required access rights without a user is redirected to
 * (`RouteCollection::$loginTarget`): a local path on the same host (the requested URI is the return target,
 * `LoginRedirect::RETURN_PARAMETER`), an absolute `https` URL of a login page on another host on the same server
 * (the request is stored as login request of `LoginHandOver`, the URL carries only its ID), or a local login page that
 * shares the login of a login host (`SharedLogin`: the request passes the login host first).
 *
 * A remote or shared target writes a file to the hand-over directory for every redirect: its `RateLimiter` allows
 * `$redirectLimit` per client IP address (key `login-target|ip|<ip bucket>`, by default 120 in 10 minutes, enough for
 * an office behind one address), more get no redirect (the error page of the missing access right).
 */
final readonly class LoginTarget
{
    /**
     * @param string $uri The local path or the absolute URL of the login page, may have a query
     * @param ?string $host The lowercase host of a remote login page, `null` for a local one
     * @param string $path The path of the login page without the query
     * @param ?LoginHandOver $loginHandOver The hand-over of a remote login page, `null` for a local one
     * @param ?string $handOverPath The local path of the hand-over page of this site, `null` for a local login page
     * @param ?SharedLogin $sharedLogin The shared login of a local login page, `null` for none
     * @param ?SharedLoginSite $sharedLoginSite The pages of the shared login, `null` for none
     * @param ?RateLimiter $rateLimiter The limit of the redirects of a remote or shared login page, `null` for none
     * @param ?RateLimit $redirectLimit The redirects per client IP address, with `$rateLimiter`
     */
    private function __construct(
        public string $uri,
        public ?string $host,
        public string $path,
        private ?LoginHandOver $loginHandOver = null,
        private ?string $handOverPath = null,
        private ?SharedLogin $sharedLogin = null,
        private ?SharedLoginSite $sharedLoginSite = null,
        private ?RateLimiter $rateLimiter = null,
        private ?RateLimit $redirectLimit = null,
    ) {}

    /**
     * @param string $path Local path of the login page (`/login.html`, may have a query)
     *
     * @throws InvalidArgumentException if the path is no local path (`LoginRedirect::isLocalPath()`)
     */
    public static function local(string $path): LoginTarget
    {
        if (!LoginRedirect::isLocalPath(uri: $path)) {
            throw new InvalidArgumentException(message: 'The login path must be a local path starting with "/"');
        }

        return new LoginTarget(
            uri: $path,
            host: null,
            path: StringUtils::beforeFirst(string: $path, before: '?'),
        );
    }

    /**
     * @param string $url Absolute URL of a login page on another host on the same server
     *                    (`https://login.example.net/login.html`, may have a query)
     * @param LoginHandOver $loginHandOver The hand-over through the directory shared with the login host
     * @param string $handOverPath The local path (without query) of the page of this site that redeems the ticket
     *                             (`LoginHandOver::redeemTicket()`)
     * @param ?RateLimiter $rateLimiter Limits the redirects (hand-over files) per client IP address (e.g.
     *     `App::getRateLimiter()`); `null` as explicit opt-out
     * @param RateLimit $redirectLimit The redirects per client IP address; raise it for many users behind one address
     *
     * @throws InvalidArgumentException if the URL is no `https` URL with a host and a local path, or has user info, a
     *                                  port or invalid characters (`LoginRedirect::findHttpsHost()`), or the
     *                                  hand-over path is no local path without query
     */
    public static function remote(
        string $url,
        LoginHandOver $loginHandOver,
        string $handOverPath,
        ?RateLimiter $rateLimiter,
        RateLimit $redirectLimit = new RateLimit(maxHits: 120, windowSeconds: 600),
    ): LoginTarget {
        if (!LoginRedirect::isLocalPath(uri: $handOverPath) || str_contains(haystack: $handOverPath, needle: '?')) {
            throw new InvalidArgumentException(message: 'The hand-over path must be a local path without query.');
        }
        $host = LoginRedirect::findHttpsHost(url: $url);
        if ($host === null) {
            throw new InvalidArgumentException(
                message: 'The login URL must be an https URL with a host and a path, without user info or port',
            );
        }

        $pathAndQuery = substr(string: $url, offset: strlen(string: 'https://' . $host));

        return new LoginTarget(
            uri: $url,
            host: $host,
            path: StringUtils::beforeFirst(string: $pathAndQuery, before: '?'),
            loginHandOver: $loginHandOver,
            handOverPath: $handOverPath,
            rateLimiter: $rateLimiter,
            redirectLimit: $redirectLimit,
        );
    }

    /**
     * The local login page of a site that shares the login of a login host (`SharedLoginSite::$loginPath`): a request
     * without login is redirected to the login host first (`SharedLogin::createCheckUrl()`), at every request, which
     * returns the visitor logged in or to this login page.
     *
     * @param ?RateLimiter $rateLimiter Limits the redirects (hand-over files) per client IP address (e.g.
     *     `App::getRateLimiter()`); `null` as explicit opt-out
     * @param RateLimit $redirectLimit The redirects per client IP address; raise it for many users behind one address
     */
    public static function shared(
        SharedLogin $sharedLogin,
        SharedLoginSite $site,
        ?RateLimiter $rateLimiter,
        RateLimit $redirectLimit = new RateLimit(maxHits: 120, windowSeconds: 600),
    ): LoginTarget {
        return new LoginTarget(
            uri: $site->loginPath,
            host: null,
            path: StringUtils::beforeFirst(string: $site->loginPath, before: '?'),
            sharedLogin: $sharedLogin,
            sharedLoginSite: $site,
            rateLimiter: $rateLimiter,
            redirectLimit: $redirectLimit,
        );
    }

    public function isRemote(): bool
    {
        return $this->host !== null;
    }

    /**
     * Whether the request is a request of the login page itself (no redirect loop): the same path, for a remote login
     * page also the same host.
     */
    public function isLoginRequest(HttpRequest $httpRequest): bool
    {
        return $httpRequest->getPath() === $this->path
            && ($this->host === null || strtolower(string: $httpRequest->getHost()) === $this->host);
    }

    /**
     * The URI of the login page: for a local login page with the requested URI as return target (not added if it is
     * no local path); for a remote one with the ID of a new login request (`LoginHandOver::startLogin()`, which also
     * sends the browser cookie); for a shared one the URL of the check at the login host
     * (`SharedLogin::createCheckUrl()`), or the local login page if the request returns from a check
     * (`SharedLogin::isChecked()`). `null` if the client used up the redirects of the rate limit (remote or shared
     * login page; nothing is written).
     *
     * @throws LogicException if the host of the request has a port or is no host name (remote or shared login page)
     * @throws RuntimeException if the directory of the hand-over or of the rate limit cannot be written (remote or
     *     shared login page)
     */
    public function createLoginUri(HttpRequest $httpRequest): ?string
    {
        if (
            $this->sharedLogin !== null
            && $this->sharedLoginSite !== null
            && !$this->sharedLogin->isChecked(httpRequest: $httpRequest)
        ) {
            if (!$this->consumeRedirect(httpRequest: $httpRequest)) {
                return null;
            }

            return $this->sharedLogin->createCheckUrl(
                httpRequest: $httpRequest,
                site: $this->sharedLoginSite,
                returnPath: $httpRequest->getUri(),
            );
        }
        if ($this->loginHandOver === null || $this->handOverPath === null) {
            return LoginRedirect::createLoginUri(loginPath: $this->uri, returnUri: $httpRequest->getUri());
        }
        if (!$this->consumeRedirect(httpRequest: $httpRequest)) {
            return null;
        }
        $requestId = $this->loginHandOver->startLogin(httpRequest: $httpRequest, handOverPath: $this->handOverPath);

        return $this->uri . (str_contains(haystack: $this->uri, needle: '?') ? '&' : '?')
            . LoginHandOver::REQUEST_PARAMETER . '=' . $requestId;
    }

    /**
     * Counts a redirect that writes a hand-over file; `false` if the client used up its redirects or has no valid IP
     * address.
     *
     * @throws RuntimeException if the directory of the rate limit cannot be written
     */
    private function consumeRedirect(HttpRequest $httpRequest): bool
    {
        if ($this->rateLimiter === null || $this->redirectLimit === null) {
            return true;
        }
        try {
            $bucket = RateLimiter::ipBucket(ipAddress: $httpRequest->getRemoteAddress());
        } catch (InvalidArgumentException) {
            return false;
        }

        return $this->rateLimiter->consume(
            'login-target|ip|' . $bucket,
            $this->redirectLimit,
        )->isAllowed;
    }
}
