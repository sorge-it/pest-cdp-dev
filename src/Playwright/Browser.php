<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserAlreadyClosedException;
use WeakMap;

/**
 * The browser of this worker, as `BrowserFactory::launch()` and `Context::browser()` give it in
 * pest-plugin-browser. After its end, `launch()` gives another one.
 *
 * Public API are the methods that `Browser` of pest-plugin-browser 5.3.0 has.
 */
final class Browser
{
    /** @var WeakMap<Chrome, self>|null */
    private static ?WeakMap $browsers = null;

    private function __construct(private readonly Chrome $chrome) {}

    /** The one object of the process. */
    public static function of(Chrome $chrome): self
    {
        self::$browsers ??= new WeakMap;

        return self::$browsers[$chrome] ??= new self($chrome);
    }

    /**
     * A context with these options only, without the defaults and the reports of `visit()`. As
     * `visit()`, it starts another browser when the flags of `Chromium` changed.
     *
     * @param  array<string, mixed>  $options  the context options of Playwright
     */
    public function newContext(array $options = []): Context
    {
        if ($this->isClosed()) {
            throw new BrowserAlreadyClosedException('The browser is already closed.');
        }

        return Worker::newContext($options);
    }

    /** Closes the browser and its contexts. */
    public function close(): void
    {
        if (! $this->isClosed()) {
            Worker::close();
        }
    }

    /** Whether the browser has ended, also by a crash. */
    public function isClosed(): bool
    {
        return ! $this->chrome->isRunning();
    }

    /** Whether the running test opened a context; as in 5.3.0, one that it closed counts too. */
    public function hasContexts(): bool
    {
        return ! $this->isClosed() && Worker::hasContexts();
    }

    /** Closes the contexts of the test; the browser stays. */
    public function reset(): void
    {
        if (! $this->isClosed()) {
            Worker::reset();
        }
    }
}
