<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Closure;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use ReflectionProperty;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The repetition of a failing call of pest-plugin-browser: that of `AwaitableWebpage`, and that of
 * the assertions of `TestableLivewire`.
 *
 * @internal
 */
final class Repeat
{
    /**
     * Repeats the call until the timeout has passed, then makes one last attempt, as
     * pest-plugin-browser does. Each attempt has the time that is left, but at least one second and
     * twice the time of the slowest attempt before it, so a slow page still answers.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  bool  $readOnly  whether the call changes nothing in the page
     * @return T
     */
    public static function untilTimeout(Closure $call, bool $readOnly): mixed
    {
        $count = Assert::getCount();
        $timeout = Playwright::timeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;
        $left = $timeout;
        $slowest = 0;
        $failure = null;

        while (true) {
            $started = hrtime(true);

            try {
                return Playwright::usingTimeout(max($left, min(1_000, $timeout), 2 * $slowest), $call);
            } catch (ExpectationFailedException|BrowserException $exception) {
                $failure = $exception;
                $slowest = max($slowest, (int) ceil((hrtime(true) - $started) / 1_000_000));
            } catch (TimeoutException $timeoutException) {
                // A wait ran out, or the browser did not answer: the page may have run the call,
                // so it is not repeated.
                if (! $readOnly || ! $failure instanceof ExpectationFailedException) {
                    throw $timeoutException;
                }

                // A read-only call had the time that was left, and ran without effect: its failure
                // before is the message. The cause tells that the page stopped answering.
                throw new ExpectationFailedException($failure->getMessage(), $failure->getComparisonFailure(), $timeoutException);
            }

            // A failed attempt may have counted assertions that the test never made.
            if (Assert::getCount() !== $count) {
                new ReflectionProperty(Assert::class, 'count')->setValue(null, $count);
            }

            if ($left <= 0) {
                throw $failure;
            }

            usleep(10_000);
            $left = max(0, (int) ceil(($deadline - hrtime(true)) / 1_000_000));
        }
    }
}
