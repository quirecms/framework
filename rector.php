<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/config',
        __DIR__.'/public',
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/packages',
    ])
    ->withSkip([
        __DIR__.'/config/reference.php',
        // Fixtures are referenced by name from tests, so "unused" code in them is deliberate.
        '*/tests/Fixtures/*',
        '*/tests/*/Fixtures/*',
        // Migrations are loaded by Doctrine, not autoloaded; leave them as written.
        '*/migrations/*',
        // Unserialized from the cache's metadata of earlier versions: a property they didn't store needs a
        // default, which a promoted or readonly property can't have.
        Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector::class => [__DIR__.'/packages/core/src/Extension/Boot/ExtensionStateResource.php'],
        Rector\Php81\Rector\Property\ReadOnlyPropertyRector::class => [__DIR__.'/packages/core/src/Extension/Boot/ExtensionStateResource.php'],
        Rector\Php82\Rector\Class_\ReadOnlyClassRector::class => [__DIR__.'/packages/core/src/Extension/Boot/ExtensionStateResource.php'],
        Rector\DeadCode\Rector\Property\RemoveDefaultValueFromAssignedPropertyRector::class => [__DIR__.'/packages/core/src/Extension/Boot/ExtensionStateResource.php'],
    ])
    ->withPhpSets(php85: true)
    ->withComposerBased(twig: true, doctrine: true, phpunit: true, symfony: true)
    ->withPreparedSets(deadCode: true, codeQuality: true, typeDeclarations: true);
