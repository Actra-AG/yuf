<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\session;

use Override;
use RuntimeException;

/**
 * Sends the cookie with `setcookie()`, which adds a header next to the session cookie (it does not replace it). Only
 * `createOptions()` is unit tested (`set()` sends headers of the test process).
 */
final readonly class NativeStrictCompanionCookieWriter implements StrictCompanionCookieWriter
{
    #[Override]
    public function set(string $name, string $value, int $expires): void
    {
        if (
            !setcookie(
                name: $name,
                value: $value,
                expires_or_options: NativeStrictCompanionCookieWriter::createOptions(expires: $expires),
            )
        ) {
            throw new RuntimeException(message: 'The Strict companion cookie of the session could not be sent.');
        }
    }

    /**
     * The options of `setcookie()`: `__Host-` requires `Secure`, path `/` and no domain.
     *
     * @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: 'Strict'}
     */
    public static function createOptions(int $expires): array
    {
        return [
            'expires' => $expires,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }
}
