<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The directories of the files that the package writes, such as a screenshot or a trace.
 *
 * @internal
 */
final class Files
{
    /**
     * Makes the directory of the file.
     */
    public static function directoryOf(string $path): void
    {
        // Another worker may make it at the same time.
        if (! is_dir(dirname($path)) && ! Quietly::run(static fn (): bool => mkdir(dirname($path), 0o755, true)) && ! is_dir(dirname($path))) {
            throw new BrowserException(sprintf('The directory of %s could not be created.', $path));
        }
    }

    /**
     * Removes the directory and the files in it.
     */
    public static function remove(string $directory): void
    {
        foreach (glob($directory.'/*') ?: [] as $file) {
            Quietly::run(static fn (): bool => unlink($file));
        }

        Quietly::run(static fn (): bool => rmdir($directory));
    }
}
