<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use BadMethodCallException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;

/**
 * The Livewire test of pest-plugin-browser, not built yet. `Livewire::visit()` of livewire/livewire
 * calls `test()` when this class exists, and falls back to Dusk without a word when it does not;
 * so the class exists, and `test()` throws.
 */
final class Livewire
{
    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public static function __callStatic(string $name, array $arguments): never
    {
        if (PestPluginBrowser::has('Api\Livewire', $name)) {
            throw NotImplementedException::method('Livewire', $name);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $name));
    }
}
