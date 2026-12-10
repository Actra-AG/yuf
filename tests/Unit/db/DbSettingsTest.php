<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\db;

use actra\yuf\db\DbSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DbSettingsTest extends TestCase
{
    private function create(
        string $hostName = 'db.example.com',
        string $databaseName = 'app',
        ?string $timeZone = 'Europe/Zurich',
        ?string $charset = null,
        ?string $timeNamesLanguage = 'de_CH',
        bool $sqlSafeUpdates = true,
    ): DbSettings {
        return new DbSettings(
            hostName: $hostName,
            databaseName: $databaseName,
            userName: 'app_user',
            password: 'not-a-real-password',
            timeZone: $timeZone,
            charset: $charset,
            timeNamesLanguage: $timeNamesLanguage,
            sqlSafeUpdates: $sqlSafeUpdates,
        );
    }

    public function testDefaults(): void
    {
        $settings = new DbSettings(
            hostName: 'db.example.com',
            databaseName: 'app',
            userName: 'app_user',
            password: 'not-a-real-password',
            timeZone: null,
        );

        $this->assertNull($settings->timeZone);
        $this->assertSame('utf8mb4', $settings->charset);
        $this->assertSame('de_CH', $settings->timeNamesLanguage);
        $this->assertTrue($settings->sqlSafeUpdates);
    }

    public function testValuesAreKept(): void
    {
        $settings = $this->create(charset: 'utf8', timeNamesLanguage: null, sqlSafeUpdates: false);

        $this->assertSame('db.example.com', $settings->hostName);
        $this->assertSame('app', $settings->databaseName);
        $this->assertSame('app_user', $settings->userName);
        $this->assertSame('not-a-real-password', $settings->password);
        $this->assertSame('Europe/Zurich', $settings->timeZone);
        $this->assertSame('utf8', $settings->charset);
        $this->assertNull($settings->timeNamesLanguage);
        $this->assertFalse($settings->sqlSafeUpdates);
    }

    public function testSeveralSettingsWithTheSameValuesCanExist(): void
    {
        $this->assertNotSame($this->create(), $this->create());
    }

    #[DataProvider('charsetProvider')]
    public function testCharsetIsNormalized(?string $charset, string $expected): void
    {
        $this->assertSame($expected, $this->create(charset: $charset)->charset);
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function charsetProvider(): array
    {
        return [
            'null' => [null, 'utf8mb4'],
            'empty' => ['', 'utf8mb4'],
            'blank' => ['  ', 'utf8mb4'],
            'trimmed' => [' latin1 ', 'latin1'],
            'utf8' => ['utf8', 'utf8'],
            'with underscore and digit' => ['utf8mb4_0900', 'utf8mb4_0900'],
        ];
    }

    #[DataProvider('invalidCharsetProvider')]
    public function testInvalidCharsetThrows(string $charset, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->create(charset: $charset);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidCharsetProvider(): array
    {
        return [
            'utf-8' => ['utf-8', 'Faulty charset setting string "utf-8". Must be "utf8" for PDO driver.'],
            'UTF-8' => ['UTF-8', 'Faulty charset setting string'],
            'dsn injection' => ['utf8;dbname=other', 'may only contain letters, digits and underscores'],
            'space' => ['utf8 mb4', 'may only contain letters, digits and underscores'],
            'inner line break' => ["utf8\nmb4", 'may only contain letters, digits and underscores'],
        ];
    }

    #[DataProvider('timeNamesLanguageProvider')]
    public function testValidTimeNamesLanguageIsAccepted(string $language): void
    {
        $this->assertSame($language, $this->create(timeNamesLanguage: $language)->timeNamesLanguage);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function timeNamesLanguageProvider(): array
    {
        return [
            'de_CH' => ['de_CH'],
            'en_US' => ['en_US'],
            'three letters' => ['fil_PH'],
            'with script' => ['sr_RS@latin'],
        ];
    }

    #[DataProvider('invalidTimeNamesLanguageProvider')]
    public function testInvalidTimeNamesLanguageThrows(string $language): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('The time names language must be a MySQL locale like "de_CH"');

        $this->create(timeNamesLanguage: $language);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidTimeNamesLanguageProvider(): array
    {
        return [
            'empty' => [''],
            'lowercase country' => ['de_ch'],
            'dash' => ['de-CH'],
            'sql' => ["de_CH'; DROP TABLE users; --"],
            'trailing line break' => ["de_CH\n"],
        ];
    }

    #[DataProvider('timeZoneProvider')]
    public function testValidTimeZoneIsAccepted(?string $timeZone): void
    {
        $this->assertSame($timeZone, $this->create(timeZone: $timeZone)->timeZone);
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function timeZoneProvider(): array
    {
        return [
            'null keeps the server zone' => [null],
            'name' => ['Europe/Zurich'],
            'three parts' => ['America/Argentina/Buenos_Aires'],
            'UTC' => ['UTC'],
            'with sign' => ['Etc/GMT+1'],
            'positive offset' => ['+01:00'],
            'negative offset' => ['-05:30'],
            'highest offset' => ['+14:00'],
            'lowest offset' => ['-13:59'],
            '64 characters' => [str_repeat(string: 'a', times: 64)],
        ];
    }

    #[DataProvider('invalidTimeZoneProvider')]
    public function testInvalidTimeZoneThrows(string $timeZone): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(
            'The time zone must be a name like "Europe/Zurich" or an offset like "+01:00", got "' . $timeZone . '".',
        );

        $this->create(timeZone: $timeZone);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidTimeZoneProvider(): array
    {
        return [
            'empty' => [''],
            'SYSTEM' => ['SYSTEM'],
            'system' => ['system'],
            'sql' => ["Europe/Zurich'; DROP TABLE users; --"],
            'space' => ['Europe Zurich'],
            'offset out of range' => ['+25:00'],
            'offset beyond +14:00' => ['+14:01'],
            'offset without sign and padding' => ['1:00'],
            '65 characters' => [str_repeat(string: 'a', times: 65)],
            'trailing line break' => ["Europe/Zurich\n"],
            'four parts' => ['a/b/c/d'],
            'leading slash' => ['/Europe/Zurich'],
        ];
    }

    #[DataProvider('invalidDsnValueProvider')]
    public function testInvalidHostNameThrows(string $hostName, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->create(hostName: $hostName);
    }

    #[DataProvider('invalidDsnValueProvider')]
    public function testInvalidDatabaseNameThrows(string $databaseName, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->create(databaseName: $databaseName);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidDsnValueProvider(): array
    {
        return [
            'empty' => ['', 'must not be empty'],
            'semicolon' => ['example.com;dbname=other', 'must not contain ";" or control characters'],
            'line break' => ["example.com\n", 'must not contain ";" or control characters'],
            'null byte' => ["example\0.com", 'must not contain ";" or control characters'],
        ];
    }

    public function testPasswordIsHiddenInDumps(): void
    {
        $settings = new DbSettings(
            hostName: 'db.example.com',
            databaseName: 'app',
            userName: 'app_user',
            password: 'not-a-real-password',
            timeZone: null,
        );

        $dump = print_r(value: $settings, return: true) . var_export(value: $settings->__debugInfo(), return: true);

        $this->assertStringNotContainsString('not-a-real-password', $dump);
        $this->assertStringContainsString('(hidden)', $dump);
    }

    #[TestWith([''])]
    #[TestWith(["/etc/ssl/ca.pem\n"])]
    public function testInvalidTlsCaFileThrows(string $tlsCaFile): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DbSettings(
            hostName: 'db.example.com',
            databaseName: 'app',
            userName: 'app_user',
            password: 'not-a-real-password',
            timeZone: null,
            tlsCaFile: $tlsCaFile,
        );
    }

    public function testMessageNamesTheInvalidSettingButNotThePassword(): void
    {
        try {
            $this->create(hostName: '');
            DbSettingsTest::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('hostName', $exception->getMessage());
            $this->assertStringNotContainsString('not-a-real-password', $exception->getMessage());
        }
    }

    public function testTimeZoneMessageDoesNotContainThePassword(): void
    {
        try {
            $this->create(timeZone: 'SYSTEM');
            DbSettingsTest::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('"SYSTEM"', $exception->getMessage());
            $this->assertStringNotContainsString('not-a-real-password', $exception->getMessage());
        }
    }
}
