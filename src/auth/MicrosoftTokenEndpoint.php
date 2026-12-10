<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\auth;

use actra\yuf\exception\UnauthorizedException;
use JsonException;
use Override;
use RuntimeException;
use SensitiveParameter;

/**
 * Redeems the code over HTTPS (`login.microsoftonline.com`, certificate and host name verified, no redirects followed)
 * with the client secret and the PKCE code verifier. Errors name the error code of Microsoft only, never the code,
 * the secret or the answer.
 */
final readonly class MicrosoftTokenEndpoint implements MicrosoftTokenClient
{
    private const string URL = 'https://login.microsoftonline.com/{tenantId}/oauth2/v2.0/token';
    /** Short: the code is redeemed within a request (a login) */
    private const int TIMEOUT_IN_SECONDS = 5;
    private const int MAX_BYTES = 1_048_576;

    #[Override]
    public function redeemCode(
        string $tenantId,
        string $clientId,
        #[SensitiveParameter]
        string $clientSecret,
        #[SensitiveParameter]
        string $code,
        string $redirectUri,
        #[SensitiveParameter]
        string $codeVerifier,
    ): string {
        MicrosoftTenantId::assertValid(tenantId: $tenantId);
        $context = stream_context_create(options: [
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
                'content' => http_build_query(
                    data: [
                        'client_id' => $clientId,
                        'client_secret' => $clientSecret,
                        'grant_type' => 'authorization_code',
                        'code' => $code,
                        'redirect_uri' => $redirectUri,
                        'code_verifier' => $codeVerifier,
                        'scope' => 'openid',
                    ],
                    encoding_type: PHP_QUERY_RFC3986,
                ),
                'timeout' => MicrosoftTokenEndpoint::TIMEOUT_IN_SECONDS,
                'follow_location' => 0,
                // The answer of an error (HTTP 400) has the error code
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ]);
        set_error_handler(callback: static fn(): bool => true);
        try {
            $json = file_get_contents(
                filename: str_replace(search: '{tenantId}', replace: $tenantId, subject: MicrosoftTokenEndpoint::URL),
                use_include_path: false,
                context: $context,
                length: MicrosoftTokenEndpoint::MAX_BYTES,
            );
        } finally {
            restore_error_handler();
        }
        if ($json === false) {
            throw new RuntimeException(message: 'The Microsoft token endpoint could not be reached (needs allow_url_fopen).');
        }

        return MicrosoftTokenEndpoint::readIdToken(json: $json);
    }

    /**
     * @throws UnauthorizedException if the answer is an error
     * @throws RuntimeException if the answer has no ID token
     */
    public static function readIdToken(#[SensitiveParameter] string $json): string
    {
        try {
            $answer = json_decode(json: $json, associative: true, depth: 8, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException(message: 'The Microsoft token endpoint answered no JSON.');
        }
        if (!is_array(value: $answer)) {
            throw new RuntimeException(message: 'The Microsoft token endpoint answered no JSON object.');
        }
        $error = $answer['error'] ?? null;
        if (is_string(value: $error)) {
            // Only the error code: the description can contain the request
            $errorCode = preg_match(pattern: '/^[a-z_]{1,64}$/D', subject: $error) === 1 ? $error : 'invalid';
            throw new UnauthorizedException(message: 'Microsoft rejected the code: ' . $errorCode);
        }
        $idToken = $answer['id_token'] ?? null;
        if (!is_string(value: $idToken) || $idToken === '') {
            throw new RuntimeException(message: 'The Microsoft token endpoint answered no ID token.');
        }

        return $idToken;
    }
}
