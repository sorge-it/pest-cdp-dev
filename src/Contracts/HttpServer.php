<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Contracts;

use Throwable;

/**
 * The server that answers the pages of `visit()`, as in pest-plugin-browser.
 *
 * @internal
 */
interface HttpServer
{
    public function start(): void;

    public function stop(): void;

    /**
     * The URL the browser opens for the URL of `visit()`.
     *
     * @param  string|null  $host  the host of `withHost()`, in place of the address of the server
     */
    public function rewrite(string $url, ?string $host = null): string;

    /**
     * Answers requests for the host, with the port of the server, until the server stops.
     */
    public function allowHost(string $host): void;

    public function flush(): void;

    /**
     * Points the app of the test at the server, before a browser test runs.
     */
    public function bootstrap(): void;

    public function lastThrowable(): ?Throwable;

    public function throwLastThrowableIfNeeded(): void;
}
