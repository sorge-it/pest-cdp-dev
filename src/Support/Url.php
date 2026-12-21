<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Contracts\HostedHttpServer;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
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
            default => self::rewrite($url, $host),
        };
    }

    /**
     * Runs the call with `Playwright::host()` on the host, and puts the host before back after
     * it, as `withTemporaryHost()` of 5.3.0. Without a host, only runs the call.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $call
     * @return TResult
     */
    public static function onHost(?string $host, Closure $call): mixed
    {
        if ($host === null) {
            return $call();
        }

        $before = Playwright::host();
        Playwright::setHost($host);

        try {
            return $call();
        } finally {
            Playwright::setHost($before);
        }
    }

    /**
     * A server of `httpServer()` reads the host of the option `host` from `Playwright::host()`,
     * as in 5.3.0.
     */
    private static function rewrite(string $path, ?string $host): string
    {
        $http = ServerManager::instance()->http();

        if ($http instanceof HostedHttpServer) {
            return $http->rewrite($path, $host);
        }

        return self::onHost($host, static fn (): string => $http->rewrite($path));
    }
}
