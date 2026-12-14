<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use BadMethodCallException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;

/**
 * The settings of pest-plugin-browser, under its name. A setting that is not built throws.
 *
 * @method static never browser(mixed ...$arguments)
 * @method static never defaultBrowserType()
 * @method static never headed()
 * @method static never host()
 * @method static never setDefaultBrowserType(mixed ...$arguments)
 * @method static never setHost(mixed ...$arguments)
 * @method static never setShouldDebugAssertions()
 * @method static never setSlowMo(mixed ...$arguments)
 * @method static never shouldDebugAssertions()
 * @method static never slowMo()
 *
 * @internal
 */
final class Playwright
{
    /**
     * As in 5.3.0, so a call that names it reaches the method, which is not built.
     */
    public const int DEFAULT_SLOW_MO = 500;

    private static ColorScheme $defaultColorScheme = ColorScheme::LIGHT;

    private static int $timeout = 5_000;

    private static bool $shouldDiffOnScreenshotAssertions = false;

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public static function __callStatic(string $name, array $arguments): never
    {
        if (PestPluginBrowser::has('Playwright\Playwright', $name)) {
            throw NotImplementedException::method('Playwright', $name);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $name));
    }

    /**
     * Milliseconds: how long a call on a page is repeated until it succeeds, and how long each
     * call to the browser may take.
     */
    public static function setTimeout(int $timeout): void
    {
        self::$timeout = $timeout;
        Defaults::setCallTimeout($timeout);
    }

    public static function timeout(): int
    {
        return self::$timeout;
    }

    /**
     * Runs the callback with another timeout for each call to the browser. `timeout()` stays.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function usingTimeout(int $timeout, callable $callback): mixed
    {
        return Defaults::usingCallTimeout($timeout, $callback);
    }

    public static function setColorScheme(ColorScheme $colorScheme): void
    {
        self::$defaultColorScheme = $colorScheme;
    }

    public static function defaultColorScheme(): ColorScheme
    {
        return self::$defaultColorScheme;
    }

    /**
     * Opens the diff view of each failed `assertScreenshotMatches()`, as `--diff` does.
     */
    public static function setShouldDiffOnScreenshotAssertions(): void
    {
        self::$shouldDiffOnScreenshotAssertions = true;
    }

    public static function shouldShowDiffOnScreenshotAssertions(): bool
    {
        return self::$shouldDiffOnScreenshotAssertions;
    }

    public static function setUserAgent(string $userAgent): void
    {
        Defaults::setUserAgent($userAgent);
    }

    /**
     * chrome-headless-shell has no window.
     */
    public static function isHeadless(): bool
    {
        return true;
    }

    /**
     * Closes the pages and contexts of the test; the browser stays for the next one.
     */
    public static function reset(): void
    {
        Worker::reset();
    }

    public static function close(): void
    {
        Worker::close();
    }
}
