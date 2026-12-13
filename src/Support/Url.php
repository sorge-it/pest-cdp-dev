<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use SorgeIt\PestPluginBrowserCdp\ServerManager;

/**
 * The URL that `visit()` opens, computed as pest-plugin-browser does: a full URL as given, a host
 * without scheme with `https://`, a path on the server of the app.
 *
 * @internal
 */
final class Url
{
    /**
     * @param  string|null  $host  the host of `withHost()` for a path, with the port of the server
     */
    public static function from(string $url, ?string $host = null): string
    {
        return match (true) {
            str_starts_with($url, 'http://') || str_starts_with($url, 'https://') => $url,
            ! str_starts_with($url, '/') => 'https://'.$url,
            default => ServerManager::instance()->http()->rewrite($url, $host),
        };
    }
}
