<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cleanables;

use SorgeIt\PestPluginBrowserCdp\Contracts\Cleanable;

/**
 * As in pest-plugin-browser: what one request shared through Inertia is gone for the next.
 *
 * @internal
 */
final readonly class Inertia implements Cleanable
{
    private const string FACTORY = 'Inertia\ResponseFactory';

    public function clean(): void
    {
        $factory = app()->make(self::FACTORY);

        if (is_object($factory) && method_exists($factory, 'flushShared')) {
            $factory->flushShared();
        }
    }

    public function applicable(): bool
    {
        return function_exists('app') && class_exists(self::FACTORY) && app()->resolved(self::FACTORY);
    }
}
