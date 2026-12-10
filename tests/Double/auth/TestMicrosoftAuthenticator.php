<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Double\auth;

use actra\yuf\auth\AuthResultEnum;
use actra\yuf\auth\AuthSession;
use actra\yuf\auth\AuthUser;
use actra\yuf\auth\LoginRateLimit;
use actra\yuf\auth\MicrosoftAuthenticator;
use actra\yuf\clock\FixedClock;
use actra\yuf\core\HttpRequest;
use actra\yuf\core\ResponseSender;
use DateTimeImmutable;
use Override;

/**
 * A Microsoft login with one known user; exposes the token login.
 */
final class TestMicrosoftAuthenticator extends MicrosoftAuthenticator
{
    /** @var list<AuthResultEnum> */
    public array $loggedResults = [];
    /** @var list<list<string>> */
    public array $lookups = [];

    public function __construct(
        HttpRequest $httpRequest,
        AuthSession $authSession,
        string $logDirectory,
        string $cacheDirectory,
        private readonly ?AuthUser $authUser,
        RecordingSsoNonceCookieWriter $nonceCookieWriter,
        FakeMicrosoftTokenClient $tokenClient,
        ?LoginRateLimit $loginRateLimit = null,
        private readonly string $knownObjectId = '99999999-8888-7777-6666-555555555555',
        private readonly string $knownTenantId = '11111111-2222-3333-4444-555555555555',
    ) {
        parent::__construct(
            httpRequest: $httpRequest,
            authSession: $authSession,
            maxAllowedWrongPasswordAttempts: 3,
            loginRateLimit: $loginRateLimit,
            logDirectory: $logDirectory,
            cacheDirectory: $cacheDirectory,
            clock: new FixedClock(now: new DateTimeImmutable()),
            nonceCookieWriter: $nonceCookieWriter,
            tokenClient: $tokenClient,
        );
    }

    public function login(
        string $tenantId,
        string $clientId,
        string $clientSecret,
        string $redirectUri,
        string $code,
        string $state,
    ): bool {
        return $this->microsoftCodeLogin(
            tenantId: $tenantId,
            clientId: $clientId,
            clientSecret: $clientSecret,
            redirectUri: $redirectUri,
            code: $code,
            state: $state,
        );
    }

    public function redirect(
        string $tenantId,
        string $clientId,
        string $redirectUri,
        ResponseSender $responseSender,
    ): never {
        $this->redirectToMicrosoftLogin(
            tenantId: $tenantId,
            clientId: $clientId,
            redirectUri: $redirectUri,
            responseSender: $responseSender,
        );
    }

    #[Override]
    protected function findAuthUserByMicrosoftAccount(string $objectId, string $tenantId): ?AuthUser
    {
        $this->lookups[] = [$objectId, $tenantId];

        return $objectId === $this->knownObjectId && $tenantId === $this->knownTenantId ? $this->authUser : null;
    }

    #[Override]
    protected function createAuthUserByUserName(string $userName): ?AuthUser
    {
        // The email address of a token is never used to find a user
        $this->lookups[] = [$userName];

        return null;
    }

    #[Override]
    protected function logAuthResult(
        ?int $userId,
        string $sessionId,
        string $ip,
        string $userName,
        AuthResultEnum $authResult,
    ): void {
        $this->loggedResults[] = $authResult;
    }

    #[Override]
    protected function checkLoginCredentials(AuthUser $authUser): bool
    {
        return true;
    }
}
