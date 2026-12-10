<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\auth;

use actra\yuf\clock\Clock;
use actra\yuf\common\LogFile;
use actra\yuf\core\HttpRequest;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\NativeResponseSender;
use actra\yuf\core\ResponseSender;
use actra\yuf\exception\UnauthorizedException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Extension point: the login with a Microsoft account (OpenID Connect authorization code flow with PKCE). A project
 * class extends it, redirects the user with `redirectToMicrosoftLogin()` and calls `microsoftCodeLogin()` in the
 * callback that receives the posted `code` and `state`, and finds the user by the account
 * (`findAuthUserByMicrosoftAccount()`).
 *
 * The user is identified by the object ID and the tenant ID of the ID token (claims `oid` and `tid`), never by the
 * email address, which the user or a tenant administrator can change. yuf creates `state`, nonce and PKCE code
 * verifier of the request, keeps them in its own short-lived `__Host-` cookie (`SsoLoginCookie`) and deletes it when
 * the provider posts back: the project stores none of them, and the session cookie keeps its `SameSite` setting. The
 * code is redeemed with the client secret and the code verifier at the token endpoint of the tenant. A failure is
 * logged (message only, never the code, the token or a secret) and the login fails.
 */
abstract class MicrosoftAuthenticator extends Authenticator
{
    /** Longer codes are refused without asking Microsoft (they are about 1 KB) */
    private const int MAX_CODE_LENGTH = 8192;

    private readonly SsoLoginCookie $loginCookie;

    /**
     * @param string $logDirectory The log directory of the project (`Core::$logDirectory`, with trailing slash)
     * @param string $cacheDirectory A writable directory for the cache of the signing keys of Microsoft
     * @param Clock $clock Checks the validity period of the ID token; also the time of the lock-out
     * @param int $lockoutSeconds See `Authenticator::__construct()`
     * @param MicrosoftTokenClient $tokenClient Redeems the code (a seam for tests)
     */
    protected function __construct(
        HttpRequest $httpRequest,
        AuthSession $authSession,
        int $maxAllowedWrongPasswordAttempts,
        ?LoginRateLimit $loginRateLimit,
        private readonly string $logDirectory,
        private readonly string $cacheDirectory,
        private readonly Clock $clock,
        SsoNonceCookieWriter $nonceCookieWriter = new NativeSsoNonceCookieWriter(),
        int $lockoutSeconds = 900,
        private readonly MicrosoftTokenClient $tokenClient = new MicrosoftTokenEndpoint(),
    ) {
        parent::__construct(
            httpRequest: $httpRequest,
            authSession: $authSession,
            maxAllowedWrongPasswordAttempts: $maxAllowedWrongPasswordAttempts,
            loginRateLimit: $loginRateLimit,
            clock: $clock,
            lockoutSeconds: $lockoutSeconds,
        );
        $this->loginCookie = new SsoLoginCookie(httpRequest: $httpRequest, cookieWriter: $nonceCookieWriter);
    }

    /**
     * Sends a cookie with the secrets of a new login and redirects the user to Microsoft.
     *
     * @param string $redirectUri The callback URI registered at Microsoft (the page that calls `microsoftCodeLogin()`):
     *     the name of the cookie depends on its path
     *
     * @throws LogicException if the user is already logged in
     * @throws InvalidArgumentException if the tenant ID is not a GUID or a domain name, or the redirect URI has no
     *     absolute path
     */
    protected function redirectToMicrosoftLogin(
        string $tenantId,
        string $clientId,
        string $redirectUri,
        ResponseSender $responseSender = new NativeResponseSender(),
    ): never {
        if ($this->authSession->isLoggedIn()) {
            throw new LogicException(message: 'User is already logged in');
        }
        MicrosoftTenantId::assertValid(tenantId: $tenantId);
        HttpResponse::redirectAndExit(
            relativeOrAbsoluteUri: MicrosoftLoginUri::create(
                tenantId: $tenantId,
                clientId: $clientId,
                redirectUri: $redirectUri,
                loginState: $this->loginCookie->issue(redirectUri: $redirectUri),
            ),
            httpRequest: $this->httpRequest,
            responseSender: $responseSender,
        );
    }

    /**
     * Checks the posted `state` against the cookie of the request (deleted in every case, so its secrets are used
     * once), counts the attempt per client IP address (`LoginRateLimit`, `ERROR_RATE_LIMITED`), redeems the code with
     * the PKCE code verifier, verifies the ID token (nonce of the cookie), finds the user
     * of the account and logs in. A callback without the cookie of this browser fails.
     *
     * @param string $clientSecret A client secret of the app registration (never in the code: environment settings)
     * @param string $redirectUri The URI of `redirectToMicrosoftLogin()`
     * @param string $code The posted `code` (`''` if missing, e.g. the posted `error` of a cancelled login)
     * @param string $state The posted `state` (`''` if missing)
     *
     * @throws LogicException if this authenticator rejected a user or logged one in already, or the user is already
     *     logged in
     */
    protected function microsoftCodeLogin(
        string $tenantId,
        string $clientId,
        #[SensitiveParameter]
        string $clientSecret,
        string $redirectUri,
        #[SensitiveParameter]
        string $code,
        #[SensitiveParameter]
        string $state,
    ): bool {
        // The session is touched only after the cookie of this browser is checked: a form post of another site has no
        // session cookie, a session started for it would replace the one of the browser
        $this->assertNotExecutedYet();
        try {
            MicrosoftTenantId::assertValid(tenantId: $tenantId);
            $loginState = $this->loginCookie->consume(redirectUri: $redirectUri);
            if (!$loginState->hasState(state: $state)) {
                throw new UnauthorizedException(message: 'Invalid state');
            }
            if ($code === '' || strlen(string: $code) > MicrosoftAuthenticator::MAX_CODE_LENGTH) {
                throw new UnauthorizedException(message: 'Missing or invalid code');
            }
            // Every redemption waits for Microsoft: counted per client IP address, like a login
            if (!$this->consumeClientAttempt()) {
                return false;
            }
            $idToken = new MicrosoftIdToken(
                tenantId: $tenantId,
                clientId: $clientId,
                ssoNonce: $loginState->nonce,
                jwtString: $this->tokenClient->redeemCode(
                    tenantId: $tenantId,
                    clientId: $clientId,
                    clientSecret: $clientSecret,
                    code: $code,
                    redirectUri: $redirectUri,
                    codeVerifier: $loginState->codeVerifier,
                ),
                cacheDirectory: $this->cacheDirectory,
                clock: $this->clock,
            );
        } catch (UnauthorizedException|InvalidArgumentException|RuntimeException $exception) {
            $this->logFailure(exception: $exception);
            $this->authResult = AuthResultEnum::FAILED_SSO_LOGIN;

            return false;
        }
        $this->assertNotLoggedIn();
        $objectId = $idToken->getObjectId();

        return $this->logInIdentifiedUser(
            authMethod: AuthMethodEnum::MICROSOFT,
            authUser: $this->findAuthUserByMicrosoftAccount(objectId: $objectId, tenantId: $idToken->getTenantId()),
            identifier: $objectId,
        );
    }

    /**
     * Finds the user of a Microsoft account by the object ID and tenant ID the project stored for the user (both GUIDs
     * in lower case, verified by the token). Never look the user up by the email address.
     *
     * @return ?AuthUser `null` if no user is linked to the account
     */
    abstract protected function findAuthUserByMicrosoftAccount(string $objectId, string $tenantId): ?AuthUser;

    private function logFailure(Throwable $exception): void
    {
        new LogFile(
            logDirectory: $this->logDirectory,
            group: 'ssoMicrosoft',
            logFileName: 'ssoMicrosoft',
            clock: $this->clock,
        )->write(
            line: $exception::class . ': ' . $exception->getMessage(),
        );
    }
}
