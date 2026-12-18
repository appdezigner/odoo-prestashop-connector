<?php

/**
 * Code style of the module: the rules of PrestaShop\CodingStandards (php-dev-tools), which the validator applies.
 */

$finder = PhpCsFixer\Finder::create()
    ->in(__DIR__ . '/module')
    ->exclude('vendor');

return (new PhpCsFixer\Config('PrestaShop coding standard'))
    ->setCacheFile(__DIR__ . '/.cache/php-cs-fixer.module.cache')
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        'concat_space' => ['spacing' => 'one'],
        'cast_spaces' => ['space' => 'single'],
        'error_suppression' => [
            'mute_deprecation_error' => false,
            'noise_remaining_usages' => false,
            'noise_remaining_usages_exclude' => [],
        ],
        'function_to_constant' => false,
        'visibility_required' => ['elements' => ['property', 'method']],
        'no_alias_functions' => false,
        'blank_line_after_opening_tag' => false,
        'phpdoc_summary' => false,
        'phpdoc_align' => ['align' => 'left'],
        'protected_to_private' => false,
        'psr_autoloading' => false,
        'self_accessor' => false,
        'yoda_style' => false,
        'non_printable_character' => true,
        'no_superfluous_phpdoc_tags' => false,
    ])
    ->setFinder($finder);
