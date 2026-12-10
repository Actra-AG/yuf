<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\session;

use actra\yuf\session\SameSiteModeEnum;
use actra\yuf\session\SessionSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SessionSettingsTest extends TestCase
{
    public function testSavePathIsNullByDefault(): void
    {
        $settings = new SessionSettings();

        $this->assertNull($settings->savePath);
        $this->assertSame('', $settings->individualName);
        $this->assertSame(3600, $settings->maxLifeTime);
        $this->assertSame(43_200, $settings->maxAbsoluteLifeTime);
        $this->assertSame(SameSiteModeEnum::STRICT, $settings->sameSiteMode);
        $this->assertSame(1, $settings->gcProbability);
        $this->assertSame(1000, $settings->gcDivisor);
    }

    public function testSavePathIsKept(): void
    {
        $settings = new SessionSettings(savePath: '/var/sessions');

        $this->assertSame('/var/sessions', $settings->savePath);
    }

    public function testLifetimeBelowOneSecondIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SessionSettings(maxLifeTime: 0);
    }

    public function testCookieNameHasTheHostPrefix(): void
    {
        $this->assertSame('__Host-PHPSESSID', new SessionSettings()->getCookieName());
        $this->assertSame('__Host-shop-session', new SessionSettings(individualName: 'shop-session')->getCookieName());
    }

    #[TestWith(['__Host-shop'])]
    #[TestWith(['1shop'])]
    #[TestWith(['shop session'])]
    #[TestWith(['shop.session'])]
    #[TestWith(['shop;x=1'])]
    public function testInvalidSessionNameIsRefused(string $individualName): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SessionSettings(individualName: $individualName);
    }

    public function testAbsoluteLifetimeShorterThanTheLifetimeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SessionSettings(maxLifeTime: 3600, maxAbsoluteLifeTime: 3599);
    }

    public function testNegativeGarbageCollectionProbabilityIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SessionSettings(gcProbability: -1);
    }

    public function testGarbageCollectionDivisorBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SessionSettings(gcDivisor: 0);
    }

    public function testGarbageCollectionCanBeSwitchedOff(): void
    {
        $this->assertSame(0, new SessionSettings(gcProbability: 0)->gcProbability);
    }
}
