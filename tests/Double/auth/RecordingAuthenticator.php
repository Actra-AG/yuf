<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Double\auth;

use actra\yuf\auth\Authenticator;
use actra\yuf\auth\AuthMethodEnum;
use actra\yuf\auth\AuthResultEnum;
use actra\yuf\auth\AuthSession;
use actra\yuf\auth\AuthUser;
use actra\yuf\auth\LoginRateLimit;
use actra\yuf\clock\FixedClock;
use actra\yuf\core\HttpRequest;
use DateTimeImmutable;
use Override;

/**
 * Records the arguments of `logAuthResult()`.
 */
final class RecordingAuthenticator extends Authenticator
{
    /**
     * @var list<array{userId: ?int, sessionId: string, ip: string, userName: string, authResult: AuthResultEnum}>
     */
    public array $loggedResults = [];
    public int $userLookups = 0;

    public function __construct(
        HttpRequest $httpRequest,
        AuthSession $authSession,
        private readonly ?AuthUser $authUser,
        int $maxAllowedWrongPasswordAttempts = 3,
        private readonly bool $credentialsAreValid = true,
        ?LoginRateLimit $loginRateLimit = null,
        string $now = TestAuthUser::NOW,
    ) {
        parent::__construct(
            httpRequest: $httpRequest,
            authSession: $authSession,
            maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
            loginRateLimit: $loginRateLimit,
            clock: new FixedClock(now: new DateTimeImmutable($now)),
        );
    }

    #[Override]
    protected function createAuthUserByUserName(string $userName): ?AuthUser
    {
        $this->userLookups++;

        return $this->authUser;
    }

    #[Override]
    protected function logAuthResult(
        ?int $userId,
        string $sessionId,
        string $ip,
        string $userName,
        AuthResultEnum $authResult,
    ): void {
        $this->loggedResults[] = [
            'userId' => $userId,
            'sessionId' => $sessionId,
            'ip' => $ip,
            'userName' => $userName,
            'authResult' => $authResult,
        ];
    }

    #[Override]
    protected function checkLoginCredentials(AuthUser $authUser): bool
    {
        if (!$this->credentialsAreValid) {
            $this->authResult = AuthResultEnum::ERROR_NO_PASSWORD;
        }

        return $this->credentialsAreValid;
    }

    public function otpLogin(string $userName): bool
    {
        return $this->doLogin(authMethod: AuthMethodEnum::OTP, userName: $userName, passwordToCheck: null);
    }

    public function verify(AuthMethodEnum $authMethod, string $userName, ?string $password): AuthResultEnum|AuthUser
    {
        return $this->verifyCredentials(authMethod: $authMethod, userName: $userName, password: $password);
    }

    public function loginVerified(AuthMethodEnum $authMethod, AuthUser $authUser, string $userName): bool
    {
        return $this->logInVerifiedUser(authMethod: $authMethod, authUser: $authUser, userName: $userName);
    }

    public function codeAttempt(string $userName, ?int $userId): bool
    {
        return $this->consumeCodeAttempt(userName: $userName, userId: $userId);
    }

    public function wrongCode(string $userName, ?int $userId): void
    {
        $this->rejectWrongCode(userName: $userName, userId: $userId);
    }
}
