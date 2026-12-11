<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Contracts;

/**
 * Static state of a package that one request leaves for the next, cleared before each request.
 *
 * @internal
 */
interface Cleanable
{
    public function clean(): void;

    public function applicable(): bool;
}
