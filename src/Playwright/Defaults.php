<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * What the settings of `Playwright` give each call and each context. pest-plugin-browser keeps
 * them out of its public class too: the call timeout in its client, the user agent private.
 *
 * @internal
 */
final class Defaults
{
    /**
     * Milliseconds for the timeout 0 of Playwright: a day, so that a browser that hangs fails the
     * test and does not hold the run forever.
     */
    public const int NO_TIMEOUT = 86_400_000;

    private static int $callTimeout = 5_000;

    private static ?string $userAgent = null;

    public static function setCallTimeout(int $timeout): void
    {
        self::$callTimeout = $timeout;
    }

    /** The timeout of each call to the browser: as in Playwright, 0 is none and one below 0 runs out at once. */
    public static function callTimeout(): int
    {
        return self::$callTimeout === 0 ? self::NO_TIMEOUT : max(1, self::$callTimeout);
    }

    /**
     * Runs the callback with another timeout for each call to the browser.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function usingCallTimeout(int $timeout, callable $callback): mixed
    {
        $previous = self::$callTimeout;
        self::$callTimeout = $timeout;

        try {
            return $callback();
        } finally {
            self::$callTimeout = $previous;
        }
    }

    /**
     * Sets the timeout as `callTimeout()` reads it, or keeps it for null.
     *
     * @return int the one before
     */
    public static function exchangeCallTimeout(?int $timeout = null): int
    {
        $previous = self::$callTimeout;
        self::$callTimeout = $timeout ?? $previous;

        return $previous;
    }

    public static function setUserAgent(?string $userAgent): void
    {
        self::$userAgent = $userAgent;
    }

    public static function userAgent(): ?string
    {
        return self::$userAgent;
    }
}
