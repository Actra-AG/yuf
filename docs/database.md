# Database

## Connection

`FrameworkDb` is a PDO connection that throws on every error, uses native prepared statements and returns native types.
It holds no static state: one object is one connection, which the project creates once and passes on.

```php
$db = new FrameworkDb(
    connectionParameters: DbConnectionParameters::forMysql(
        dbSettings: new DbSettings(
            hostName: 'db.example.com',
            databaseName: 'app',
            userName: 'app_user',
            password: $password,
            timeZone: $environmentSettings->timeZone,
        ),
    ),
    queryLog: new DbQueryLogList(clock: new SystemClock()),
);
```

- `DbSettings` validates its values (they end up in the DSN and the init command). `sqlSafeUpdates` is on by default
  (MySQL refuses `UPDATE` and `DELETE` without a key). `connectTimeoutInSeconds` (default 3) limits the wait for an
  unreachable database.
- `timeZone` (required) sets the time zone of the database session (`time_zone`), so that `NOW()`,
  `CURRENT_TIMESTAMP`, `CURDATE()` and `TIMESTAMP` columns agree with PHP. Pass the `defaultTimeZone` of the
  environment settings, or `null` to keep the zone of the server. A name (`Europe/Zurich`, `UTC`) needs the time zone
  tables of the server (`mariadb-tzinfo-to-sql` / `mysql_tzinfo_to_sql`); without them the connection fails with a
  `DbConnectionException` saying so. A fixed offset (`+01:00`) ignores daylight saving time: use it only for zones
  without. Check a server with `SELECT @@session.time_zone, NOW()`.
- Use `?` placeholders for every value (`select()`, `selectRows()`, `selectRow()`, `execute()`, `prepareSelect()`). The
  values are `float|int|string|null`: convert booleans to `0` / `1`.
- `createInQuery()` creates the placeholders of an `IN (...)` list, `getLastInsertId()` returns the generated ID as
  `int`, `getQueryLog()` the queries run with `logQuery: true`.
- A `DbRuntimeException` carries the SQL and the number of bound values, never the values (they may be personal data).
- Tests: `new FrameworkDb(connectionParameters: new DbConnectionParameters(dsn: 'sqlite::memory:'), queryLog: new DbQueryLogList(clock: new FixedClock(…)))`.

## Databases of the project

`Repositories` reads the databases from `.env.php` and opens each on its first use, once per request. Views get it
without a constructor argument: `App::withRepositories()` in the front controller, `$this->repositories()` in the view.

```php
// .env.php: one block per database, "main" is its name
'db.main.hostName' => 'db',
'db.main.databaseName' => 'db',
'db.main.userName' => 'db',
'db.main.password' => 'db',
'db.main.timeZone' => null, // optional, default: defaultTimeZone; null: the zone of the server (see Connection)
'db.main.tlsCaFile' => '/etc/ssl/db-ca.pem', // optional, remote server only: TLS with verified certificate

// public/index.php
App::fromEnvironment(envFilePath: __DIR__ . '/../.env.php', copyrightYear: 2026)
    ->withRepositories()
    ->withHtmlRoute(path: '/', viewGroup: 'frontend', requiresLogin: false)
    ->run();

// a view
$events = $this->repositories()->db(name: 'main')->selectRows(sql: 'SELECT * FROM events ORDER BY id DESC');
```

A project with own repositories extends the class and passes it with
`withRepositories(class: ProjectRepositories::class)`. Its base view narrows the return type once, so every view gets
the own methods:

```php
class ProjectRepositories extends Repositories
{
    private ?EventRepository $events = null;

    public function events(): EventRepository
    {
        return $this->events ??= new EventRepository(db: $this->db(name: 'main'));
    }
}

abstract class FrontendView extends BaseView
{
    #[Override]
    protected function repositories(): ProjectRepositories
    {
        $repositories = parent::repositories();
        if (!$repositories instanceof ProjectRepositories) {
            throw new LogicException(message: 'Set App::withRepositories(class: ProjectRepositories::class).');
        }

        return $repositories;
    }
}
```

- The constructor is final (`App` creates the object): further dependencies are built inside the class.
- `App::getRepositories()` returns the same object for the project's own setup (e.g. the `connectDb` of a backend:
  `static fn(): FrameworkDb => $app->getRepositories()->db(name: 'main')`), so each database is opened once per
  request.
- `createDb()` may be overridden (another query log, an SQLite database in tests). `ViewTestClient` takes the
  repositories of a view test (`repositories:`).

## Typed rows

`select()` returns untyped `stdClass` rows. `selectRows()` and `selectRow()` return `DbRow` objects whose getters throw
a `DbRowValueException` (column, expected and actual type) for a missing column, `NULL` in a non-nullable getter or a
wrong type. Nothing is cast silently.

```php
final readonly class User
{
    public function __construct(
        public int $id,
        public string $name,
        public ?DateTimeImmutable $lastLogin,
        public UserStatusEnum $status,
    ) {
    }

    public static function fromRow(DbRow $row): User
    {
        return new User(
            id: $row->getInt(column: 'id'),
            name: $row->getString(column: 'name'),
            lastLogin: $row->getNullableDateTimeImmutable(column: 'last_login'),
            status: $row->getEnum(column: 'status', enumClass: UserStatusEnum::class),
        );
    }
}

$row = $db->selectRow(sql: 'SELECT * FROM users WHERE id = ?', parameters: [$id]);
$user = $row === null ? null : User::fromRow(row: $row);
$users = array_map(callback: User::fromRow(...), array: $db->selectRows(sql: 'SELECT * FROM users ORDER BY name'));
```

- Getters: `getString`, `getInt`, `getFloat`, `getDecimal` (canonical decimal string like `'12.50'`), `getBool`
  (`0`/`1`), `getDateTimeImmutable` (DATE, DATETIME, TIMESTAMP), `getEnum`, each with a `getNullable…` variant (except
  `getBool`), and `has()`.
- `getStringList(column:, separator: ',')` splits a string column (`'read,write'`) into `list<string>`: `[]` for `NULL`
  and `''`, empty parts are skipped. Like `getString()` it does not trim (`'a, b'` gives `['a', ' b']`).
- `selectRow()` returns `null` for no row and throws `DbRowCountException` for more than one (it reads at most two).
- `iterateRows()` (`DbSelectStmt::executeAndIterate()`) returns the rows one by one, for exports and cron jobs over
  large tables. A CSV export passes them to `CsvFile::pushDownloadAndExit(moreRows: …)`, which writes them one by one.
- `DbSelectStmt` has the same (`executeAndFetchRows()`, `executeAndFetchRow()`).
- Date and time columns are parsed in the PHP default time zone: set `DbSettings(timeZone:)` to the same zone.
  `DATETIME` columns are stored as given, `TIMESTAMP` columns are converted with the session zone; setting the option
  does not change existing data. Local times in the hour that is repeated when daylight saving time ends cannot be told
  apart in `DATETIME` columns.
  Write them with `DbDateTime::toDateTimeString()` / `toDateString()` (and the `toNullable…` variants) instead of
  `->format('Y-m-d H:i:s')`: they convert the value to the default time zone first, so a value in another time zone
  (e.g. UTC from an external API) reads back as the same point in time.

### Typed values in table columns

Columns of a `DbResultTable` or `SmartTable` get each row as `TableItem`. `getRow()` returns it as `DbRow`;
`renderValue()` returns the HTML-encoded value, `getRawValue()` the value as the database delivers it (a scalar or
`NULL`: `TableItem` holds nothing else).

```php
$dbResultTable->addColumn(abstractTableColumn: new CallbackColumn(
    identifier: 'path',
    label: HtmlText::fromText(text: 'Pfad'),
    callbackFunction: fn(TableItem $tableItem): string => HtmlEncoder::encode(
        value: Category::getPath(id: $tableItem->getRow()->getInt(column: 'ID')),
    ),
));
```

## Query builder

`DbQuery` is created from an SQL query and extended before execution:

```php
$query = DbQuery::createFromSqlQuery(
    query: 'SELECT users.* FROM users WHERE users.active = ?',
    parameters: [1],
);
$query->addJoinPart(joinPart: 'LEFT JOIN groups ON groups.id = users.group_id', parameters: []);
$query->addWherePart(wherePart: 'groups.name = ?', parameters: ['admin']);
$query->addOrderPart(column: 'users.name');
```

- The query of `createFromSqlQuery()` consists of `SELECT`, `FROM`, optional joins and an optional `WHERE` only.
  `GROUP BY`, `HAVING`, `ORDER BY`, `LIMIT` and `UNION` are rejected: sorting and paging are added by `DbQuery`
  (`addOrderPart()`, the offset and row count of `selectFromDb()`). `getTotalAmount()` counts the distinct rows of a
  `SELECT DISTINCT`.
- `selectRowsFromDb(db:, offset:, rowCount:)` is `selectFromDb()` with typed rows: `list<DbRow>` (via `selectRows()`).
- Every added part has exactly one parameter per `?`. Joins go between `FROM` and `WHERE`; each `addWherePart()`
  condition is wrapped in parentheses and combined with `AND`.
- `addOrderPart()` without `parameters` accepts column names only (letters, digits, `_`, `.`, backticks; several
  separated by a comma). Never pass user input that was not checked against your own whitelist of sortable columns.
- With `parameters`, the first argument of `addOrderPart()` is an SQL expression, taken over unchanged: it must never
  contain user input and must not end with `ASC` or `DESC` (use `ascending:`). `clearOrderParts()` removes all sorting.
- A `DbResultTable` replaces the order parts of its query when the user sorts. Rows with equal values in the sort column
  come in an undefined order (MariaDB), also across pages: add a stable secondary order with
  `$dbResultTable->addSortTieBreaker(column: 'c.id')` (after every sort column, also one chosen by the user).

```php
$query->addWherePart(
    wherePart: 'MATCH(products.searchContent) AGAINST (? IN BOOLEAN MODE)',
    parameters: [$searchTerm],
);
$query->addOrderPart(
    column: 'MATCH(products.searchContent) AGAINST (? IN BOOLEAN MODE)',
    parameters: [$searchTerm],
    ascending: false,
);
```

## Boolean search

`SearchQueryBuilder::createBooleanQuery()` turns a search text into a `WHERE` condition with bound parameters:

```php
$data = SearchQueryBuilder::createBooleanQuery(
    spaceSeparatedFieldNames: 'person.firstName person.lastName',
    queryText: $searchTerm, // e.g. 'term +kap -"old address"'
);
$query->addWherePart(wherePart: $data->query, parameters: $data->params);
```

- Every word must be contained in at least one of the fields (`LIKE '%word%'`). Words are combined with `OR`; `and`,
  `or`, `not` or `+word` / `-word` change that. `"quoted phrases"` are one word.
- Case-insensitive, HTML tags are removed, `%`, `_`, `?` and `\` are searched literally. An empty text gives `1=1`.
  Only the first 20 words are used (`SearchQueryBuilder::MAX_SEARCH_WORDS`): no index helps a `LIKE '%…%'`.
- The field names are validated (columns, optionally `table.column` or quoted with backticks); an invalid one throws an
  `InvalidArgumentException`.
