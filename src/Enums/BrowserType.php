<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Enums;

/**
 * The browsers of pest-plugin-browser. Each case loads, so code that names one runs; only `CHROME`
 * starts a browser, as the package drives Chrome and Chromium only.
 *
 * @internal
 */
enum BrowserType: string
{
    case CHROME = 'chrome';
    case FIREFOX = 'firefox';
    case SAFARI = 'safari';

    /**
     * The name of the browser type in Playwright.
     */
    public function toPlaywrightName(): string
    {
        return match ($this) {
            self::CHROME => 'chromium',
            self::FIREFOX => 'firefox',
            self::SAFARI => 'webkit',
        };
    }
}
