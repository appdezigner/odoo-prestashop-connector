<?php

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/packages', __DIR__ . '/docker', __DIR__ . '/bin'])
    ->exclude('vendor');

return (new PhpCsFixer\Config())
    ->setCacheFile(__DIR__ . '/.cache/php-cs-fixer.cache')
    ->setRules([
        '@PSR12' => true,
        'array_syntax' => ['syntax' => 'short'],
        'concat_space' => ['spacing' => 'one'],
        'no_unused_imports' => true,
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'single_quote' => true,
        'trailing_comma_in_multiline' => ['elements' => ['arrays', 'arguments', 'parameters', 'match']],
    ])
    ->setFinder($finder);
