<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use SorgeIt\PestPluginBrowserCdp\Cleanables\Inertia;
use SorgeIt\PestPluginBrowserCdp\Cleanables\Livewire;
use SorgeIt\PestPluginBrowserCdp\Cleanables\Ziggy;
use SorgeIt\PestPluginBrowserCdp\Contracts\Cleanable;

/**
 * The app serves every request in the test process, so static state of a package would leak from
 * one request into the next; as pest-plugin-browser does, it is cleared before each request.
 *
 * @internal
 */
final class GlobalState
{
    /**
     * @var list<class-string<Cleanable>>
     */
    private const array CLEANERS = [Ziggy::class, Livewire::class, Inertia::class];

    public static function flush(): void
    {
        foreach (self::CLEANERS as $cleaner) {
            $instance = new $cleaner;

            if ($instance->applicable()) {
                $instance->clean();
            }
        }
    }
}
