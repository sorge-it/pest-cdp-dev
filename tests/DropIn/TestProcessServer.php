<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\DropIn;

use Pest\Browser\Contracts\HttpServer;
use Pest\Browser\Playwright\Playwright;
use SorgeIt\HttpServer\Request;
use SorgeIt\HttpServer\Response;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer;
use Throwable;

/**
 * A server of `httpServer()` in the test process on sorge-it/http-server, which the package serves
 * while a test waits for the browser. It answers with the path and the host of `Playwright::host()`.
 * It checks no `Host` header; a server of your own checks it.
 */
final class TestProcessServer implements HttpServer, InProcessServer
{
    private ?Server $server = null;

    private ?Throwable $lastThrowable = null;

    public function start(): void
    {
        $this->running();
    }

    public function stop(): void
    {
        // A closed server must not stay: the next bootstrap() starts a new one.
        try {
            $this->server?->close();
        } finally {
            $this->server = null;
        }
    }

    public function rewrite(string $url): string
    {
        // running() starts the server for a test without bootstrap().
        $address = $this->running()->address();
        $colon = (int) strrpos($address, ':');

        return 'http://'.(Playwright::host() ?? substr($address, 0, $colon)).substr($address, $colon).$url;
    }

    public function flush(): void
    {
        $this->lastThrowable = null;
    }

    public function bootstrap(): void
    {
        $this->start();
    }

    public function lastThrowable(): ?Throwable
    {
        return $this->lastThrowable;
    }

    public function throwLastThrowableIfNeeded(): void
    {
        if ($this->lastThrowable instanceof Throwable) {
            throw $this->lastThrowable;
        }
    }

    public function server(): ?Server
    {
        return $this->server;
    }

    private function running(): Server
    {
        return $this->server ??= new Server(
            static fn (Request $request): Response => new Response(200, ['Content-Type' => 'text/html'], '<p>Answered in the test process at '.$request->path().' for the host '.(Playwright::host() ?? 'of the server').'</p>'),
            // An error of the handler fails the test; without onError, close() would throw it.
            onError: function (Throwable $throwable): void {
                $this->lastThrowable = $throwable;
            },
        );
    }
}
