<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use LogicException;
use Override;

/**
 * The listed titles are pages, in every file group of the route: also pages with a view but without a content file.
 */
final readonly class FileTitleList implements FileTitleLookup
{
    /**
     * @param list<string> $fileTitles Titles with a hyphen (`['about-us', 'news-archive']`), compared exactly
     *
     * @throws LogicException for a title without hyphen (it needs no entry), with other characters than letters,
     *     digits, `_` and single hyphens between them, with `__DASH__` or longer than 200 characters: it would never
     *     be found
     */
    public function __construct(private array $fileTitles)
    {
        foreach ($fileTitles as $fileTitle) {
            if (!HyphenatedFileTitle::isValid(fileTitle: $fileTitle)) {
                throw new LogicException(message: '"' . $fileTitle . '" is no file title with a hyphen.');
            }
        }
    }

    #[Override]
    public function hasFileTitle(Route $route, ?string $fileGroup, string $fileTitle): bool
    {
        return in_array(needle: $fileTitle, haystack: $this->fileTitles, strict: true);
    }
}
