<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

/**
 * The rule for file titles with a hyphen, shared by the request and the configured titles.
 */
final class HyphenatedFileTitle
{
    // Both limit the lookups of a request with many hyphens; a title of 200 characters has at most 100 parts
    public const int MAX_PARTS = 100;
    private const int MAX_LENGTH = 200;

    /**
     * Names of letters, digits and `_`, separated by single hyphens; without `__DASH__`, the placeholder of a hyphen
     * within a path variable.
     */
    public static function isValid(string $fileTitle): bool
    {
        return strlen(string: $fileTitle) <= HyphenatedFileTitle::MAX_LENGTH
            && !str_contains(haystack: $fileTitle, needle: '__DASH__')
            && preg_match(pattern: '/^[A-Za-z0-9_]+(?:-[A-Za-z0-9_]+)+$/D', subject: $fileTitle) === 1;
    }
}
