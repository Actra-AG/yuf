<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Double\session;

use actra\yuf\session\StrictCompanionCookieWriter;
use Override;

/**
 * Records the companion cookies instead of sending them.
 */
final class RecordingStrictCompanionCookieWriter implements StrictCompanionCookieWriter
{
    /** @var list<array{name: string, value: string, expires: int}> */
    public array $cookies = [];

    #[Override]
    public function set(string $name, string $value, int $expires): void
    {
        $this->cookies[] = ['name' => $name, 'value' => $value, 'expires' => $expires];
    }
}
