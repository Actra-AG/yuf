<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\security;

use actra\yuf\exception\UnauthorizedException;

/**
 * A request from another site that changes data (a form post, marked `Sec-Fetch-Site: cross-site` by the browser) to a
 * route without `acceptsCrossSitePost`: refused before the view, without touching the session (401).
 */
final class CrossSiteRequestRefusedException extends UnauthorizedException {}
