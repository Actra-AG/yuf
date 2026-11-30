<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace app\view\backend;

use actra\yuf\auth\AccessRightCollection;
use actra\yuf\core\BaseView;
use actra\yuf\core\InputParameterCollection;
use actra\yuf\core\ViewContext;
use actra\yuf\form\component\collection\Form;
use actra\yuf\form\component\field\TextField;
use actra\yuf\form\component\FormControl;
use actra\yuf\html\HtmlText;
use LogicException;
use Override;

// A guarded page (requiresStrictContext, see example/public/index.php): a link from another site gets the "Continue"
// page (app/error_docs/continue.html), a form post from another site is refused
final class BackendView extends BaseView
{
    private const string NOTE_SESSION_KEY = 'note';

    public function __construct(ViewContext $context)
    {
        parent::__construct(
            context: $context,
            requiredViewGroupName: 'backend',
            ipWhitelist: [],
            authUser: null,
            requiredAccessRights: AccessRightCollection::createEmpty(),
            inputParameterCollection: new InputParameterCollection(),
        );
    }

    #[Override]
    public function execute(): void
    {
        $session = $this->context->session ?? throw new LogicException(message: 'The backend needs a session.');
        $form = new Form(context: $this->context->formContext, name: 'note');
        $note = new TextField(name: 'note', label: HtmlText::fromText(text: 'Note'), maxLength: 100);
        $form->addField(formField: $note);
        $form->addComponent(formComponent: new FormControl(name: 'save', submitLabel: HtmlText::fromText(text: 'Save')));
        if ($form->validate()) {
            // Stored in the session: it survives links from other sites (the session cookie is Lax)
            $session->set(key: BackendView::NOTE_SESSION_KEY, value: $note->getValueAsString());
        }

        $replacements = $this->getHtmlDocument()->replacements;
        $replacements->addText(identifier: 'title', text: 'Backend');
        $replacements->addText(
            identifier: 'note',
            text: $session->getString(key: BackendView::NOTE_SESSION_KEY) ?? '(none)',
        );
        $replacements->addHtml(identifier: 'form', html: $form->render());
    }
}
