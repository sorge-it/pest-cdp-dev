<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;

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
     * @param  array<int, string>|string  $url
     * @param  array<string, mixed>  $options  the context options and the goto() options of Playwright
     */
    public function visit(array|string $url, array $options = []): PendingAwaitablePage
    {
        if (is_array($url)) {
            throw NotImplementedException::usage('visit() with a list of URLs');
        }

        // An error of the app that the document before left belongs to that document.
        ServerManager::instance()->http()->flush();

        return new PendingAwaitablePage($url, $options);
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
