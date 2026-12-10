<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\auth;

use actra\yuf\auth\MicrosoftTokenEndpoint;
use actra\yuf\auth\SsoLoginCookie;
use actra\yuf\auth\SsoLoginState;
use actra\yuf\exception\UnauthorizedException;
use actra\yuf\tests\Double\auth\RecordingSsoNonceCookieWriter;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The cookie with the secrets of an SSO login, the secrets themselves and the answer of the token endpoint.
 */
final class SsoLoginCookieTest extends TestCase
{
    private const string VALUE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef'
        . '.abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789'
        . '.abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';

    public function testIssuedSecretsAreRandomAndSentInTheCookieOfTheCallback(): void
    {
        $writer = new RecordingSsoNonceCookieWriter();
        $cookie = new SsoLoginCookie(httpRequest: HttpRequestFactory::create(), cookieWriter: $writer);

        $first = $cookie->issue(redirectUri: 'https://example.com/sso/callback?x=1');
        $second = $cookie->issue(redirectUri: 'https://example.com/sso/callback');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $first->state);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $first->nonce);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $first->codeVerifier);
        $this->assertNotSame($first->state, $first->nonce);
        $this->assertNotSame($first->toCookieValue(), $second->toCookieValue());
        $this->assertSame(
            [
                ['name' => SsoLoginCookieTest::cookieName(), 'value' => $first->toCookieValue(), 'maxAge' => 600],
                ['name' => SsoLoginCookieTest::cookieName(), 'value' => $second->toCookieValue(), 'maxAge' => 600],
            ],
            $writer->setCookies,
        );
    }

    public function testConsumeReturnsTheSecretsAndDeletesTheCookie(): void
    {
        $writer = new RecordingSsoNonceCookieWriter();
        $cookie = new SsoLoginCookie(
            httpRequest: HttpRequestFactory::create(cookies: [SsoLoginCookieTest::cookieName() => SsoLoginCookieTest::VALUE]),
            cookieWriter: $writer,
        );

        $loginState = $cookie->consume(redirectUri: 'https://example.com/sso/callback');

        $this->assertSame(SsoLoginCookieTest::VALUE, $loginState->toCookieValue());
        $this->assertTrue($loginState->hasState(state: substr(string: SsoLoginCookieTest::VALUE, offset: 0, length: 64)));
        $this->assertFalse($loginState->hasState(state: ''));
        $this->assertSame([SsoLoginCookieTest::cookieName()], $writer->deletedCookies);
    }

    public function testConsumeWithoutCookieFails(): void
    {
        $cookie = new SsoLoginCookie(
            httpRequest: HttpRequestFactory::create(),
            cookieWriter: new RecordingSsoNonceCookieWriter(),
        );

        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessageIs('Missing SSO login cookie');

        $cookie->consume(redirectUri: 'https://example.com/sso/callback');
    }

    public function testCookieOfAnotherCallbackIsNotAccepted(): void
    {
        $cookie = new SsoLoginCookie(
            httpRequest: HttpRequestFactory::create(cookies: [SsoLoginCookieTest::cookieName() => SsoLoginCookieTest::VALUE]),
            cookieWriter: new RecordingSsoNonceCookieWriter(),
        );

        $this->expectException(UnauthorizedException::class);

        $cookie->consume(redirectUri: 'https://example.com/other/callback');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidValueProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'nonce only' => [substr(string: SsoLoginCookieTest::VALUE, offset: 65, length: 64)];
        yield 'upper case' => [strtoupper(string: SsoLoginCookieTest::VALUE)];
        yield 'short verifier' => [substr(string: SsoLoginCookieTest::VALUE, offset: 0, length: -1)];
        yield 'with line break' => [SsoLoginCookieTest::VALUE . "\n"];
    }

    #[DataProvider('invalidValueProvider')]
    public function testConsumeOfAnInvalidValueFailsAndDeletesTheCookie(string $value): void
    {
        $writer = new RecordingSsoNonceCookieWriter();
        $cookie = new SsoLoginCookie(
            httpRequest: HttpRequestFactory::create(cookies: [SsoLoginCookieTest::cookieName() => $value]),
            cookieWriter: $writer,
        );

        try {
            $cookie->consume(redirectUri: 'https://example.com/sso/callback');
            SsoLoginCookieTest::fail('The value was accepted.');
        } catch (UnauthorizedException) {
            $this->assertCount(1, $writer->deletedCookies);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidRedirectUriProvider(): iterable
    {
        yield 'no path' => ['https://example.com'];
        yield 'relative' => ['sso/callback'];
        yield 'semicolon' => ['https://example.com/a;b'];
        yield 'space' => ['https://example.com/a b'];
    }

    #[DataProvider('invalidRedirectUriProvider')]
    public function testRedirectUriWithoutUsablePathIsRefused(string $redirectUri): void
    {
        $cookie = new SsoLoginCookie(
            httpRequest: HttpRequestFactory::create(),
            cookieWriter: new RecordingSsoNonceCookieWriter(),
        );

        $this->expectException(InvalidArgumentException::class);

        $cookie->issue(redirectUri: $redirectUri);
    }

    public function testNameHasTheHostPrefixAndDependsOnThePathOnly(): void
    {
        $this->assertSame(
            SsoLoginCookieTest::cookieName(),
            SsoLoginCookie::getName(redirectUri: 'https://a.example/sso/callback?x'),
        );
        $this->assertNotSame(SsoLoginCookieTest::cookieName(), SsoLoginCookie::getName(redirectUri: 'https://a.example/sso/'));
        $this->assertStringStartsWith('__Host-', SsoLoginCookieTest::cookieName());
    }

    public function testCodeChallengeIsTheS256OfTheVerifier(): void
    {
        // RFC 7636, appendix B
        $loginState = SsoLoginState::fromCookieValue(
            value: substr(string: SsoLoginCookieTest::VALUE, offset: 0, length: 130)
            . 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
        );

        $this->assertNotNull($loginState);
        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $loginState->getCodeChallenge());
    }

    public function testIdTokenOfTheAnswerOfTheTokenEndpoint(): void
    {
        $this->assertSame('a.b.c', MicrosoftTokenEndpoint::readIdToken(json: '{"id_token":"a.b.c","access_token":"x"}'));
    }

    public function testErrorOfTheTokenEndpointNamesTheErrorCodeOnly(): void
    {
        $this->expectException(UnauthorizedException::class);
        $this->expectExceptionMessageIs('Microsoft rejected the code: invalid_grant');

        MicrosoftTokenEndpoint::readIdToken(
            json: '{"error":"invalid_grant","error_description":"AADSTS70008: code secret-code expired"}',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unexpectedAnswerProvider(): iterable
    {
        yield 'no JSON' => ['<html>'];
        yield 'list' => ['[1]'];
        yield 'no ID token' => ['{"access_token":"x"}'];
        yield 'empty ID token' => ['{"id_token":""}'];
    }

    #[DataProvider('unexpectedAnswerProvider')]
    public function testUnexpectedAnswerOfTheTokenEndpointFails(string $json): void
    {
        $this->expectException(RuntimeException::class);

        MicrosoftTokenEndpoint::readIdToken(json: $json);
    }

    private static function cookieName(): string
    {
        return '__Host-yuf-sso-login-' . substr(string: hash(algo: 'sha256', data: '/sso/callback'), offset: 0, length: 16);
    }
}
