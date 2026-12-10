<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\session;

use InvalidArgumentException;

/**
 * The settings of the PHP session that the session handler applies before it starts the session.
 */
final readonly class SessionSettings
{
    /**
     * @param ?string $savePath Where file sessions are stored, `null` for the default of the project
     * @param string $individualName The name of the session cookie without the prefix `__Host-` (see
     *     `getCookieName()`), empty for `PHPSESSID`; letters, digits, `_` and `-`, starting with a letter
     * @param int $maxLifeTime Seconds without activity until a session expires
     * @param int $maxAbsoluteLifeTime Seconds after its start until a session expires however active it is (default
     *     12 hours): a stolen session cookie does not work forever
     * @param int $gcProbability With `$gcDivisor`: the chance that a request collects expired sessions (default 1/1000)
     * @param SameSiteModeEnum $sameSiteMode The `SameSite` protection of the session cookie (see the cases)
     *
     * @throws InvalidArgumentException if a number is out of range
     */
    public function __construct(
        public ?string $savePath = null,
        public string $individualName = '',
        public int $maxLifeTime = 3600,
        public int $gcProbability = 1,
        public int $gcDivisor = 1000,
        public SameSiteModeEnum $sameSiteMode = SameSiteModeEnum::STRICT,
        public int $maxAbsoluteLifeTime = 43_200,
    ) {
        if ($maxLifeTime < 1) {
            throw new InvalidArgumentException(message: 'The session lifetime must be at least one second.');
        }
        if ($individualName !== '' && preg_match(pattern: '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', subject: $individualName) !== 1) {
            throw new InvalidArgumentException(
                message: 'The session name must start with a letter and contain only letters, digits, _ and -.',
            );
        }
        if ($maxAbsoluteLifeTime < $maxLifeTime) {
            throw new InvalidArgumentException(
                message: 'The absolute session lifetime must not be shorter than the lifetime without activity.',
            );
        }
        if ($gcProbability < 0 || $gcDivisor < 1) {
            throw new InvalidArgumentException(
                message: 'The garbage collection probability must not be negative and its divisor must be at least 1.',
            );
        }
    }

    /**
     * The name of the session cookie: with the prefix `__Host-`, the browser accepts it only with `Secure`, path `/`
     * and without domain, so no other subdomain can set or overwrite it.
     */
    public function getCookieName(): string
    {
        return '__Host-' . ($this->individualName !== '' ? $this->individualName : 'PHPSESSID');
    }
}
