<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\App;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Testbench;
use Override;

/**
 * A Laravel app with Livewire that forces `https` for every URL in a service provider, as many
 * apps do.
 */
abstract class TestCase extends Testbench
{
    /**
     * The middleware group `web`, which Livewire uses, encrypts the cookies with the key.
     *
     * @param  Application  $app
     */
    #[Override]
    protected function defineEnvironment($app): void
    {
        $app->make(Repository::class)->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }

    /**
     * @return list<class-string<ServiceProvider>>
     */
    #[Override]
    protected function getPackageProviders($app): array
    {
        return [ForcesHttps::class, LivewireServiceProvider::class];
    }
}

final class ForcesHttps extends ServiceProvider
{
    public function boot(): void
    {
        URL::forceScheme('https');
    }
}
