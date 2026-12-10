<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\db;

use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\HostPatterns;
use actra\yuf\db\Repositories;
use actra\yuf\tests\Double\db\SqliteRepositories;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The databases are read from the environment settings and opened once per name, on the first use.
 */
final class RepositoriesTest extends TestCase
{
    /**
     * @param array<string, mixed> $values
     */
    private static function environment(array $values): EnvironmentSettings
    {
        return new EnvironmentSettings(
            errorReporting: E_ALL,
            timeZone: 'Europe/Zurich',
            allowedDomains: new HostPatterns(patterns: ['example.com']),
            logEmailRecipient: '',
            debug: false,
            robots: 'noindex',
            values: $values,
        );
    }

    /**
     * @return array<string, string>
     */
    private static function dbValues(string $name): array
    {
        return [
            'db.' . $name . '.hostName' => 'db.example.com',
            'db.' . $name . '.databaseName' => 'app_' . $name,
            'db.' . $name . '.userName' => 'user_' . $name,
            'db.' . $name . '.password' => 'secret',
        ];
    }

    public function testSettingsAreReadFromTheEnvironment(): void
    {
        $repositories = new Repositories(environmentSettings: self::environment(values: self::dbValues(name: 'main')));

        $dbSettings = $repositories->createDbSettings(name: 'main');

        $this->assertSame('db.example.com', $dbSettings->hostName);
        $this->assertSame('app_main', $dbSettings->databaseName);
        $this->assertSame('user_main', $dbSettings->userName);
        $this->assertSame('secret', $dbSettings->password);
    }

    public function testTimeZoneIsTheDefaultTimeZoneWithoutOwnSetting(): void
    {
        $repositories = new Repositories(environmentSettings: self::environment(values: self::dbValues(name: 'main')));

        $this->assertSame('Europe/Zurich', $repositories->createDbSettings(name: 'main')->timeZone);
    }

    public function testTimeZoneCanBeSetPerDatabase(): void
    {
        $repositories = new Repositories(
            environmentSettings: self::environment(
                values: [...self::dbValues(name: 'main'), 'db.main.timeZone' => '+01:00'],
            ),
        );

        $this->assertSame('+01:00', $repositories->createDbSettings(name: 'main')->timeZone);
    }

    public function testTlsCaFileIsOptional(): void
    {
        $withTls = new Repositories(
            environmentSettings: self::environment(
                values: [...self::dbValues(name: 'main'), 'db.main.tlsCaFile' => '/etc/ssl/db-ca.pem'],
            ),
        );
        $withoutTls = new Repositories(environmentSettings: self::environment(values: self::dbValues(name: 'main')));

        $this->assertSame('/etc/ssl/db-ca.pem', $withTls->createDbSettings(name: 'main')->tlsCaFile);
        $this->assertNull($withoutTls->createDbSettings(name: 'main')->tlsCaFile);
    }

    public function testTimeZoneNullKeepsTheZoneOfTheServer(): void
    {
        $repositories = new Repositories(
            environmentSettings: self::environment(
                values: [...self::dbValues(name: 'main'), 'db.main.timeZone' => null],
            ),
        );

        $this->assertNull($repositories->createDbSettings(name: 'main')->timeZone);
    }

    public function testMissingSettingThrows(): void
    {
        $repositories = new Repositories(environmentSettings: self::environment(values: self::dbValues(name: 'main')));

        try {
            $repositories->db(name: 'other');
            RepositoriesTest::fail('An UnexpectedValueException was expected.');
        } catch (UnexpectedValueException $exception) {
            $this->assertStringContainsString('"db.other.hostName"', $exception->getMessage());
        }
    }

    public function testDatabaseIsOpenedOncePerName(): void
    {
        $repositories = new SqliteRepositories(
            environmentSettings: self::environment(
                values: [...self::dbValues(name: 'main'), ...self::dbValues(name: 'archive')],
            ),
        );

        $main = $repositories->db(name: 'main');

        $this->assertSame($main, $repositories->db(name: 'main'));
        $this->assertNotSame($main, $repositories->db(name: 'archive'));
        $this->assertSame(
            ['app_main', 'app_archive'],
            array_map(
                callback: static fn($dbSettings): string => $dbSettings->databaseName,
                array: $repositories->openedDbSettings,
            ),
        );
    }

    public function testProjectRepositoriesUseTheDatabase(): void
    {
        $repositories = new SqliteRepositories(environmentSettings: self::environment(values: self::dbValues(name: 'main')));

        $this->assertSame('Ben', $repositories->userName(id: 2));
        $this->assertNull($repositories->userName(id: 99));
    }
}
