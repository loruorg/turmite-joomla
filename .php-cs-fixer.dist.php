<?php

$finder = PhpCsFixer\Finder::create()->in(__DIR__)->exclude(['dist', 'node_modules']);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12'                     => true,
        'array_syntax'               => ['syntax' => 'short'],
        'binary_operator_spaces'     => ['operators' => ['=>' => 'align_single_space_minimal', '=' => 'align']],
        'no_unused_imports'          => true,
        'ordered_imports'            => true,
        'native_function_invocation' => ['include' => ['@compiler_optimized']],
        'trailing_comma_in_multiline' => ['elements' => ['arrays']],
    ])
    ->setFinder($finder);
