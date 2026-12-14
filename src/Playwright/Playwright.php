<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use BadMethodCallException;
use SorgeIt\PestPluginBrowserCdp\Enums\BrowserType;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserNotSupportedException;

/**
 * The settings of pest-plugin-browser, under its name.
 *
 * @internal
 */
final class Playwright
{
    /**
     * The milliseconds of `--slow-mo` without a value, and of `slowMo()` without an argument.
     */
    public const int DEFAULT_SLOW_MO = 500;

    /**
     * @var array<string, BrowserFactory> by the name of the browser type in Playwright
     */
    private static array $browserTypes = [];

    private static bool $headless = true;

    private static bool $shouldDebugAssertions = false;

    private static bool $shouldDiffOnScreenshotAssertions = false;

    private static bool $shouldTrace = false;

    private static bool $shouldOpenTraces = true;

    private static BrowserType $defaultBrowserType = BrowserType::CHROME;

    private static ColorScheme $defaultColorScheme = ColorScheme::LIGHT;

    private static int $timeout = 5_000;

    private static int $slowMo = 0;

    private static ?string $host = null;

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public static function __callStatic(string $name, array $arguments): never
    {
        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $name));
    }

    /**
     * The browser of the type, which holds the browser of this worker. Only Chrome.
     */
    public static function browser(BrowserType $browserType): BrowserFactory
    {
        if ($browserType !== BrowserType::CHROME) {
            throw BrowserNotSupportedException::unsupported();
        }

        $name = $browserType->toPlaywrightName();

        return self::$browserTypes[$name] ??= new BrowserFactory;
    }

    /**
     * Closes the browser and its pages; the next `visit()` starts a new one.
     */
    public static function close(): void
    {
        self::browser(BrowserType::CHROME)->close();
        self::$browserTypes = [];
    }

    /**
     * Ends the browser at once, as `close()`. In 5.3.0 the browser belongs to the Node server, which
     * keeps it; here the package owns the process, which would stay until the end of the run.
     */
    public static function forget(): void
    {
        self::close();
    }

    /**
     * Starts each browser from now on with a window.
     */
    public static function headed(): void
    {
        self::$headless = false;
    }

    public static function isHeadless(): bool
    {
        return self::$headless;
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

    public static function setColorScheme(ColorScheme $colorScheme): void
    {
        self::$defaultColorScheme = $colorScheme;
    }

    public static function defaultColorScheme(): ColorScheme
    {
        return self::$defaultColorScheme;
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
     * Milliseconds that each action waits after it, as `slowMo` of Playwright; 0 for none.
     */
    public static function setSlowMo(int $milliseconds): void
    {
        self::$slowMo = $milliseconds;
    }

    public static function slowMo(): int
    {
        return self::$slowMo;
    }

    public static function setUserAgent(string $userAgent): void
    {
        Defaults::setUserAgent($userAgent);
    }

    /**
     * The host of each path of `visit()` and `navigate()` from now on, unless the page names its
     * own; null for the address of the app server.
     */
    public static function setHost(?string $host): void
    {
        self::$host = $host;
    }

    public static function host(): ?string
    {
        return self::$host;
    }

    /**
     * Stops after a failed browser test with an open page until a key is pressed, as `--debug`
     * does.
     */
    public static function setShouldDebugAssertions(): void
    {
        self::$shouldDebugAssertions = true;
    }

    public static function shouldDebugAssertions(): bool
    {
        return self::$shouldDebugAssertions;
    }

    /**
     * Records a trace of each test, and keeps that of a failed test, as `--trace` does. With
     * `$open`, the run opens the trace viewer when a test failed, except on CI; null keeps it.
     */
    public static function setShouldTrace(?bool $open = null): void
    {
        self::$shouldTrace = true;
        self::$shouldOpenTraces = $open ?? self::$shouldOpenTraces;
    }

    public static function shouldTrace(): bool
    {
        return self::$shouldTrace;
    }

    public static function shouldOpenTraces(): bool
    {
        return self::$shouldOpenTraces;
    }

    /**
     * Whether the running test opened a page that is still open.
     */
    public static function hasContexts(): bool
    {
        return self::browser(BrowserType::CHROME)->hasContexts();
    }

    /**
     * Closes the pages and contexts of the test; the browser stays for the next one.
     */
    public static function reset(): void
    {
        self::browser(BrowserType::CHROME)->reset();
    }

    /**
     * Only Chrome: another type fails at once.
     */
    public static function setDefaultBrowserType(BrowserType $browserType): void
    {
        if ($browserType !== BrowserType::CHROME) {
            throw BrowserNotSupportedException::unsupported();
        }

        self::$defaultBrowserType = $browserType;
    }

    public static function defaultBrowserType(): BrowserType
    {
        return self::$defaultBrowserType;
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
}
