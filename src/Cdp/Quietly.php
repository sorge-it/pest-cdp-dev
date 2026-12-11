<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use Closure;

/**
 * Runs a call whose warning is an expected answer, such as a write to a pipe the browser closed.
 * Pest reports a warning even under `@`, so it would show up in the test that drives the page.
 *
 * @internal
 */
final class Quietly
{
    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    public static function run(Closure $call): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
