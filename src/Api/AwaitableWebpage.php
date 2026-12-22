<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\Failure;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;
use SorgeIt\PestPluginBrowserCdp\Support\Repeat;
use SorgeIt\PestPluginBrowserCdp\Support\Step;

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
     * The steps in the history. Only a step to another document drops the error of the document
     * before; a step within the document, or none at an end of the history, keeps it.
     */
    private const array HISTORY = ['back', 'forward'];

    /**
     * The calls that only read the page. Another call, such as `script()` or `click()`, may have
     * changed the page in an attempt that ended without an answer.
     */
    private const array READ_ONLY = [
        'assertAriaAttribute', 'assertAttribute', 'assertAttributeContains', 'assertAttributeDoesntContain', 'assertAttributeMissing',
        'assertButtonDisabled', 'assertButtonEnabled', 'assertChecked', 'assertCount', 'assertDataAttribute', 'assertDisabled', 'assertDontSee',
        'assertDontSeeIn', 'assertDontSeeLink', 'assertEnabled', 'assertFocused', 'assertFragmentBeginsWith', 'assertFragmentIs',
        'assertFragmentIsNot', 'assertHostIs', 'assertHostIsNot', 'assertIndeterminate', 'assertMissing', 'assertNoBrokenImages',
        'assertNoConsoleLogs', 'assertNoJavaScriptErrors', 'assertNoMissingImages', 'assertNoSmoke', 'assertNotChecked', 'assertNotFocused',
        'assertNotPresent', 'assertNotSelected', 'assertPathBeginsWith', 'assertPathContains', 'assertPathEndsWith', 'assertPathIs',
        'assertPathIsNot', 'assertPortIs', 'assertPortIsNot', 'assertPresent', 'assertQueryStringHas', 'assertQueryStringMissing',
        'assertRadioNotSelected', 'assertRadioSelected', 'assertRoute', 'assertSchemeIs', 'assertSchemeIsNot', 'assertSee',
        'assertSeeAnythingIn', 'assertSeeIn', 'assertSeeLink', 'assertSeeNothingIn', 'assertSelected', 'assertSourceHas', 'assertSourceInHas',
        'assertSourceInMissing', 'assertSourceMissing', 'assertTitle', 'assertTitleContains', 'assertUrlIs', 'assertValue', 'assertValueIsNot',
        'assertVisible', 'attribute', 'content', 'text', 'url', 'value', 'waitForText',
    ];

    /** @param  string  $initialUrl  the URL of `visit()`, which the messages of assertions name */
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
        $server = ServerManager::instance()->http();
        $call = in_array($name, self::HISTORY, true)
            ? fn (): Webpage => $this->step($name, $webpage, $server)
            : static fn (): mixed => $webpage->{$name}(...$arguments);

        // `navigate()` in the callback of `withinFrame()` loads a document of the frame only; the
        // document of the tab stays, with its error.
        if (in_array($name, self::NEW_DOCUMENT, true) && ($name === 'refresh' || $this->page->frame() === $this->page->frames()->main())) {
            $server->flush();
        }

        $count = Assert::getCount();
        $run = fn (): mixed => in_array($name, PestPluginBrowser::NON_AWAITABLE, true) || Playwright::timeout() <= 1_000
            ? $call()
            : Repeat::untilTimeout($call, in_array($name, self::READ_ONLY, true));
        $tracing = $this->page->context()->tracing();

        try {
            if ($tracing->path() === null) {
                $result = $run();
            } else {
                // As 5.3.0: the trace groups the calls of the step under its title and the line of the test.
                $frame = Tracing::frames()[0] ?? null;
                $result = $tracing->group(Step::title($name, $arguments), $frame['file'] ?? null, $frame['line'] ?? null, $run);
            }
        } catch (ExpectationFailedException $exception) {
            // As in pest-plugin-browser: under `withoutExceptionHandling()` the app's own error wins.
            $server->throwLastThrowableIfNeeded();
            Failure::count($count);

            throw Failure::onPage($this->page, $exception);
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            $server->throwLastThrowableIfNeeded();
            Failure::count($count);

            throw Failure::onPage($this->page, Failure::from($exception));
        }

        $server->throwLastThrowableIfNeeded();

        return $result === $webpage ? $this : $result;
    }

    public function page(): Page
    {
        return $this->page;
    }

    /**
     * Calls `back()` or `forward()` of the `Webpage`. A step that brought a new document, or was
     * sent and ran out of time, drops the error that the document before left, unless the new
     * document left one of its own: an old error must not hide the timeout.
     */
    private function step(string $name, Webpage $webpage, HttpServer $server): Webpage
    {
        $before = $server->lastThrowable();
        $documents = $this->page->documents();
        $steps = $this->page->steps();

        try {
            $webpage->{$name}();
        } catch (TimeoutException $timeoutException) {
            if ($this->page->steps() !== $steps && $server->lastThrowable() === $before) {
                $server->flush();
            }

            throw $timeoutException;
        }

        if ($this->page->documents() !== $documents && $server->lastThrowable() === $before) {
            $server->flush();
        }

        return $webpage;
    }
}
