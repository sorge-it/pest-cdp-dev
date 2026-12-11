<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use BadMethodCallException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;

/**
 * The city a page opens from in pest-plugin-browser, not built yet: each of its methods throws.
 */
final class From
{
    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): never
    {
        if (PestPluginBrowser::has('Api\From', $name)) {
            throw NotImplementedException::method('From', $name);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $name));
    }
}
