<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\auth;

/**
 * Sends the cookie of the SSO nonce (see `SsoNonceCookie`): `Secure`, `HttpOnly`, `SameSite=None` (the identity
 * provider returns with a form post from another site), path `/` and no domain (required by the `__Host-` prefix of
 * its name). A seam for tests; the default is `NativeSsoNonceCookieWriter`.
 */
interface SsoNonceCookieWriter
{
    public function set(string $name, string $value, int $maxAgeInSeconds): void;

    /**
     * Expires the cookie.
     */
    public function delete(string $name): void;
}
