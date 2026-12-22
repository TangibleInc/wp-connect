<?php

declare(strict_types=1);

// The rules are TangibleInc/lms-monorepo's (.php-cs-fixer.php, 21 Dec 2026), unchanged.
// Only the finder differs: this repo checks src/, which is what ships.

$finder = PhpCsFixer\Finder::create()
    ->in([
        __DIR__ . '/src',
    ])
    ->name('*.php')
    ->ignoreDotFiles(true)
    ->ignoreVCS(true);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        '@Symfony:risky' => true,
        '@DoctrineAnnotation' => true,

        // Indentation: 4 spaces (matches .editorconfig, PSR-12 standard)
        'indentation_type' => true,

        // Additional Symfony best practices
        'array_syntax' => ['syntax' => 'short'],
        'declare_strict_types' => true,
        'native_function_invocation' => [
            'include' => ['@compiler_optimized'],
            'scope' => 'namespaced',
        ],
        'curly_braces_position' => [
            'functions_opening_brace' => 'same_line',
            'classes_opening_brace' => 'same_line',        // optional
            'anonymous_classes_opening_brace' => 'same_line',
            'anonymous_functions_opening_brace' => 'same_line',
            'control_structures_opening_brace' => 'same_line',
        ],
        'no_unused_imports' => true,
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'strict_param' => true,

        // Code quality
        'phpdoc_order' => true,
        'phpdoc_separation' => true,
        'phpdoc_align' => ['align' => 'left'],
        'no_superfluous_phpdoc_tags' => false,
        'strict_comparison' => true,
        'trailing_comma_in_multiline' => true,
        'yoda_style' => false,

        // Modern PHP
        'modernize_types_casting' => true,
        'no_alias_functions' => true,
        'void_return' => true,
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/.php-cs-fixer.cache');
