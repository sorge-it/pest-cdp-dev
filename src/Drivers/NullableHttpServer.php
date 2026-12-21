<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Drivers;

use Override;
use SorgeIt\PestPluginBrowserCdp\Contracts\HostedHttpServer;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use Throwable;

/**
 * Without a Laravel app there is nothing to serve. `Url` asks it only for a path, which then has
 * no page to go to: it fails with the path and the fix, where pest-plugin-browser hands the path
 * to the browser, which names only an invalid URL.
 *
 * @internal
 */
final class NullableHttpServer implements HostedHttpServer
{
    #[Override]
    public function rewrite(string $url, ?string $host = null): never
    {
        throw new BrowserException(sprintf(
            'The path `%s` needs the Laravel app of the test, and no app serves this test. With Laravel, let the test extend your TestCase: pest()->extend(Tests\TestCase::class)->in(\'Browser\') in tests/Pest.php. Without Laravel, give a full URL.',
            $url,
        ));
    }

    #[Override]
    public function allowHost(string $host): void {}

    #[Override]
    public function start(): void {}

    #[Override]
    public function stop(): void {}

    #[Override]
    public function flush(): void {}

    #[Override]
    public function bootstrap(): void {}

    #[Override]
    public function lastThrowable(): ?Throwable
    {
        return null;
    }

    #[Override]
    public function throwLastThrowableIfNeeded(): void {}
}
