<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cleanables;

use SorgeIt\PestPluginBrowserCdp\Contracts\Cleanable;

/**
 * As in pest-plugin-browser: the state of Livewire from one request is gone for the next.
 *
 * @internal
 */
final readonly class Livewire implements Cleanable
{
    private const string MANAGER = 'Livewire\LivewireManager';

    public function clean(): void
    {
        $manager = app()->make(self::MANAGER);

        if (is_object($manager) && method_exists($manager, 'flushState')) {
            $manager->flushState();
        }
    }

    public function applicable(): bool
    {
        return function_exists('app') && class_exists(self::MANAGER) && app()->resolved(self::MANAGER);
    }
}
