<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\auth;

use actra\yuf\exception\UnauthorizedException;
use RuntimeException;
use SensitiveParameter;

/**
 * Redeems the authorization code of a Microsoft login at the token endpoint of the tenant. `MicrosoftTokenEndpoint`
 * is the production implementation; tests use one without network.
 */
interface MicrosoftTokenClient
{
    /**
     * @return string The ID token (JWT, not verified yet)
     *
     * @throws UnauthorizedException if Microsoft rejects the code (e.g. used, expired, wrong code verifier)
     * @throws RuntimeException if the token endpoint cannot be reached or answers something unexpected
     */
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
    ): string;
}
