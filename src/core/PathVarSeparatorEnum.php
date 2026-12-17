<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

/**
 * The character between the file title and the path variables of a file name. Only characters that browsers and mail
 * programs never encode in a URL; not `.`, it starts the file extension.
 */
enum PathVarSeparatorEnum: string
{
    /** `/news-2026.html`: the default */
    case HYPHEN = '-';
    /** `/news-archive_2026.html`: file titles may contain `-`, but no `_` */
    case UNDERSCORE = '_';
    /** `/news-archive~2026.html`: file titles may contain `-` and `_` */
    case TILDE = '~';
}
