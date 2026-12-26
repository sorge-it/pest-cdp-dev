<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\Failure;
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

    /**
     * Repeats the callback until it passes or the timeout of `Playwright` has passed. An error of
     * the browser is a failed expectation here, as each one is in 5.3.0.
     */
    public function waitForExpectation(callable $callback): mixed
    {
        $count = Assert::getCount();
        $failed = false;

        try {
            return Repeat::untilTimeout(function () use ($callback, &$failed): mixed {
                if ($failed) {
                    $this->serve();
                }

                $failed = true;

                try {
                    // As in 5.3.0, no attempt has more than the timeout of `Playwright`.
                    return Playwright::usingTimeout(min(Defaults::callTimeout(), Playwright::timeout()), $callback);
                } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
                    throw Failure::from($exception);
                }
            }, readOnly: false);
        } catch (ExpectationFailedException $expectationFailedException) {
            Failure::count($count);

            throw $expectationFailedException;
        }
    }

    /** The app answers the page only while the test waits for the browser. */
    private function serve(): void
    {
        try {
            Worker::lastPage()?->wait(0.01);
        } catch (GoneException) {
            // The test gets the failure of its expectation, not that of the page.
        }
    }
}
