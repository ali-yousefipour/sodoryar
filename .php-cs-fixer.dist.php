<?php

declare(strict_types=1);

$paths = [__FILE__, __DIR__.'/scripts/quality.php', __DIR__.'/tools/quality/fixtures/security.php'];
foreach (['check-php', 'check-quality', 'check-deployment-scope', 'test-payments', 'test-invoice-flow', 'test-branch-permissions'] as $name) {
    $paths[] = __DIR__.'/scripts/'.$name;
}
$finder = PhpCsFixer\Finder::create()->append($paths);

// Enforce formatting on development PHP without rewriting financial source.
return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules(['@PSR12' => true])
    ->setFinder($finder)
    ->setCacheFile(__DIR__.'/.quality-reports/php-cs-fixer.cache');
