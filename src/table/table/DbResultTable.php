<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\table\table;

use actra\yuf\clock\Clock;
use actra\yuf\common\CsvFile;
use actra\yuf\core\HttpRequest;
use actra\yuf\core\NativeResponseSender;
use actra\yuf\core\ResponseSender;
use actra\yuf\db\DbQuery;
use actra\yuf\db\FrameworkDb;
use actra\yuf\security\SecurityHeaderSettings;
use actra\yuf\session\Session;
use actra\yuf\session\SessionSectionEnum;
use actra\yuf\table\column\AbstractTableColumn;
use actra\yuf\table\column\ActionsColumn;
use actra\yuf\table\column\CallbackColumn;
use actra\yuf\table\filter\TableFilter;
use actra\yuf\table\renderer\SortableTableHeadRenderer;
use actra\yuf\table\renderer\TablePaginationRenderer;
use actra\yuf\table\TableItem;
use actra\yuf\table\TableItemCollection;
use actra\yuf\table\TableMessages;
use actra\yuf\table\TableSessionState;
use actra\yuf\table\TableSortDirectionEnum;
use actra\yuf\template\TemplateEngine;
use Generator;
use InvalidArgumentException;
use Override;

/**
 * Extension point (`actra/backend` extends it for its tables): a table of the result of a database query, with sorting,
 * pagination and an optional filter. Sorting and page come from the query string of the request (never from posted
 * data), the sort column only from the sortable columns of this table, and are kept in the session.
 */
class DbResultTable extends SmartTable
{
    protected const string PARAM_SORT = 'sort';
    protected const string PARAM_RESET = 'reset';
    protected const string PARAM_PAGE = 'page';
    public const string PARAM_FIND = 'find';

    private const string SORT_COLUMN_KEY = 'sortColumn';
    private const string SORT_DIRECTION_KEY = 'sortDirection';
    private const string PAGINATION_PAGE_KEY = 'paginationPage';
    protected const string FILTER = '[filter]';
    protected const string PAGINATION = '[pagination]';
    protected const string TABLE_FOOTER = '[footer]';
    /** @var array<string, string> Names and values as they are in the request; the links encode them */
    public private(set) array $additionalLinkParameters = [];
    private ?int $totalAmount = null;
    private bool $filledDataBySelectQuery = false;
    private bool $isFilterAndSortingApplied = false;
    private ?AbstractTableColumn $defaultSortColumn = null;
    /** Whether the current sorting has been chosen by the user instead of being the default one. */
    private bool $hasUserDefinedSorting = false;
    /** @var array<string, bool> Ascending per escaped column, appended after the order part of the sort column */
    private array $sortTieBreakers = [];
    private TablePaginationRenderer $tablePaginationRenderer;
    private int $filledAmount = 0;
    private readonly TableSessionState $state;

    /**
     * @param string $identifier Can be the name of the main table but must be unique per page
     * @param Session $session Keeps sorting and page of the user (`ViewContext::$session`)
     * @param int $itemsPerPage Rows per page, at least 1
     * @param bool $limitToOnePage Whether a result that does not fit on one page is cut instead of paginated
     * @param TableMessages $messages The texts of the table (German by default)
     */
    public function __construct(
        string $identifier,
        public readonly FrameworkDb $db,
        public readonly DbQuery $dbQuery,
        private readonly TemplateEngine $templateEngine,
        private readonly HttpRequest $httpRequest,
        Session $session,
        private readonly ?TableFilter $tableFilter = null,
        ?TablePaginationRenderer $tablePaginationRenderer = null,
        ?SortableTableHeadRenderer $sortableTableHeadRenderer = null,
        private readonly int $itemsPerPage = 25,
        public bool $limitToOnePage = false,
        TableMessages $messages = new TableMessages(),
    ) {
        if ($itemsPerPage < 1) {
            throw new InvalidArgumentException(
                message: 'Items per page of table "' . $identifier . '" must be at least 1, '
                . $itemsPerPage . ' given.',
            );
        }
        parent::__construct(
            identifier: $identifier,
            tableHeadRenderer: $sortableTableHeadRenderer ?? new SortableTableHeadRenderer(),
            tableItemCollection: new TableItemCollection(),
            messages: $messages,
        );
        $this->fullHtml = DbResultTable::FILTER . '<div class="table-meta table-meta-header">'
            . SmartTable::TOTAL_AMOUNT . DbResultTable::PAGINATION . '</div><div class="table-wrap">'
            . SmartTable::TABLE . '</div>' . DbResultTable::TABLE_FOOTER;
        $this->state = new TableSessionState(session: $session, section: SessionSectionEnum::TABLES);
        $this->tablePaginationRenderer = $tablePaginationRenderer ?? new TablePaginationRenderer();
    }

    #[Override]
    protected function getNoDataHtml(): string
    {
        return DbResultTable::FILTER . parent::getNoDataHtml();
    }

    #[Override]
    public function addColumn(AbstractTableColumn $abstractTableColumn, bool $isDefaultSortColumn = false): void
    {
        parent::addColumn(abstractTableColumn: $abstractTableColumn);

        if ($isDefaultSortColumn) {
            $this->defaultSortColumn = $abstractTableColumn;
        }
    }

    /**
     * Adds a stable secondary order after the sort column (chosen by the user or the default one), so rows with equal
     * values in the sort column keep their order across pages (e.g. the primary key). Recommended for every sortable
     * table. A tie-breaker equal to the current sort column is skipped; adding a column again changes its direction.
     *
     * @param string $column Column of the query (e.g. "c.id"), chosen by the application (never user input)
     *
     * @throws InvalidArgumentException For an empty or incomplete column or other characters than [a-zA-Z0-9_.`]
     */
    public function addSortTieBreaker(string $column, bool $ascending = true): void
    {
        $this->sortTieBreakers[DbQuery::escapeOrderColumn(column: $column)] = $ascending;
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function getTemplatePlaceholders(): array
    {
        $pagination = $this->tablePaginationRenderer->render(
            dbResultTable: $this,
            templateEngine: $this->templateEngine,
            entriesPerPage: $this->itemsPerPage,
        );

        return [
            DbResultTable::FILTER => $this->tableFilter?->render(templateEngine: $this->templateEngine) ?? '',
            DbResultTable::PAGINATION => $pagination,
            DbResultTable::TABLE_FOOTER => $pagination === ''
                ? ''
                : '<div class="table-meta table-meta-footer">' . $pagination . '</div>',
        ];
    }

    public function fillBySelectQuery(): void
    {
        if ($this->filledDataBySelectQuery) {
            return;
        }

        $this->applyFilterAndSorting();
        $this->initPaginationPage();
        $res = $this->dbQuery->selectFromDb(
            db: $this->db,
            offset: ($this->getCurrentPaginationPage() - 1) * $this->itemsPerPage,
            rowCount: $this->itemsPerPage,
        );
        foreach ($res as $dataItem) {
            $this->addDataItem(tableItem: new TableItem(dataObject: $dataItem));
        }
        $this->filledDataBySelectQuery = true;
        $this->filledAmount = count(value: $res);
    }

    /**
     * Sends all rows of the table as CSV download and ends the script: the rows the table shows with its current
     * filter and sorting, but not only the current page. Nothing is held in memory (the rows are read and written one
     * by one), and the page of the table is not changed. Call it before the table renders anything.
     *
     * The first row has the labels of the columns (tags removed, entities decoded), then one row per result row with
     * the values as the database delivers them (`NULL` is an empty cell, so no cell moves). An `ActionsColumn` and a
     * `CallbackColumn` without export value (`exportValueFunction:`) are not exported; the other columns need a column
     * of their identifier in the query.
     *
     * @param string $fileName Name of the download, chosen by the application (never user input)
     * @param ?SecurityHeaderSettings $securityHeaderSettings HSTS of the site (in a view:
     *                                                       `$this->context->securityHeaderSettings`); `null`: none
     */
    public function exportCsv(
        string $fileName,
        Clock $clock,
        ?SecurityHeaderSettings $securityHeaderSettings,
        ResponseSender $responseSender = new NativeResponseSender(),
    ): never {
        $exportColumns = array_filter(
            array: $this->columns,
            callback: static fn(AbstractTableColumn $column): bool => !$column instanceof ActionsColumn
                && (!$column instanceof CallbackColumn || $column->isExported()),
        );
        $this->applyFilterAndSorting();
        $csvFile = new CsvFile(
            fileName: $fileName,
            headersList: array_values(
                array: array_map(
                    callback: static fn(AbstractTableColumn $column): string => html_entity_decode(
                        string: strip_tags(string: $column->label->render()),
                        flags: ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
                        encoding: 'UTF-8',
                    ),
                    array: $exportColumns,
                ),
            ),
        );
        $csvFile->pushDownloadAndExit(
            httpRequest: $this->httpRequest,
            clock: $clock,
            securityHeaderSettings: $securityHeaderSettings,
            responseSender: $responseSender,
            moreRows: $this->iterateExportRows(columns: array_values(array: $exportColumns)),
        );
    }

    /**
     * @param list<AbstractTableColumn> $columns The columns to export
     *
     * @return Generator<int, list<bool|float|int|string>>
     */
    private function iterateExportRows(array $columns): Generator
    {
        $dbQueryData = $this->dbQuery->getDbQueryData(offset: 0, rowCount: PHP_INT_MAX);
        foreach ($this->db->iterateRows(sql: $dbQueryData->query, parameters: $dbQueryData->params) as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $cells[] = ($column instanceof CallbackColumn
                    ? $column->getExportValue(row: $row)
                    : $row->getScalar(column: $column->identifier)) ?? '';
            }
            yield $cells;
        }
    }

    /**
     * Validates the filter and applies the sorting of the user (else the default one) and the tie-breakers to the
     * query, once.
     */
    private function applyFilterAndSorting(): void
    {
        if ($this->isFilterAndSortingApplied) {
            return;
        }
        $this->isFilterAndSortingApplied = true;
        $this->tableFilter?->validate(dbResultTable: $this);
        $this->initSorting();
        $sortColumn = $this->getCurrentSortColumn();
        if ($sortColumn === null || $sortColumn === '') {
            return;
        }
        if ($this->hasUserDefinedSorting) {
            // A sorting which has been chosen by the user replaces the one of the given DbQuery
            // (e.g. a sorting by the relevance of a fulltext search).
            $this->dbQuery->clearOrderParts();
        }
        $this->dbQuery->addOrderPart(
            column: $sortColumn,
            ascending: $this->getCurrentSortDirection()->isAscending(),
        );
        $escapedSortColumn = DbQuery::escapeOrderColumn(column: $sortColumn);
        foreach ($this->sortTieBreakers as $escapedColumn => $ascending) {
            if ($escapedColumn !== $escapedSortColumn) {
                $this->dbQuery->addOrderPart(column: $escapedColumn, ascending: $ascending);
            }
        }
    }

    private function initSorting(): void
    {
        $requestedSorting = $this->readRequestedSorting();
        if ($requestedSorting !== null) {
            [$requestedSortColumn, $requestedSortDirection] = $requestedSorting;
            $this->state->set(
                identifier: $this->identifier,
                index: DbResultTable::SORT_COLUMN_KEY,
                value: $requestedSortColumn,
            );
            $this->state->set(
                identifier: $this->identifier,
                index: DbResultTable::SORT_DIRECTION_KEY,
                value: $requestedSortDirection->value,
            );
        }

        if ($this->httpRequest->getQueryString(name: DbResultTable::PARAM_RESET) !== null) {
            // Back to the default sorting: the defaults are not stored
            $this->state->remove(identifier: $this->identifier, index: DbResultTable::SORT_COLUMN_KEY);
            $this->state->remove(identifier: $this->identifier, index: DbResultTable::SORT_DIRECTION_KEY);
        }
        // The sorting has been chosen by the user, either within this request or a previous one.
        $this->hasUserDefinedSorting = $this->getStoredSortColumn() !== null;
    }

    /**
     * The sorting of the request (`sort=<table>|<column>|<direction>`) if it is valid for this table: the column has to
     * be one of its sortable columns (a whitelist, the value is never used otherwise).
     *
     * @return array{string, TableSortDirectionEnum}|null
     */
    private function readRequestedSorting(): ?array
    {
        $requestedSorting = trim(string: (string) $this->httpRequest->getQueryString(name: DbResultTable::PARAM_SORT));
        $parts = explode(separator: '|', string: $requestedSorting);
        if (count(value: $parts) !== 3) {
            return null;
        }
        [$requestedTable, $requestedColumn, $requestedDirection] = $parts;
        $direction = TableSortDirectionEnum::tryFrom(value: $requestedDirection);
        if ($requestedTable !== $this->identifier || $direction === null) {
            return null;
        }
        foreach ($this->columns as $abstractTableColumn) {
            if ($abstractTableColumn->isSortable && $abstractTableColumn->identifier === $requestedColumn) {
                return [$abstractTableColumn->identifier, $direction];
            }
        }

        return null;
    }

    /**
     * The column the table is sorted by: the choice of the user, else the default sort column (the first column if
     * none is defined as default); `null` for a table without columns.
     */
    public function getCurrentSortColumn(): ?string
    {
        return $this->getStoredSortColumn() ?? $this->getDefaultSortColumn()?->identifier;
    }

    private function getStoredSortColumn(): ?string
    {
        $storedSortColumn = $this->state->get(identifier: $this->identifier, index: DbResultTable::SORT_COLUMN_KEY);
        if ($storedSortColumn === null || $storedSortColumn === '') {
            return null;
        }

        // The session is not trusted: only a sortable column of this table is used, otherwise the default applies
        return array_any(
            $this->columns,
            static fn(AbstractTableColumn $column): bool => $column->isSortable
                && $column->identifier === $storedSortColumn,
        ) ? $storedSortColumn : null;
    }

    private function getDefaultSortColumn(): ?AbstractTableColumn
    {
        return $this->defaultSortColumn ?? ($this->columns === [] ? null : current(array: $this->columns));
    }

    private function initPaginationPage(): void
    {
        $inputPageArr = explode(
            separator: '|',
            string: trim(
                string: (string) $this->httpRequest->getQueryString(name: DbResultTable::PARAM_PAGE),
            ),
        );
        $inputPage = (int) $inputPageArr[0];
        $inputTable = trim(string: array_key_exists(key: 1, array: $inputPageArr) ? $inputPageArr[1] : '');
        // A page whose offset does not fit into an integer cannot exist
        $lastPossiblePage = intdiv(num1: PHP_INT_MAX, num2: $this->itemsPerPage);
        if ($inputTable === $this->identifier && $inputPage > 0 && $inputPage <= $lastPossiblePage) {
            $this->setCurrentPaginationPage(page: $inputPage);
        }

        if (
            $this->httpRequest->getQueryString(name: DbResultTable::PARAM_FIND) !== null
            || $this->httpRequest->getQueryString(name: DbResultTable::PARAM_RESET) !== null
        ) {
            $this->setCurrentPaginationPage(page: 1);
        }
    }

    public function setCurrentPaginationPage(int $page): void
    {
        // The first page is the default, it needs no entry in the session
        if ($page === $this->getCurrentPaginationPage()) {
            return;
        }
        $this->state->set(
            identifier: $this->identifier,
            index: DbResultTable::PAGINATION_PAGE_KEY,
            value: (string) $page,
        );
    }

    /**
     * The page of the user, 1 if none is stored.
     */
    public function getCurrentPaginationPage(): int
    {
        $storedPage = (int) $this->state->get(identifier: $this->identifier, index: DbResultTable::PAGINATION_PAGE_KEY);

        return max(1, $storedPage);
    }

    /**
     * The sort direction: the choice of the user, else the one of the default sort column (ascending if the column
     * does not say otherwise).
     */
    public function getCurrentSortDirection(): TableSortDirectionEnum
    {
        $storedDirection = $this->state->get(identifier: $this->identifier, index: DbResultTable::SORT_DIRECTION_KEY);
        if ($storedDirection !== null && $this->getStoredSortColumn() !== null) {
            $direction = TableSortDirectionEnum::tryFrom(value: $storedDirection);
            if ($direction !== null) {
                return $direction;
            }
        }

        return TableSortDirectionEnum::fromAscending(
            ascending: $this->getDefaultSortColumn()?->sortAscendingByDefault !== false,
        );
    }

    /**
     * @param string $key Name of a parameter of the links (not encoded)
     * @param string $value Not encoded
     */
    public function addAdditionalLinkParameter(string $key, string $value): void
    {
        $this->additionalLinkParameters[$key] = $value;
    }

    #[Override]
    public function getTotalAmount(): int
    {
        if ($this->totalAmount !== null) {
            return $this->totalAmount;
        }

        $this->fillBySelectQuery();

        if ($this->limitToOnePage) {
            return $this->totalAmount = $this->filledAmount;
        }
        // A page that is not full is the last one: the total is known without a COUNT query (an empty page after the
        // first one may be beyond the end, so it is counted)
        $currentPage = $this->getCurrentPaginationPage();
        if ($this->filledAmount < $this->itemsPerPage && ($currentPage === 1 || $this->filledAmount > 0)) {
            return $this->totalAmount = ($currentPage - 1) * $this->itemsPerPage + $this->filledAmount;
        }

        return $this->totalAmount = $this->dbQuery->getTotalAmount(db: $this->db);
    }
}
