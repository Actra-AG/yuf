<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\form\renderer;

use actra\yuf\form\component\collection\Form;
use actra\yuf\html\HtmlText;
use actra\yuf\tests\Double\form\FormContextFactory;
use PHPUnit\Framework\TestCase;

/**
 * The errors of the form itself, above its fields (DefaultFormRenderer).
 */
final class FormErrorsMarkupTest extends TestCase
{
    private function createForm(): Form
    {
        return new Form(context: FormContextFactory::create(), name: 'import', csrfProtection: false);
    }

    public function testOneErrorIsAParagraph(): void
    {
        $form = $this->createForm();
        $form->addError(errorMessage: HtmlText::fromText(text: 'First'));

        $this->assertSame(
            '<form method="post" action="?import"><p class="form-error" role="alert" aria-live="assertive">'
            . '<strong>First</strong></p></form>',
            $form->render(),
        );
    }

    public function testTwoErrorsAreOneListWithTwoItems(): void
    {
        $form = $this->createForm();
        $form->addError(errorMessage: HtmlText::fromText(text: 'First'));
        $form->addError(errorMessage: HtmlText::fromText(text: 'Second'));

        $this->assertSame(
            '<form method="post" action="?import"><div class="form-error" role="alert" aria-live="assertive">'
            . '<ul><li>First</li><li>Second</li></ul></div></form>',
            $form->render(),
        );
    }
}
