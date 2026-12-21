<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use BadMethodCallException;
use Closure;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\LaravelHttpServer;
use SorgeIt\PestPluginBrowserCdp\Enums\BrowserType;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;

/**
 * What `pest()->browser()` gives: the settings of the run. Pest's own `visit()` checks that this
 * class exists, so it is also the sign that a browser plugin is installed.
 *
 * @internal
 */
final readonly class Configuration
{
    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): never
    {
        if (in_array($name, PestPluginBrowser::OUT_OF_SCOPE['Configuration'], true)) {
            throw NotImplementedException::outOfScope(sprintf('Configuration::%s() of pest-plugin-browser', $name));
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s(). pest()->browser() has the settings of pest-plugin-browser; the flags and limits of pest-plugin-browser-cdp are on Chromium and Limits, set in tests/Pest.php.', self::class, $name));
    }

    public function inLightMode(): self
    {
        Playwright::setColorScheme(ColorScheme::LIGHT);

        return $this;
    }

    public function inDarkMode(): self
    {
        Playwright::setColorScheme(ColorScheme::DARK);

        return $this;
    }

    public function timeout(int $milliseconds): self
    {
        Playwright::setTimeout($milliseconds);

        return $this;
    }

    public function userAgent(string $userAgent): self
    {
        Playwright::setUserAgent($userAgent);

        return $this;
    }

    /**
     * Opens the diff view of each failed screenshot assertion.
     */
    public function diff(): self
    {
        Playwright::setShouldDiffOnScreenshotAssertions();

        return $this;
    }

    /**
     * Chrome is the only browser; chrome-headless-shell is a Chromium.
     */
    public function inChrome(): self
    {
        Playwright::setDefaultBrowserType(BrowserType::CHROME);

        return $this;
    }

    /**
     * Starts the browser with a window, which needs a Chrome with a window in
     * `CDP_BROWSER_CHROME`.
     */
    public function headed(): self
    {
        Playwright::headed();

        return $this;
    }

    /**
     * Each action waits the milliseconds after it.
     */
    public function slowMo(int $milliseconds = Playwright::DEFAULT_SLOW_MO): self
    {
        Playwright::setSlowMo($milliseconds);

        return $this;
    }

    /**
     * Opens each path of `visit()` on the host, unless the page names its own; null for the
     * address of the app server. While the app server runs, `app.url` and the URL generator follow
     * at once.
     */
    public function withHost(?string $host): self
    {
        Playwright::setHost($host);

        // As 5.3.0: makes no server, so `httpServer()` may follow in tests/Pest.php.
        $servers = ServerManager::instance();

        if ($servers->hasHttp() && ($http = $servers->http()) instanceof LaravelHttpServer) {
            $http->syncGeneratedUrls();
        }

        return $this;
    }

    /**
     * Serves the pages of `visit()` with the server of the factory in place of the app server, as
     * 5.3.0 does. The server runs in a process of its own, or in the test process on
     * `sorge-it/http-server` with the contract `InProcessServer`.
     *
     * @param  Closure(): HttpServer  $factory
     */
    public function httpServer(Closure $factory): self
    {
        ServerManager::instance()->setHttpServerFactory($factory);

        return $this;
    }

    /**
     * Gives each browser test a window, and stops after a failed one with an open page until a key
     * is pressed.
     */
    public function debug(): self
    {
        Playwright::setShouldDebugAssertions();

        return $this;
    }

    /**
     * Records a trace of each test, and keeps that of a failed test. With `$open`, the run opens
     * the trace viewer when a test failed, except on CI.
     */
    public function trace(bool $open = true): self
    {
        Playwright::setShouldTrace($open);

        return $this;
    }
}
