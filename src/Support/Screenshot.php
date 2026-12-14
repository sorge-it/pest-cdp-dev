<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Pest\TestSuite;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * Where screenshots go, as in pest-plugin-browser: `tests/Browser/Screenshots` of the suite.
 *
 * @internal
 */
final class Screenshot
{
    public static function dir(): string
    {
        return TestSuite::getInstance()->rootPath.'/tests/Browser/Screenshots';
    }

    /**
     * The path of the file; a name without an extension gets `.png`.
     */
    public static function path(string $filename): string
    {
        $path = self::dir().'/'.ltrim($filename, '/');

        return pathinfo($path, PATHINFO_EXTENSION) === '' ? $path.'.png' : $path;
    }

    /**
     * The name of a screenshot of the running test, as pest-plugin-browser names it.
     */
    public static function name(): string
    {
        // @phpstan-ignore-next-line Pest's test() gives a proxy of the running test case here.
        return str_replace('__pest_evaluable_', '', test()->name());
    }

    /**
     * Saves the base64 picture under the name.
     *
     * @return string the name
     */
    public static function save(string $binary, string $filename): string
    {
        self::write(self::path($filename), (string) base64_decode($binary, true), 'The screenshot');

        return $filename;
    }

    /**
     * Writes the file below the directory of the screenshots, and makes its directory.
     *
     * @param  string  $what  the name of the file in the message, such as `The screenshot`
     */
    public static function write(string $path, string $bytes, string $what): void
    {
        // Another worker may make it at the same time.
        if (! is_dir(dirname($path)) && ! Quietly::run(static fn (): bool => mkdir(dirname($path), 0o755, true)) && ! is_dir(dirname($path))) {
            throw new BrowserException(sprintf('The directory of %s could not be created.', $path));
        }

        if (file_put_contents($path, $bytes) === false) {
            throw new BrowserException(sprintf('%s %s could not be written.', $what, $path));
        }
    }

    /**
     * Removes the screenshots of an earlier run, as pest-plugin-browser does at the start.
     */
    public static function cleanup(): void
    {
        foreach ([self::dir().'/Sliders', self::dir().'/ImageDiffView', self::dir()] as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            foreach (glob($directory.'/*') ?: [] as $file) {
                Quietly::run(static fn (): bool => is_file($file) && unlink($file));
            }

            // A directory the user put inside stays, and so does this one.
            Quietly::run(static fn (): bool => rmdir($directory));
        }
    }
}
