<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\clock\Clock;
use actra\yuf\common\FileCache;
use actra\yuf\mailer\SmtpEncryptionEnum;
use actra\yuf\mailer\SmtpMailer;
use actra\yuf\security\RateLimiter;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * @internal The services `App` and `CliApp` create on first use: one object shared by all copies of an app (its
 *     `with…()` methods return clones), so the project and its libraries get the same mailer, rate limiter and logger.
 */
final class AppServices
{
    public ?SmtpMailer $smtpMailer = null;
    public ?RateLimiter $rateLimiter = null;
    public ?Logger $defaultLogger = null;

    /**
     * @throws UnexpectedValueException if a key `mailer.*` is missing, has the wrong type or an unknown encryption
     * @throws InvalidArgumentException for `none` with a user name and a server on another host
     */
    public static function createSmtpMailer(
        EnvironmentSettings $environmentSettings,
        string $serverAddress,
        FileCache $serverNameCache,
        Clock $clock,
    ): SmtpMailer {
        return new SmtpMailer(
            serverAddress: $serverAddress,
            hostName: $environmentSettings->getString(key: 'mailer.hostname'),
            smtpUserName: $environmentSettings->getString(key: 'mailer.username'),
            smtpPassword: $environmentSettings->getString(key: 'mailer.password'),
            serverNameCache: $serverNameCache,
            clock: $clock,
            encryption: $environmentSettings->getEnum(key: 'mailer.encryption', enumClass: SmtpEncryptionEnum::class),
            port: $environmentSettings->getInt(key: 'mailer.port'),
        );
    }

    /**
     * @throws UnexpectedValueException if `rateLimit.secret` is missing or no string
     * @throws InvalidArgumentException if the secret is shorter than 32 bytes
     */
    public static function createRateLimiter(
        EnvironmentSettings $environmentSettings,
        string $cacheDirectory,
        Clock $clock,
    ): RateLimiter {
        return new RateLimiter(
            directory: $cacheDirectory . 'rateLimit',
            secret: $environmentSettings->getString(key: 'rateLimit.secret'),
            clock: $clock,
        );
    }
}
