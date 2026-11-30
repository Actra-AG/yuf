<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\session;

use actra\yuf\exception\UnauthorizedException;

/**
 * A guarded route (`Route::$requiresStrictContext`) was requested without the `Strict` cookie of the session, e.g. by a
 * link from another site. The exception handler answers an HTML page view with the "Continue" page (a link to the same
 * URL, whose click comes from the site itself and has the cookie), everything else as unauthorized.
 */
final class StrictContextRequiredException extends UnauthorizedException {}
