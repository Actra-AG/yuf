<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\core\FileTitleList;
use actra\yuf\core\Route;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileTitleListTest extends TestCase
{
    public function testOnlyKnowsTheListedTitlesExactly(): void
    {
        $route = new Route(path: '/', viewDirectory: '/tmp/views/', requiresLogin: false);
        $list = new FileTitleList(fileTitles: ['about-us']);

        $this->assertTrue($list->hasFileTitle(route: $route, fileGroup: null, fileTitle: 'about-us'));
        $this->assertTrue($list->hasFileTitle(route: $route, fileGroup: 'group', fileTitle: 'about-us'));
        $this->assertFalse($list->hasFileTitle(route: $route, fileGroup: null, fileTitle: 'About-us'));
        $this->assertFalse($list->hasFileTitle(route: $route, fileGroup: null, fileTitle: 'about-us-team'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTitleProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'without hyphen' => ['about'];
        yield 'extension' => ['about-us.html'];
        yield 'path' => ['../about-us'];
        yield 'double hyphen' => ['about--us'];
        yield 'hyphen at the end' => ['about-us-'];
        yield 'placeholder' => ['about-us__DASH__x'];
        yield 'too long' => ['a-' . str_repeat(string: 'b', times: 199)];
    }

    #[DataProvider('invalidTitleProvider')]
    public function testATitleThatIsNeverFoundThrows(string $fileTitle): void
    {
        $this->expectException(LogicException::class);

        new FileTitleList(fileTitles: [$fileTitle]);
    }
}
