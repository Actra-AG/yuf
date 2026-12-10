<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\auth;

use actra\yuf\core\HttpRequest;
use actra\yuf\exception\UnauthorizedException;
use InvalidArgumentException;

/**
 * The secrets of an SSO login (`SsoLoginState`), kept by yuf in its own short-lived cookie (never in the session,
 * whose cookie stays `SameSite=Strict`): created for the redirect to the identity provider (`issue()`), read and
 * deleted once when the provider posts back (`consume()`). The cookie is `Secure`, `HttpOnly`, `SameSite=None`,
 * valid for ten minutes, and has the prefix `__Host-` (path `/`, no domain), so another host of the same domain
 * cannot set it; its name contains a hash of the path of the callback, so several callbacks do not share it.
 *
 * @internal
 */
final readonly class SsoLoginCookie
{
    public const string NAME_PREFIX = '__Host-yuf-sso-login-';
    public const int MAX_AGE_IN_SECONDS = 600;
    private const string PATH_PATTERN = '#^/[A-Za-z0-9._~!$&\'()*+,=:@%/-]*$#D';

    public function __construct(
        private HttpRequest $httpRequest,
        private SsoNonceCookieWriter $cookieWriter = new NativeSsoNonceCookieWriter(),
    ) {}

    /**
     * Creates the secrets of a new login and sends them in the cookie.
     *
     * @param string $redirectUri The URI the provider returns to: its path is part of the name of the cookie
     *
     * @throws InvalidArgumentException if the URI has no usable path
     */
    public function issue(string $redirectUri): SsoLoginState
    {
        $loginState = SsoLoginState::create();
        $this->cookieWriter->set(
            name: SsoLoginCookie::getName(redirectUri: $redirectUri),
            value: $loginState->toCookieValue(),
            maxAgeInSeconds: SsoLoginCookie::MAX_AGE_IN_SECONDS,
        );

        return $loginState;
    }

    /**
     * Returns the secrets of the request and deletes the cookie, whether or not the login succeeds: they are used once.
     *
     * @param string $redirectUri The URI of `issue()`
     *
     * @throws InvalidArgumentException if the URI has no usable path
     * @throws UnauthorizedException if the request has no (valid) cookie
     */
    public function consume(string $redirectUri): SsoLoginState
    {
        $name = SsoLoginCookie::getName(redirectUri: $redirectUri);
        $value = $this->httpRequest->getCookie(name: $name);
        if ($value === null) {
            throw new UnauthorizedException(message: 'Missing SSO login cookie');
        }
        $this->cookieWriter->delete(name: $name);

        return SsoLoginState::fromCookieValue(value: $value)
            ?? throw new UnauthorizedException(message: 'Invalid SSO login cookie');
    }

    /**
     * The name of the cookie of a callback: `NAME_PREFIX` and the first 16 hex characters of the SHA-256 of its path.
     *
     * @throws InvalidArgumentException if the URI has no usable path
     */
    public static function getName(string $redirectUri): string
    {
        $path = parse_url(url: $redirectUri, component: PHP_URL_PATH);
        if (!is_string(value: $path) || preg_match(pattern: SsoLoginCookie::PATH_PATTERN, subject: $path) !== 1) {
            throw new InvalidArgumentException(message: 'The redirect URI of the SSO login needs an absolute path.');
        }

        return SsoLoginCookie::NAME_PREFIX . substr(string: hash(algo: 'sha256', data: $path), offset: 0, length: 16);
    }
}
