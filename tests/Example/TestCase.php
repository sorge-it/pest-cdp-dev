<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\Example;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Orchestra\Testbench\Concerns\WithLaravelMigrations;
use Orchestra\Testbench\TestCase as Testbench;
use Override;

/**
 * The app behind the Laravel examples of the README: the users table of a new Laravel app, a home
 * page, and the routes of `routes/web.php`, which the README shows.
 */
abstract class TestCase extends Testbench
{
    use WithLaravelMigrations;

    /**
     * The key that the `.env` of a new Laravel app holds: the middleware group `web` encrypts the
     * cookies with it.
     *
     * @param  Application  $app
     */
    #[Override]
    protected function defineEnvironment($app): void
    {
        $app->make(Repository::class)->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    /**
     * @param  Router  $router
     */
    #[Override]
    protected function defineRoutes($router): void
    {
        $router->get('/', static fn (): string => '<!DOCTYPE html><title>Home</title><a href="https://laravel.com/docs">Documentation</a>');
        $router->middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
