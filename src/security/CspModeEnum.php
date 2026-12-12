<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\security;

/**
 * How the Content Security Policy of the pages applies, per environment (`'csp'` in the environment file).
 */
enum CspModeEnum: string
{
    /** `Content-Security-Policy`: the browser blocks what the policy does not allow (default) */
    case ENFORCE = 'enforce';
    /** `Content-Security-Policy-Report-Only`: the browser only reports violations in its console (e.g. locally) */
    case REPORT_ONLY = 'reportOnly';
    /** No Content Security Policy header */
    case OFF = 'off';
}
