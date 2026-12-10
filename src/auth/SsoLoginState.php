<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\auth;

use SensitiveParameter;

/**
 * The secrets of one SSO login request (OpenID Connect code flow): `state` (checked against the callback, against
 * login CSRF), `nonce` (checked against the ID token) and the PKCE code verifier (RFC 7636, sent only with the code
 * to the token endpoint). Each one 32 random bytes; kept in the cookie of `SsoLoginCookie`.
 *
 * @internal
 */
final readonly class SsoLoginState
{
    private const int RANDOM_BYTES = 32;
    /** state and nonce: 64 hex characters; code verifier: 43 base64url characters */
    private const string COOKIE_VALUE_PATTERN = '/^([0-9a-f]{64})\.([0-9a-f]{64})\.([A-Za-z0-9_-]{43})$/D';

    private function __construct(
        #[SensitiveParameter]
        public string $state,
        #[SensitiveParameter]
        public string $nonce,
        #[SensitiveParameter]
        public string $codeVerifier,
    ) {}

    public static function create(): SsoLoginState
    {
        return new SsoLoginState(
            state: bin2hex(string: random_bytes(length: SsoLoginState::RANDOM_BYTES)),
            nonce: bin2hex(string: random_bytes(length: SsoLoginState::RANDOM_BYTES)),
            codeVerifier: SsoLoginState::base64Url(bytes: random_bytes(length: SsoLoginState::RANDOM_BYTES)),
        );
    }

    /**
     * @return ?SsoLoginState `null` if the value is not one of `toCookieValue()`
     */
    public static function fromCookieValue(#[SensitiveParameter] string $value): ?SsoLoginState
    {
        if (preg_match(pattern: SsoLoginState::COOKIE_VALUE_PATTERN, subject: $value, matches: $matches) !== 1) {
            return null;
        }

        return new SsoLoginState(state: $matches[1], nonce: $matches[2], codeVerifier: $matches[3]);
    }

    public function toCookieValue(): string
    {
        return $this->state . '.' . $this->nonce . '.' . $this->codeVerifier;
    }

    /**
     * The PKCE code challenge of method `S256`: base64url of the SHA-256 of the code verifier.
     */
    public function getCodeChallenge(): string
    {
        return SsoLoginState::base64Url(bytes: hash(algo: 'sha256', data: $this->codeVerifier, binary: true));
    }

    /**
     * Whether the `state` of the callback is the one of this login (constant time).
     */
    public function hasState(string $state): bool
    {
        return hash_equals(known_string: $this->state, user_string: $state);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(string: strtr(string: base64_encode(string: $bytes), from: '+/', to: '-_'), characters: '=');
    }
}
