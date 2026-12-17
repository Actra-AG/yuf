<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\core\Language;
use actra\yuf\core\LanguageCollection;
use actra\yuf\core\LocaleHandler;
use actra\yuf\core\Route;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RouteTest extends TestCase
{
    private string $viewDirectory;

    #[Override]
    protected function setUp(): void
    {
        $this->viewDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yuf-route-'
            . bin2hex(string: random_bytes(length: 8)) . DIRECTORY_SEPARATOR;
        $languageDirectory = $this->viewDirectory . 'frontend/language/en/';
        mkdir(directory: $languageDirectory, recursive: true);
        file_put_contents(
            filename: $languageDirectory . 'global.lang.php',
            data: "<?php\n\$txt = ['global' => 'G'];\n",
        );
        file_put_contents(
            filename: $languageDirectory . 'detail.lang.php',
            data: "<?php\n\$txt = ['detail' => 'D'];\n",
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        $files = glob(pattern: $this->viewDirectory . 'frontend/language/en/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink(filename: $file);
        }
        rmdir(directory: $this->viewDirectory . 'frontend/language/en');
        rmdir(directory: $this->viewDirectory . 'frontend/language');
        rmdir(directory: $this->viewDirectory . 'frontend');
        rmdir(directory: $this->viewDirectory);
    }

    private function createLocaleHandler(Language $language): LocaleHandler
    {
        return new LocaleHandler(
            language: $language,
            availableLanguages: new LanguageCollection(languages: [$language]),
        );
    }

    public function testViewDirectoryIsExtendedByViewGroup(): void
    {
        $route = new Route(path: '/', viewDirectory: '/app/view/', requiresLogin: false, viewGroup: 'frontend');

        $this->assertSame('/app/view/frontend/', $route->viewDirectory);
    }

    public function testViewDirectoryWithoutViewGroupEndsWithSlash(): void
    {
        $route = new Route(path: '/', viewDirectory: '/app/view/', requiresLogin: false);

        $this->assertSame('/app/view//', $route->viewDirectory);
    }

    public function testLoadLocalizedTextLoadsTheGlobalAndTheFileTexts(): void
    {
        $english = new Language(code: 'en', locale: 'en_US.UTF-8');
        $route = new Route(path: '/', viewDirectory: $this->viewDirectory, requiresLogin: false, viewGroup: 'frontend', language: $english);
        $localeHandler = $this->createLocaleHandler(language: $english);

        $route->loadLocalizedText(fileTitle: 'detail', localeHandler: $localeHandler);

        $this->assertSame(['global' => 'G', 'detail' => 'D'], $localeHandler->getAllText());
    }

    public function testLoadLocalizedTextWithoutFileTitleLoadsOnlyTheGlobalTexts(): void
    {
        $english = new Language(code: 'en', locale: 'en_US.UTF-8');
        $route = new Route(path: '/', viewDirectory: $this->viewDirectory, requiresLogin: false, viewGroup: 'frontend', language: $english);
        $localeHandler = $this->createLocaleHandler(language: $english);

        $route->loadLocalizedText(fileTitle: '', localeHandler: $localeHandler);

        $this->assertSame(['global' => 'G'], $localeHandler->getAllText());
    }

    public function testLoadLocalizedTextDoesNotLoadAFileOutsideOfTheLanguageDirectory(): void
    {
        file_put_contents(
            filename: $this->viewDirectory . 'frontend/language/outside.lang.php',
            data: "<?php\n\$txt = ['outside' => 'O'];\n",
        );
        $english = new Language(code: 'en', locale: 'en_US.UTF-8');
        $route = new Route(path: '/', viewDirectory: $this->viewDirectory, requiresLogin: false, viewGroup: 'frontend', language: $english);
        $localeHandler = $this->createLocaleHandler(language: $english);

        $this->expectException(RuntimeException::class);

        try {
            $route->loadLocalizedText(fileTitle: '../outside', localeHandler: $localeHandler);
        } finally {
            unlink(filename: $this->viewDirectory . 'frontend/language/outside.lang.php');
        }
    }

    public function testLoadLocalizedTextIgnoresAMissingFile(): void
    {
        $english = new Language(code: 'en', locale: 'en_US.UTF-8');
        $route = new Route(path: '/', viewDirectory: $this->viewDirectory, requiresLogin: false, viewGroup: 'frontend', language: $english);
        $localeHandler = $this->createLocaleHandler(language: $english);

        $route->loadLocalizedText(fileTitle: 'unknown', localeHandler: $localeHandler);

        $this->assertSame(['global' => 'G'], $localeHandler->getAllText());
    }

    public function testLoadLocalizedTextIgnoresALanguageWithoutDirectory(): void
    {
        $german = new Language(code: 'de', locale: 'de_CH.UTF-8');
        $route = new Route(path: '/', viewDirectory: $this->viewDirectory, requiresLogin: false, viewGroup: 'frontend', language: $german);
        $localeHandler = $this->createLocaleHandler(language: $german);

        $route->loadLocalizedText(fileTitle: 'detail', localeHandler: $localeHandler);

        $this->assertSame([], $localeHandler->getAllText());
    }

    public function testRouteWithoutLanguageHasNoTexts(): void
    {
        $route = new Route(path: '/', viewDirectory: $this->viewDirectory, requiresLogin: false, viewGroup: 'frontend');
        $localeHandler = new LocaleHandler(language: null, availableLanguages: new LanguageCollection());

        $route->loadLocalizedText(fileTitle: 'detail', localeHandler: $localeHandler);

        $this->assertSame([], $localeHandler->getAllText());
    }

    public function testRouteWithRequestLanguageLoadsTheTextsOfTheLanguageOfTheLocaleHandler(): void
    {
        $english = new Language(code: 'en', locale: 'en_US.UTF-8');
        $route = new Route(
            path: '/',
            viewDirectory: $this->viewDirectory,
            requiresLogin: false,
            viewGroup: 'frontend',
            usesRequestLanguage: true,
        );
        $localeHandler = $this->createLocaleHandler(language: $english);

        $route->loadLocalizedText(fileTitle: 'detail', localeHandler: $localeHandler);

        $this->assertSame(['global' => 'G', 'detail' => 'D'], $localeHandler->getAllText());
    }

    public function testRouteWithFixedLanguageIgnoresTheLanguageOfTheLocaleHandler(): void
    {
        $german = new Language(code: 'de', locale: 'de_CH.UTF-8');
        $english = new Language(code: 'en', locale: 'en_US.UTF-8');
        $route = new Route(path: '/', viewDirectory: $this->viewDirectory, requiresLogin: false, viewGroup: 'frontend', language: $german);
        $localeHandler = $this->createLocaleHandler(language: $english);

        $route->loadLocalizedText(fileTitle: 'detail', localeHandler: $localeHandler);

        $this->assertSame([], $localeHandler->getAllText());
    }

    public function testFixedLanguageAndRequestLanguageThrow(): void
    {
        $this->expectException(LogicException::class);

        new Route(
            path: '/',
            viewDirectory: $this->viewDirectory,
            requiresLogin: false,
            language: new Language(code: 'de', locale: 'de_CH.UTF-8'),
            usesRequestLanguage: true,
        );
    }

    public function testUnguardedFileTitlesAreOnlyExemptFromTheGuard(): void
    {
        $route = new Route(
            path: '/backend/',
            viewDirectory: '/app/view/',
            requiresLogin: false,
            requiresStrictContext: true,
            unguardedFileTitles: ['loginShared'],
        );

        $this->assertFalse($route->requiresStrictContextFor(fileTitle: 'loginShared'));
        // Compared exactly: another spelling stays guarded
        $this->assertTrue($route->requiresStrictContextFor(fileTitle: 'loginshared'));
        $this->assertTrue($route->requiresStrictContextFor(fileTitle: 'index'));
    }

    public function testRouteWithoutGuardDoesNotRequireTheStrictContext(): void
    {
        $route = new Route(path: '/', viewDirectory: '/app/view/', requiresLogin: false);

        $this->assertFalse($route->requiresStrictContextFor(fileTitle: 'index'));
    }

    /**
     * @return array<string, array{bool, list<string>, string}>
     */
    public static function invalidUnguardedFileTitlesProvider(): array
    {
        return [
            'route not guarded' => [false, ['loginShared'], 'has unguardedFileTitles but not requiresStrictContext'],
            'empty title' => [true, [''], 'empty title in unguardedFileTitles'],
            'duplicate titles' => [true, ['loginShared', 'loginShared'], 'duplicate titles in unguardedFileTitles'],
        ];
    }

    /**
     * @param list<string> $fileTitles
     */
    #[DataProvider('invalidUnguardedFileTitlesProvider')]
    public function testInvalidUnguardedFileTitlesThrow(
        bool $requiresStrictContext,
        array $fileTitles,
        string $expectedMessage,
    ): void {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        new Route(
            path: '/backend/',
            viewDirectory: '/app/view/',
            requiresLogin: false,
            requiresStrictContext: $requiresStrictContext,
            unguardedFileTitles: $fileTitles,
        );
    }

    public function testRouteWithLoginRequiresItForAllButThePublicPages(): void
    {
        $route = new Route(
            path: '/backend/',
            viewDirectory: '/app/view/',
            requiresLogin: true,
            publicFileTitles: ['passwordReset'],
        );

        $this->assertTrue($route->requiresLoginFor(fileTitle: 'index'));
        $this->assertFalse($route->requiresLoginFor(fileTitle: 'passwordReset'));
        $this->assertFalse(
            new Route(path: '/', viewDirectory: '/app/view/', requiresLogin: false)->requiresLoginFor(fileTitle: 'index'),
        );
    }

    public function testPublicFileTitlesNeedALoginRoute(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('has publicFileTitles but not requiresLogin');

        new Route(path: '/', viewDirectory: '/app/view/', requiresLogin: false, publicFileTitles: ['index']);
    }

    public function testRequiresViewWithAViewCallbackThrows(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('has requiresView and a viewCallback');

        new Route(
            path: '/',
            viewDirectory: '/app/view/',
            requiresLogin: false,
            viewCallback: static fn(): string => '',
            requiresView: true,
        );
    }
}
