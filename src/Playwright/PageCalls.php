<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\ScreenshotMismatchException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\ImageComparator;
use UnexpectedValueException;

/**
 * The methods of `Page`.
 *
 * @internal
 */
final readonly class PageCalls extends Calls
{
    protected const array SLOW = [
        'goBack', 'goForward', 'keyboardDown', 'keyboardInsertText', 'keyboardPress', 'keyboardType', 'keyboardUp', 'mouseClick', 'mouseDown', 'mouseMove',
        'mouseUp', 'mouseWheel', 'reload', 'touchscreenTap',
    ];

    /** The milliseconds for the last events of the frames of other sites. */
    private const int FRAME_TIMEOUT = 1_000;

    /** The methods `webStorage…` of Playwright on the storage of the kind. */
    private const string WEB_STORAGE = <<<'JS'
        (kind, method, name, value) => {
            const storage = globalThis[`${kind}Storage`];

            switch (method) {
                case 'webStorageItems':
                    return Array.from(storage, (_, index) => storage.key(index)).map((key) => ({ name: key, value: storage.getItem(key) }));
                case 'webStorageGetItem':
                    return storage.getItem(name);
                case 'webStorageSetItem':
                    storage.setItem(name, value);

                    return null;
                case 'webStorageRemoveItem':
                    storage.removeItem(name);

                    return null;
                default:
                    storage.clear();

                    return null;
            }
        }
        JS;

    public function result(): ?array
    {
        return match ($this->method) {
            'addInitScript' => $this->addInitScript(),
            'bringToFront' => $this->done(fn (): array => $this->page->send('Page.bringToFront')),
            // As Playwright, `cancelPickLocator` and `pickLocator` are not actions of the trace.
            'cancelPickLocator' => $this->cancelPick(),
            'clearConsoleMessages' => $this->done(fn () => $this->log()->clearMessages()),
            'clearPageErrors' => $this->done(fn () => $this->log()->clearErrors()),
            'close' => $this->close(),
            'consoleMessages' => $this->consoleMessages(),
            'emulateMedia' => $this->emulateMedia(),
            'expectScreenshot' => $this->expectScreenshot(),
            'goBack' => $this->navigate($this->page->back(...)),
            'goForward' => $this->navigate($this->page->forward(...)),
            'hideHighlight' => $this->done($this->page->hideHighlights(...)),
            'keyboardDown' => $this->press($this->page->keyboard()->down(...)),
            'keyboardInsertText' => $this->insertText(),
            'keyboardPress' => $this->press($this->page->keyboard()->press(...), true),
            'keyboardType' => $this->typeText(),
            'keyboardUp' => $this->press($this->page->keyboard()->up(...)),
            'mouseClick' => $this->click(),
            'mouseDown' => $this->button($this->page->mouse()->down(...)),
            'mouseMove' => $this->move(),
            'mouseUp' => $this->button($this->page->mouse()->up(...)),
            'mouseWheel' => $this->wheel(),
            'pageErrors' => $this->pageErrors(),
            'pdf' => $this->pdf(),
            'pickLocator' => $this->pick(),
            'reload' => $this->navigate($this->page->reload(...)),
            'requestGC' => $this->done(fn (): array => $this->page->send('HeapProfiler.collectGarbage')),
            // The handlers of `beforeunload` can keep the page open, so the call does not wait.
            'runBeforeUnload' => $this->done(fn () => $this->page->notify('Page.close', [])),
            'screenshot' => $this->screenshot(),
            'setDockTile' => $this->setDockTile(),
            'setExtraHTTPHeaders' => $this->setHeaders(),
            'setViewportSize' => $this->setViewportSize(),
            'startCSSCoverage' => $this->startCssCoverage(),
            'startJSCoverage' => $this->startJsCoverage(),
            'stopCSSCoverage' => ['entries' => $this->run($this->page->cssCoverage()->stop(...))],
            'stopJSCoverage' => ['entries' => $this->run($this->page->jsCoverage()->stop(...))],
            'touchscreenTap' => $this->tap(),
            'webStorageClear' => $this->done($this->webStorage()),
            'webStorageGetItem' => $this->value($this->webStorage('name')),
            'webStorageItems' => ['items' => $this->run($this->webStorage())],
            'webStorageRemoveItem' => $this->done($this->webStorage('name')),
            'webStorageSetItem' => $this->done($this->webStorage('name', 'value')),
            default => null,
        };
    }

    protected function type(): string
    {
        return 'Page';
    }

    /** @return array<string, mixed> */
    private function cancelPick(): array
    {
        $this->page->context()->recorder()->cancel();

        return [];
    }

    /**
     * It waits for the user, so only the timeout of this call ends it, not the one of each call.
     *
     * @return array<string, mixed>
     */
    private function pick(): array
    {
        return ['selector' => $this->page->context()->recorder()->pick($this->page, Validator::timeout($this->params) === null ? Defaults::NO_TIMEOUT : Defaults::callTimeout())];
    }

    private function float(string $key): float
    {
        return Validator::required($this->params, $key, '', 'float', Validator::float(...));
    }

    /** @return array<string, mixed> */
    private function addInitScript(): array
    {
        $source = $this->required('source');

        return ['disposable' => ['guid' => $this->run(fn (): string => $this->page->addInitScript($source)->guid())]];
    }

    /** @return array<string, mixed> */
    private function close(): array
    {
        $this->string('reason');

        return $this->done($this->page->close(...));
    }

    /**
     * The navigation without its `Response`.
     *
     * @param  Closure(string): Page  $call
     * @return array<string, mixed>
     */
    private function navigate(Closure $call): array
    {
        $waitUntil = $this->waitUntil();

        return $this->done(static fn (): Page => $call($waitUntil));
    }

    /**
     * @param  Closure(string, float): void|Closure(string): void  $call
     * @param  bool  $delays  whether the method has the parameter `delay`
     * @return array<string, mixed>
     */
    private function press(Closure $call, bool $delays = false): array
    {
        $key = $this->required('key');
        $delay = $delays ? [Validator::optional($this->params, 'delay', '', Validator::float(...)) ?? 0.0] : [];

        return $this->done(static fn () => $call($key, ...$delay));
    }

    /** @return array<string, mixed> */
    private function insertText(): array
    {
        $text = $this->required('text');

        return $this->done(fn () => $this->page->keyboard()->insertText($text));
    }

    /** @return array<string, mixed> */
    private function typeText(): array
    {
        $text = $this->required('text');
        $delay = Validator::optional($this->params, 'delay', '', Validator::float(...)) ?? 0.0;

        return $this->done(function () use ($text, $delay): void {
            $timeout = Defaults::callTimeout();

            if (! $this->page->keyboard()->type($text, $delay, hrtime(true) + $timeout * 1_000_000)) {
                throw TimeoutException::waiting('The end of the typing', $this->page->url(), $timeout);
            }
        });
    }

    /**
     * The parameters `button` and `clickCount`.
     *
     * @return array{string, int}
     */
    private function buttonAndCount(): array
    {
        return [
            Validator::optional($this->params, 'button', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['left', 'right', 'middle'])) ?? 'left',
            Validator::optional($this->params, 'clickCount', '', Validator::integer(...)) ?? 1,
        ];
    }

    /**
     * @param  Closure(string, int): void  $call
     * @return array<string, mixed>
     */
    private function button(Closure $call): array
    {
        $button = $this->buttonAndCount();

        return $this->done(static fn () => $call(...$button));
    }

    /** @return array<string, mixed> */
    private function click(): array
    {
        [$x, $y] = [$this->float('x'), $this->float('y')];
        $delay = Validator::optional($this->params, 'delay', '', Validator::float(...)) ?? 0.0;
        $button = $this->buttonAndCount();

        return $this->done(fn () => $this->page->mouse()->click($x, $y, ...[...$button, $delay]));
    }

    /** @return array<string, mixed> */
    private function move(): array
    {
        [$x, $y] = [$this->float('x'), $this->float('y')];
        $steps = Validator::optional($this->params, 'steps', '', Validator::integer(...)) ?? 1;

        return $this->done(fn () => $this->page->mouse()->move($x, $y, $steps));
    }

    /** @return array<string, mixed> */
    private function wheel(): array
    {
        [$x, $y] = [$this->float('deltaX'), $this->float('deltaY')];

        return $this->done(fn () => $this->page->mouse()->wheel($x, $y));
    }

    /** @return array<string, mixed> */
    private function tap(): array
    {
        [$x, $y] = [$this->float('x'), $this->float('y')];

        return $this->done(function () use ($x, $y): void {
            if (($this->page->context()->options()['hasTouch'] ?? false) !== true) {
                throw new BrowserException('hasTouch must be enabled on the browser context before using the touchscreen.');
            }

            $this->page->input('Page', 'touchscreenTap', ['x' => $x, 'y' => $y]);
            $this->page->tap($x, $y);
        });
    }

    /** @return array<string, mixed> */
    private function emulateMedia(): array
    {
        $media = ContextOptions::media($this->params);

        return $this->done(fn () => $this->page->emulateMedia($media));
    }

    /** @return array<string, mixed> */
    private function setHeaders(): array
    {
        $headers = Validator::required($this->params, 'headers', '', 'array', static fn (mixed $value, string $path): array => Validator::array($value, $path, ContextOptions::nameValue(...)));

        return $this->done(fn () => $this->page->setExtraHttpHeaders($headers));
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function setDockTile(): array
    {
        $this->page->send('Browser.setDockTile', ['image' => Validator::required($this->params, 'image', '', 'base64-encoded buffer', Validator::binary(...))]);

        return [];
    }

    /** @return array<string, mixed> */
    private function setViewportSize(): array
    {
        $size = Validator::required($this->params, 'viewportSize', '', 'object', Validator::object(...));
        $width = Validator::required($size, 'width', 'viewportSize', 'integer', Validator::integer(...));
        $height = Validator::required($size, 'height', 'viewportSize', 'integer', Validator::integer(...));

        return $this->done(fn (): Page => $this->page->setViewportSize($width, $height));
    }

    /** @return array<string, mixed> */
    private function pdf(): array
    {
        $params = Pdf::params($this->params);

        return ['pdf' => $this->run(fn (): string => Call::string($this->page->send('Page.printToPDF', Pdf::options($params)), 'data'))];
    }

    /** @return array<string, mixed> */
    private function startCssCoverage(): array
    {
        $resets = Validator::optional($this->params, 'resetOnNavigation', '', Validator::boolean(...)) ?? true;

        return $this->done(fn () => $this->page->cssCoverage()->start($resets));
    }

    /** @return array<string, mixed> */
    private function startJsCoverage(): array
    {
        $resets = Validator::optional($this->params, 'resetOnNavigation', '', Validator::boolean(...)) ?? true;
        $anonymous = $this->boolean('reportAnonymousScripts');

        return $this->done(fn () => $this->page->jsCoverage()->start($resets, $anonymous));
    }

    /**
     * The call of the method on the storage of the parameter `kind`, with the parameters of these keys.
     *
     * @return Closure(): mixed
     */
    private function webStorage(string ...$keys): Closure
    {
        $kind = Validator::enum($this->params['kind'] ?? null, 'kind', ['local', 'session']);
        $arguments = array_values(array_map($this->required(...), $keys));

        return fn (): mixed => $this->page->call(self::WEB_STORAGE, [$kind, $this->method, ...$arguments]);
    }

    /** @return array<string, mixed> */
    private function screenshot(): array
    {
        $options = $this->screenshotOptions(true);

        return ['binary' => $this->run(fn (): string => $this->page->capture($options->validated()))];
    }

    /** @return array<string, mixed> */
    private function expectScreenshot(): array
    {
        $expected = Validator::optional($this->params, 'expected', '', Validator::binary(...));
        $isNot = Validator::required($this->params, 'isNot', '', 'boolean', Validator::boolean(...));
        $locator = Validator::optional($this->params, 'locator', '', $this->locatorOf(...));
        $comparator = $this->string('comparator') ?? 'pixelmatch';
        $maxDiffPixels = Validator::optional($this->params, 'maxDiffPixels', '', Validator::integer(...));
        $maxDiffPixelRatio = Validator::optional($this->params, 'maxDiffPixelRatio', '', Validator::float(...));
        $threshold = Validator::optional($this->params, 'threshold', '', Validator::float(...)) ?? 0.2;
        // Again with the options of a picture below: the scheme has them before `type`.
        Validator::optional($this->params, 'fullPage', '', Validator::boolean(...));
        Validator::optional($this->params, 'clip', '', Validator::rect(...));
        $type = Validator::optional($this->params, 'type', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['png', 'webp'])) ?? 'png';

        $options = $this->screenshotOptions(true, ['quality']);
        $capture = function (int $milliseconds, int $deadline) use ($locator, $options): string {
            $picture = $options->validated();

            if (! $locator instanceof Locator) {
                $this->page->context()->events()->handlers($this->page)?->check($deadline);
            }

            $this->page->waitForFrames($milliseconds, $deadline);

            return (string) base64_decode($locator instanceof Locator ? $this->page->elementPicture($locator, $picture) : $this->page->capture($picture), true);
        };
        $tab = $this->page->context()->pictureTab();
        $images = new ImageComparator($threshold, $maxDiffPixels, $maxDiffPixelRatio, $type === 'webp' ? $tab->png(...) : null, $comparator === 'pixelmatch' ? null : $tab->count(...));
        $expectation = new ScreenshotExpectation($capture, $images, $expected === null ? null : (string) base64_decode($expected, true), $isNot);

        return $this->run(function () use ($comparator, $expectation, $tab): array {
            try {
                if (! in_array($comparator, ['pixelmatch', 'ssim-cie94'], true)) {
                    throw new UnexpectedValueException(sprintf('Configuration specifies unknown comparator "%s"', $comparator));
                }

                $actual = $expectation->settle(Defaults::callTimeout(), $this->page->url());
            } catch (BrowserException|GoneException|LimitException|ScreenshotMismatchException|TimeoutException|UnexpectedValueException $exception) {
                throw new BrowserException('Expect failed: '.$exception->getMessage(), previous: $exception);
            } finally {
                $tab->close();
            }

            return $actual === null ? [] : ['actual' => base64_encode($actual)];
        });
    }

    /** The strict locator of a parameter with a `frame` and a `selector`. */
    private function locatorOf(mixed $value, string $path): Locator
    {
        $locator = Validator::object($value, $path);
        $frame = ($this->reference)($locator['frame'] ?? null, $path.'.frame', 'Frame');
        assert($frame instanceof Frame);

        return new Locator($this->page->inFrame($frame), Validator::required($locator, 'selector', $path, 'string', Validator::string(...)));
    }

    /** What the page and each of its frames have logged until now. */
    private function log(): PageLog
    {
        $this->page->readReports();
        // A frame that hangs has no answer, and its messages are not worth the timeout of the call.
        $deadline = hrtime(true) + self::FRAME_TIMEOUT * 1_000_000;
        Call::settleAll(array_map(static fn (Session $session): array => [$session, 'Runtime.evaluate', ['expression' => '0'], null, null], $this->page->frames()->sessions()), $deadline, self::FRAME_TIMEOUT);

        return $this->page->pageLog();
    }

    /** Whether the parameter `filter` asks also for what came before the current document. */
    private function all(): bool
    {
        return Validator::optional($this->params, 'filter', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['all', 'since-navigation'])) === 'all';
    }

    /** @return array<string, mixed> */
    private function pageErrors(): array
    {
        $all = $this->all();

        return ['errors' => $this->run(fn (): array => array_map(static fn (array $error): array => ['error' => $error['error']], $this->log()->errors($all)))];
    }

    /** @return array<string, mixed> */
    private function consoleMessages(): array
    {
        $all = $this->all();
        // As Playwright, so the test gets each later message too.
        $this->page->context()->events()->subscribe($this->page->guid(), 'console');

        return ['messages' => $this->run(function () use ($all): array {
            $messages = $this->log()->messages($all);
            // The text of an element comes after the first answer of its frame, which had the message.
            $this->log();

            return array_map(PageLog::serialize(...), $messages);
        })];
    }
}
