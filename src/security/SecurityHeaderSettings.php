<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\security;

use InvalidArgumentException;

/**
 * The security headers of HTML pages next to the Content Security Policy (`App::withSecurityHeaders()`):
 * `Cross-Origin-Opener-Policy`, `Permissions-Policy` and the `includeSubDomains` of HSTS. `X-Frame-Options` is
 * derived from `frame-ancestors` of the CSP (`HttpResponse::createHtmlResponse()`). The values are trusted
 * configuration of the application.
 */
final readonly class SecurityHeaderSettings
{
    /** Browser features no page of the application uses unless it allows them */
    public const string DEFAULT_PERMISSIONS_POLICY = 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), '
        . 'serial=(), bluetooth=(), hid=(), midi=(), magnetometer=(), gyroscope=(), accelerometer=(), '
        . 'display-capture=(), browsing-topics=()';

    /**
     * @param ?CrossOriginOpenerPolicyEnum $crossOriginOpenerPolicy `null`: no header
     * @param string $permissionsPolicy The value of `Permissions-Policy` (e.g. `geolocation=(self)` for a page with a
     *     map of the position), `''`: no header
     * @param bool $hstsIncludeSubDomains `includeSubDomains` in `Strict-Transport-Security`: only if every subdomain
     *     of the host has HTTPS (it cannot be taken back for a year)
     *
     * @throws InvalidArgumentException if the Permissions-Policy contains control characters
     */
    public function __construct(
        public ?CrossOriginOpenerPolicyEnum $crossOriginOpenerPolicy = CrossOriginOpenerPolicyEnum::SAME_ORIGIN,
        public string $permissionsPolicy = SecurityHeaderSettings::DEFAULT_PERMISSIONS_POLICY,
        public bool $hstsIncludeSubDomains = false,
    ) {
        if (preg_match(pattern: '/[\x00-\x1F\x7F]/', subject: $permissionsPolicy) === 1) {
            throw new InvalidArgumentException(message: 'The Permissions-Policy must not contain control characters.');
        }
    }
}
