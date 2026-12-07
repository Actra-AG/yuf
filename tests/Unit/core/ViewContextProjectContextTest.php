<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\core;

use actra\yuf\tests\Double\core\ConfigurableTestView;
use actra\yuf\tests\Double\core\ViewContextFactory;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Views read the project context of the application from their context.
 */
final class ViewContextProjectContextTest extends TestCase
{
    public function testViewReadsTheProjectContextOfItsContext(): void
    {
        $projectContext = new stdClass();
        $view = new ConfigurableTestView(context: ViewContextFactory::create(projectContext: $projectContext));

        $this->assertSame($projectContext, $view->callProjectContext());
    }

    public function testWithoutProjectContextTheViewGetsAHint(): void
    {
        $view = new ConfigurableTestView(context: ViewContextFactory::create());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('No project context is set: add it with App::withProjectContext().');
        $view->callProjectContext();
    }
}
