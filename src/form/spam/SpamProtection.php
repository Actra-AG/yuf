<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\form\spam;

use actra\yuf\clock\Clock;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The spam protection of a public form, added with `Form::addSpamProtection()`: a honeypot text field that must stay
 * empty (hidden by the CSS of the project) and a hidden field with the signed render time, checked by `SpamCheck` in
 * `Form::validate()`, the rate limit of the submits (`FormRateLimit`) and optionally a blocklist of senders and
 * contents (`SpamBlocklist`) and a CAPTCHA (`FormCaptcha`).
 */
final readonly class SpamProtection
{
    public SpamCheck $spamCheck;

    /**
     * @param string $secret At least 32 bytes, e.g. from `.env.php`; never from the request
     * @param ?FormRateLimit $rateLimit Counts every submit per client IP address; `null` as explicit opt-out (e.g. the
     *     form is limited elsewhere)
     * @param ?FormCaptcha $captcha A CAPTCHA widget, verified after all other rules; `null` as explicit opt-out
     * @param ?SpamBlocklist $blocklist Senders and contents to reject, checked before the other rules; `null` as
     *     explicit opt-out
     * @param string $honeypotName Name (and id) of the honeypot field
     * @param string $renderTimeName Name of the hidden field with the signed render time
     * @param int $minSeconds A submission earlier than this after rendering is too fast
     * @param int $maxSeconds A submission later than this after rendering is expired
     *
     * @throws InvalidArgumentException if the secret is too short, the time range is invalid or two fields of the spam
     *     protection have the same name
     */
    public function __construct(
        Clock $clock,
        #[SensitiveParameter]
        string $secret,
        public ?FormRateLimit $rateLimit,
        public ?FormCaptcha $captcha,
        public ?SpamBlocklist $blocklist,
        public string $honeypotName = 'internal',
        public string $renderTimeName = 'timestamp',
        int $minSeconds = 3,
        int $maxSeconds = 3600,
    ) {
        $fieldNames = [$honeypotName, $renderTimeName];
        if ($captcha !== null) {
            $fieldNames[] = $captcha->fieldName;
        }
        if (count(value: array_unique(array: $fieldNames)) !== count(value: $fieldNames)) {
            throw new InvalidArgumentException(message: 'The fields of the spam protection need different names.');
        }
        $this->spamCheck = new SpamCheck(
            clock: $clock,
            secret: $secret,
            minSeconds: $minSeconds,
            maxSeconds: $maxSeconds,
        );
    }
}
