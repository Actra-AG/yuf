<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\tests\Double\core;

use actra\yuf\core\FileTitleLookup;
use actra\yuf\core\Route;
use Override;

/**
 * Knows the given titles and records the questions.
 */
final class RecordingFileTitleLookup implements FileTitleLookup
{
    /** @var list<string> `<file group>/<file title>` */
    public array $questions = [];

    /**
     * @param list<string> $fileTitles
     */
    public function __construct(private readonly array $fileTitles = []) {}

    #[Override]
    public function hasFileTitle(Route $route, ?string $fileGroup, string $fileTitle): bool
    {
        $this->questions[] = $fileGroup . '/' . $fileTitle;

        return in_array(needle: $fileTitle, haystack: $this->fileTitles, strict: true);
    }
}
