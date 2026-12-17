<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\core\FileTitleLookup;
use actra\yuf\core\HostPatterns;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\PathVarSeparatorEnum;
use actra\yuf\core\RequestHandler;
use actra\yuf\core\ResolvedRoute;
use actra\yuf\core\Route;
use actra\yuf\core\RouteCollection;
use actra\yuf\exception\NotFoundException;
use actra\yuf\tests\Double\core\HttpRequestFactory;
use actra\yuf\tests\Double\core\RecordingFileTitleLookup;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * File titles with hyphens (`Route::$hyphenatedFileTitles` or another `Route::$pathVarSeparator`).
 */
final class RequestHandlerHyphenatedTitleTest extends TestCase
{
    private function resolve(
        string $uri,
        ?FileTitleLookup $lookup,
        string $path = '/',
        ?string $forceFileName = null,
        string $defaultFileName = 'index.html',
        PathVarSeparatorEnum $separator = PathVarSeparatorEnum::HYPHEN,
    ): ResolvedRoute {
        return new RequestHandler(
            httpRequest: HttpRequestFactory::create(host: 'example.com', uri: $uri),
            routeCollection: new RouteCollection(routes: [new Route(
                path: $path,
                viewDirectory: '/tmp/views/',
                requiresLogin: true,
                defaultFileName: $defaultFileName,
                forceFileName: $forceFileName,
                publicFileTitles: ['agenda', 'about-us'],
                hyphenatedFileTitles: $lookup,
                pathVarSeparator: $separator,
            )]),
            availableLanguages: new LanguageCollection(),
            hostPolicy: new HostPatterns(patterns: ['example.com']),
            session: null,
        )->resolveRoute();
    }

    /**
     * @return iterable<string, array{string, non-empty-list<string>}>
     */
    public static function fileNameProvider(): iterable
    {
        yield 'longest title' => ['/agenda-archive-2025.html', ['agenda-archive-2025']];
        yield 'shorter title and a variable' => ['/agenda-archive-2026.html', ['agenda-archive', '2026']];
        yield 'title and two variables' => ['/news-article-my-title.html', ['news-article', 'my', 'title']];
        yield 'no title with hyphen' => ['/agenda-2026-12.html', ['agenda', '2026', '12']];
        yield 'without hyphen' => ['/agenda.html', ['agenda']];
        yield 'without extension' => ['/agenda-archive', ['agenda-archive']];
        yield 'dash in a variable' => ['/agenda-archive-a__DASH__b.html', ['agenda-archive', 'a-b']];
        yield 'dash is no part of a title' => ['/agenda-archive__DASH__2025.html', ['agenda', 'archive-2025']];
        yield 'empty variable' => ['/agenda-archive-.html', ['agenda-archive', '']];
        yield 'double hyphen' => ['/agenda--archive.html', ['agenda', '', 'archive']];
    }

    /**
     * @param non-empty-list<string> $pathVars
     */
    #[DataProvider('fileNameProvider')]
    public function testTheLongestKnownTitleWins(string $uri, array $pathVars): void
    {
        $resolvedRoute = $this->resolve(
            uri: $uri,
            lookup: new RecordingFileTitleLookup(
                fileTitles: ['agenda-archive', 'agenda-archive-2025', 'news-article'],
            ),
        );

        $this->assertSame($pathVars[0], $resolvedRoute->fileTitle);
        $this->assertSame($pathVars, $resolvedRoute->pathVars);
    }

    public function testWithoutLookupTheFirstHyphenStartsThePathVariables(): void
    {
        $this->assertSame(['about', 'us'], $this->resolve(uri: '/about-us.html', lookup: null)->pathVars);
    }

    /**
     * The access rules see the page that is shown, not the first part of its name.
     */
    public function testTheLoginIsDecidedByTheResolvedTitle(): void
    {
        $archive = $this->resolve(
            uri: '/agenda-archive.html',
            lookup: new RecordingFileTitleLookup(fileTitles: ['agenda-archive']),
        );
        $this->assertTrue($archive->route->requiresLoginFor(fileTitle: $archive->fileTitle));

        $public = $this->resolve(
            uri: '/about-us.html',
            lookup: new RecordingFileTitleLookup(fileTitles: ['about-us']),
        );
        $this->assertFalse($public->route->requiresLoginFor(fileTitle: $public->fileTitle));

        $unknown = $this->resolve(uri: '/about-us.html', lookup: new RecordingFileTitleLookup());
        $this->assertTrue($unknown->route->requiresLoginFor(fileTitle: $unknown->fileTitle));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidFileNameProvider(): iterable
    {
        yield 'parent directory' => ['/..%2fa-b.html'];
        yield 'slash' => ['/a%2fb-c.html'];
        yield 'backslash' => ['/a\\b-c.html'];
        yield 'null byte' => ['/a%00-b.html'];
        yield 'dot' => ['/a.b-c.html'];
    }

    #[DataProvider('invalidFileNameProvider')]
    public function testTheLookupIsNeverAskedForAPath(string $uri): void
    {
        $lookup = new RecordingFileTitleLookup();
        try {
            $this->resolve(uri: $uri, lookup: $lookup, path: '/${fileName}');
            RequestHandlerHyphenatedTitleTest::fail('NotFoundException expected');
        } catch (NotFoundException) {
            $this->assertSame([], $lookup->questions);
        }
    }

    public function testTheLookupIsNotAskedWithAnInvalidFileGroup(): void
    {
        $lookup = new RecordingFileTitleLookup();
        try {
            $this->resolve(uri: '/shop/../x/a-b.html', lookup: $lookup, path: '/shop/${fileGroup}/${fileName}');
            RequestHandlerHyphenatedTitleTest::fail('NotFoundException expected');
        } catch (NotFoundException) {
            $this->assertSame([], $lookup->questions);
        }
    }

    public function testTheLookupIsAskedFromTheLongestToTheShortestTitleWithTheGroup(): void
    {
        $lookup = new RecordingFileTitleLookup();
        $this->resolve(uri: '/shop/g/a-b-c.html', lookup: $lookup, path: '/shop/${fileGroup}/${fileName}');

        $this->assertSame(['g/a-b-c', 'g/a-b'], $lookup->questions);
    }

    public function testManyHyphensAskALimitedNumberOfTimes(): void
    {
        $lookup = new RecordingFileTitleLookup();
        $this->resolve(uri: '/' . str_repeat(string: 'a-', times: 2000) . 'a.html', lookup: $lookup);

        $this->assertCount(99, $lookup->questions);
    }

    public function testTheForcedAndTheDefaultFileNameMayHaveAHyphen(): void
    {
        $lookup = new RecordingFileTitleLookup(fileTitles: ['about-us']);

        $this->assertSame(
            'about-us',
            $this->resolve(uri: '/x.html', lookup: $lookup, forceFileName: 'about-us.html')->fileTitle,
        );
        $this->assertSame(
            'about-us',
            $this->resolve(uri: '/', lookup: $lookup, defaultFileName: 'about-us.html')->fileTitle,
        );
    }

    /**
     * @return iterable<string, array{string, PathVarSeparatorEnum, non-empty-list<string>}>
     */
    public static function separatorProvider(): iterable
    {
        $underscore = PathVarSeparatorEnum::UNDERSCORE;
        $tilde = PathVarSeparatorEnum::TILDE;
        yield 'underscore' => ['/news-archive_2026_my-title.html', $underscore, ['news-archive', '2026', 'my-title']];
        yield 'tilde' => ['/news-archive~2026~my_title-x.html', $tilde, ['news-archive', '2026', 'my_title-x']];
        yield 'title with underscore' => ['/news_archive~2026.html', $tilde, ['news_archive', '2026']];
        yield 'without variable' => ['/about-us.html', $underscore, ['about-us']];
        yield 'no placeholder' => ['/news~a__DASH__b.html', $tilde, ['news', 'a__DASH__b']];
    }

    /**
     * @param non-empty-list<string> $pathVars
     */
    #[DataProvider('separatorProvider')]
    public function testAnotherSeparatorAllowsHyphensInEveryTitle(
        string $uri,
        PathVarSeparatorEnum $separator,
        array $pathVars,
    ): void {
        $resolvedRoute = $this->resolve(uri: $uri, lookup: null, separator: $separator);

        $this->assertSame($pathVars[0], $resolvedRoute->fileTitle);
        $this->assertSame($pathVars, $resolvedRoute->pathVars);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTitleWithTildeProvider(): iterable
    {
        yield from RequestHandlerHyphenatedTitleTest::invalidFileNameProvider();
        yield 'hyphen at the start' => ['/-about.html'];
        yield 'hyphen at the end' => ['/about-~2.html'];
        yield 'double hyphen' => ['/about--us.html'];
    }

    #[DataProvider('invalidTitleWithTildeProvider')]
    public function testAnotherSeparatorStillAllowsNamesOnly(string $uri): void
    {
        $this->expectException(NotFoundException::class);

        $this->resolve(uri: $uri, lookup: null, path: '/${fileName}', separator: PathVarSeparatorEnum::TILDE);
    }

    public function testALookupWithAnotherSeparatorThrows(): void
    {
        $this->expectException(LogicException::class);

        $this->resolve(
            uri: '/about-us.html',
            lookup: new RecordingFileTitleLookup(),
            separator: PathVarSeparatorEnum::UNDERSCORE,
        );
    }
}
