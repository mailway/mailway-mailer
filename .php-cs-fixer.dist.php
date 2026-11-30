<?php

// symfony/symfony's own rule set (minus its file header), so the code can be
// proposed upstream unchanged. The migration sets follow this package's PHP
// floor (composer.json).
$finder = (new PhpCsFixer\Finder())
    ->in([__DIR__.'/src', __DIR__.'/tests'])
    ->append([__FILE__]);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules([
        '@PHP8x2Migration' => true,
        '@PHP8x2Migration:risky' => true,
        '@PHPUnit10x0Migration:risky' => true,
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'php_unit_attributes' => true,
    ])
    ->setFinder($finder);
