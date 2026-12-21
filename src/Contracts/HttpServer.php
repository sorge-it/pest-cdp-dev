<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Contracts;

use Throwable;

/**
 * The server that answers the pages of `visit()`, with the methods and signatures of
 * pest-plugin-browser 5.3.0, so a server written for it, given to `httpServer()`, loads here too.
 * Public, as in 5.3.0.
 */
interface HttpServer
{
    public function start(): void;

    public function stop(): void;

    /**
     * The URL the browser opens for a path of `visit()` or `navigate()`. While this method runs,
     * `Playwright::host()` is the host of the page. It also comes in a test without `bootstrap()`,
     * so a server that is not running must start here too.
     */
    public function rewrite(string $url): string;

    public function flush(): void;

    /**
     * Runs before each browser test. The package never calls `start()`, so a server that is not
     * running must start here.
     */
    public function bootstrap(): void;

    public function lastThrowable(): ?Throwable;

    public function throwLastThrowableIfNeeded(): void;
}
