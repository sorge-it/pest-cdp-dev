<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;

/**
 * The browser of a type, as `Playwright::browser()` gives it in pest-plugin-browser: here the
 * browser of this worker, which `launch()` or the first call after `visit()` starts.
 *
 * @internal
 */
final class BrowserFactory
{
    /** The browser that runs, or a new one. */
    public function launch(): Browser
    {
        return Browser::of(Worker::chrome());
    }

    /** Closes the browser and its pages. */
    public function close(): void
    {
        Worker::close();
    }

    /** Whether the browser has a context, that is, whether the running test opened a page. */
    public function hasContexts(): bool
    {
        return Worker::hasContexts();
    }

    /** Closes the contexts of the test; the browser stays. */
    public function reset(): void
    {
        Worker::reset();
    }
}
