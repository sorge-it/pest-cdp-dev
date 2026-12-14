<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use ReflectionProperty;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use Throwable;

/**
 * pest-plugin-browser reports every error of the browser as a failed expectation, so a test
 * reports it as a failure, not as an error. The cause stays as the previous exception.
 *
 * @internal
 */
final class Failure
{
    public static function from(BrowserException|GoneException|LimitException|TimeoutException $exception): ExpectationFailedException
    {
        return new ExpectationFailedException($exception->getMessage(), null, $exception);
    }

    /**
     * The failure with what pest-plugin-browser adds to it, such as the screenshot of the page; the
     * failure alone if that fails.
     */
    public static function onPage(Page $page, ExpectationFailedException $exception): ExpectationFailedException
    {
        try {
            return BrowserExpectationFailedException::from($page, $exception);
        } catch (Throwable) {
            return $exception;
        }
    }

    /**
     * A call that fails counts one assertion, as an assertion of PHPUnit counts before it fails:
     * else Pest reports a test that failed on its first call also as risky (pest-plugin-browser
     * #298).
     *
     * @param  int  $count  the count of assertions before the call
     */
    public static function count(int $count): void
    {
        new ReflectionProperty(Assert::class, 'count')->setValue(null, $count + 1);
    }
}
