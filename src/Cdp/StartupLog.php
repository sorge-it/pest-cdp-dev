<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to PHP, only the message of a missing X server; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

/**
 * The output of a browser with a window that ended at its start, as Playwright 1.65.1 rewrites it
 * in `doRewriteStartupLog()`: a missing X server becomes a hint in a box.
 *
 * @internal
 */
final class StartupLog
{
    /**
     * The line of the output that Playwright rewrites as a missing X server.
     */
    public const string MARKER = 'Missing X server';

    /**
     * `kNoXServerRunningError` of Playwright, word for word.
     */
    public const string NO_X_SERVER = "Looks like you launched a headed browser without having a XServer running.\nSet either 'headless: true' or use 'xvfb-run <your-playwright-app>' before running Playwright.\n\n<3 Playwright Team";

    /**
     * The lines that Playwright adds to the message of a failed start, or nothing when the output
     * holds no message that Playwright rewrites.
     */
    public static function rewrite(string $logs): string
    {
        return str_contains($logs, self::MARKER) ? "\nBrowser logs:\n\n".self::box(self::NO_X_SERVER, 1) : '';
    }

    /**
     * The text in a box of lines, as `wrapInASCIIBox()` of Playwright.
     */
    private static function box(string $text, int $padding): string
    {
        $lines = explode("\n", $text);
        $width = max(array_map(strlen(...), $lines));

        return implode("\n", [
            '╔'.str_repeat('═', $width + $padding * 2).'╗',
            ...array_map(static fn (string $line): string => '║'.str_repeat(' ', $padding).$line.str_repeat(' ', $width - strlen($line) + $padding).'║', $lines),
            '╚'.str_repeat('═', $width + $padding * 2).'╝',
        ]);
    }
}
