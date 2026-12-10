<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\auth;

use actra\yuf\auth\AuthResultEnum;
use actra\yuf\auth\AuthSession;
use actra\yuf\auth\LoginRateLimit;
use actra\yuf\auth\SsoLoginCookie;
use actra\yuf\auth\SsoLoginState;
use actra\yuf\clock\FixedClock;
use actra\yuf\core\RecordingResponseSender;
use actra\yuf\core\ResponseSender;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\security\RateLimit;
use actra\yuf\security\RateLimiter;
use actra\yuf\security\RateLimitFailModeEnum;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\NativeSessionStorage;
use actra\yuf\session\Session;
use actra\yuf\tests\Double\auth\FakeMicrosoftTokenClient;
use actra\yuf\tests\Double\auth\RecordingSsoNonceCookieWriter;
use actra\yuf\tests\Double\auth\TestAuthUser;
use actra\yuf\tests\Double\auth\TestJwtIssuer;
use actra\yuf\tests\Double\auth\TestMicrosoftAuthenticator;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use actra\yuf\tests\Double\core\RecordingLogger;
use actra\yuf\tests\Double\session\NonStartingSessionHandler;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\TestCase;

/**
 * The Microsoft login with code flow and PKCE (the token endpoint is a fake, the signing key comes from the cache
 * directory, no network). The token is issued for the current time of the test process, so the default clock of the
 * token applies.
 */
final class MicrosoftAuthenticatorTest extends TestCase
{
    private const string TENANT_ID = '11111111-2222-3333-4444-555555555555';
    private const string CLIENT_ID = 'client-id';
    private const string CLIENT_SECRET = 'client-secret-value';
    private const string STATE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const string NONCE = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
    private const string CODE_VERIFIER = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';
    private const string LOGIN_COOKIE = MicrosoftAuthenticatorTest::STATE . '.' . MicrosoftAuthenticatorTest::NONCE
        . '.' . MicrosoftAuthenticatorTest::CODE_VERIFIER;
    private const string CODE = 'authorization-code-value';
    private const string OBJECT_ID = '99999999-8888-7777-6666-555555555555';
    private const string REDIRECT_URI = 'https://example.com/sso/callback';

    private string $directory;
    private TestJwtIssuer $issuer;
    private AuthSession $authSession;
    private RecordingSsoNonceCookieWriter $cookieWriter;
    private FakeMicrosoftTokenClient $tokenClient;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yuf-sso-auth-test-'
            . bin2hex(string: random_bytes(length: 8)) . DIRECTORY_SEPARATOR;
        mkdir(directory: $this->directory . 'cache', recursive: true);
        mkdir(directory: $this->directory . 'log');
        $this->issuer = new TestJwtIssuer();
        file_put_contents(
            filename: $this->directory . 'cache' . DIRECTORY_SEPARATOR . 'ssoMicrosoftKeys-'
            . MicrosoftAuthenticatorTest::TENANT_ID . '.json',
            data: $this->issuer->createKeySetJson(),
        );
        $this->authSession = new AuthSession(session: new Session(storage: new ArraySessionStorage()));
        $this->cookieWriter = new RecordingSsoNonceCookieWriter();
        $this->tokenClient = new FakeMicrosoftTokenClient();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->removeDirectory(path: rtrim(string: $this->directory, characters: DIRECTORY_SEPARATOR));
    }

    private function removeDirectory(string $path): void
    {
        $entries = scandir(directory: $path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir(filename: $path . DIRECTORY_SEPARATOR . $entry)
                ? $this->removeDirectory(path: $path . DIRECTORY_SEPARATOR . $entry)
                : unlink(filename: $path . DIRECTORY_SEPARATOR . $entry);
        }
        rmdir(directory: $path);
    }

    /**
     * @param ?string $loginCookie The login cookie of the request, `null` for none
     */
    private function createAuthenticator(
        ?string $loginCookie = MicrosoftAuthenticatorTest::LOGIN_COOKIE,
        ?LoginRateLimit $loginRateLimit = null,
    ): TestMicrosoftAuthenticator {
        $cookieName = SsoLoginCookie::getName(redirectUri: MicrosoftAuthenticatorTest::REDIRECT_URI);

        return new TestMicrosoftAuthenticator(
            httpRequest: HttpRequestFactory::create(cookies: $loginCookie === null ? [] : [$cookieName => $loginCookie]),
            authSession: $this->authSession,
            logDirectory: $this->directory . 'log' . DIRECTORY_SEPARATOR,
            cacheDirectory: $this->directory . 'cache',
            authUser: TestAuthUser::create(accessRights: []),
            nonceCookieWriter: $this->cookieWriter,
            tokenClient: $this->tokenClient,
            loginRateLimit: $loginRateLimit,
        );
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function createIdToken(array $changes = []): string
    {
        $now = time();

        return $this->issuer->createJwt(payload: $changes + [
            'nbf' => $now - 10,
            'iat' => $now - 10,
            'exp' => $now + 3600,
            'aud' => MicrosoftAuthenticatorTest::CLIENT_ID,
            'tid' => MicrosoftAuthenticatorTest::TENANT_ID,
            'iss' => 'https://login.microsoftonline.com/' . MicrosoftAuthenticatorTest::TENANT_ID . '/v2.0',
            'nonce' => MicrosoftAuthenticatorTest::NONCE,
            'oid' => MicrosoftAuthenticatorTest::OBJECT_ID,
            'email' => 'user@example.org',
        ]);
    }

    private function login(
        TestMicrosoftAuthenticator $authenticator,
        string $idToken,
        string $state = MicrosoftAuthenticatorTest::STATE,
        string $code = MicrosoftAuthenticatorTest::CODE,
        string $tenantId = MicrosoftAuthenticatorTest::TENANT_ID,
    ): bool {
        $this->tokenClient->idToken = $idToken;

        return $authenticator->login(
            tenantId: $tenantId,
            clientId: MicrosoftAuthenticatorTest::CLIENT_ID,
            clientSecret: MicrosoftAuthenticatorTest::CLIENT_SECRET,
            redirectUri: MicrosoftAuthenticatorTest::REDIRECT_URI,
            code: $code,
            state: $state,
        );
    }

    public function testValidTokenLogsTheUserInByObjectIdAndTenantId(): void
    {
        $authenticator = $this->createAuthenticator();

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $this->createIdToken());

        $this->assertTrue($loggedIn);
        $this->assertSame(AuthResultEnum::SUCCESSFUL_MICROSOFT_LOGIN, $authenticator->authResult);
        $this->assertTrue($this->authSession->isLoggedIn());
        $this->assertSame(
            [[MicrosoftAuthenticatorTest::OBJECT_ID, MicrosoftAuthenticatorTest::TENANT_ID]],
            $authenticator->lookups,
        );
    }

    public function testEmailClaimDoesNotIdentifyTheUser(): void
    {
        $authenticator = $this->createAuthenticator();
        // The mail address of a known user, another account
        $idToken = $this->createIdToken(
            changes: ['oid' => '00000000-0000-0000-0000-000000000001', 'email' => 'user@example.org'],
        );

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $idToken);

        $this->assertFalse($loggedIn);
        $this->assertSame(AuthResultEnum::ERROR_UNKNOWN_USER_NAME, $authenticator->authResult);
        $this->assertSame(
            [['00000000-0000-0000-0000-000000000001', MicrosoftAuthenticatorTest::TENANT_ID]],
            $authenticator->lookups,
        );
        $this->assertFalse($this->authSession->isLoggedIn());
    }

    public function testUnknownAccountIsLoggedLikeAnUnknownUser(): void
    {
        $authenticator = $this->createAuthenticator();

        $loggedIn = $this->login(
            authenticator: $authenticator,
            idToken: $this->createIdToken(changes: ['oid' => '00000000-0000-0000-0000-000000000001']),
        );

        $this->assertFalse($loggedIn);
        $this->assertSame([AuthResultEnum::ERROR_UNKNOWN_USER_NAME], $authenticator->loggedResults);
    }

    public function testCallbacksAreLimitedPerClientBeforeMicrosoftIsAsked(): void
    {
        $loginRateLimit = new LoginRateLimit(
            rateLimiter: new RateLimiter(
                directory: $this->directory . 'cache',
                secret: str_repeat(string: 's', times: 32),
                clock: new FixedClock(now: new DateTimeImmutable()),
                purgeProbabilityPercent: 0,
            ),
            failMode: RateLimitFailModeEnum::CLOSED,
            logger: new RecordingLogger(),
            clientLimits: [new RateLimit(maxHits: 1, windowSeconds: 900)],
        );
        $unknownAccount = $this->createIdToken(changes: ['oid' => '00000000-0000-0000-0000-000000000001']);
        $this->login(authenticator: $this->createAuthenticator(loginRateLimit: $loginRateLimit), idToken: $unknownAccount);
        $authenticator = $this->createAuthenticator(loginRateLimit: $loginRateLimit);

        $this->assertFalse($this->login(authenticator: $authenticator, idToken: $this->createIdToken()));

        $this->assertSame(AuthResultEnum::ERROR_RATE_LIMITED, $authenticator->authResult);
        $this->assertCount(1, $this->tokenClient->requests);
    }

    public function testCodeIsRedeemedWithTheCodeVerifierOfTheCookie(): void
    {
        $this->login(authenticator: $this->createAuthenticator(), idToken: $this->createIdToken());

        $this->assertSame(
            [
                [
                    'tenantId' => MicrosoftAuthenticatorTest::TENANT_ID,
                    'clientId' => MicrosoftAuthenticatorTest::CLIENT_ID,
                    'clientSecret' => MicrosoftAuthenticatorTest::CLIENT_SECRET,
                    'code' => MicrosoftAuthenticatorTest::CODE,
                    'redirectUri' => MicrosoftAuthenticatorTest::REDIRECT_URI,
                    'codeVerifier' => MicrosoftAuthenticatorTest::CODE_VERIFIER,
                ],
            ],
            $this->tokenClient->requests,
        );
    }

    public function testLoginCookieOfTheCallbackIsDeletedOnSuccess(): void
    {
        $this->login(authenticator: $this->createAuthenticator(), idToken: $this->createIdToken());

        $this->assertSame(
            [SsoLoginCookie::getName(redirectUri: MicrosoftAuthenticatorTest::REDIRECT_URI)],
            $this->cookieWriter->deletedCookies,
        );
    }

    public function testAnotherStateFailsTheLoginWithoutRedeemingTheCode(): void
    {
        $authenticator = $this->createAuthenticator();

        $loggedIn = $this->login(
            authenticator: $authenticator,
            idToken: $this->createIdToken(),
            state: str_repeat(string: 'f', times: 64),
        );

        $this->assertFalse($loggedIn);
        $this->assertSame(AuthResultEnum::FAILED_SSO_LOGIN, $authenticator->authResult);
        $this->assertSame([], $this->tokenClient->requests);
        $this->assertCount(1, $this->cookieWriter->deletedCookies);
        $this->assertStringContainsString('Invalid state', $this->readLog());
    }

    public function testMissingCodeFailsTheLoginWithoutAskingMicrosoft(): void
    {
        $authenticator = $this->createAuthenticator();

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $this->createIdToken(), code: '');

        $this->assertFalse($loggedIn);
        $this->assertSame([], $this->tokenClient->requests);
    }

    public function testRejectedCodeFailsTheLoginAndIsLoggedWithoutCodeAndSecret(): void
    {
        $authenticator = $this->createAuthenticator();
        $this->tokenClient->exception = new UnauthorizedException(message: 'Microsoft rejected the code: invalid_grant');

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $this->createIdToken());

        $this->assertFalse($loggedIn);
        $this->assertSame(AuthResultEnum::FAILED_SSO_LOGIN, $authenticator->authResult);
        $log = $this->readLog();
        $this->assertStringContainsString('Microsoft rejected the code: invalid_grant', $log);
        $this->assertStringNotContainsString(MicrosoftAuthenticatorTest::CODE, $log);
        $this->assertStringNotContainsString(MicrosoftAuthenticatorTest::CLIENT_SECRET, $log);
        $this->assertStringNotContainsString(MicrosoftAuthenticatorTest::CODE_VERIFIER, $log);
    }

    public function testNonceCookieIsDeletedWhenTheTokenDoesNotVerify(): void
    {
        $authenticator = $this->createAuthenticator();

        $loggedIn = $this->login(
            authenticator: $authenticator,
            idToken: $this->createIdToken(changes: ['aud' => 'other-client']),
        );

        $this->assertFalse($loggedIn);
        $this->assertCount(1, $this->cookieWriter->deletedCookies);
    }

    public function testTokenWithoutNonceCookieFailsTheLogin(): void
    {
        $authenticator = $this->createAuthenticator(loginCookie: null);

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $this->createIdToken());

        $this->assertFalse($loggedIn);
        $this->assertSame(AuthResultEnum::FAILED_SSO_LOGIN, $authenticator->authResult);
        $this->assertSame([], $authenticator->lookups);
        $this->assertStringContainsString('Missing SSO login cookie', $this->readLog());
    }

    /**
     * The callback accepts form posts from other sites (`acceptsCrossSitePost`): a post without the nonce cookie of this
     * browser has no session cookie either, a session started for it would replace the one of the browser.
     */
    public function testTokenWithoutNonceCookieDoesNotStartTheSession(): void
    {
        $sessionHandler = new NonStartingSessionHandler();
        $this->authSession = new AuthSession(
            session: new Session(storage: new NativeSessionStorage(sessionHandler: $sessionHandler)),
        );
        $authenticator = $this->createAuthenticator(loginCookie: null);

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $this->createIdToken());

        $this->assertFalse($loggedIn);
        $this->assertSame(0, $sessionHandler->starts);
    }

    public function testTokenWithAnEmptyNonceAndNoCookieFailsTheLogin(): void
    {
        $authenticator = $this->createAuthenticator(loginCookie: null);

        $idToken = $this->createIdToken(changes: ['nonce' => '']);

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $idToken);

        $this->assertFalse($loggedIn);
        $this->assertFalse($this->authSession->isLoggedIn());
    }

    public function testTokenWithAnEmptyNonceAndAnEmptyCookieFailsTheLogin(): void
    {
        $authenticator = $this->createAuthenticator(loginCookie: '');

        $idToken = $this->createIdToken(changes: ['nonce' => '']);

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $idToken);

        $this->assertFalse($loggedIn);
        $this->assertFalse($this->authSession->isLoggedIn());
    }

    public function testTokenWithAnotherNonceThanTheCookieFailsTheLogin(): void
    {
        $authenticator = $this->createAuthenticator();
        $idToken = $this->createIdToken(changes: ['nonce' => str_repeat(string: 'f', times: 64)]);

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $idToken);

        $this->assertFalse($loggedIn);
        $this->assertSame(AuthResultEnum::FAILED_SSO_LOGIN, $authenticator->authResult);
    }

    public function testTokenThatDoesNotVerifyFailsTheLoginAndIsLoggedWithoutTokenAndNonce(): void
    {
        $authenticator = $this->createAuthenticator();
        $idToken = $this->createIdToken(changes: ['aud' => 'other-client']);

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $idToken);

        $this->assertFalse($loggedIn);
        $this->assertSame(AuthResultEnum::FAILED_SSO_LOGIN, $authenticator->authResult);
        $this->assertFalse($this->authSession->isLoggedIn());
        $log = $this->readLog();
        $this->assertStringContainsString('UnauthorizedException: Missing or invalid aud', $log);
        $this->assertStringNotContainsString($idToken, $log);
        $this->assertStringNotContainsString(MicrosoftAuthenticatorTest::NONCE, $log);
        $this->assertStringNotContainsString('user@example.org', $log);
    }

    public function testInvalidTenantIdFailsTheLogin(): void
    {
        $authenticator = $this->createAuthenticator();

        $loggedIn = $this->login(authenticator: $authenticator, idToken: $this->createIdToken(), tenantId: '../etc');

        $this->assertFalse($loggedIn);
        $this->assertSame(AuthResultEnum::FAILED_SSO_LOGIN, $authenticator->authResult);
        $this->assertSame([], $this->tokenClient->requests);
    }

    public function testRedirectSendsTheSecretsInTheCookieAndOnlyStateNonceAndChallengeToMicrosoft(): void
    {
        $authenticator = $this->createAuthenticator();

        $response = RecordingResponseSender::capture(
            action: fn(ResponseSender $sender) => $authenticator->redirect(
                tenantId: MicrosoftAuthenticatorTest::TENANT_ID,
                clientId: MicrosoftAuthenticatorTest::CLIENT_ID,
                redirectUri: MicrosoftAuthenticatorTest::REDIRECT_URI,
                responseSender: $sender,
            ),
        );

        $this->assertCount(1, $this->cookieWriter->setCookies);
        $cookie = $this->cookieWriter->setCookies[0];
        $this->assertSame(SsoLoginCookie::getName(redirectUri: MicrosoftAuthenticatorTest::REDIRECT_URI), $cookie['name']);
        $this->assertSame(600, $cookie['maxAge']);
        $loginState = SsoLoginState::fromCookieValue(value: $cookie['value']);
        $this->assertNotNull($loginState);
        $location = $response->getHeader(key: 'Location');
        $this->assertNotNull($location);
        parse_str(string: (string) parse_url(url: $location, component: PHP_URL_QUERY), result: $query);
        $this->assertSame(
            [
                'client_id' => MicrosoftAuthenticatorTest::CLIENT_ID,
                'response_type' => 'code',
                'redirect_uri' => MicrosoftAuthenticatorTest::REDIRECT_URI,
                'response_mode' => 'form_post',
                'scope' => 'openid',
                'state' => $loginState->state,
                'nonce' => $loginState->nonce,
                'code_challenge' => $loginState->getCodeChallenge(),
                'code_challenge_method' => 'S256',
            ],
            $query,
        );
        $this->assertStringNotContainsString($loginState->codeVerifier, $location);
    }

    public function testRedirectCreatesANewNonceEveryTime(): void
    {
        for ($request = 0; $request < 2; $request++) {
            RecordingResponseSender::capture(
                action: fn(ResponseSender $sender) => $this->createAuthenticator()->redirect(
                    tenantId: MicrosoftAuthenticatorTest::TENANT_ID,
                    clientId: MicrosoftAuthenticatorTest::CLIENT_ID,
                    redirectUri: MicrosoftAuthenticatorTest::REDIRECT_URI,
                    responseSender: $sender,
                ),
            );
        }

        $values = array_column(array: $this->cookieWriter->setCookies, column_key: 'value');
        $this->assertCount(2, $values);
        $this->assertCount(2, array_unique(array: $values));
    }

    private function readLog(): string
    {
        $content = '';
        $paths = glob(pattern: $this->directory . 'log/ssoMicrosoft/*/*/*/*.log');
        foreach ($paths === false ? [] : $paths as $path) {
            $content .= file_get_contents(filename: $path);
        }

        return $content;
    }
}
