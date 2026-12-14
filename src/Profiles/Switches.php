<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the values as PHP strings; sources in THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Profiles;

use InvalidArgumentException;

/**
 * @internal what each switch of the profile `Minimal` does and where it comes from
 */
final class Switches
{
    public const string PLAYWRIGHT_SWITCHES = 'Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts';

    public const string PLAYWRIGHT_LAUNCH = 'Playwright 1.60, packages/playwright-core/src/server/chromium/chromium.ts';

    public const string PUPPETEER = 'Puppeteer 25.16, packages/puppeteer-core/src/node/ChromeLauncher.ts';

    public const string POINTER = '--blink-settings=primaryHoverType=2,availableHoverTypes=2,primaryPointerType=4,availablePointerTypes=4';

    /**
     * The names of the flags that only a browser without a window gets, as `_innerDefaultArgs()` of
     * Playwright 1.65.1 for `headless: true`.
     */
    public const array HEADLESS = ['--headless', '--hide-scrollbars', '--mute-audio', '--blink-settings'];

    /**
     * @var array<string, array{string, string}> the argument => what it does, its source
     */
    private const array SWITCHES = [
        '--headless' => ['Starts the browser without a window. `chrome-headless-shell` has none in any case.', self::PLAYWRIGHT_LAUNCH],
        '--hide-scrollbars' => ['Draws no scrollbars, so a screenshot shows only the page.', self::PLAYWRIGHT_LAUNCH],
        '--mute-audio' => ['Plays no sound.', self::PLAYWRIGHT_LAUNCH],
        self::POINTER => ['Tells CSS media queries that the device has a mouse that can hover, as a desktop has.', self::PLAYWRIGHT_LAUNCH],
        '--no-sandbox' => ["Starts the renderers without Chrome's sandbox. Most containers give Chrome no user namespace for it.", self::PLAYWRIGHT_LAUNCH],
        '--disable-background-networking' => ['Stops the requests the browser makes on its own, such as for Safe Browsing.', self::PLAYWRIGHT_SWITCHES],
        '--disable-background-timer-throttling' => ['Runs the timers of a page in the background at full rate.', self::PLAYWRIGHT_SWITCHES],
        '--disable-backgrounding-occluded-windows' => ['Treats a window that another one covers as visible.', self::PLAYWRIGHT_SWITCHES],
        '--disable-back-forward-cache' => ['Loads a page again when the history goes back to it, instead of from memory.', self::PLAYWRIGHT_SWITCHES],
        '--disable-breakpad' => ['Turns off the crash reporter.', self::PLAYWRIGHT_SWITCHES],
        '--disable-component-update' => ['Downloads no update of a component after the start.', self::PLAYWRIGHT_SWITCHES],
        '--no-default-browser-check' => ['Does not ask to be the default browser.', self::PLAYWRIGHT_SWITCHES],
        '--disable-default-apps' => ['Installs no default apps.', self::PLAYWRIGHT_SWITCHES],
        '--disable-dev-shm-usage' => ['Puts shared memory in the directory for temporary files, not in `/dev/shm`, which a container makes small.', self::PLAYWRIGHT_SWITCHES],
        '--disable-extensions' => ['Loads no extension.', self::PLAYWRIGHT_SWITCHES],
        '--enable-features=CDPScreenshotNewSurface' => ['Takes a screenshot from a new surface, so it does not wait for more frames.', self::PLAYWRIGHT_SWITCHES],
        '--disable-hang-monitor' => ['Shows no dialog for a page that does not respond.', self::PLAYWRIGHT_SWITCHES],
        '--disable-ipc-flooding-protection' => ['Does not slow down a page that navigates or changes its history very often.', self::PLAYWRIGHT_SWITCHES],
        '--disable-popup-blocking' => ['Opens each popup.', self::PLAYWRIGHT_SWITCHES],
        '--disable-prompt-on-repost' => ['Sends a form again on reload without asking.', self::PLAYWRIGHT_SWITCHES],
        '--disable-renderer-backgrounding' => ['Gives the renderer of a page in the background the same priority as one in the foreground.', self::PLAYWRIGHT_SWITCHES],
        '--force-color-profile=srgb' => ['Renders all colors in sRGB, whatever the display.', self::PLAYWRIGHT_SWITCHES],
        '--metrics-recording-only' => ['Records metrics, but sends none.', self::PLAYWRIGHT_SWITCHES],
        '--no-first-run' => ['Skips the dialogs of the first start.', self::PLAYWRIGHT_SWITCHES],
        '--password-store=basic' => ['Keeps passwords in the user data directory, not in the system keyring.', self::PLAYWRIGHT_SWITCHES],
        '--use-mock-keychain' => ['Does not use the macOS Keychain, so no dialog asks for access.', self::PLAYWRIGHT_SWITCHES],
        '--disable-sync' => ['Turns off the sync of the user data directory with an account.', self::PLAYWRIGHT_SWITCHES],
        '--enable-automation' => ['Marks the browser as driven by automation.', self::PUPPETEER],
    ];

    public static function flag(string $argument, string $why): Flag
    {
        if (! isset(self::SWITCHES[$argument])) {
            throw new InvalidArgumentException(sprintf('The flag `%s` has no entry.', $argument));
        }

        [$does, $source] = self::SWITCHES[$argument];

        return new Flag($argument, $does, $why, $source);
    }
}
