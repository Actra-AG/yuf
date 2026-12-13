<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\common;

use actra\yuf\common\SearchState;
use actra\yuf\core\InputSourceEnum;
use actra\yuf\form\FormOptions;
use actra\yuf\html\HtmlText;
use actra\yuf\session\ArraySessionStorage;
use actra\yuf\session\Session;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use Override;
use PHPUnit\Framework\TestCase;

/**
 * What a `SearchState` remembers across requests (in `yuf.search.<instance name>`) and when it forgets it.
 * `SearchStateRequestTest` covers where the input comes from and the basics; this class adds the edge cases and the
 * storage layout. Defaults are returned but not written: only what the user chose is remembered.
 *
 * A request is simulated by creating a helper with the session of the previous request. The behaviour tests only
 * use `helper()` and the return values; the value shapes are pinned in `testStorageLayout…()` only.
 */
final class SearchStateSessionTest extends TestCase
{
    private const array RANGE = ['minDate' => '2026-01-01', 'maxDate' => '2026-12-31'];

    private ArraySessionStorage $storage;
    private Session $session;

    #[Override]
    protected function setUp(): void
    {
        $this->storage = new ArraySessionStorage();
        $this->session = new Session(storage: $this->storage);
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $post
     */
    private function helper(array $query = [], array $post = [], string $instanceName = 'users'): SearchState
    {
        return SearchState::create(
            instanceName: $instanceName,
            httpRequest: HttpRequestFactory::create(queryParameters: $query, postParameters: $post),
            valueSource: InputSourceEnum::POST,
            session: $this->session,
        );
    }

    /**
     * @param array<int|string, string> $items
     */
    private static function options(array $items): FormOptions
    {
        $formOptions = new FormOptions();
        foreach ($items as $key => $html) {
            $formOptions->addItem(key: (string) $key, htmlText: HtmlText::fromHtml(html: $html));
        }

        return $formOptions;
    }

    public function testStorageLayoutIsOneArrayPerInstanceInTheSearchSection(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status');
        $this->helper(post: ['level' => 'b'])->checkOptionsFilter(
            formOptions: SearchStateSessionTest::options(items: ['a' => 'A', 'b' => 'B']),
            fieldName: 'level',
        );
        $this->helper(query: ['find' => ''], post: ['groups' => ['1']])->checkMultiOptionsFilter(
            formOptions: SearchStateSessionTest::options(items: ['1' => 'One', '2' => 'Two']),
            fieldName: 'groups',
        );
        $this->helper(post: ['from' => '2026-03-01', 'to' => '2026-04-30'])->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
        );

        $this->assertSame(
            [
                'yuf' => [
                    'search' => [
                        'users' => [
                            'status' => 'active',
                            'level' => 'b',
                            'groups' => ['1'],
                            'from' => '01.03.2026',
                            'to' => '30.04.2026',
                        ],
                    ],
                ],
            ],
            $this->storage->all(),
        );
    }

    /**
     * Fix of v4.30.0: before, the defaults were written on the first read.
     */
    public function testFieldsWithoutInputWriteNothingIntoTheSession(): void
    {
        $this->assertSame('all', $this->helper()->checkString(fieldName: 'status', default: 'all'));
        $groups = SearchStateSessionTest::options(items: ['3' => 'Three']);
        $level = SearchStateSessionTest::options(items: ['a' => 'A']);
        $this->assertSame(
            ['3'],
            $this->helper()->checkMultiOptionsFilter(formOptions: $groups, fieldName: 'groups', default: ['3']),
        );
        $this->assertSame(
            'a',
            $this->helper()->checkOptionsFilter(formOptions: $level, fieldName: 'level', default: 'a'),
        );
        $range = $this->helper()->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
        );

        $this->assertSame('2026-01-01', $range['dateFrom']->format(format: 'Y-m-d'));
        $this->assertSame('2026-12-31', $range['dateTo']->format(format: 'Y-m-d'));
        $this->assertSame([], $this->storage->all());
    }

    public function testStorageLayoutOfTheDateRangeIsTheDisplayFormatOfTheChosenDates(): void
    {
        $this->helper(post: ['from' => '2026-03-01'])->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
        );

        $this->assertSame(['yuf' => ['search' => ['users' => ['from' => '01.03.2026']]]], $this->storage->all());
    }

    public function testReadingARememberedValueDoesNotChangeTheSession(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status');
        $before = $this->storage->all();

        $this->helper()->checkString(fieldName: 'status');

        $this->assertSame($before, $this->storage->all());
    }

    public function testValueIsRememberedForTheNextRequests(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status', default: 'all');

        $this->assertSame('active', $this->helper()->checkString(fieldName: 'status', default: 'all'));
        $this->assertSame('active', $this->helper()->checkString(fieldName: 'status', default: 'all'));
    }

    public function testPreselectionIsRememberedEvenIfItEqualsTheDefault(): void
    {
        // The page /list.html?status=open preselects "open"; the form then posts to another URL without it
        $first = $this->helper()->checkString(fieldName: 'status', default: 'open', preselected: 'open');

        $this->assertSame('open', $first);
        $this->assertSame('open', $this->helper()->checkString(fieldName: 'status', default: 'all'));
    }

    public function testInputWinsOverThePreselection(): void
    {
        $value = $this->helper(post: ['status' => 'blocked'])->checkString(fieldName: 'status', preselected: 'open');

        $this->assertSame('blocked', $value);
        $this->assertSame('blocked', $this->helper()->checkString(fieldName: 'status'));
    }

    public function testPreselectionReplacesTheRememberedValue(): void
    {
        $this->helper(post: ['status' => 'blocked'])->checkString(fieldName: 'status');

        $this->assertSame('open', $this->helper()->checkString(fieldName: 'status', preselected: 'open'));
        $this->assertSame('open', $this->helper()->checkString(fieldName: 'status'));
    }

    public function testFilterPreselectionIsRememberedAndAnUnknownOneIgnored(): void
    {
        $options = SearchStateSessionTest::options(items: ['1' => 'A', '2' => 'B']);

        $this->assertSame(2, $this->helper()->checkIntOptionsFilter(formOptions: $options, fieldName: 'level', default: 2, preselected: 2));
        $this->assertSame(2, $this->helper()->checkIntOptionsFilter(formOptions: $options, fieldName: 'level'));
        $this->assertSame(2, $this->helper()->checkIntOptionsFilter(formOptions: $options, fieldName: 'level', preselected: 9));
    }

    public function testNewInputReplacesTheRememberedValue(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status');

        $this->assertSame('blocked', $this->helper(post: ['status' => 'blocked'])->checkString(fieldName: 'status'));
        $this->assertSame('blocked', $this->helper()->checkString(fieldName: 'status'));
    }

    public function testEmptyInputReplacesTheRememberedValueByTheEmptyString(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status', default: 'all');

        $this->assertSame('', $this->helper(post: ['status' => ''])->checkString(fieldName: 'status', default: 'all'));
        $this->assertSame('', $this->helper()->checkString(fieldName: 'status', default: 'all'));
    }

    /**
     * Decision of v4.30.0: a default is not remembered, so a changed default applies until the user chose a value.
     */
    public function testDefaultIsOnlyUsedWhenNothingIsRemembered(): void
    {
        $this->assertSame('all', $this->helper()->checkString(fieldName: 'status', default: 'all'));
        $this->assertSame('other', $this->helper()->checkString(fieldName: 'status', default: 'other'));

        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status', default: 'all');

        $this->assertSame('active', $this->helper()->checkString(fieldName: 'status', default: 'other'));
    }

    public function testValuesAreKeptPerInstanceAndField(): void
    {
        $this->helper(post: ['status' => 'active', 'term' => 'ann'])->checkString(fieldName: 'status');
        $this->helper(post: ['status' => 'active', 'term' => 'ann'])->checkString(fieldName: 'term');

        $this->assertSame('', $this->helper(instanceName: 'orders')->checkString(fieldName: 'status'));
        $this->assertSame('ann', $this->helper()->checkString(fieldName: 'term'));
        $this->assertSame('active', $this->helper()->checkString(fieldName: 'status'));
    }

    public function testFindWithInputRemembersTheInputInsteadOfTheDefault(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status', default: 'all');

        $value = $this->helper(query: ['find' => ''], post: ['status' => 'blocked'])->checkString(
            fieldName: 'status',
            default: 'all',
        );

        $this->assertSame('blocked', $value);
        $this->assertSame('blocked', $this->helper()->checkString(fieldName: 'status', default: 'all'));
    }

    public function testResetOnlyForgetsTheFieldsThatAreChecked(): void
    {
        $this->helper(post: ['status' => 'active', 'term' => 'ann'])->checkString(fieldName: 'status');
        $this->helper(post: ['status' => 'active', 'term' => 'ann'])->checkString(fieldName: 'term');

        $this->helper(query: ['reset' => ''])->checkString(fieldName: 'status');

        $this->assertSame('', $this->helper()->checkString(fieldName: 'status'));
        $this->assertSame('ann', $this->helper()->checkString(fieldName: 'term'));
    }

    public function testFilterKeepsTheRememberedKeyForAnUnknownKeyAndStartsWithTheDefault(): void
    {
        $options = SearchStateSessionTest::options(items: ['a' => 'A', 'b' => 'B']);

        $first = $this->helper(post: ['level' => 'x'])->checkOptionsFilter(formOptions: $options, fieldName: 'level', default: 'a');
        $this->helper(post: ['level' => 'b'])->checkOptionsFilter(formOptions: $options, fieldName: 'level', default: 'a');
        $next = $this->helper(post: ['level' => 'x'])->checkOptionsFilter(formOptions: $options, fieldName: 'level', default: 'a');

        $this->assertSame('a', $first);
        $this->assertSame('b', $next);
    }

    public function testFilterIsResetByFindAndResetToTheDefault(): void
    {
        $options = SearchStateSessionTest::options(items: ['a' => 'A', 'b' => 'B']);
        $this->helper(post: ['level' => 'b'])->checkOptionsFilter(formOptions: $options, fieldName: 'level', default: 'a');

        $value = $this->helper(query: ['reset' => ''])->checkOptionsFilter(formOptions: $options, fieldName: 'level', default: 'a');

        $this->assertSame('a', $value);
        $this->assertSame('a', $this->helper()->checkOptionsFilter(formOptions: $options, fieldName: 'level', default: 'a'));
    }

    public function testMultiFilterIsRememberedAndResetToTheDefaultByFindAndReset(): void
    {
        $options = SearchStateSessionTest::options(items: ['1' => 'One', '2' => 'Two', '5' => 'Five']);
        $this->helper(query: ['find' => ''], post: ['groups' => ['2']])->checkMultiOptionsFilter(
            formOptions: $options,
            fieldName: 'groups',
        );

        $remembered = $this->helper()->checkMultiOptionsFilter(formOptions: $options, fieldName: 'groups', default: ['5']);
        $reset = $this->helper(query: ['reset' => ''])->checkMultiOptionsFilter(
            formOptions: $options,
            fieldName: 'groups',
            default: ['5'],
        );

        $this->assertSame(['2'], $remembered);
        $this->assertSame(['5'], $reset);
        $this->assertSame(['5'], $this->helper()->checkMultiOptionsFilter(formOptions: $options, fieldName: 'groups'));
    }

    public function testDateRangeIsRememberedAndFindAndResetGoBackToTheWholeRange(): void
    {
        $this->helper(post: ['from' => '2026-03-01', 'to' => '2026-04-30'])->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
        );

        $remembered = $this->helper()->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
        );
        $reset = $this->helper(query: ['reset' => ''])->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
            defaultFrom: '2026-02-01',
        );

        $this->assertSame('2026-03-01', $remembered['dateFrom']->format(format: 'Y-m-d'));
        $this->assertSame('2026-04-30', $remembered['dateTo']->format(format: 'Y-m-d'));
        $this->assertSame('2026-02-01', $reset['dateFrom']->format(format: 'Y-m-d'));
        $this->assertSame('2026-12-31', $reset['dateTo']->format(format: 'Y-m-d'));
    }

    public function testDateRangeWithInvalidOrReversedInputIsCorrected(): void
    {
        $reversed = $this->helper(post: ['from' => '2026-06-01', 'to' => '2026-03-01'])->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
        );
        $invalid = $this->helper(post: ['from' => 'nonsense', 'to' => ''])->checkDateRangeFilter(
            dateRange: SearchStateSessionTest::RANGE,
            fromField: 'from',
            toField: 'to',
        );

        $this->assertSame('2026-06-01', $reversed['dateTo']->format(format: 'Y-m-d'));
        $this->assertSame('2026-01-01', $invalid['dateFrom']->format(format: 'Y-m-d'));
        $this->assertSame('2026-12-31', $invalid['dateTo']->format(format: 'Y-m-d'));
        $this->assertSame(
            '2026-01-01',
            $this->helper()->checkDateRangeFilter(
                dateRange: SearchStateSessionTest::RANGE,
                fromField: 'from',
                toField: 'to',
            )['dateFrom']->format(format: 'Y-m-d'),
        );
    }

    public function testValuesAreGoneAfterTheUserDataWasCleared(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status');

        $this->session->clearUserData();

        $this->assertSame('', $this->helper()->checkString(fieldName: 'status'));
    }

    public function testValuesOfAnotherSessionAreNotVisible(): void
    {
        $this->helper(post: ['status' => 'active'])->checkString(fieldName: 'status');
        $this->storage->replaceAll(data: []);

        $this->assertSame('', $this->helper()->checkString(fieldName: 'status'));
    }
}
