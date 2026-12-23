<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\auth;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Extension point: the user of a login, as the project loads it (a project class extends it and persists the changes
 * in the `db…()` methods). `Authenticator` reads the user, counts the password attempts, upgrades outdated password
 * hashes and confirms a successful login through it.
 */
abstract class AuthUser
{
    /** The longest lock-out, however many attempts were counted */
    public const int MAX_LOCKOUT_SECONDS = 86_400;

    /**
     * @param ?DateTimeImmutable $lastWrongPasswordAttempt When the last attempt was counted
     *     (`registerWrongPasswordAttempt()`), `null` if none is stored
     * @param ?Password $password `null` for a user without password: a password login is refused
     *     (`AuthResultEnum::ERROR_NO_PASSWORD_LOGIN_ACTIVE`, not counted), the other login methods work
     * @param list<string> $ipWhitelist IP addresses and ranges the user may log in from (see
     *     `IpValidator::isInWhitelist()`), empty for all
     */
    public function __construct(
        public readonly int $id,
        public readonly bool $isActive,
        public private(set) int $wrongPasswordAttempts,
        public private(set) ?DateTimeImmutable $lastWrongPasswordAttempt,
        private readonly AccessRightCollection $accessRightCollection,
        public private(set) ?Password $password,
        public readonly array $ipWhitelist,
    ) {}

    public function hasOneOfRights(AccessRightCollection $accessRightCollection): bool
    {
        if (!$this->isActive) {
            return false;
        }

        return $this->accessRightCollection->hasOneOfAccessRights(accessRightCollection: $accessRightCollection);
    }

    /**
     * The end of the lock-out: `$lockoutSeconds` after the last counted attempt once the user has
     * `$maxAllowedWrongPasswordAttempts`, doubled with every further attempt, at most `MAX_LOCKOUT_SECONDS`. `null` below
     * the limit or without a stored time of the last attempt.
     */
    public function getLockedUntil(int $maxAllowedWrongPasswordAttempts, int $lockoutSeconds): ?DateTimeImmutable
    {
        if ($lockoutSeconds < 1) {
            throw new InvalidArgumentException(message: 'The lock-out must last at least 1 second.');
        }
        $lastAttempt = $this->lastWrongPasswordAttempt;
        if ($this->wrongPasswordAttempts < $maxAllowedWrongPasswordAttempts || $lastAttempt === null) {
            return null;
        }
        $seconds = $this->getLockoutDuration(
            maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
            lockoutSeconds: $lockoutSeconds,
        );

        return $lastAttempt->add(interval: new DateInterval(duration: 'PT' . $seconds . 'S'));
    }

    /**
     * The seconds of the lock-out with the current attempts (at least `$lockoutSeconds`).
     */
    private function getLockoutDuration(int $maxAllowedWrongPasswordAttempts, int $lockoutSeconds): int
    {
        // Limited exponent: 2 ** 20 times any lock-out is longer than the maximum
        $exponent = clamp(value: $this->wrongPasswordAttempts - $maxAllowedWrongPasswordAttempts, min: 0, max: 20);

        return min($lockoutSeconds * 2 ** $exponent, AuthUser::MAX_LOCKOUT_SECONDS);
    }

    public function isLockedOut(
        int $maxAllowedWrongPasswordAttempts,
        int $lockoutSeconds,
        DateTimeImmutable $now,
    ): bool {
        $lockedUntil = $this->getLockedUntil(
            maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
            lockoutSeconds: $lockoutSeconds,
        );

        return $lockedUntil !== null && $now < $lockedUntil;
    }

    /**
     * Counts a password attempt in the database before the password is checked. `false` if the user is locked out
     * (`isLockedOut()`, also by a parallel request): the password must not be checked then. The database decides (see `dbRegisterWrongPasswordAttempt()`), so parallel requests cannot get more
     * attempts than the limit. The right password resets the counter (`resetWrongPasswordAttempts()`).
     */
    public function registerWrongPasswordAttempt(
        int $maxAllowedWrongPasswordAttempts,
        int $lockoutSeconds,
        DateTimeImmutable $now,
    ): bool {
        if (
            $this->isLockedOut(
                maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
                lockoutSeconds: $lockoutSeconds,
                now: $now,
            )
        ) {
            return false;
        }
        $lockoutDuration = $this->getLockoutDuration(
            maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
            lockoutSeconds: $lockoutSeconds,
        );
        if (
            !$this->dbRegisterWrongPasswordAttempt(
                maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
                lockedBefore: $now->sub(interval: new DateInterval(duration: 'PT' . $lockoutDuration . 'S')),
                attemptTime: $now,
            )
        ) {
            return false;
        }
        $this->wrongPasswordAttempts++;
        $this->lastWrongPasswordAttempt = $now;

        return true;
    }

    /**
     * Resets the counter after the right password (or the right second factor) and after a successful login.
     */
    public function resetWrongPasswordAttempts(): void
    {
        if ($this->wrongPasswordAttempts === 0 && $this->lastWrongPasswordAttempt === null) {
            return;
        }
        $this->dbResetWrongPasswordAttempts();
        $this->wrongPasswordAttempts = 0;
        $this->lastWrongPasswordAttempt = null;
    }

    /**
     * Atomically counts one attempt, only if the user is below the limit or the lock-out is over, in one statement
     * (all values as bound arguments):
     * `UPDATE users SET wrong_login_attempts = wrong_login_attempts + 1, last_wrong_login_attempt = :attemptTime
     * WHERE id = :id AND (wrong_login_attempts < :max OR last_wrong_login_attempt IS NULL
     * OR last_wrong_login_attempt <= :lockedBefore)`. Never read the counter first and write it afterwards: parallel
     * requests would all pass the check.
     *
     * @return bool `true` if the attempt was counted (one row changed), `false` if the user is locked out
     */
    abstract protected function dbRegisterWrongPasswordAttempt(
        int $maxAllowedWrongPasswordAttempts,
        DateTimeImmutable $lockedBefore,
        DateTimeImmutable $attemptTime,
    ): bool;

    /**
     * `UPDATE users SET wrong_login_attempts = 0, last_wrong_login_attempt = NULL WHERE id = ?`
     */
    abstract protected function dbResetWrongPasswordAttempts(): void;

    /**
     * Resets the wrong password attempts and stores the login.
     */
    public function confirmSuccessfulLogin(): int
    {
        $this->resetWrongPasswordAttempts();

        return $this->dbConfirmSuccessfulLogin();
    }

    /**
     * @return int The ID of the new login (`AuthSession::getAuthSessionId()`)
     */
    abstract protected function dbConfirmSuccessfulLogin(): int;

    /**
     * Stores a new hash of the password the user just logged in with: called by the `Authenticator` after a
     * successful password login if `Password::needsRehash()` says the stored hash is outdated.
     */
    public function rehashPassword(#[SensitiveParameter] string $rawPassword): void
    {
        $newPassword = Password::generateNew(rawPassword: $rawPassword);
        $this->dbUpdatePassword(newPassword: $newPassword);
        $this->password = $newPassword;
    }

    /**
     * Persists the new password hash (`Password::$salt` and `Password::$hash`). Does not change the wrong password
     * attempts.
     */
    abstract protected function dbUpdatePassword(Password $newPassword): void;
}
