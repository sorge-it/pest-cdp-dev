<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\DropIn;

use Pest\Browser\Contracts\HttpServer;
use SorgeIt\HttpServer\Request;
use SorgeIt\HttpServer\Response;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use Throwable;

/**
 * A server of `httpServer()` in the test process on sorge-it/http-server, which the package serves
 * while a test waits for the browser. It answers with the path and the host of `Playwright::host()`.
 */
final class TestProcessServer implements HttpServer, InProcessServer
{
    private ?Server $server = null;

    public function start(): void
    {
        $this->running();
    }

    public function stop(): void
    {
        $this->server?->close();
        $this->server = null;
    }

    public function rewrite(string $url): string
    {
        $address = $this->running()->address();
        $colon = (int) strrpos($address, ':');

        return 'http://'.(Playwright::host() ?? substr($address, 0, $colon)).substr($address, $colon).$url;
    }

    public function flush(): void {}

    public function bootstrap(): void
    {
        $this->start();
    }

    public function lastThrowable(): ?Throwable
    {
        return null;
    }

    public function throwLastThrowableIfNeeded(): void {}

    public function server(): ?Server
    {
        return $this->server;
    }

    private function running(): Server
    {
        return $this->server ??= new Server(static fn (Request $request): Response => new Response(200, ['Content-Type' => 'text/html'], '<p>Answered in the test process at '.$request->path().' for the host '.(Playwright::host() ?? 'of the server').'</p>'));
    }
}
