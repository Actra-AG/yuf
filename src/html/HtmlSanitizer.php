<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\html;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use InvalidArgumentException;

/**
 * Reduces HTML from an external source (e.g. product texts of an API) to an allowlist of tags and attributes. Parsed
 * like a browser does (HTML5): disallowed elements are unwrapped (their text is kept), `script`, `style`, `template`,
 * `base`, `meta` and the raw text elements `noscript`, `noembed`, `noframes`, `xmp`, `plaintext` and `iframe` are
 * removed with their content (and cannot be allowed), comments and all other attributes are dropped.
 */
final class HtmlSanitizer
{
    /**
     * Text formatting, lists and tables; no attributes except `colspan`/`rowspan`, no URLs
     */
    public const array DEFAULT_ALLOWED_TAGS = [
        'p' => [],
        'br' => [],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        'sub' => [],
        'sup' => [],
        'table' => [],
        'thead' => [],
        'tbody' => [],
        'tr' => [],
        'th' => ['colspan', 'rowspan'],
        'td' => ['colspan', 'rowspan'],
    ];
    private const string HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';
    // `base` changes the target of every relative URL, `meta` can redirect (refresh) or set the CSP and charset. The
    // content of the raw text elements is parsed differently by PHP (scripting off: `noscript` has elements) and by
    // browsers (text), so sanitized markup would turn into script there (mXSS)
    private const array REMOVED_TAGS = [
        'script',
        'style',
        'template',
        'base',
        'meta',
        'noscript',
        'noembed',
        'noframes',
        'xmp',
        'plaintext',
        'iframe',
    ];
    // Not validated: CSS (`style`), HTML (`srcdoc`), refresh URLs (`http-equiv` with `content`), URL lists of applets
    private const array FORBIDDEN_ATTRIBUTES = ['style', 'srcdoc', 'http-equiv', 'archive'];
    // Attributes with a single URL, including obsolete ones that browsers still load or follow
    private const array URL_ATTRIBUTES = [
        'href',
        'src',
        'cite',
        'action',
        'formaction',
        'poster',
        'background',
        'data',
        'codebase',
        'classid',
        'longdesc',
        'manifest',
        'icon',
        'lowsrc',
        'dynsrc',
        'profile',
    ];
    // Attributes with URLs separated by ASCII whitespace
    private const array URL_LIST_ATTRIBUTES = ['ping'];
    // Attributes with image candidates (`url descriptor, …`)
    private const array SRCSET_ATTRIBUTES = ['srcset', 'imagesrcset'];
    private const array ALLOWED_URL_SCHEMES = ['http', 'https', 'mailto', 'tel'];
    // ASCII whitespace of the HTML spec, which separates the candidates of `srcset` and is stripped around URLs
    private const string ASCII_WHITESPACE = "\t\n\f\r ";

    /**
     * @param array<string, list<string>> $allowedTags Lowercase tag name => allowed lowercase attribute names; URLs
     *     in allowed URL attributes (`href`, `src`, `data`, `ping`, …) are kept only for http, https, mailto, tel or
     *     without scheme (`ping`: every URL); `srcset` and `imagesrcset` are kept only if every candidate URL is
     *     allowed and every descriptor (`2x`, `640w`) is valid, and written back normalized (`url descriptor, …`)
     * @param array<string, list<string>> $allowedUrlPrefixes Lowercase tag name (also in `$allowedTags`) => URL
     *     prefixes, e.g. `['img' => ['/images/']]`: URL attributes of these tags (`src`, `srcset`, `href`, …) are kept
     *     only if they also start with one of the prefixes (case-sensitive, after stripping surrounding ASCII
     *     whitespace) and contain no backslash and no `.`/`..` segment in the path after it. A prefix is a
     *     root-relative path (`/images/`, not `//`) or an `https://host/` URL, each ending with `/`
     *
     * @throws InvalidArgumentException if the allowlist contains `script`, `style`, `template`, `base`, `meta`, the
     *     attributes
     *     `style`, `srcdoc`, `http-equiv`, `archive`, event handlers (`on*`) or names that are not lowercase, or for an invalid URL prefix or a URL prefix of a tag
     *     that is not in the allowlist
     */
    public static function sanitize(string $html, array $allowedTags, array $allowedUrlPrefixes = []): string
    {
        HtmlSanitizer::checkAllowedTags(allowedTags: $allowedTags);
        HtmlSanitizer::checkAllowedUrlPrefixes(allowedUrlPrefixes: $allowedUrlPrefixes, allowedTags: $allowedTags);
        if (trim(string: $html) === '') {
            return '';
        }
        $document = HTMLDocument::createEmpty();
        $source = $document->createElement(localName: 'div');
        $source->innerHTML = $html;
        $target = $document->createElement(localName: 'div');
        HtmlSanitizer::copyChildren(
            document: $document,
            from: $source,
            to: $target,
            allowedTags: $allowedTags,
            allowedUrlPrefixes: $allowedUrlPrefixes,
        );
        // Unwrapping can leave nesting that the parser builds differently (e.g. li in li); parsing the result again
        // makes the output idempotent
        $source->innerHTML = $target->innerHTML;

        return $source->innerHTML;
    }

    /**
     * The rule of the URL attributes (`href`, `src`, …) of `sanitize()`, e.g. to check a link target that a user
     * enters: true for http, https, mailto, tel (case-insensitive) and URLs without scheme (relative, `#anchor`,
     * `?query`, empty string); false for every other scheme (`javascript:`, `data:`, …), also when control characters
     * or whitespace hide it (`java\tscript:`), and for a colon before the first `/`, `?` or `#`. Pass the decoded
     * value (no HTML entities).
     */
    public static function isAllowedUrl(string $url): bool
    {
        // Browsers ignore control characters and whitespace in the scheme ("java\tscript:")
        $normalizedUrl = preg_replace(pattern: '/[\x00-\x20\x7F]+/', replacement: '', subject: $url) ?? '';
        if (preg_match(pattern: '/^([a-z][a-z0-9+.\-]*):/i', subject: $normalizedUrl, matches: $matches) !== 1) {
            // Relative URL; a colon before the first "/", "?" or "#" would be a scheme
            return preg_match(pattern: '/^[^\/?#]*:/', subject: $normalizedUrl) !== 1;
        }

        return in_array(
            needle: strtolower(string: $matches[1]),
            haystack: HtmlSanitizer::ALLOWED_URL_SCHEMES,
            strict: true,
        );
    }

    /**
     * @param array<string, list<string>> $allowedTags
     */
    private static function checkAllowedTags(array $allowedTags): void
    {
        foreach ($allowedTags as $tagName => $attributeNames) {
            if (preg_match(pattern: '/^[a-z][a-z0-9]*$/', subject: $tagName) !== 1) {
                throw new InvalidArgumentException(message: 'Invalid tag name: ' . $tagName);
            }
            if (in_array(needle: $tagName, haystack: HtmlSanitizer::REMOVED_TAGS, strict: true)) {
                throw new InvalidArgumentException(message: 'Tag not allowed: ' . $tagName);
            }
            foreach ($attributeNames as $attributeName) {
                if (preg_match(pattern: '/^[a-z][a-z0-9-]*$/', subject: $attributeName) !== 1) {
                    throw new InvalidArgumentException(message: 'Invalid attribute name: ' . $attributeName);
                }
                if (
                    str_starts_with(haystack: $attributeName, needle: 'on')
                    || in_array(needle: $attributeName, haystack: HtmlSanitizer::FORBIDDEN_ATTRIBUTES, strict: true)
                ) {
                    throw new InvalidArgumentException(message: 'Attribute not allowed: ' . $attributeName);
                }
            }
        }
    }

    /**
     * @param array<string, list<string>> $allowedUrlPrefixes
     * @param array<string, list<string>> $allowedTags
     */
    private static function checkAllowedUrlPrefixes(array $allowedUrlPrefixes, array $allowedTags): void
    {
        foreach ($allowedUrlPrefixes as $tagName => $urlPrefixes) {
            if (!array_key_exists(key: $tagName, array: $allowedTags)) {
                throw new InvalidArgumentException(message: 'URL prefixes for a tag that is not allowed: ' . $tagName);
            }
            if ($urlPrefixes === []) {
                throw new InvalidArgumentException(message: 'No URL prefixes for tag: ' . $tagName);
            }
            foreach ($urlPrefixes as $urlPrefix) {
                if (
                    // No control characters, whitespace, backslash, query or fragment
                    preg_match(pattern: '/[\x00-\x20\x7F\\\\?#]/', subject: $urlPrefix) === 1
                    // Root-relative path (not protocol-relative "//") or https URL with host, ending with "/"
                    || preg_match(
                        pattern: '#^(?:/[^/]|https://[a-z0-9.-]+(?::[0-9]+)?/)#',
                        subject: $urlPrefix,
                    ) !== 1
                    || !str_ends_with(haystack: $urlPrefix, needle: '/')
                ) {
                    throw new InvalidArgumentException(message: 'Invalid URL prefix: ' . $urlPrefix);
                }
            }
        }
    }

    /**
     * @param array<string, list<string>> $allowedTags
     * @param array<string, list<string>> $allowedUrlPrefixes
     */
    private static function copyChildren(
        HTMLDocument $document,
        Node $from,
        Element $to,
        array $allowedTags,
        array $allowedUrlPrefixes,
    ): void {
        foreach ($from->childNodes as $node) {
            if ($node instanceof Text) {
                $to->append($document->createTextNode(data: $node->data));

                continue;
            }
            if (!$node instanceof Element) {
                // Comments and processing instructions
                continue;
            }
            $tagName = $node->localName;
            if (in_array(needle: $tagName, haystack: HtmlSanitizer::REMOVED_TAGS, strict: true)) {
                continue;
            }
            // Foreign elements (SVG, MathML) are unwrapped even if their name is allowed
            if ($node->namespaceURI !== HtmlSanitizer::HTML_NAMESPACE || !array_key_exists(
                key: $tagName,
                array: $allowedTags,
            )) {
                HtmlSanitizer::copyChildren(
                    document: $document,
                    from: $node,
                    to: $to,
                    allowedTags: $allowedTags,
                    allowedUrlPrefixes: $allowedUrlPrefixes,
                );

                continue;
            }
            $element = $document->createElement(localName: $tagName);
            $urlPrefixes = array_key_exists(key: $tagName, array: $allowedUrlPrefixes)
                ? $allowedUrlPrefixes[$tagName]
                : null;
            foreach ($allowedTags[$tagName] as $attributeName) {
                $value = $node->getAttribute(qualifiedName: $attributeName);
                if ($value === null) {
                    continue;
                }
                $value = HtmlSanitizer::sanitizeAttributeValue(
                    attributeName: $attributeName,
                    value: $value,
                    urlPrefixes: $urlPrefixes,
                );
                if ($value === null) {
                    continue;
                }
                $element->setAttribute(qualifiedName: $attributeName, value: $value);
            }
            HtmlSanitizer::copyChildren(
                document: $document,
                from: $node,
                to: $element,
                allowedTags: $allowedTags,
                allowedUrlPrefixes: $allowedUrlPrefixes,
            );
            $to->append($element);
        }
    }

    /**
     * @param list<string>|null $urlPrefixes Null: no prefix rule for this tag
     *
     * @return string|null Null to drop the attribute
     */
    private static function sanitizeAttributeValue(string $attributeName, string $value, ?array $urlPrefixes): ?string
    {
        if (in_array(needle: $attributeName, haystack: HtmlSanitizer::SRCSET_ATTRIBUTES, strict: true)) {
            return HtmlSanitizer::sanitizeSrcset(srcset: $value, urlPrefixes: $urlPrefixes);
        }
        if (in_array(needle: $attributeName, haystack: HtmlSanitizer::URL_LIST_ATTRIBUTES, strict: true)) {
            return HtmlSanitizer::sanitizeUrlList(urlList: $value, urlPrefixes: $urlPrefixes);
        }
        if (!in_array(needle: $attributeName, haystack: HtmlSanitizer::URL_ATTRIBUTES, strict: true)) {
            return $value;
        }

        return HtmlSanitizer::isAllowedUrlWithPrefix(url: $value, urlPrefixes: $urlPrefixes) ? $value : null;
    }

    /**
     * @param list<string>|null $urlPrefixes
     */
    private static function isAllowedUrlWithPrefix(string $url, ?array $urlPrefixes): bool
    {
        if (!HtmlSanitizer::isAllowedUrl(url: $url)) {
            return false;
        }
        if ($urlPrefixes === null) {
            return true;
        }
        // Browsers strip surrounding whitespace; other leading characters (e.g. control characters) fail the prefix
        $trimmedUrl = trim(string: $url, characters: HtmlSanitizer::ASCII_WHITESPACE);
        foreach ($urlPrefixes as $urlPrefix) {
            if (str_starts_with(haystack: $trimmedUrl, needle: $urlPrefix)) {
                return HtmlSanitizer::isPathWithoutTraversal(
                    path: substr(string: $trimmedUrl, offset: strlen(string: $urlPrefix)),
                );
            }
        }

        return false;
    }

    /**
     * False if the path (after the prefix) leaves it: a backslash (a "/" for browsers) or a "." or ".." segment, also
     * percent-encoded (`%2e`) or split by tabs and line breaks (which browsers remove)
     */
    private static function isPathWithoutTraversal(string $path): bool
    {
        $path = preg_replace(pattern: '/[\t\n\r]+/', replacement: '', subject: $path) ?? '';
        $path = substr(string: $path, offset: 0, length: strcspn(string: $path, characters: '?#'));
        if (str_contains(haystack: $path, needle: '\\')) {
            return false;
        }
        foreach (explode(separator: '/', string: $path) as $segment) {
            $decodedSegment = str_replace(search: '%2e', replace: '.', subject: strtolower(string: $segment));
            if ($decodedSegment === '.' || $decodedSegment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string>|null $urlPrefixes
     *
     * @return string|null Normalized `url url …`; null if it is empty or a URL is not allowed
     */
    private static function sanitizeUrlList(string $urlList, ?array $urlPrefixes): ?string
    {
        $urls = preg_split(
            pattern: '/[' . HtmlSanitizer::ASCII_WHITESPACE . ']+/',
            subject: $urlList,
            flags: PREG_SPLIT_NO_EMPTY,
        );
        if ($urls === false || $urls === []) {
            return null;
        }
        foreach ($urls as $url) {
            if (!HtmlSanitizer::isAllowedUrlWithPrefix(url: $url, urlPrefixes: $urlPrefixes)) {
                return null;
            }
        }

        return implode(separator: ' ', array: $urls);
    }

    /**
     * @param list<string>|null $urlPrefixes
     *
     * @return string|null Normalized `url descriptor, …`; null if a candidate or its URL is not allowed
     */
    private static function sanitizeSrcset(string $srcset, ?array $urlPrefixes): ?string
    {
        $candidates = HtmlSanitizer::parseSrcset(srcset: $srcset);
        if ($candidates === null) {
            return null;
        }
        $normalizedCandidates = [];
        foreach ($candidates as [$url, $descriptor]) {
            if (!HtmlSanitizer::isAllowedUrlWithPrefix(url: $url, urlPrefixes: $urlPrefixes)) {
                return null;
            }
            $normalizedCandidates[] = $descriptor === '' ? $url : $url . ' ' . $descriptor;
        }

        return implode(separator: ', ', array: $normalizedCandidates);
    }

    /**
     * Splits `srcset` into candidates like the HTML spec ("parse a srcset attribute"), but strict: null for an empty
     * candidate (`a.jpg 1x, , b.jpg 2x`, trailing comma), more than one descriptor or an invalid descriptor
     *
     * @return list<array{string, string}>|null URL and descriptor (`''`, `640w` or `2x`)
     */
    private static function parseSrcset(string $srcset): ?array
    {
        $rest = trim(string: $srcset, characters: HtmlSanitizer::ASCII_WHITESPACE);
        $candidates = [];
        while (true) {
            // The URL runs up to the next whitespace; a URL may contain commas, except at its start and end
            $url = substr(
                string: $rest,
                offset: 0,
                length: strcspn(string: $rest, characters: HtmlSanitizer::ASCII_WHITESPACE),
            );
            $rest = substr(string: $rest, offset: strlen(string: $url));
            // Empty attribute, or nothing / a comma after a comma
            if ($url === '' || str_starts_with(haystack: $url, needle: ',')) {
                return null;
            }
            if (str_ends_with(haystack: $url, needle: ',')) {
                // A trailing comma ends the candidate without descriptor
                $url = substr(string: $url, offset: 0, length: -1);
                if (str_ends_with(haystack: $url, needle: ',')) {
                    return null;
                }
                $descriptor = '';
                $hasNextCandidate = true;
            } else {
                $descriptorLength = strcspn(string: $rest, characters: ',');
                $descriptor = trim(
                    string: substr(string: $rest, offset: 0, length: $descriptorLength),
                    characters: HtmlSanitizer::ASCII_WHITESPACE,
                );
                if ($descriptor !== '' && !HtmlSanitizer::isValidSrcsetDescriptor(descriptor: $descriptor)) {
                    return null;
                }
                $hasNextCandidate = $descriptorLength < strlen(string: $rest);
                // Skip the descriptor and the comma
                $rest = substr(string: $rest, offset: $descriptorLength + 1);
            }
            $candidates[] = [$url, $descriptor];
            if (!$hasNextCandidate) {
                return $candidates;
            }
            $rest = ltrim(string: $rest, characters: HtmlSanitizer::ASCII_WHITESPACE);
        }
    }

    /**
     * Width (`640w`, greater than 0) or pixel density (`2x`, `1.5x`, greater than 0); a single descriptor only
     */
    private static function isValidSrcsetDescriptor(string $descriptor): bool
    {
        if (preg_match(pattern: '/^[1-9][0-9]*w$/', subject: $descriptor) === 1) {
            return true;
        }

        return preg_match(pattern: '/^[0-9]+(?:\.[0-9]+)?x$/', subject: $descriptor) === 1
            && (float) substr(string: $descriptor, offset: 0, length: -1) > 0;
    }
}
