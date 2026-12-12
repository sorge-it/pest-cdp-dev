<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use Closure;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use ReflectionProperty;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\Failure;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;
use Throwable;

/**
 * The open page of `visit()`. As in pest-plugin-browser, a call that fails, also a script that
 * throws, is repeated until `Playwright::timeout()` has passed, if it is over 1000 ms. A call the
 * browser did not answer in time is not repeated: it may have run without an answer.
 *
 * @mixin Webpage
 */
final readonly class AwaitableWebpage
{
    /**
     * The calls that load a new document. An error of the app that the document before left
     * belongs to that document, as at `visit()`.
     */
    private const array NEW_DOCUMENT = ['navigate', 'refresh'];

    /**
     * The calls that only read the page. Another call, such as `script()` or `click()`, may have
     * changed the page in an attempt that ended without an answer.
     */
    private const array READ_ONLY = [
        'assertAriaAttribute', 'assertAttribute', 'assertAttributeContains', 'assertAttributeDoesntContain', 'assertAttributeMissing',
        'assertButtonDisabled', 'assertButtonEnabled', 'assertChecked', 'assertCount', 'assertDataAttribute', 'assertDisabled', 'assertDontSee',
        'assertDontSeeIn', 'assertDontSeeLink', 'assertEnabled', 'assertFocused', 'assertIndeterminate', 'assertMissing',
        'assertNoJavaScriptErrors', 'assertNotChecked', 'assertNotFocused', 'assertNotPresent', 'assertNotSelected', 'assertPathIs',
        'assertPresent', 'assertRadioNotSelected', 'assertRadioSelected', 'assertSee', 'assertSeeAnythingIn', 'assertSeeIn', 'assertSeeLink',
        'assertSeeNothingIn', 'assertSelected', 'assertSourceHas', 'assertSourceInHas', 'assertSourceInMissing', 'assertSourceMissing',
        'assertValue', 'assertValueIsNot', 'assertVisible', 'attribute', 'content', 'text', 'url', 'value', 'waitForText',
    ];

    /**
     * @param  string  $initialUrl  the URL of `visit()`, which the messages of assertions name
     */
    public function __construct(
        private Page $page,
        private string $initialUrl,
    ) {}

    /**
     * A call that gives the `Webpage` back gives this object, so a chain stays on it.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        $webpage = new Webpage($this->page, $this->initialUrl);
        $call = static fn (): mixed => $webpage->{$name}(...$arguments);

        $server = ServerManager::instance()->http();

        if (in_array($name, self::NEW_DOCUMENT, true)) {
            $server->flush();
        }

        $count = Assert::getCount();

        try {
            $result = in_array($name, PestPluginBrowser::NON_AWAITABLE, true) || Playwright::timeout() <= 1_000
                ? $call()
                : $this->repeat($call, in_array($name, self::READ_ONLY, true));
        } catch (ExpectationFailedException $exception) {
            // As in pest-plugin-browser: under `withoutExceptionHandling()` the app's own error wins.
            $server->throwLastThrowableIfNeeded();
            Failure::count($count);

            throw $this->failure($exception);
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            $server->throwLastThrowableIfNeeded();
            Failure::count($count);

            throw $this->failure(Failure::from($exception));
        }

        $server->throwLastThrowableIfNeeded();

        return $result === $webpage ? $this : $result;
    }

    public function page(): Page
    {
        return $this->page;
    }

    /**
     * The failure with what pest-plugin-browser adds to it; the failure alone if that fails.
     */
    private function failure(ExpectationFailedException $exception): ExpectationFailedException
    {
        try {
            return BrowserExpectationFailedException::from($this->page, $exception);
        } catch (Throwable) {
            return $exception;
        }
    }

    /**
     * Repeats the call until the timeout has passed, then makes one last attempt, as
     * pest-plugin-browser does. Each attempt has the time that is left, but at least one second and
     * twice the time of the slowest attempt before it: an attempt late in the timeout still gets
     * its answer from a slow page.
     *
     * @param  Closure(): mixed  $call
     * @param  bool  $readOnly  whether the call changes nothing in the page
     */
    private function repeat(Closure $call, bool $readOnly): mixed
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
