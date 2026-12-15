<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cleanables;

use Livewire\LivewireManager;
use SorgeIt\PestPluginBrowserCdp\Contracts\Cleanable;

/**
 * As in pest-plugin-browser: the state of Livewire from one request is gone for the next.
 *
 * @internal
 */
final readonly class Livewire implements Cleanable
{
    public function clean(): void
    {
        app()->make(LivewireManager::class)->flushState();
    }

    public function applicable(): bool
    {
        return function_exists('app') && class_exists(LivewireManager::class) && app()->resolved(LivewireManager::class);
    }
}
