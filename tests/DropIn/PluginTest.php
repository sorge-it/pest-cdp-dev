<?php

declare(strict_types=1);

use PHPUnit\Util\ExcludeList;
use PHPUnit\Util\Filter;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Plugin;

it('keeps the frames of the package out of the trace of a failed test, as 5.3.0 does', function (): void {
    $source = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR;

    try {
        (new Plugin)->handleArguments(['pest', '--headed']);
        $trace = '';
    } catch (NotImplementedException $notImplementedException) {
        $trace = Filter::stackTraceFromThrowableAsString($notImplementedException);
    }

    expect(new ExcludeList(true)->isExcluded($source.'Plugin.php'))->toBeTrue()
        ->and(new ExcludeList(true)->isExcluded(__FILE__))->toBeFalse()
        ->and($trace)->toContain(__FILE__)
        ->and($trace)->not->toContain($source);
});
