<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Double\auth;

use actra\yuf\auth\AccessRightCollection;
use actra\yuf\auth\AuthUser;
use actra\yuf\auth\Password;
use DateTimeImmutable;
use Override;

final class TestAuthUser extends AuthUser
{
    /** The time of `RecordingAuthenticator`, and of the last wrong attempt of a created user with attempts */
    public const string NOW = '2026-01-01 12:00:00';

    public int $registerCalls = 0;
    public int $resetCalls = 0;
    public int $confirmCalls = 0;
    public ?Password $storedPassword = null;

    /**
     * @param list<string> $ipWhitelist
     */
    private function __construct(
        private readonly AttemptCounter $counter,
        int $id,
        bool $isActive,
        int $wrongPasswordAttempts,
        ?DateTimeImmutable $lastWrongPasswordAttempt,
        AccessRightCollection $accessRightCollection,
        ?Password $password,
        array $ipWhitelist,
    ) {
        parent::__construct(
            id: $id,
            isActive: $isActive,
            wrongPasswordAttempts: $wrongPasswordAttempts,
            lastWrongPasswordAttempt: $lastWrongPasswordAttempt,
            accessRightCollection: $accessRightCollection,
            password: $password,
            ipWhitelist: $ipWhitelist,
        );
    }

    /**
     * @param list<string> $accessRights
     * @param list<string> $ipWhitelist
     * @param ?AttemptCounter $counter The counter of the "database" row; several users with the same counter are
     *     the same user in parallel requests (default: an own counter that starts with `$wrongPasswordAttempts`)
     * @param ?DateTimeImmutable $lastWrongPasswordAttempt default: `NOW` if there are attempts and
     *     `$hasLastWrongPasswordAttempt`
     */
    public static function create(
        array $accessRights,
        bool $isActive = true,
        int $wrongPasswordAttempts = 0,
        array $ipWhitelist = [],
        ?Password $password = null,
        bool $hasPassword = true,
        ?AttemptCounter $counter = null,
        ?DateTimeImmutable $lastWrongPasswordAttempt = null,
        bool $hasLastWrongPasswordAttempt = true,
    ): TestAuthUser {
        if ($hasLastWrongPasswordAttempt && $wrongPasswordAttempts > 0) {
            $lastWrongPasswordAttempt ??= new DateTimeImmutable(TestAuthUser::NOW);
        }

        return new TestAuthUser(
            counter: $counter ?? new AttemptCounter(
                value: $wrongPasswordAttempts,
                lastAttempt: $lastWrongPasswordAttempt,
            ),
            id: 1,
            isActive: $isActive,
            wrongPasswordAttempts: $wrongPasswordAttempts,
            lastWrongPasswordAttempt: $lastWrongPasswordAttempt,
            accessRightCollection: AccessRightCollection::createFromStringArray(input: $accessRights),
            password: $hasPassword ? $password ?? Password::generateNew(rawPassword: 'test') : null,
            ipWhitelist: $ipWhitelist,
        );
    }

    #[Override]
    protected function dbRegisterWrongPasswordAttempt(
        int $maxAllowedWrongPasswordAttempts,
        DateTimeImmutable $lockedBefore,
        DateTimeImmutable $attemptTime,
    ): bool {
        $this->registerCalls++;
        // The conditional UPDATE of the project
        $lastAttempt = $this->counter->lastAttempt;
        if (
            $this->counter->value >= $maxAllowedWrongPasswordAttempts
            && $lastAttempt !== null
            && $lastAttempt > $lockedBefore
        ) {
            return false;
        }
        $this->counter->value++;
        $this->counter->lastAttempt = $attemptTime;

        return true;
    }

    #[Override]
    protected function dbResetWrongPasswordAttempts(): void
    {
        $this->resetCalls++;
        $this->counter->value = 0;
        $this->counter->lastAttempt = null;
    }

    #[Override]
    protected function dbConfirmSuccessfulLogin(): int
    {
        $this->confirmCalls++;

        return 0;
    }

    #[Override]
    protected function dbUpdatePassword(Password $newPassword): void
    {
        $this->storedPassword = $newPassword;
    }
}
