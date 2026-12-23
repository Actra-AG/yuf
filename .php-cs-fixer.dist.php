<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

/** @var array<string, bool|array<string, mixed>> $rules */
$rules = require __DIR__ . '/vendor/actra/coding-standard/config/php-cs-fixer.php';
$header = (require __DIR__ . '/vendor/actra/coding-standard/config/php-cs-fixer-header.php')(
    copyright: 'Actra AG - https://www.actra.ch',
    license: 'MIT',
    // Code adapted from third-party libraries keeps its license (see README.md, section "License")
    thirdParty: [
        ['path' => '/src/phone/', 'license' => 'Apache-2.0'],
        ['path' => '/src/mailer/', 'license' => 'LGPL-2.1-only', 'contains' => 'PHPMailer'],
    ],
);

return new Config()
    ->setRiskyAllowed(true)
    // PHP-CS-Fixer 3.95 supports the syntax up to PHP 8.5 only: remove this once it supports PHP 8.6
    ->setUnsupportedPhpVersionAllowed(true)
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRules([
        ...$rules,
        'header_comment' => $header['rule'],
        // Takes the placeholder of a partial function application (`trim(string: ?)`) for a ternary operator: remove
        // this once PHP-CS-Fixer supports PHP 8.6
        'ternary_operator_spaces' => false,
    ])
    ->setRuleCustomisationPolicy($header['policy'])
    ->setFinder(
        Finder::create()
            ->in([
                __DIR__ . '/src',
                __DIR__ . '/tests',
                __DIR__ . '/example',
            ])
            // Generated code: phone number metadata (src/phone/data) and template cache of the example (example/app/cache)
            ->exclude(['phone/data', 'app/cache'])
            ->append([__FILE__]),
    );
