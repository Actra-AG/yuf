<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\core\EnvironmentSettings;
use actra\yuf\core\HostPatterns;
use actra\yuf\db\Repositories;
use actra\yuf\tests\Double\core\ConfigurableTestView;
use actra\yuf\tests\Double\core\ViewContextFactory;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * Views read the repositories of the application from their context.
 */
final class ViewContextRepositoriesTest extends TestCase
{
    public function testViewReadsTheRepositoriesOfItsContext(): void
    {
        $repositories = new Repositories(
            environmentSettings: new EnvironmentSettings(
                errorReporting: E_ALL,
                timeZone: 'UTC',
                allowedDomains: new HostPatterns(patterns: ['example.com']),
                logEmailRecipient: '',
                debug: false,
                robots: 'noindex',
            ),
        );
        $view = new ConfigurableTestView(context: ViewContextFactory::create(repositories: $repositories));

        $this->assertSame($repositories, $view->callRepositories());
    }

    public function testWithoutRepositoriesTheViewGetsAHint(): void
    {
        $view = new ConfigurableTestView(context: ViewContextFactory::create());

        try {
            $view->callRepositories();
            ViewContextRepositoriesTest::fail('A LogicException was expected.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('App::withRepositories()', $exception->getMessage());
        }
    }
}
