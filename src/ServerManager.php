<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\LaravelHttpServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\NullableHttpServer;

/**
 * The server of this Pest worker, as in pest-plugin-browser: the app of the test when there is a
 * Laravel app, else none.
 *
 * @internal
 */
final class ServerManager
{
    public const string DEFAULT_HOST = '127.0.0.1';

    private static ?self $instance = null;

    private ?LaravelHttpServer $laravel = null;

    private ?NullableHttpServer $nullable = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    /**
     * Decided at each call, not once per run: a suite may hold Laravel tests and plain ones, and
     * Laravel may be installed where the running test has no app.
     */
    public function http(): HttpServer
    {
        if (function_exists('app') && app()->bound('config')) {
            return $this->laravel ??= new LaravelHttpServer(self::DEFAULT_HOST);
        }

        return $this->nullable ??= new NullableHttpServer;
    }

    /**
     * The server the wait loops serve, once one runs.
     */
    public function served(): ?Server
    {
        return $this->laravel?->server();
    }

    /**
     * Stops the server of the app, also when the last test had no app.
     */
    public function stop(): void
    {
        $this->laravel?->stop();
    }
}
