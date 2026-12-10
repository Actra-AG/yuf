<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\mailbox;

use RuntimeException;

/**
 * A message is larger than `ImapSettings::$maxMessageBytes` and was not fetched. Move it to another folder (e.g. for
 * manual review), otherwise every later run finds it again.
 */
final class ImapMessageTooLargeException extends RuntimeException
{
    public function __construct(public readonly int $uid, public readonly int $size, public readonly int $maxBytes)
    {
        parent::__construct(
            message: 'The message with UID ' . $uid . ' has ' . $size . ' bytes, more than the maximum of ' . $maxBytes
            . '.',
        );
    }
}
