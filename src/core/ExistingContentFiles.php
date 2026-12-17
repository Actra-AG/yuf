<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use Override;

/**
 * Every content file of the route is a page: `<view directory>/<viewGroup>/html/[<fileGroup>/]<file title>.html`.
 *
 * Not for a directory with hyphenated templates that only a view shows (`contentFileName`): they would be pages of
 * their own, without the access check of that view. List the pages with `FileTitleList` there, or put a dot in the
 * name of such a template (`report.detail.html`): a file title never has one.
 */
final readonly class ExistingContentFiles implements FileTitleLookup
{
    #[Override]
    public function hasFileTitle(Route $route, ?string $fileGroup, string $fileTitle): bool
    {
        $directory = $route->viewDirectory . 'html/' . ($fileGroup === null ? '' : $fileGroup . '/');

        return is_file(filename: $directory . $fileTitle . '.html');
    }
}
