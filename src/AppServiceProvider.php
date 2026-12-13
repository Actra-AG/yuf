<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf;

use actra\yuf\clock\Clock;
use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\Logger;
use actra\yuf\db\Repositories;
use actra\yuf\mailer\SmtpMailer;
use actra\yuf\security\RateLimiter;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

/**
 * The services of an application from `.env.php`, in a web request (`App`) and in a CLI script (`CliApp`) alike: a
 * library or a factory of the project that takes this interface sets itself up the same way in the front controller
 * and in a cron job (e.g. `ActraBackend::fromApp()`).
 */
interface AppServiceProvider
{
    /** The clock of the logger, the mailer, the rate limiter and the repositories, also for the project's own classes */
    public Clock $clock { get; }

    /** The settings of `.env.php`, also the own keys of the project (`getString()`, `getInt()`, …) */
    public function getEnvironmentSettings(): EnvironmentSettings;

    /** The languages of the application (`App`: added to this collection when it runs) */
    public function getLanguages(): LanguageCollection;

    /** The logger of the application, the same for all its copies */
    public function getLogger(): Logger;

    /**
     * The `SmtpMailer` of `mailer.*` of `.env.php`, the same for all copies of the application.
     *
     * @param ?Clock $clock `null`: the clock of the application; another clock creates a new mailer that is not shared
     *
     * @throws UnexpectedValueException if a key is missing, has the wrong type or an unknown encryption
     * @throws InvalidArgumentException for `none` with a user name and a server on another host
     */
    public function getSmtpMailer(?Clock $clock = null): SmtpMailer;

    /**
     * The rate limiter with `rateLimit.secret` of `.env.php`, the same for all copies of the application.
     *
     * @param ?Clock $clock `null`: the clock of the application; another clock creates a new limiter that is not
     *     shared
     *
     * @throws UnexpectedValueException if `rateLimit.secret` is missing or no string
     * @throws InvalidArgumentException if the secret is shorter than 32 bytes
     */
    public function getRateLimiter(?Clock $clock = null): RateLimiter;

    /**
     * The databases of `withRepositories()`.
     *
     * @throws LogicException if `withRepositories()` was not called
     */
    public function getRepositories(): Repositories;
}
