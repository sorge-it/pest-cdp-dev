<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Support\Repeat;

/**
 * The wait of 5.3.0 for an expectation of the test itself, such as one on a fake that a request of
 * the page reaches.
 *
 * @internal
 */
final class Execution
{
    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    /** Repeats the callback until it passes or the timeout of `Playwright` has passed. */
    public function waitForExpectation(callable $callback): mixed
    {
        $failed = false;

        return Repeat::untilTimeout(static function () use ($callback, &$failed): mixed {
            if ($failed) {
                // The app answers the page only while the test waits for the browser.
                Worker::lastPage()?->wait(0.01);
            }

            $failed = true;

            return $callback();
        }, readOnly: false);
    }
}
