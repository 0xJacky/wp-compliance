<?php

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__ . '/plugin')
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PSR12' => true,
        'no_multiple_statements_per_line' => true,
        'array_indentation' => true,
    ])
    ->setFinder($finder);
