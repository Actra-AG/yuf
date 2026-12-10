<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\clock\FixedClock;
use actra\yuf\core\ContentType;
use actra\yuf\core\HttpResponse;
use actra\yuf\core\HttpStatusCodeEnum;
use actra\yuf\security\CrossOriginOpenerPolicyEnum;
use actra\yuf\security\CspNonce;
use actra\yuf\security\CspPolicySettings;
use actra\yuf\security\SecurityHeaderSettings;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpResponseSecurityHeadersTest extends TestCase
{
    public function testFileResponseWithoutCachingKeepsHsts(): void
    {
        $httpResponse = HttpResponse::createResponseFromFilePath(
            absolutePathToFile: __FILE__,
            forceDownload: true,
            individualFileName: null,
            maxAge: 0,
            httpRequest: HttpRequestFactory::create(),
            clock: new FixedClock(now: new DateTimeImmutable()),
            securityHeaderSettings: new SecurityHeaderSettings(),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertArrayHasKey('Strict-Transport-Security', $headers);
        $this->assertSame('max-age=31536000', $headers['Strict-Transport-Security']);
    }

    public function testHtmlResponseSendsHstsForOneYear(): void
    {
        $httpResponse = HttpResponse::createHtmlResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            htmlContent: '<p>Test</p>',
            cspPolicySettings: null,
            nonce: null,
            httpRequest: HttpRequestFactory::create(),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertArrayHasKey('Strict-Transport-Security', $headers);
        $this->assertSame('max-age=31536000', $headers['Strict-Transport-Security']);
    }

    public function testResponsesForbidMimeSniffingAndLimitTheReferrer(): void
    {
        $httpResponse = HttpResponse::createHtmlResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            htmlContent: '<p>Test</p>',
            cspPolicySettings: null,
            nonce: null,
            httpRequest: HttpRequestFactory::create(),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertArrayHasKey('X-Content-Type-Options', $headers);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertArrayHasKey('Referrer-Policy', $headers);
        $this->assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy']);
    }

    public function testCspHeaderContainsTheNonceForScriptsAndStyles(): void
    {
        $cspNonce = new CspNonce(value: 'fixed+nonce==');
        // The default policy reads protocol and host of the request
        $httpResponse = HttpResponse::createHtmlResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            htmlContent: '<p>Test</p>',
            cspPolicySettings: new CspPolicySettings(),
            nonce: $cspNonce->value,
            httpRequest: HttpRequestFactory::create(host: 'example.test'),
        );

        $headers = $httpResponse->listHeaders();
        $this->assertArrayHasKey('Content-Security-Policy', $headers);
        $policy = $headers['Content-Security-Policy'];
        $this->assertMatchesRegularExpression("#script-src [^;]*'nonce-fixed\\+nonce=='#", $policy);
        $this->assertMatchesRegularExpression("#style-src [^;]*'nonce-fixed\\+nonce=='#", $policy);
    }

    public function testHtmlResponseHasCoopPermissionsPolicyAndFrameOptionsByDefault(): void
    {
        $headers = HttpResponseSecurityHeadersTest::htmlHeaders(cspPolicySettings: new CspPolicySettings());

        $this->assertSame('same-origin', $headers['Cross-Origin-Opener-Policy'] ?? null);
        $this->assertSame(SecurityHeaderSettings::DEFAULT_PERMISSIONS_POLICY, $headers['Permissions-Policy'] ?? null);
        $this->assertStringContainsString('camera=()', SecurityHeaderSettings::DEFAULT_PERMISSIONS_POLICY);
        $this->assertSame('DENY', $headers['X-Frame-Options'] ?? null);
        $this->assertSame('max-age=31536000', $headers['Strict-Transport-Security'] ?? null);
    }

    /**
     * @return iterable<string, array{?CspPolicySettings, ?string}>
     */
    public static function frameOptionsProvider(): iterable
    {
        yield 'no CSP' => [null, 'DENY'];
        yield 'frame-ancestors none' => [new CspPolicySettings(frameAncestors: "'none'"), 'DENY'];
        yield 'no frame-ancestors' => [new CspPolicySettings(frameAncestors: ''), 'DENY'];
        yield 'frame-ancestors self' => [new CspPolicySettings(frameAncestors: "'self'"), 'SAMEORIGIN'];
        yield 'other ancestors: the CSP decides' => [
            new CspPolicySettings(frameAncestors: "'self' https://partner.example"),
            null,
        ];
    }

    #[DataProvider('frameOptionsProvider')]
    public function testFrameOptionsFollowFrameAncestors(?CspPolicySettings $cspPolicySettings, ?string $expected): void
    {
        $headers = HttpResponseSecurityHeadersTest::htmlHeaders(cspPolicySettings: $cspPolicySettings);

        $this->assertSame($expected, $headers['X-Frame-Options'] ?? null);
    }

    public function testSecurityHeadersAreConfigurable(): void
    {
        $headers = HttpResponseSecurityHeadersTest::htmlHeaders(
            cspPolicySettings: null,
            securityHeaderSettings: new SecurityHeaderSettings(
                crossOriginOpenerPolicy: CrossOriginOpenerPolicyEnum::SAME_ORIGIN_ALLOW_POPUPS,
                permissionsPolicy: 'geolocation=(self)',
                hstsIncludeSubDomains: true,
            ),
        );

        $this->assertSame('same-origin-allow-popups', $headers['Cross-Origin-Opener-Policy'] ?? null);
        $this->assertSame('geolocation=(self)', $headers['Permissions-Policy'] ?? null);
        $this->assertSame('max-age=31536000; includeSubDomains', $headers['Strict-Transport-Security'] ?? null);
    }

    /**
     * The browser keeps the HSTS header it saw last: JSON, text and files send the same value as the pages.
     */
    public function testEveryResponseSendsTheHstsOfTheSettings(): void
    {
        $settings = new SecurityHeaderSettings(hstsIncludeSubDomains: true);
        $responses = [
            HttpResponse::createResponseFromString(
                httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
                contentString: '{}',
                contentType: ContentType::createJson(),
                httpRequest: HttpRequestFactory::create(),
                securityHeaderSettings: $settings,
            ),
            HttpResponse::createResponseFromFilePath(
                absolutePathToFile: __FILE__,
                forceDownload: true,
                individualFileName: null,
                maxAge: 0,
                httpRequest: HttpRequestFactory::create(),
                clock: new FixedClock(now: new DateTimeImmutable()),
                securityHeaderSettings: $settings,
            ),
        ];

        foreach ($responses as $httpResponse) {
            $this->assertSame(
                'max-age=31536000; includeSubDomains',
                $httpResponse->listHeaders()['Strict-Transport-Security'] ?? null,
            );
        }
    }

    public function testResponseWithoutSettingsSendsNoHsts(): void
    {
        $httpResponse = HttpResponse::createResponseFromString(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            contentString: 'text',
            contentType: ContentType::createTxt(),
            httpRequest: HttpRequestFactory::create(),
            securityHeaderSettings: null,
        );

        $this->assertArrayNotHasKey('Strict-Transport-Security', $httpResponse->listHeaders());
    }

    public function testSecurityHeadersCanBeLeftOut(): void
    {
        $headers = HttpResponseSecurityHeadersTest::htmlHeaders(
            cspPolicySettings: null,
            securityHeaderSettings: new SecurityHeaderSettings(crossOriginOpenerPolicy: null, permissionsPolicy: ''),
        );

        $this->assertArrayNotHasKey('Cross-Origin-Opener-Policy', $headers);
        $this->assertArrayNotHasKey('Permissions-Policy', $headers);
    }

    public function testPermissionsPolicyWithLineBreakIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SecurityHeaderSettings(permissionsPolicy: "camera=()\r\nSet-Cookie: x=1");
    }

    /**
     * @return array<string, string>
     */
    private static function htmlHeaders(
        ?CspPolicySettings $cspPolicySettings,
        SecurityHeaderSettings $securityHeaderSettings = new SecurityHeaderSettings(),
    ): array {
        return HttpResponse::createHtmlResponse(
            httpStatusCode: HttpStatusCodeEnum::HTTP_OK,
            htmlContent: '<p>Test</p>',
            cspPolicySettings: $cspPolicySettings,
            nonce: $cspPolicySettings === null ? null : 'nonce',
            httpRequest: HttpRequestFactory::create(host: 'example.test'),
            securityHeaderSettings: $securityHeaderSettings,
        )->listHeaders();
    }
}
