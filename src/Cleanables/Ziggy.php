<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cleanables;

use SorgeIt\PestPluginBrowserCdp\Contracts\Cleanable;

/**
 * As in pest-plugin-browser: Ziggy writes its routes into each page again, not only the first.
 *
 * @internal
 */
final readonly class Ziggy implements Cleanable
{
    private const string GENERATOR = 'Tighten\Ziggy\BladeRouteGenerator';

    public function clean(): void
    {
        self::GENERATOR::$generated = false;
    }

    public function applicable(): bool
    {
        return function_exists('app') && class_exists(self::GENERATOR) && property_exists(self::GENERATOR, 'generated');
    }
}
