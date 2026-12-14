<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;

/**
 * Opens a file with the program of the system, as pest-plugin-browser does, but without a shell.
 *
 * @internal
 */
final class Shell
{
    /**
     * `open` on macOS, `xdg-open` elsewhere, with the path as its one argument. As `exec()` in
     * pest-plugin-browser, it waits for the program; a program that is missing or fails fails
     * nothing, and its output goes nowhere.
     */
    public static function open(string $file): void
    {
        $nowhere = ['file', '/dev/null', 'w'];
        $process = Quietly::run(static fn (): mixed => proc_open([PHP_OS_FAMILY === 'Darwin' ? 'open' : 'xdg-open', $file], [['file', '/dev/null', 'r'], $nowhere, $nowhere], $pipes));

        if (is_resource($process)) {
            proc_close($process);
        }
    }
}
