<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/src',
        __DIR__.'/tests',
    ])
    ->withImportNames(removeUnusedImports: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        privatization: true,
        codingStyle: true,
    )
    ->withPhpSets()
    // Up to 2.8, the rule adds the code of the previous exception; NarrowPreviousExceptionCodeArgRector
    // of 2.9 removes it again. Each throw in a catch with a variable in src/ passes it as previous.
    ->withSkip([
        ThrowWithPreviousExceptionRector::class,
    ]);
