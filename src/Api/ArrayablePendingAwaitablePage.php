<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use BadMethodCallException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;

/**
 * The pages of `visit()` with a list of URLs in pest-plugin-browser, not built yet: each of its
 * methods throws.
 */
final class ArrayablePendingAwaitablePage
{
    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): never
    {
        if (PestPluginBrowser::has('Api\ArrayablePendingAwaitablePage', $name)) {
            throw NotImplementedException::method('ArrayablePendingAwaitablePage', $name);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $name));
    }
}
