<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Contracts;

/**
 * A server of this package: it takes the host of `visit()` as an argument and answers requests
 * for a host only once it is allowed.
 *
 * @internal
 */
interface HostedHttpServer extends HttpServer
{
    /**
     * @param  string|null  $host  the host of `withHost()`, in place of the address of the server
     */
    public function rewrite(string $url, ?string $host = null): string;

    /**
     * Answers requests for the host, with the port of the server, until the server stops.
     */
    public function allowHost(string $host): void;
}
