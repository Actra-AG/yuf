<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\form;

use actra\yuf\form\FormMessages;
use Error;
use PHPUnit\Framework\TestCase;

final class FormMessagesTest extends TestCase
{
    public function testWithReplacesSingleTexts(): void
    {
        $german = FormMessages::german();

        $messages = $german->with(selectEmptyOption: '-- Bitte wählen --');

        $this->assertSame('-- Bitte wählen --', $messages->selectEmptyOption);
        $this->assertSame($german->invalidInput, $messages->invalidInput);
        $this->assertSame('-- Bitte auswählen --', $german->selectEmptyOption);
    }

    public function testWithAnUnknownNameThrows(): void
    {
        $this->expectException(Error::class);
        FormMessages::german()->with(unknownText: 'x');
    }

    public function testDefaultsAreEnglish(): void
    {
        $messages = new FormMessages();

        $this->assertSame('The invalid input was ignored.', $messages->invalidInput);
        $this->assertSame('The given value is invalid.', $messages->invalidValue);
        $this->assertSame('The entered zip code is invalid.', $messages->invalidZipCode);
        $this->assertSame('Please select one of the options.', $messages->selectOneOption);
        $this->assertSame('-- Please select --', $messages->selectEmptyOption);
        $this->assertSame('Selected invalid value in field [field]', $messages->invalidOption);
        $this->assertSame(
            'The form could not be submitted because of a technical problem (invalid CSRF token). Please try again.',
            $messages->invalidCsrfToken,
        );
        $this->assertSame('Cancel', $messages->cancel);
        $this->assertSame('remove', $messages->removeFile);
        $this->assertSame('The file was empty:', $messages->fileEmpty);
        $this->assertSame('The file was uploaded incompletely:', $messages->fileIncomplete);
        $this->assertSame('The file was too big:', $messages->fileTooBig);
        $this->assertSame('A technical error occurred while uploading the file:', $messages->fileTechnicalError);
        $this->assertSame('The file is larger than [maxSize]:', $messages->fileExceedsMaxSize);
        $this->assertSame('The type of the file is not allowed:', $messages->fileTypeNotAllowed);
        $this->assertSame('Only [max] file(s) allowed.', $messages->tooManyFiles);
        $this->assertSame('A file named "[fileName]" has already been uploaded.', $messages->duplicateFile);
        $this->assertSame('The password must have at least [min] characters.', $messages->passwordTooShort);
        $this->assertSame('For internal use only', $messages->spamHoneypotLabel);
        $this->assertSame(
            'Please leave the field labelled "For internal use only" empty.',
            $messages->spamHoneypotFilled,
        );
        $this->assertSame('Please try again.', $messages->spamRetry);
        $this->assertSame('Please enter a valid e-mail address.', $messages->spamRejectedEmailAddress);
        $this->assertSame(
            'The security check failed. Please confirm again that you are human.',
            $messages->captchaFailed,
        );
        $this->assertSame(
            'The security check is not available at the moment. Please try again later.',
            $messages->captchaUnavailable,
        );
    }

    public function testGermanTexts(): void
    {
        $messages = FormMessages::german();

        $this->assertSame('Die ungültige Eingabe wurde ignoriert.', $messages->invalidInput);
        $this->assertSame('Der angegebene Wert ist ungültig.', $messages->invalidValue);
        $this->assertSame('Die eingegebene PLZ ist ungültig.', $messages->invalidZipCode);
        $this->assertSame('Bitte wählen Sie eine der Optionen aus.', $messages->selectOneOption);
        $this->assertSame('-- Bitte auswählen --', $messages->selectEmptyOption);
        $this->assertSame('Ungültige Auswahl im Feld [field].', $messages->invalidOption);
        $this->assertSame(
            'Das Formular konnte wegen eines technischen Problems (ungültiges CSRF-Token) nicht übermittelt werden.'
            . ' Bitte versuchen Sie es erneut.',
            $messages->invalidCsrfToken,
        );
        $this->assertSame('Abbrechen', $messages->cancel);
        $this->assertSame('löschen', $messages->removeFile);
        $this->assertSame('Die Datei war leer:', $messages->fileEmpty);
        $this->assertSame('Die Datei wurde unvollständig hochgeladen:', $messages->fileIncomplete);
        $this->assertSame('Die Datei war zu gross:', $messages->fileTooBig);
        $this->assertSame(
            'Es ist ein technischer Fehler beim Hochladen der Datei aufgetreten:',
            $messages->fileTechnicalError,
        );
        $this->assertSame('Die Datei ist grösser als [maxSize]:', $messages->fileExceedsMaxSize);
        $this->assertSame('Der Dateityp ist nicht erlaubt:', $messages->fileTypeNotAllowed);
        $this->assertSame('Nur [max] Datei(en) möglich.', $messages->tooManyFiles);
        $this->assertSame(
            'Es wurde bereits eine Datei mit dem Dateinamen "[fileName]" hochgeladen.',
            $messages->duplicateFile,
        );
        $this->assertSame('Das Passwort muss mindestens [min] Zeichen lang sein.', $messages->passwordTooShort);
        $this->assertSame('Nur für interne Zwecke', $messages->spamHoneypotLabel);
        $this->assertSame(
            'Bitte lassen Sie das Feld mit der Bezeichnung "Nur für interne Zwecke" leer.',
            $messages->spamHoneypotFilled,
        );
        $this->assertSame('Bitte versuchen Sie es erneut.', $messages->spamRetry);
        $this->assertSame('Bitte geben Sie eine gültige E-Mail-Adresse ein.', $messages->spamRejectedEmailAddress);
        $this->assertSame(
            'Die Sicherheitsprüfung ist fehlgeschlagen. Bitte bestätigen Sie erneut, dass Sie ein Mensch sind.',
            $messages->captchaFailed,
        );
        $this->assertSame(
            'Die Sicherheitsprüfung ist im Moment nicht verfügbar. Bitte versuchen Sie es später erneut.',
            $messages->captchaUnavailable,
        );
    }

    public function testGermanHasNoEnglishDefaultText(): void
    {
        $englishTexts = $this->textsOf(messages: new FormMessages());
        $germanTexts = $this->textsOf(messages: FormMessages::german());

        $this->assertSame(array_keys($englishTexts), array_keys($germanTexts));
        foreach ($germanTexts as $name => $germanText) {
            $this->assertArrayHasKey($name, $englishTexts);
            $this->assertNotSame($englishTexts[$name], $germanText, 'English text in ' . $name);
        }
    }

    public function testGermanHasTheSamePlaceholdersAsTheEnglishDefaults(): void
    {
        $englishTexts = $this->textsOf(messages: new FormMessages());
        $germanTexts = $this->textsOf(messages: FormMessages::german());

        foreach ($englishTexts as $name => $englishText) {
            $this->assertArrayHasKey($name, $germanTexts);
            $this->assertSame(
                $this->placeholdersOf(text: $englishText),
                $this->placeholdersOf(text: $germanTexts[$name]),
                'Placeholders in ' . $name,
            );
        }
    }

    public function testIndividualTextsOverrideTheDefaultsAndTheRestStaysEnglish(): void
    {
        $messages = new FormMessages(invalidInput: 'Ungültig.', cancel: 'Zurück');

        $this->assertSame('Ungültig.', $messages->invalidInput);
        $this->assertSame('Zurück', $messages->cancel);
        $this->assertSame('The given value is invalid.', $messages->invalidValue);
    }

    /**
     * @return array<string>
     */
    private function textsOf(FormMessages $messages): array
    {
        $texts = [];
        foreach (get_object_vars($messages) as $name => $text) {
            $this->assertIsString($text);
            $texts[$name] = $text;
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private function placeholdersOf(string $text): array
    {
        preg_match_all('/\[\w+]/', $text, $matches);
        $placeholders = $matches[0];
        sort($placeholders);

        return $placeholders;
    }
}
