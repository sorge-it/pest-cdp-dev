<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use SorgeIt\PestPluginBrowserCdp\Api\ArrayablePendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;

/**
 * `$this->visit()` in each Pest test, and through it Pest's own `visit()`.
 *
 * @internal
 */
trait Browsable
{
    /**
     * Runs before each browser test: the app of the test answers the browser from here on.
     */
    public function __markAsBrowserTest(): void
    {
        ServerManager::instance()->http()->bootstrap();
    }

    /**
     * A list of URLs gives one page for each, under its key, each in a context of its own.
     *
     * @template TUrl of array<int, string>|string
     *
     * @param  TUrl  $url
     * @param  array<string, mixed>  $options  the context options and the goto() options of Playwright
     * @return (TUrl is array<int, string> ? ArrayablePendingAwaitablePage : PendingAwaitablePage)
     */
    public function visit(array|string $url, array $options = []): ArrayablePendingAwaitablePage|PendingAwaitablePage
    {
        // An error of the app that the document before left belongs to that document.
        ServerManager::instance()->http()->flush();

        if (is_string($url)) {
            return new PendingAwaitablePage($url, $options);
        }

        return new ArrayablePendingAwaitablePage(array_map(static fn (string $each): PendingAwaitablePage => new PendingAwaitablePage($each, $options), $url));
    }

    /**
     * The `$_SERVER` entries of each request of the page: those of `$serverVariables` on the test.
     *
     * @return array<array-key, mixed>
     */
    protected function serverVariables(): array
    {
        $variables = property_exists($this, 'serverVariables') ? $this->serverVariables : [];

        return is_array($variables) ? $variables : [];
    }
}
