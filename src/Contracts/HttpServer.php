<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Contracts;

use Throwable;

/**
 * The server that answers the pages of `visit()`, with the methods and signatures of
 * pest-plugin-browser 5.3.0, so a server written for it, given to `httpServer()`, runs here too.
 * Public, as in 5.3.0.
 */
interface HttpServer
{
    public function start(): void;

    public function stop(): void;

    /**
     * The URL the browser opens for the path of `visit()`. While it runs, `Playwright::host()` is
     * the host of `withHost()` or of the option `host` of `visit()`, as in 5.3.0.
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
