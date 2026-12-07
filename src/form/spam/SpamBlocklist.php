<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\form\spam;

use actra\yuf\core\Logger;
use actra\yuf\phone\PhoneNumber;
use actra\yuf\phone\PhoneParseException;
use actra\yuf\phone\PhoneRenderer;
use InvalidArgumentException;

/**
 * Senders and contents a public form rejects (`SpamProtection::$blocklist`), e.g. the address, the domain and the
 * phone number of a directory service that sends the same advertisement again and again. `Form::validate()` compares
 * the values of all e-mail fields with `$emailAddresses`, the values of all text, textarea and e-mail fields with
 * `$phrases` and the values of all phone number fields with `$phoneNumbers` (also the child fields of toggle fields;
 * not the fields of the spam protection).
 */
final readonly class SpamBlocklist
{
    /** @var list<string> Trimmed and lower case */
    public array $emailAddresses;
    /** @var list<string> Lower case */
    public array $phrases;
    /** @var list<string> In the internal format (`+41.790000000`) */
    public array $phoneNumbers;

    /**
     * @param list<string> $emailAddresses Compared case-insensitively with the whole address
     * @param list<string> $phrases Found case-insensitively anywhere in a value (e.g. `example.com`)
     * @param list<string> $phoneNumbers In international format (`+41 79 000 00 00`); compared with the number of a
     *     phone number field in any format (`079 000 00 00`)
     * @param bool $silentDrop A match makes `validate()` fail without an error (`Form::$spamDropped`), so the project
     *     can show its usual confirmation and the sender gets no hint to change the text; otherwise the form gets the
     *     error `FormMessages::$spamRejectedEmailAddress` or `$spamRejectedContent`
     * @param ?Logger $logger Logs each match with the form name and the kind of entry, never the submitted values;
     *     `null` as explicit opt-out
     *
     * @throws InvalidArgumentException if an entry is empty or a phone number is not in international format
     */
    public function __construct(
        array $emailAddresses,
        array $phrases,
        array $phoneNumbers,
        public bool $silentDrop,
        public ?Logger $logger,
    ) {
        $this->emailAddresses = array_map(
            callback: static fn(string $emailAddress): string => SpamBlocklist::normalizeText(
                text: trim(string: $emailAddress),
                kind: 'e-mail address',
            ),
            array: $emailAddresses,
        );
        $this->phrases = array_map(
            callback: static fn(string $phrase): string => SpamBlocklist::normalizeText(text: $phrase, kind: 'phrase'),
            array: $phrases,
        );
        $this->phoneNumbers = array_map(
            callback: static fn(string $phoneNumber): string => SpamBlocklist::normalizePhoneNumber(
                phoneNumber: $phoneNumber,
            ) ?? throw new InvalidArgumentException(
                message: 'The phone number ' . $phoneNumber . ' of the spam blocklist is not in international format.',
            ),
            array: $phoneNumbers,
        );
    }

    /**
     * The first entry the submitted values match: e-mail addresses, then phrases, then phone numbers.
     *
     * @param list<string> $emailAddresses The values of the e-mail fields
     * @param list<string> $texts The values of the text, textarea and e-mail fields
     * @param list<string> $phoneNumbers The values of the phone number fields (a valid number in the internal format)
     *
     * @return ?SpamBlocklistMatchEnum `null` if no entry matches
     */
    public function match(array $emailAddresses, array $texts, array $phoneNumbers): ?SpamBlocklistMatchEnum
    {
        foreach ($emailAddresses as $emailAddress) {
            if (
                in_array(
                    needle: mb_strtolower(string: trim(string: $emailAddress)),
                    haystack: $this->emailAddresses,
                    strict: true,
                )
            ) {
                return SpamBlocklistMatchEnum::EMAIL_ADDRESS;
            }
        }
        foreach ($texts as $text) {
            $lowerText = mb_strtolower(string: $text);
            foreach ($this->phrases as $phrase) {
                if (str_contains(haystack: $lowerText, needle: $phrase)) {
                    return SpamBlocklistMatchEnum::PHRASE;
                }
            }
        }
        foreach ($phoneNumbers as $phoneNumber) {
            $normalized = SpamBlocklist::normalizePhoneNumber(phoneNumber: $phoneNumber);
            if ($normalized !== null && in_array(needle: $normalized, haystack: $this->phoneNumbers, strict: true)) {
                return SpamBlocklistMatchEnum::PHONE_NUMBER;
            }
        }

        return null;
    }

    private static function normalizeText(string $text, string $kind): string
    {
        if (trim(string: $text) === '') {
            throw new InvalidArgumentException(message: 'The spam blocklist contains an empty ' . $kind . '.');
        }

        return mb_strtolower(string: $text);
    }

    /**
     * @return ?string The number in the internal format; `null` if it is not a phone number in international format
     */
    private static function normalizePhoneNumber(string $phoneNumber): ?string
    {
        try {
            $parsed = PhoneNumber::createFromString(input: $phoneNumber, defaultCountryCode: null);
        } catch (PhoneParseException) {
            return null;
        }

        return PhoneRenderer::renderInternalFormat(phoneNumber: $parsed);
    }
}
