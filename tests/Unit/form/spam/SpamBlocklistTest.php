<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Unit\form\spam;

use actra\yuf\form\spam\SpamBlocklist;
use actra\yuf\form\spam\SpamBlocklistMatchEnum;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpamBlocklistTest extends TestCase
{
    private static function createBlocklist(): SpamBlocklist
    {
        return new SpamBlocklist(
            emailAddresses: ['INFO@example.com', 'office@example.com'],
            phrases: ['Spam-Directory.example'],
            phoneNumbers: ['+41 79 000 00 00'],
            silentDrop: true,
            logger: null,
        );
    }

    /**
     * @return array<string, array{string, ?SpamBlocklistMatchEnum}>
     */
    public static function provideEmailAddresses(): array
    {
        return [
            'same' => ['info@example.com', SpamBlocklistMatchEnum::EMAIL_ADDRESS],
            'other case' => ['Info@Example.COM', SpamBlocklistMatchEnum::EMAIL_ADDRESS],
            'with spaces' => [' info@example.com ', SpamBlocklistMatchEnum::EMAIL_ADDRESS],
            'second address' => ['office@example.com', SpamBlocklistMatchEnum::EMAIL_ADDRESS],
            'other address' => ['customer@example.com', null],
            'address containing an entry' => ['xinfo@example.com', null],
        ];
    }

    #[DataProvider('provideEmailAddresses')]
    public function testEmailAddresses(string $emailAddress, ?SpamBlocklistMatchEnum $expected): void
    {
        $match = SpamBlocklistTest::createBlocklist()->match(
            emailAddresses: [$emailAddress],
            texts: [],
            phoneNumbers: [],
        );

        $this->assertSame($expected, $match);
    }

    /**
     * @return array<string, array{string, ?SpamBlocklistMatchEnum}>
     */
    public static function provideTexts(): array
    {
        return [
            'within a text' => ["Hello\nVisit www.spam-directory.example today", SpamBlocklistMatchEnum::PHRASE],
            'other case' => ['SPAM-DIRECTORY.EXAMPLE', SpamBlocklistMatchEnum::PHRASE],
            'similar text' => ['spam-directory.example.org is not spam-directory example', SpamBlocklistMatchEnum::PHRASE],
            'different text' => ['spam directory example', null],
            'no phone number in a text' => ['Call +41 79 000 00 00', null],
        ];
    }

    #[DataProvider('provideTexts')]
    public function testPhrases(string $text, ?SpamBlocklistMatchEnum $expected): void
    {
        $match = SpamBlocklistTest::createBlocklist()->match(
            emailAddresses: [],
            texts: ['first text', $text],
            phoneNumbers: [],
        );

        $this->assertSame($expected, $match);
    }

    /**
     * @return array<string, array{string, ?SpamBlocklistMatchEnum}>
     */
    public static function providePhoneNumbers(): array
    {
        return [
            'internal format of a phone number field' => ['+41.790000000', SpamBlocklistMatchEnum::PHONE_NUMBER],
            'international format' => ['+41 79 000 00 00', SpamBlocklistMatchEnum::PHONE_NUMBER],
            'without spaces' => ['+41790000000', SpamBlocklistMatchEnum::PHONE_NUMBER],
            'other number' => ['+41.790000001', null],
            'empty' => ['', null],
            'no phone number' => ['abc', null],
        ];
    }

    #[DataProvider('providePhoneNumbers')]
    public function testPhoneNumbers(string $phoneNumber, ?SpamBlocklistMatchEnum $expected): void
    {
        $match = SpamBlocklistTest::createBlocklist()->match(
            emailAddresses: [],
            texts: [],
            phoneNumbers: [$phoneNumber],
        );

        $this->assertSame($expected, $match);
    }

    public function testEmptyBlocklistMatchesNothing(): void
    {
        $blocklist = new SpamBlocklist(
            emailAddresses: [],
            phrases: [],
            phoneNumbers: [],
            silentDrop: false,
            logger: null,
        );

        $this->assertNull(
            $blocklist->match(emailAddresses: ['a@example.com'], texts: ['text'], phoneNumbers: ['+41.790000000']),
        );
    }

    /**
     * @return array<string, array{list<string>, list<string>, list<string>}>
     */
    public static function provideInvalidEntries(): array
    {
        return [
            'empty e-mail address' => [[' '], [], []],
            'empty phrase' => [[], [''], []],
            'blank phrase' => [[], ['  '], []],
            'phone number without country code' => [[], [], ['079 000 00 00']],
            'no phone number' => [[], [], ['abc']],
        ];
    }

    /**
     * @param list<string> $emailAddresses
     * @param list<string> $phrases
     * @param list<string> $phoneNumbers
     */
    #[DataProvider('provideInvalidEntries')]
    public function testInvalidEntriesThrow(array $emailAddresses, array $phrases, array $phoneNumbers): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SpamBlocklist(
            emailAddresses: $emailAddresses,
            phrases: $phrases,
            phoneNumbers: $phoneNumbers,
            silentDrop: false,
            logger: null,
        );
    }
}
