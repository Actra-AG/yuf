<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\db;

use actra\yuf\clock\Clock;
use actra\yuf\clock\SystemClock;
use actra\yuf\core\EnvironmentSettings;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * The databases of the project, read from the environment file (`.env.php`) and opened on the first use: one
 * `FrameworkDb` per name and request. A database `<name>` needs the keys `db.<name>.hostName`,
 * `db.<name>.databaseName`, `db.<name>.userName` and `db.<name>.password` (strings); `db.<name>.timeZone` is optional
 * (default: `defaultTimeZone`; `null` keeps the zone of the server, for a server without time zone tables; see
 * `DbSettings`).
 *
 * ```php
 * // .env.php
 * 'db.main.hostName' => 'db',
 * 'db.main.databaseName' => 'db',
 * 'db.main.userName' => 'db',
 * 'db.main.password' => 'db',
 * ```
 *
 * Set it with `App::withRepositories()`, views read it with `BaseView::repositories()`.
 *
 * Extension point: a project extends it with its own repositories (e.g. `events()`, built on `db()`) and passes its
 * class to `App::withRepositories(class: ProjectRepositories::class)`. `createDb()` may be overridden (e.g. another
 * query log, a test database).
 */
class Repositories
{
    /** @var array<string, FrameworkDb> */
    private array $dbs = [];

    /**
     * @param Clock $clock The clock of the query logs (`App::withRepositories()` passes the clock of the App)
     */
    final public function __construct(
        protected readonly EnvironmentSettings $environmentSettings,
        protected readonly Clock $clock = new SystemClock(),
    ) {}

    /**
     * The database `name`, opened on the first call
     *
     * @throws UnexpectedValueException if a setting of the database is missing or has the wrong type
     * @throws InvalidArgumentException if a setting of the database is invalid
     * @throws DbConnectionException if the connection cannot be opened
     */
    public function db(string $name): FrameworkDb
    {
        return $this->dbs[$name] ??= $this->createDb(dbSettings: $this->createDbSettings(name: $name));
    }

    /**
     * The settings of the database `name` from the environment file
     *
     * @throws UnexpectedValueException if a setting is missing or has the wrong type
     * @throws InvalidArgumentException if a setting is invalid
     */
    public function createDbSettings(string $name): DbSettings
    {
        $prefix = 'db.' . $name . '.';
        $environment = $this->environmentSettings;

        return new DbSettings(
            hostName: $environment->getString(key: $prefix . 'hostName'),
            databaseName: $environment->getString(key: $prefix . 'databaseName'),
            userName: $environment->getString(key: $prefix . 'userName'),
            password: $environment->getString(key: $prefix . 'password'),
            timeZone: $environment->has(key: $prefix . 'timeZone')
                ? $environment->getNullableString(key: $prefix . 'timeZone')
                : $environment->timeZone,
            tlsCaFile: $environment->has(key: $prefix . 'tlsCaFile')
                ? $environment->getString(key: $prefix . 'tlsCaFile')
                : null,
        );
    }

    /**
     * @throws DbConnectionException if the connection cannot be opened
     */
    protected function createDb(DbSettings $dbSettings): FrameworkDb
    {
        return new FrameworkDb(
            connectionParameters: DbConnectionParameters::forMysql(dbSettings: $dbSettings),
            queryLog: new DbQueryLogList(clock: $this->clock),
        );
    }
}
