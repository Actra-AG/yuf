<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\session;

use RuntimeException;

/**
 * Sends the `Strict` companion cookie of the session (`SameSiteModeEnum::LAX_WITH_STRICT_COMPANION`): `Secure`,
 * `HttpOnly`, `SameSite=Strict`, path `/` and no domain (the requirements of the `__Host-` prefix). A seam for tests;
 * the default is `NativeStrictCompanionCookieWriter`.
 */
interface StrictCompanionCookieWriter
{
    /**
     * @param int $expires Unix time the cookie expires, 0 for the end of the browser session (like the session cookie)
     *
     * @throws RuntimeException if the cookie cannot be sent (output was sent already)
     */
    public function set(string $name, string $value, int $expires): void;
}
