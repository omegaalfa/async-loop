<?php

if (PHP_VERSION_ID > 80399) {
    putenv('PHP_CS_FIXER_IGNORE_ENV=1');
}

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->exclude(['vendor', 'coverage']);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules([
    '@PSR12' => true,
    'declare_strict_types' => true,
    ])
    ->setFinder($finder);
