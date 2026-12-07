<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Double\db;

use actra\yuf\db\DbSettings;
use actra\yuf\db\FrameworkDb;
use actra\yuf\db\Repositories;
use Override;

/**
 * Repositories whose databases are in-memory SQLite databases (`SqliteDatabase`), with the settings they were opened
 * with, and a project-like repository method.
 */
final class SqliteRepositories extends Repositories
{
    /** @var list<DbSettings> */
    public array $openedDbSettings = [];

    public function userName(int $id): ?string
    {
        return $this->db(name: 'main')->selectRow(
            sql: 'SELECT name FROM users WHERE id = ?',
            parameters: [$id],
        )?->getString(column: 'name');
    }

    #[Override]
    protected function createDb(DbSettings $dbSettings): FrameworkDb
    {
        $this->openedDbSettings[] = $dbSettings;

        return SqliteDatabase::create();
    }
}
