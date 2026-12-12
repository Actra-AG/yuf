<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\mailer\SmtpMailer;
use actra\yuf\security\RateLimiter;

/**
 * @internal The services `App` creates on first use: one object shared by all copies of an `App` (its `with…()`
 *     methods return clones), so the project and its libraries get the same mailer, rate limiter and logger.
 */
final class AppServices
{
    public ?SmtpMailer $smtpMailer = null;
    public ?RateLimiter $rateLimiter = null;
    public ?Logger $defaultLogger = null;
}
