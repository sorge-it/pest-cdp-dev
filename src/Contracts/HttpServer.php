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
     */
    public function rewrite(string $url): string;

    public function flush(): void;

    /**
     * Points the app of the test at the server, before a browser test runs.
     */
    public function bootstrap(): void;

    public function lastThrowable(): ?Throwable;

    public function throwLastThrowableIfNeeded(): void;
}
