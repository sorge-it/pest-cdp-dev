<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Contracts;

use SorgeIt\HttpServer\Server;

/**
 * A server of `httpServer()` that answers in the test process. The package serves the server that
 * `server()` returns while a test waits for the browser, as it serves the Laravel app. A server
 * in the test process without this contract answers no request.
 */
interface InProcessServer
{
    /**
     * The server while it runs, else null.
     */
    public function server(): ?Server;
}
