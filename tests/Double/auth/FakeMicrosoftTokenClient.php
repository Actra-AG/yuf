<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Double\auth;

use actra\yuf\auth\MicrosoftTokenClient;
use actra\yuf\exception\UnauthorizedException;
use Override;
use SensitiveParameter;

/**
 * Answers with `$idToken` (or throws `$exception`) and records the requests, without network.
 */
final class FakeMicrosoftTokenClient implements MicrosoftTokenClient
{
    /**
     * @var list<array{tenantId: string, clientId: string, clientSecret: string, code: string, redirectUri: string,
     *     codeVerifier: string}>
     */
    public array $requests = [];
    public string $idToken = '';
    public ?UnauthorizedException $exception = null;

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
        $this->requests[] = [
            'tenantId' => $tenantId,
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'code' => $code,
            'redirectUri' => $redirectUri,
            'codeVerifier' => $codeVerifier,
        ];
        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->idToken;
    }
}
