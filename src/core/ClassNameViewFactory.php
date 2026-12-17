<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

use actra\yuf\exception\NotFoundException;
use Closure;
use LogicException;
use Override;

/**
 * Default: the class name is built from the route and the file name, the view is created with
 * `new $className(context: $context)`, or with the `create` closure, which passes further dependencies.
 */
final readonly class ClassNameViewFactory implements ViewFactory
{
    /**
     * @param (Closure(class-string<BaseView> $className, ViewContext $context): BaseView)|null $create Creates the
     *     view of an existing class that extends `BaseView`, e.g. with a project context:
     *     `fn(string $className, ViewContext $context): BaseView => new $className(context: $context, project: $p)`
     */
    public function __construct(private ?Closure $create = null) {}

    /**
     * A class name has no hyphen: `about-us.html` has the class `about__us`, so `about_us.html` has another one. Does
     * not refuse titles that share a class (`about__us.html`), only `createView()` does: an own factory that refuses
     * pages compares the class name, not the title, and case-insensitively, as PHP class names are.
     */
    public function createClassName(ViewContext $context): string
    {
        $route = $context->route;
        $classNameParts = [
            $route->viewClassPrefix,
            'view',
            $route->viewGroup,
            'php',
        ];
        if ($context->fileGroup !== null) {
            $classNameParts[] = $context->fileGroup;
        }
        $classNameParts[] = str_replace(search: '-', replace: '__', subject: $context->fileTitle);

        return implode(
            separator: '\\',
            array: $classNameParts,
        );
    }

    /**
     * @throws NotFoundException for a file title that would share its class with another one, on a route whose titles may
     *     contain hyphens: with `__` (the class of `about-us`) or with `_` next to a hyphen
     */
    #[Override]
    public function createView(ViewContext $context): ?BaseView
    {
        if (
            $context->route->allowsHyphenatedFileTitles()
            && preg_match(pattern: '/__|_-|-_/', subject: $context->fileTitle) === 1
        ) {
            throw new NotFoundException();
        }
        $className = $this->createClassName(context: $context);
        if (!class_exists(class: $className)) {
            return null;
        }
        if (!is_subclass_of(
            object_or_class: $className,
            class: BaseView::class,
        )) {
            throw new LogicException(
                message: 'The class ' . $className . ' must extend ' . BaseView::class . '.',
            );
        }

        if ($this->create === null) {
            return new $className(context: $context);
        }

        return ($this->create)($className, $context);
    }
}
