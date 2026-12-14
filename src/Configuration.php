<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use BadMethodCallException;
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
        if (PestPluginBrowser::has('Configuration', $name)) {
            throw NotImplementedException::method('Configuration', $name);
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
        return $this;
    }
}
