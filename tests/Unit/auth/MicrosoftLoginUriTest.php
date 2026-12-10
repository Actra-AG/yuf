<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\auth;

use actra\yuf\auth\MicrosoftLoginUri;
use actra\yuf\auth\SsoLoginState;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MicrosoftLoginUriTest extends TestCase
{
    private const string STATE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const string NONCE = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    public function testUriHasTheParametersOfTheCodeFlowWithPkce(): void
    {
        $uri = MicrosoftLoginUri::create(
            tenantId: 'tenant-1',
            clientId: 'client-1',
            redirectUri: 'https://example.com/login?x=1&y=2',
            loginState: MicrosoftLoginUriTest::loginState(),
        );

        // Code challenge of the verifier of RFC 7636, appendix B
        $this->assertSame(
            'https://login.microsoftonline.com/tenant-1/oauth2/v2.0/authorize?client_id=client-1&response_type=code'
            . '&redirect_uri=https%3A%2F%2Fexample.com%2Flogin%3Fx%3D1%26y%3D2&response_mode=form_post&scope=openid'
            . '&state=' . MicrosoftLoginUriTest::STATE . '&nonce=' . MicrosoftLoginUriTest::NONCE
            . '&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM&code_challenge_method=S256',
            $uri,
        );
    }

    public function testValuesCannotAddParameters(): void
    {
        $uri = MicrosoftLoginUri::create(
            tenantId: 'tenant-1',
            clientId: 'client&scope=profile',
            redirectUri: 'https://example.com/',
            loginState: MicrosoftLoginUriTest::loginState(),
        );

        $this->assertStringContainsString('client_id=client%26scope%3Dprofile&', $uri);
    }

    public function testTenantIdThatIsNoHostNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MicrosoftLoginUri::create(
            tenantId: 'evil.example.com/',
            clientId: 'c',
            redirectUri: 'r',
            loginState: MicrosoftLoginUriTest::loginState(),
        );
    }

    private static function loginState(): SsoLoginState
    {
        $loginState = SsoLoginState::fromCookieValue(
            value: MicrosoftLoginUriTest::STATE . '.' . MicrosoftLoginUriTest::NONCE
            . '.dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
        );
        MicrosoftLoginUriTest::assertNotNull($loginState);

        return $loginState;
    }
}
