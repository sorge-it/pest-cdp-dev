<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Contracts;

use SorgeIt\HttpServer\Server;

/**
 * A server of `httpServer()` that answers in the Pest process. The package serves the server that
 * this method returns while a test waits for the browser, as it serves the Laravel app. A server
 * in the Pest process without this contract gets no request answered.
 */
interface InProcessServer
{
    /**
     * The server while it runs, else null.
     */
    public function server(): ?Server;
}
