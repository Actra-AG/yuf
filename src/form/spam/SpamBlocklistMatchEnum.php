<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\form\spam;

/**
 * The kind of entry of a `SpamBlocklist` that a submission matched.
 */
enum SpamBlocklistMatchEnum
{
    case EMAIL_ADDRESS;
    case PHRASE;
    case PHONE_NUMBER;
}
