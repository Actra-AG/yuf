<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\template\tag;

use actra\yuf\template\TemplateException;
use Closure;
use Override;

/**
 * `<tst:loadSubTpl tplfile="path"/>`: renders another template with the same data. `tplfile="{key}"` takes the path
 * from the template data: set it in the view, never from the request. Such a path must be an existing `.html` file
 * below the template base directory (symbolic links resolved), without a stream wrapper (`phar://`) or control
 * characters: no settings, logs or other files of the project.
 */
final readonly class LoadSubTplTag implements TemplateTag
{
    /**
     * @param string $templateBaseDirectory The directory that a path from the template data must not leave (the base
     *                                      directory of the project, `Core::$baseDirectory`)
     */
    public function __construct(private string $templateBaseDirectory) {}

    #[Override]
    public function getName(): string
    {
        return 'loadSubTpl';
    }

    #[Override]
    public function render(TemplateTagContext $context, array $attributes, ?Closure $body): string
    {
        $templateFile = $context->requireAttribute(attributes: $attributes, name: 'tplfile');
        if (preg_match(pattern: '/^\{(.+)\}$/', subject: $templateFile, matches: $matches) === 1) {
            $templateFile = $context->text(value: $context->resolve(selector: $matches[1]));
            if ($templateFile === '') {
                return '';
            }
            $this->assertSafePath(templateFile: $templateFile);
        }
        if ($templateFile === '') {
            return '';
        }

        return $context->renderTemplate(templateFile: $templateFile);
    }

    /**
     * @throws TemplateException if the path from the template data could reach other files than templates
     */
    private function assertSafePath(string $templateFile): void
    {
        if (
            preg_match(pattern: '/[\x00-\x1F\x7F]/', subject: $templateFile) === 1
            || str_contains(haystack: $templateFile, needle: '://')
        ) {
            throw new TemplateException(reason: 'Unsafe sub-template path from the template data');
        }
        $realFile = realpath(path: $templateFile);
        $realBaseDirectory = realpath(path: $this->templateBaseDirectory);
        $isUnsafe = $realFile === false
            || $realBaseDirectory === false
            || !is_file(filename: $realFile)
            || !str_ends_with(haystack: $realFile, needle: '.html')
            || !str_starts_with(haystack: $realFile, needle: rtrim(string: $realBaseDirectory, characters: '/') . '/');
        if ($isUnsafe) {
            throw new TemplateException(reason: 'Unsafe sub-template path from the template data');
        }
    }
}
