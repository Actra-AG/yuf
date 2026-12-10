<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\form\component\collection;

use actra\yuf\clock\FixedClock;
use actra\yuf\form\component\collection\Form;
use actra\yuf\form\component\field\EmailField;
use actra\yuf\form\component\field\HiddenIntegerField;
use actra\yuf\form\component\field\PhoneNumberField;
use actra\yuf\form\component\field\TextAreaField;
use actra\yuf\form\component\field\TextField;
use actra\yuf\form\component\field\ToggleField;
use actra\yuf\form\component\FormControl;
use actra\yuf\form\FormInput;
use actra\yuf\form\FormMessages;
use actra\yuf\form\FormOptions;
use actra\yuf\form\settings\AutoCompleteEnum;
use actra\yuf\form\spam\SpamBlocklist;
use actra\yuf\form\spam\SpamCheck;
use actra\yuf\form\spam\SpamProtection;
use actra\yuf\html\HtmlText;
use actra\yuf\tests\Double\core\RecordingLogger;
use actra\yuf\tests\Double\form\FormContextFactory;
use actra\yuf\tests\Double\security\InMemoryCsrfTokenSource;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `Form::addSpamProtection()`: the fields at the position of the call, the check in `validate()` and the messages.
 */
final class FormSpamProtectionTest extends TestCase
{
    private const string SECRET = '0123456789abcdef0123456789abcdef';
    private const int RENDERED_AT = 1_800_000_000;

    private function createForm(
        int $now,
        FormMessages $messages = new FormMessages(),
        bool $withCsrf = false,
        ?HtmlText $globalErrorMessage = null,
        ?SpamBlocklist $blocklist = null,
    ): Form {
        $form = new Form(
            context: FormContextFactory::create(
                csrfTokenSource: $withCsrf ? new InMemoryCsrfTokenSource(token: 'expected-token') : null,
            ),
            name: 'contact',
            globalErrorMessage: $globalErrorMessage,
            messages: $messages,
            csrfProtection: $withCsrf,
        );
        $form->addField(
            formField: new EmailField(
                name: 'email',
                label: HtmlText::fromText(text: 'E-Mail'),
                value: null,
                invalidError: HtmlText::fromText(text: 'invalid'),
                mailDomainResolver: null,
                requiredError: HtmlText::fromText(text: 'required'),
            ),
        );
        $form->addSpamProtection(
            spamProtection: new SpamProtection(
                clock: FormSpamProtectionTest::clockAt(timestamp: $now),
                secret: FormSpamProtectionTest::SECRET,
                rateLimit: null,
                captcha: null,
                blocklist: $blocklist,
            ),
        );
        $form->addComponent(formComponent: new FormControl(name: 'submit', submitLabel: HtmlText::fromText(text: 'Send')));

        return $form;
    }

    private static function clockAt(int $timestamp): FixedClock
    {
        return new FixedClock(now: new DateTimeImmutable(datetime: '@' . $timestamp));
    }

    /**
     * The value of the hidden render time field in the HTML (its random part differs per rendering).
     */
    private static function renderedTime(string $html): string
    {
        if (preg_match(pattern: '/name="timestamp" value="([^"]*)"/', subject: $html, matches: $matches) !== 1) {
            FormSpamProtectionTest::fail('The form has no render time.');
        }

        return $matches[1];
    }

    private static function spamCheckAt(int $timestamp): SpamCheck
    {
        return new SpamCheck(
            clock: FormSpamProtectionTest::clockAt(timestamp: $timestamp),
            secret: FormSpamProtectionTest::SECRET,
        );
    }

    private static function signedRenderTime(?string $sessionBinding = null): string
    {
        return new SpamCheck(
            clock: FormSpamProtectionTest::clockAt(timestamp: FormSpamProtectionTest::RENDERED_AT),
            secret: FormSpamProtectionTest::SECRET,
        )->signRenderTime(formName: 'contact', sessionBinding: $sessionBinding);
    }

    /**
     * @param array<string, string> $post
     */
    private function send(Form $form, array $post): bool
    {
        return $form->validate(input: FormInput::fromArray(data: $post, query: [$form->sentIndicator => '']));
    }

    /**
     * @return array{email: string, internal: string, timestamp: string, csrftoken: string}
     */
    private static function validPost(?string $sessionBinding = null): array
    {
        return [
            'email' => 'customer@example.com',
            'internal' => '',
            'timestamp' => FormSpamProtectionTest::signedRenderTime(sessionBinding: $sessionBinding),
            'csrftoken' => 'expected-token',
        ];
    }

    public function testValidSubmission(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10);

        $this->assertTrue($this->send(form: $form, post: FormSpamProtectionTest::validPost()));
    }

    public function testValidSubmissionWithCsrfToken(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10, withCsrf: true);

        $this->assertTrue(
            $this->send(form: $form, post: FormSpamProtectionTest::validPost(sessionBinding: 'expected-token')),
        );
    }

    public function testRenderTimeOfAnotherSessionIsRejected(): void
    {
        $form = $this->createForm(
            now: FormSpamProtectionTest::RENDERED_AT + 10,
            messages: FormMessages::german(),
            withCsrf: true,
        );

        $isValid = $this->send(form: $form, post: FormSpamProtectionTest::validPost(sessionBinding: 'other-token'));

        $this->assertFalse($isValid);
        $this->assertSame('Bitte versuchen Sie es erneut.', $form->errorCollection->getFirstError()->render());
    }

    public function testRenderedTimeIsBoundToTheSessionOfTheForm(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT, withCsrf: true);

        $renderedTime = FormSpamProtectionTest::renderedTime(html: $form->render());

        $spamCheck = FormSpamProtectionTest::spamCheckAt(timestamp: FormSpamProtectionTest::RENDERED_AT + 10);
        $this->assertTrue($spamCheck->isValidRenderTime(
            formName: 'contact',
            signedRenderTime: $renderedTime,
            sessionBinding: 'expected-token',
        ));
        $this->assertFalse($spamCheck->isValidRenderTime(
            formName: 'contact',
            signedRenderTime: $renderedTime,
            sessionBinding: 'other-token',
        ));
    }

    public function testFilledHoneypotIsAnErrorOfTheForm(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10, messages: FormMessages::german());

        $this->assertFalse($this->send(form: $form, post: ['internal' => 'spam'] + FormSpamProtectionTest::validPost()));
        $this->assertSame(1, $form->errorCollection->count());
        $this->assertSame(
            'Bitte lassen Sie das Feld mit der Bezeichnung &quot;Nur für interne Zwecke&quot; leer.',
            $form->errorCollection->getFirstError()->render(),
        );
    }

    public function testTooFastSubmission(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 2, messages: FormMessages::german());

        $this->assertFalse($this->send(form: $form, post: FormSpamProtectionTest::validPost()));
        $this->assertSame('Bitte versuchen Sie es erneut.', $form->errorCollection->getFirstError()->render());
    }

    public function testExpiredSubmission(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 3601);

        $this->assertFalse($this->send(form: $form, post: FormSpamProtectionTest::validPost()));
        $this->assertSame('Please try again.', $form->errorCollection->getFirstError()->render());
    }

    public function testMissingRenderTime(): void
    {
        $post = FormSpamProtectionTest::validPost();
        unset($post['timestamp']);
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10);

        $this->assertFalse($this->send(form: $form, post: $post));
        $this->assertSame('Please try again.', $form->errorCollection->getFirstError()->render());
    }

    public function testManipulatedRenderTimeAsListIsAVisibleErrorOfTheForm(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10);

        $isValid = $form->validate(
            input: FormInput::fromArray(
                data: ['timestamp' => ['1']] + FormSpamProtectionTest::validPost(),
                query: [$form->sentIndicator => ''],
            ),
        );

        $this->assertFalse($isValid);
        $this->assertSame('Please try again.', $form->errorCollection->getFirstError()->render());
    }

    public function testUnsentFormIsNotChecked(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT);

        $this->assertFalse($form->validate(input: FormInput::fromArray(data: [])));
        $this->assertFalse($form->hasErrors(withChildElements: true));
    }

    public function testSpamFieldsDoNotCountAsChanges(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10);
        $this->send(form: $form, post: ['email' => ''] + FormSpamProtectionTest::validPost());

        $this->assertFalse($form->hasChanges());
    }

    /**
     * @return array<string, array{array<string, string>, int}>
     */
    public static function provideSpamWithInvalidFields(): array
    {
        return [
            'filled honeypot' => [['internal' => 'spam'], FormSpamProtectionTest::RENDERED_AT + 10],
            'expired render time' => [[], FormSpamProtectionTest::RENDERED_AT + 3601],
            'too fast' => [[], FormSpamProtectionTest::RENDERED_AT + 1],
            'forged render time' => [['timestamp' => FormSpamProtectionTest::RENDERED_AT . '.' . str_repeat(string: '0', times: 64)], FormSpamProtectionTest::RENDERED_AT + 10],
        ];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('provideSpamWithInvalidFields')]
    public function testInvalidFieldsShowOnlyTheFieldErrorsAndTheGlobalErrorMessage(array $post, int $now): void
    {
        $form = $this->createForm(
            now: $now,
            messages: FormMessages::german(),
            globalErrorMessage: HtmlText::fromText(text: 'Bitte prüfen Sie Ihre Eingaben.'),
        );

        $this->assertFalse($this->send(form: $form, post: $post + ['email' => 'invalid'] + FormSpamProtectionTest::validPost()));
        $this->assertSame(1, $form->errorCollection->count());
        $this->assertSame('Bitte prüfen Sie Ihre Eingaben.', $form->errorCollection->getFirstError()->render());
        $this->assertSame('invalid', $form->getField(name: 'email')->errorCollection->getFirstError()->render());
    }

    public function testForgedRenderTime(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10);

        $this->assertFalse($this->send(form: $form, post: ['timestamp' => FormSpamProtectionTest::RENDERED_AT . '.' . str_repeat(string: '0', times: 64)] + FormSpamProtectionTest::validPost()));
        $this->assertSame('Please try again.', $form->errorCollection->getFirstError()->render());
    }

    public function testRenderingAfterFieldErrorsKeepsAValidPostedRenderTime(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 3600);
        $post = FormSpamProtectionTest::validPost();
        $this->send(form: $form, post: ['email' => 'invalid'] + $post);

        $this->assertStringContainsString('value="' . $post['timestamp'] . '"', $form->render());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function provideReplacedRenderTimes(): array
    {
        return [
            'expired' => [['timestamp' => FormSpamProtectionTest::signedRenderTime()]],
            'forged' => [['timestamp' => FormSpamProtectionTest::RENDERED_AT . '.' . str_repeat(string: '0', times: 64)]],
            'missing' => [['timestamp' => '']],
            'unsigned' => [['timestamp' => 'posted']],
        ];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('provideReplacedRenderTimes')]
    public function testRenderingAfterFieldErrorsReplacesAnInvalidRenderTimeWithTheCurrentTime(array $post): void
    {
        $now = FormSpamProtectionTest::RENDERED_AT + 3601;
        $form = $this->createForm(now: $now);
        $this->send(form: $form, post: $post + ['email' => 'invalid'] + FormSpamProtectionTest::validPost());

        $html = $form->render();

        $renderedTime = FormSpamProtectionTest::renderedTime(html: $html);
        $this->assertStringStartsWith($now . '.', $renderedTime);
        $this->assertTrue(FormSpamProtectionTest::spamCheckAt(timestamp: $now)->isValidRenderTime(
            formName: 'contact',
            signedRenderTime: $renderedTime,
            sessionBinding: null,
        ));
        $this->assertStringNotContainsString('posted', $html);
    }

    public function testMarkupIsTheMarkupOfTheFieldsProjectsAddThemselves(): void
    {
        $protected = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT, messages: FormMessages::german());
        $own = new Form(
            context: FormContextFactory::create(),
            name: 'contact',
            messages: FormMessages::german(),
            csrfProtection: false,
        );
        $own->addField(
            formField: new EmailField(
                name: 'email',
                label: HtmlText::fromText(text: 'E-Mail'),
                value: null,
                invalidError: HtmlText::fromText(text: 'invalid'),
                mailDomainResolver: null,
                requiredError: HtmlText::fromText(text: 'required'),
            ),
        );
        $own->addField(
            formField: new TextField(
                name: 'internal',
                label: HtmlText::fromHtml(html: 'Nur für interne Zwecke'),
                autoComplete: AutoCompleteEnum::OFF,
            ),
        );
        $own->addField(formField: new HiddenIntegerField(name: 'timestamp', value: FormSpamProtectionTest::RENDERED_AT));
        $own->addComponent(formComponent: new FormControl(name: 'submit', submitLabel: HtmlText::fromText(text: 'Send')));

        $protectedHtml = $protected->render();

        $this->assertSame(
            str_replace(
                search: 'value="' . FormSpamProtectionTest::RENDERED_AT . '"',
                replace: 'value="' . FormSpamProtectionTest::renderedTime(html: $protectedHtml) . '"',
                subject: $own->render(),
            ),
            $protectedHtml,
        );
    }

    public function testSecondSpamProtectionThrows(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT);

        $this->expectException(LogicException::class);
        $form->addSpamProtection(
            spamProtection: new SpamProtection(
                clock: FormSpamProtectionTest::clockAt(timestamp: FormSpamProtectionTest::RENDERED_AT),
                secret: FormSpamProtectionTest::SECRET,
                rateLimit: null,
                captcha: null,
                blocklist: null,
            ),
        );
    }

    private static function createBlocklist(bool $silentDrop, ?RecordingLogger $logger = null): SpamBlocklist
    {
        return new SpamBlocklist(
            emailAddresses: ['info@example.com'],
            phrases: ['spam-directory.example'],
            phoneNumbers: ['+41 79 000 00 00'],
            silentDrop: $silentDrop,
            logger: $logger,
        );
    }

    /**
     * A contact form with the fields the blocklist checks: e-mail, text, textarea, phone number and the text field of
     * a toggle option.
     */
    private function createContactForm(SpamBlocklist $blocklist, FormMessages $messages = new FormMessages()): Form
    {
        $form = $this->createForm(
            now: FormSpamProtectionTest::RENDERED_AT + 10,
            messages: $messages,
            blocklist: $blocklist,
        );
        $form->addField(formField: new TextField(name: 'company', label: HtmlText::fromText(text: 'Company')));
        $form->addField(formField: new TextAreaField(name: 'message', label: HtmlText::fromText(text: 'Message')));
        $form->addField(
            formField: new PhoneNumberField(
                name: 'phone',
                label: HtmlText::fromText(text: 'Phone'),
                value: null,
                invalidErrorMessage: HtmlText::fromText(text: 'invalid phone'),
            ),
        );
        $options = new FormOptions();
        $options->addItem(key: 'no', htmlText: HtmlText::fromText(text: 'No'));
        $options->addItem(key: 'yes', htmlText: HtmlText::fromText(text: 'Yes'));
        $callback = new ToggleField(
            name: 'callback',
            label: HtmlText::fromText(text: 'Callback'),
            formOptions: $options,
            initialValue: 'no',
        );
        $callback->addChildField(
            mainOption: 'yes',
            childField: new TextField(name: 'note', label: HtmlText::fromText(text: 'Note')),
        );
        $form->addField(formField: $callback);

        return $form;
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function provideBlockedContents(): array
    {
        return [
            'e-mail address' => [['email' => ' INFO@example.com']],
            'phrase in the e-mail address' => [['email' => 'sales@spam-directory.example']],
            'phrase in a text field' => [['company' => 'Spam-Directory.example AG']],
            'phrase in a textarea' => [['message' => "Hello\nVisit SPAM-DIRECTORY.EXAMPLE today"]],
            'phrase in the field of a toggle option' => [['callback' => 'yes', 'note' => 'spam-directory.example']],
            'phone number in international format' => [['phone' => '+41 79 000 00 00']],
            'phone number in national format' => [['phone' => '079 000 00 00']],
        ];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('provideBlockedContents')]
    public function testBlocklistDropsMatchesSilently(array $post): void
    {
        $logger = new RecordingLogger();
        $form = $this->createContactForm(
            blocklist: FormSpamProtectionTest::createBlocklist(silentDrop: true, logger: $logger),
        );

        $this->assertFalse($this->send(form: $form, post: $post + FormSpamProtectionTest::validPost()));
        $this->assertTrue($form->spamDropped);
        $this->assertFalse($form->hasErrors(withChildElements: true));
        $this->assertStringNotContainsString('form-error', $form->render());
        $this->assertCount(1, $logger->loggedMessages);
        $this->assertStringStartsWith(
            'The spam blocklist rejected a submission of form contact (',
            $logger->loggedMessages[0],
        );
    }

    public function testLogContainsTheKindOfEntryButNoSubmittedValue(): void
    {
        $logger = new RecordingLogger();
        $form = $this->createContactForm(
            blocklist: FormSpamProtectionTest::createBlocklist(silentDrop: true, logger: $logger),
        );

        $this->send(form: $form, post: ['message' => 'Visit spam-directory.example'] + FormSpamProtectionTest::validPost());

        $this->assertSame(['The spam blocklist rejected a submission of form contact (PHRASE).'], $logger->loggedMessages);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function provideAllowedContents(): array
    {
        return [
            'similar text' => [['message' => 'spam directory example', 'company' => 'directory.example']],
            'phrase in the field of an unselected toggle option' => [['note' => 'spam-directory.example']],
            'other phone number' => [['phone' => '079 000 00 01']],
            'empty phone number' => [['phone' => '']],
        ];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('provideAllowedContents')]
    public function testBlocklistAllowsOtherContents(array $post): void
    {
        $form = $this->createContactForm(blocklist: FormSpamProtectionTest::createBlocklist(silentDrop: true));

        $this->assertTrue($this->send(form: $form, post: $post + FormSpamProtectionTest::validPost()));
        $this->assertFalse($form->spamDropped);
    }

    public function testSilentDropWinsOverAVisibleErrorOfAnotherRule(): void
    {
        $form = $this->createContactForm(blocklist: FormSpamProtectionTest::createBlocklist(silentDrop: true));

        $isValid = $this->send(
            form: $form,
            post: ['internal' => 'spam', 'message' => 'spam-directory.example'] + FormSpamProtectionTest::validPost(),
        );

        $this->assertFalse($isValid);
        $this->assertTrue($form->spamDropped);
        $this->assertFalse($form->hasErrors(withChildElements: true));
    }

    public function testBlocklistIsNotCheckedWithFieldErrors(): void
    {
        $form = $this->createContactForm(blocklist: FormSpamProtectionTest::createBlocklist(silentDrop: true));

        $isValid = $this->send(
            form: $form,
            post: ['email' => 'invalid', 'message' => 'spam-directory.example'] + FormSpamProtectionTest::validPost(),
        );

        $this->assertFalse($isValid);
        $this->assertFalse($form->spamDropped);
    }

    public function testRejectedEmailAddressIsAVisibleErrorWithoutSilentDrop(): void
    {
        $form = $this->createContactForm(
            blocklist: FormSpamProtectionTest::createBlocklist(silentDrop: false),
            messages: FormMessages::german(),
        );

        $this->assertFalse($this->send(form: $form, post: ['email' => 'INFO@example.com'] + FormSpamProtectionTest::validPost()));
        $this->assertFalse($form->spamDropped);
        $this->assertSame(
            'Bitte geben Sie eine gültige E-Mail-Adresse ein.',
            $form->errorCollection->getFirstError()->render(),
        );
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function provideRejectedContents(): array
    {
        return [
            'phrase' => [['message' => 'spam-directory.example']],
            'phone number' => [['phone' => '+41790000000']],
        ];
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('provideRejectedContents')]
    public function testRejectedContentIsAVisibleErrorWithoutSilentDrop(array $post): void
    {
        $form = $this->createContactForm(
            blocklist: FormSpamProtectionTest::createBlocklist(silentDrop: false),
            messages: FormMessages::german(),
        );

        $this->assertFalse($this->send(form: $form, post: $post + FormSpamProtectionTest::validPost()));
        $this->assertSame(1, $form->errorCollection->count());
        $this->assertSame(
            'Ihre Nachricht konnte nicht gesendet werden.',
            $form->errorCollection->getFirstError()->render(),
        );
    }

    public function testWithoutBlocklistNothingIsRejected(): void
    {
        $form = $this->createForm(now: FormSpamProtectionTest::RENDERED_AT + 10);

        $this->assertTrue($this->send(form: $form, post: ['email' => 'info@example.com'] + FormSpamProtectionTest::validPost()));
        $this->assertFalse($form->spamDropped);
    }
}
