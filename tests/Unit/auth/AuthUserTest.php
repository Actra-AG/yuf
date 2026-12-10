<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\auth;

use actra\yuf\auth\AccessRightCollection;
use actra\yuf\tests\Double\auth\AttemptCounter;
use actra\yuf\tests\Double\auth\TestAuthUser;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AuthUserTest extends TestCase
{
    public function testActiveUserHasTheRightsOfItsCollection(): void
    {
        $authUser = TestAuthUser::create(accessRights: ['read', 'write']);

        $this->assertTrue(
            $authUser->hasOneOfRights(
                accessRightCollection: AccessRightCollection::createFromStringArray(input: ['write']),
            ),
        );
        $this->assertFalse(
            $authUser->hasOneOfRights(
                accessRightCollection: AccessRightCollection::createFromStringArray(input: ['admin']),
            ),
        );
    }

    public function testInactiveUserHasNoRights(): void
    {
        $authUser = TestAuthUser::create(accessRights: ['read'], isActive: false);

        $this->assertFalse(
            $authUser->hasOneOfRights(
                accessRightCollection: AccessRightCollection::createFromStringArray(input: ['read']),
            ),
        );
    }

    public function testRegisteredAttemptIsCountedInTheDatabaseAndInTheUser(): void
    {
        $authUser = TestAuthUser::create(accessRights: [], wrongPasswordAttempts: 1);
        $now = AuthUserTest::at(time: '12:05:00');

        $isRegistered = AuthUserTest::register(authUser: $authUser, now: $now);

        $this->assertTrue($isRegistered);
        $this->assertSame(2, $authUser->wrongPasswordAttempts);
        $this->assertEquals($now, $authUser->lastWrongPasswordAttempt);
        $this->assertSame(1, $authUser->registerCalls);
    }

    public function testAttemptAtTheLimitIsRefusedAndTheUserIsLocked(): void
    {
        $counter = new AttemptCounter(value: 3, lastAttempt: AuthUserTest::at(time: '12:00:00'));
        // Loaded before a parallel request counted the last attempt
        $authUser = TestAuthUser::create(accessRights: [], wrongPasswordAttempts: 2, counter: $counter);

        $isRegistered = AuthUserTest::register(authUser: $authUser, now: AuthUserTest::at(time: '12:00:01'));

        $this->assertFalse($isRegistered);
        $this->assertSame(2, $authUser->wrongPasswordAttempts);
        $this->assertSame(3, $counter->value);
    }

    public function testLockedUserIsRefusedWithoutDatabaseCall(): void
    {
        $authUser = TestAuthUser::create(accessRights: [], wrongPasswordAttempts: 3);

        $this->assertFalse(AuthUserTest::register(authUser: $authUser, now: AuthUserTest::at(time: '12:14:59')));
        $this->assertSame(0, $authUser->registerCalls);
    }

    public function testLockOutEndsAfterTheLockoutSecondsAndAllowsOneMoreAttempt(): void
    {
        $authUser = TestAuthUser::create(accessRights: [], wrongPasswordAttempts: 3);
        $now = AuthUserTest::at(time: '12:15:00');

        $this->assertFalse(
            $authUser->isLockedOut(maxAllowedWrongPasswordAttempts: 3, lockoutSeconds: 900, now: $now),
        );
        $this->assertTrue(AuthUserTest::register(authUser: $authUser, now: $now));
        $this->assertSame(4, $authUser->wrongPasswordAttempts);
        // The next lock-out lasts twice as long
        $this->assertEquals(
            AuthUserTest::at(time: '12:45:00'),
            $authUser->getLockedUntil(maxAllowedWrongPasswordAttempts: 3, lockoutSeconds: 900),
        );
        $this->assertFalse(AuthUserTest::register(authUser: $authUser, now: AuthUserTest::at(time: '12:44:59')));
    }

    public function testLockOutDoublesAndIsLimitedToOneDay(): void
    {
        $lockedUntil = static fn(int $attempts): ?DateTimeImmutable => TestAuthUser::create(
            accessRights: [],
            wrongPasswordAttempts: $attempts,
        )->getLockedUntil(maxAllowedWrongPasswordAttempts: 3, lockoutSeconds: 900);

        $this->assertNull($lockedUntil(2));
        $this->assertEquals(AuthUserTest::at(time: '12:15:00'), $lockedUntil(3));
        $this->assertEquals(AuthUserTest::at(time: '13:00:00'), $lockedUntil(5));
        $this->assertEquals(new DateTimeImmutable('2026-01-02 12:00:00'), $lockedUntil(10));
        $this->assertEquals(new DateTimeImmutable('2026-01-02 12:00:00'), $lockedUntil(PHP_INT_MAX));
    }

    public function testUserAtTheLimitWithoutTimeOfTheLastAttemptIsNotLocked(): void
    {
        // A row from before the time of the last attempt was stored
        $authUser = TestAuthUser::create(accessRights: [], wrongPasswordAttempts: 5, hasLastWrongPasswordAttempt: false);

        $this->assertNull($authUser->getLockedUntil(maxAllowedWrongPasswordAttempts: 3, lockoutSeconds: 900));
        $this->assertTrue(AuthUserTest::register(authUser: $authUser, now: AuthUserTest::at(time: '12:00:00')));
        $this->assertSame(6, $authUser->wrongPasswordAttempts);
        $this->assertTrue(
            $authUser->isLockedOut(
                maxAllowedWrongPasswordAttempts: 3,
                lockoutSeconds: 900,
                now: AuthUserTest::at(time: '12:00:01'),
            ),
        );
    }

    public function testResetSetsTheAttemptsToZero(): void
    {
        $counter = new AttemptCounter(value: 2, lastAttempt: AuthUserTest::at(time: '12:00:00'));
        $authUser = TestAuthUser::create(accessRights: [], wrongPasswordAttempts: 2, counter: $counter);

        $authUser->resetWrongPasswordAttempts();

        $this->assertSame(0, $authUser->wrongPasswordAttempts);
        $this->assertNull($authUser->lastWrongPasswordAttempt);
        $this->assertSame(0, $counter->value);
        $this->assertNull($counter->lastAttempt);
    }

    public function testResetWithoutAttemptsNeedsNoDatabaseCall(): void
    {
        $authUser = TestAuthUser::create(accessRights: []);

        $authUser->resetWrongPasswordAttempts();

        $this->assertSame(0, $authUser->resetCalls);
    }

    public function testSuccessfulLoginResetsTheAttempts(): void
    {
        $authUser = TestAuthUser::create(accessRights: [], wrongPasswordAttempts: 2);

        $authUser->confirmSuccessfulLogin();

        $this->assertSame(0, $authUser->wrongPasswordAttempts);
        $this->assertSame(1, $authUser->resetCalls);
        $this->assertSame(1, $authUser->confirmCalls);
    }

    public function testLockoutOfZeroSecondsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TestAuthUser::create(accessRights: [])->getLockedUntil(maxAllowedWrongPasswordAttempts: 3, lockoutSeconds: 0);
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01 ' . $time);
    }

    private static function register(TestAuthUser $authUser, DateTimeImmutable $now): bool
    {
        return $authUser->registerWrongPasswordAttempt(
            maxAllowedWrongPasswordAttempts: 3,
            lockoutSeconds: 900,
            now: $now,
        );
    }

    public function testRehashStoresAndKeepsTheNewPassword(): void
    {
        $authUser = TestAuthUser::create(accessRights: []);
        $oldPassword = $authUser->password;

        $authUser->rehashPassword(rawPassword: 'new secret');

        $this->assertNotSame($oldPassword, $authUser->password);
        $this->assertSame($authUser->password, $authUser->storedPassword);
        $this->assertNotNull($authUser->password);
        $this->assertTrue($authUser->password->isValid(rawPassword: 'new secret'));
        $this->assertSame(0, $authUser->wrongPasswordAttempts);
    }
}
