<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use Closure;
use Throwable;

/**
 * Ends several things of which one can fail: a failure does not keep the others.
 *
 * @internal
 */
final class Each
{
    /**
     * Runs the step for each item, then throws the first failure.
     *
     * @template T
     *
     * @param  iterable<T>  $items
     * @param  Closure(T): mixed  $step
     */
    public static function run(iterable $items, Closure $step): void
    {
        $failure = null;

        foreach ($items as $item) {
            try {
                $step($item);
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }
}
