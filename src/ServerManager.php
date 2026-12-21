<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use Closure;
use LogicException;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\LaravelHttpServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\NullableHttpServer;

/**
 * The server of this Pest worker, as in pest-plugin-browser: the server of the factory of
 * `httpServer()`, else the app of the test when there is a Laravel app, else none.
 *
 * @internal
 */
final class ServerManager
{
    public const string DEFAULT_HOST = '127.0.0.1';

    private static ?self $instance = null;

    /** @var (Closure(): HttpServer)|null */
    private ?Closure $factory = null;

    /** The server of your own, from the factory. */
    private ?HttpServer $own = null;

    private ?LaravelHttpServer $laravel = null;

    private ?NullableHttpServer $nullable = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    /**
     * As 5.3.0: the factory comes before the first server.
     *
     * @param  Closure(): HttpServer  $factory
     */
    public function setHttpServerFactory(Closure $factory): void
    {
        if ($this->hasHttp()) {
            throw new LogicException('The HTTP server factory must be configured before the browser server is created.');
        }

        $this->factory = $factory;
    }

    public function hasHttp(): bool
    {
        return $this->own instanceof HttpServer || $this->laravel instanceof LaravelHttpServer || $this->nullable instanceof NullableHttpServer;
    }

    /**
     * The server of the factory, made once. Without a factory, decided at each call, not once per
     * run: a suite may hold Laravel tests and plain ones, and Laravel may be installed where the
     * running test has no app.
     */
    public function http(): HttpServer
    {
        if ($this->factory instanceof Closure) {
            return $this->own ??= ($this->factory)();
        }

        if (function_exists('app') && app()->bound('config')) {
            return $this->laravel ??= new LaravelHttpServer(self::DEFAULT_HOST);
        }

        return $this->nullable ??= new NullableHttpServer;
    }

    /**
     * The server in this process that the wait loops serve, once one runs.
     */
    public function served(): ?Server
    {
        $http = $this->factory instanceof Closure ? $this->own : $this->laravel;

        return $http instanceof InProcessServer ? $http->server() : null;
    }

    /**
     * Stops each server in the test process after each test, also when the last test had no app,
     * so the next test answers no request of a page before it. A server of the factory in a
     * process of its own runs on until the run ends, as in 5.3.0.
     */
    public function stop(): void
    {
        try {
            if ($this->own instanceof InProcessServer) {
                $this->own->stop();
            }
        } finally {
            $this->laravel?->stop();
        }
    }

    /**
     * Stops each server, at the end of the run.
     */
    public function close(): void
    {
        try {
            $this->own?->stop();
        } finally {
            $this->laravel?->stop();
        }
    }
}
