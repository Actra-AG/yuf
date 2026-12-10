<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\security;

/**
 * The values of the `Cross-Origin-Opener-Policy` header.
 */
enum CrossOriginOpenerPolicyEnum: string
{
    /** No window of another origin keeps a reference to the page (default) */
    case SAME_ORIGIN = 'same-origin';
    /** Like `SAME_ORIGIN`, but popups the page opens keep their opener (e.g. payment providers that use a popup) */
    case SAME_ORIGIN_ALLOW_POPUPS = 'same-origin-allow-popups';
    case UNSAFE_NONE = 'unsafe-none';
}
