<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

/**
 * Says which file titles with a hyphen are pages of a route (`Route::$hyphenatedFileTitles`), so `/about-us.html` is
 * the page `about-us` instead of the page `about` with the path variable `us`. Implement it in the project if neither
 * `ExistingContentFiles` nor `FileTitleList` knows the pages, e.g. for content files in a directory per language.
 */
interface FileTitleLookup
{
    /**
     * Asked from the longest to the shortest title of the requested file name until one is found, never for a title
     * without hyphen: up to 99 times per request, so keep it cheap (no query per
     * call).
     *
     * @param ?string $fileGroup Validated group of the file, `null` for none
     * @param string $fileTitle Names of letters, digits and `_`, separated by single hyphens; never a path
     */
    public function hasFileTitle(Route $route, ?string $fileGroup, string $fileTitle): bool;
}
