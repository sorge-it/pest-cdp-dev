<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Closure;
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
     * @param  string|null  $host  the host of the page for a path, with the port of the server
     */
    public static function from(string $url, ?string $host = null): string
    {
        return match (true) {
            str_starts_with($url, 'http://') || str_starts_with($url, 'https://') => $url,
            ! str_starts_with($url, '/') => 'https://'.$url,
            default => self::onHost($host, static fn (): string => ServerManager::instance()->http()->rewrite($url)),
        };
    }

    /**
     * As `withTemporaryHost()` of 5.3.0: the server reads the host of the page from
     * `Playwright::host()` during the call. Without a host, `Playwright::host()` stays.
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
}
