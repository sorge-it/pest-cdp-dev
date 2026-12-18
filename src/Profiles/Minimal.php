<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Profiles;

use Override;

/**
 * The default: the flags that make a page look and run as with pest-plugin-browser, and those
 * that keep the browser quiet. The other flags of Playwright 1.60, which the README lists, cost
 * 3 s of browser CPU on 246 tests (2026-10-28).
 */
final readonly class Minimal implements Profile
{
    private const string LOOKS = 'A page renders as with pest-plugin-browser, and a screenshot is the same picture.';

    private const string RUNS = 'The timers of a page run at full rate, even in a page that a parallel test hides.';

    private const string QUIET = "The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU.";

    private const string NO_DIALOG = 'No dialog or prompt of the browser stops a test.';

    private const string CONTAINER = 'The browser starts in a container.';

    private const string SANDBOX = 'On Linux only, where most containers give Chrome no user namespace for its sandbox. Playwright sets it on every platform unless `chromiumSandbox` is true; on macOS, the package leaves it out to close a security hole, so `chrome-headless-shell` starts with its sandbox and renders.';

    #[Override]
    public function flags(): array
    {
        return [
            Switches::flag('--headless', "The command line matches Playwright's."),
            Switches::flag('--enable-automation', '`Browser.getBrowserCommandLine` of CDP works only with it. `navigator.webdriver` is true without it as well (2026-10-28).'),
            Switches::flag('--disable-dev-shm-usage', self::CONTAINER),
            Switches::flag('--force-color-profile=srgb', self::LOOKS),
            Switches::flag('--hide-scrollbars', self::LOOKS),
            Switches::flag('--mute-audio', 'A test on a desktop machine is silent.'),
            Switches::flag(Switches::POINTER, self::LOOKS),
            Switches::flag('--disable-background-networking', self::QUIET),
            Switches::flag('--disable-background-timer-throttling', self::RUNS),
            Switches::flag('--disable-backgrounding-occluded-windows', self::RUNS),
            Switches::flag('--disable-renderer-backgrounding', self::RUNS),
            Switches::flag('--disable-back-forward-cache', 'A page that the history goes back to loads again, as with pest-plugin-browser.'),
            Switches::flag('--disable-breakpad', self::QUIET),
            Switches::flag('--disable-component-update', self::QUIET),
            Switches::flag('--disable-default-apps', self::QUIET),
            Switches::flag('--disable-extensions', self::QUIET),
            Switches::flag('--disable-hang-monitor', self::NO_DIALOG),
            Switches::flag('--disable-ipc-flooding-protection', 'A test that navigates fast is not slowed down.'),
            Switches::flag('--disable-popup-blocking', 'A popup opens as with pest-plugin-browser.'),
            Switches::flag('--disable-prompt-on-repost', self::NO_DIALOG),
            Switches::flag('--disable-sync', self::QUIET),
            Switches::flag('--metrics-recording-only', self::QUIET),
            Switches::flag('--no-first-run', self::NO_DIALOG),
            Switches::flag('--no-default-browser-check', self::NO_DIALOG),
            Switches::flag('--password-store=basic', self::NO_DIALOG),
            Switches::flag('--use-mock-keychain', self::NO_DIALOG),
            Switches::flag('--enable-features=CDPScreenshotNewSurface', 'A screenshot takes less time, as with pest-plugin-browser.'),
            ...(PHP_OS_FAMILY === 'Linux' ? [Switches::flag('--no-sandbox', self::SANDBOX)] : []),
        ];
    }
}
