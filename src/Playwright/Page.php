<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use ArrayObject;
use Closure;
use Deprecated;
use HeadlessChromium\Communication\Connection;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use HeadlessChromium\Exception\CommunicationException;
use HeadlessChromium\Exception\OperationTimedOut;
use HeadlessChromium\Exception\TargetDestroyed;
use HeadlessChromium\Page as CdpPage;
use Pest\Support\Container;
use Pest\TestSuite;
use PHPUnit\Framework\ExpectationFailedException;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection as CdpConnection;
use SorgeIt\PestPluginBrowserCdp\Cdp\Json;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\ScreenshotMismatchException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\ImageComparator;
use SorgeIt\PestPluginBrowserCdp\Support\ImageDiffView;
use SorgeIt\PestPluginBrowserCdp\Support\JavaScriptSerializer;
use SorgeIt\PestPluginBrowserCdp\Support\Png;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;
use SorgeIt\PestPluginBrowserCdp\Support\Selector;
use SorgeIt\PestPluginBrowserCdp\Support\Shell;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use UnexpectedValueException;

/**
 * One tab, driven over CDP the way Playwright drives a page: the calls and the waits go to its main
 * frame, or to the frame of `inFrame()`; the keyboard, the mouse, the screenshot, the viewport, the
 * history and the reports belong to the tab, as to the `Page` of Playwright.
 *
 * Public API are the methods that `Page` of pest-plugin-browser 5.3.0 has.
 */
final class Page
{
    /**
     * As `documentContent()` of Playwright: the doctype and the document element, with each open
     * shadow root in it as a declarative one if asked.
     */
    private const string CONTENT = <<<'JS'
        (includeShadow) => {
            const doctype = document.doctype ? new XMLSerializer().serializeToString(document.doctype) : '';
            const root = document.documentElement;

            if (!root || !includeShadow) {
                return doctype + (root ? root.outerHTML : '');
            }

            const roots = (node) => [...node.querySelectorAll('*')].filter((element) => element.shadowRoot).flatMap((element) => [element.shadowRoot, ...roots(element.shadowRoot)]);
            const empty = root.cloneNode(false).outerHTML;
            const end = empty.lastIndexOf('</');

            return doctype + empty.slice(0, end) + root.getHTML({ shadowRoots: roots(document) }) + empty.slice(end);
        }
        JS;

    /**
     * The source of each image that pest-plugin-browser counts as broken: complete, but without a
     * width.
     */
    private const string BROKEN_IMAGES = <<<'JS'
        Array.from(document.images)
            .filter(img => img.complete && img.naturalWidth === 0)
            .map(img => img.src)
        JS;

    /**
     * As `waitForFunctionExpression()` of Playwright with the polling `raf`: true once the document
     * is complete, checked at once and then at each frame. After the milliseconds left, it gives
     * false and stops, as Playwright stops its poll at the timeout.
     */
    private const string READY = <<<'JS'
        new Promise((resolve) => {
            const end = Date.now() + %d;
            const next = () => document.readyState === 'complete' ? resolve(true) : Date.now() >= end ? resolve(false) : requestAnimationFrame(next);
            next();
        })
        JS;

    /** As `addStyleContent()` of Playwright: the style in the head, once it has loaded. */
    private const string ADD_STYLE = <<<'JS'
        async (content) => {
            const style = document.createElement('style');
            style.type = 'text/css';
            style.appendChild(document.createTextNode(content));
            const loaded = new Promise((resolve, reject) => {
                style.onload = resolve;
                style.onerror = reject;
            });
            document.head.appendChild(style);
            await loaded;
        }
        JS;

    /** Two frames of the page, as the wait of `rafrafTimeout()` of Playwright. */
    private const string RAFRAF = 'new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)))';

    /**
     * axe-core takes the answers of its own origin only, so it would skip each frame of another
     * origin, as it does in pest-plugin-browser.
     */
    private const string ALL_ORIGINS = 'axe.configure({ allowedOrigins: ["<unsafe_all_origins>"] })';

    /** The options of a picture that 5.3.0 sends with `screenshot` and `expectScreenshot`. */
    private const array SCREENSHOT = ['type' => 'png', 'caret' => 'hide', 'animations' => 'disabled', 'scale' => 'css'];

    private const array FILE_CHOOSER = ['Page.setInterceptFileChooserDialog', ['enabled' => true]];

    /** The source of axe-core, read once for the process. */
    private static ?string $axe = null;

    /** The actions that run now, one inside another; only the outermost one waits for slowMo. */
    private static int $acting = 0;

    private bool $strictLocators = true;

    /**
     * The size of the viewport in CSS pixels, as `emulateViewport()` set it last; null for the size
     * of the window, as with `noDefaultViewport`.
     *
     * @var array{int, int}|null
     */
    private ?array $viewport = null;

    /** The frame that the calls of a frame of Playwright go to. */
    private Frame $frame;

    /** The tab of a page of `inFrame()`; null for the tab itself. */
    private ?self $tab = null;

    private readonly FrameManager $frames;

    private readonly Screenshotter $screenshotter;

    private readonly Keyboard $keyboard;

    private readonly Mouse $mouse;

    /**
     * The connection of the browser, which outlives the page: slowMo waits on it after an action
     * that closed its own page.
     */
    private readonly Connection $connection;

    /** Kept, as a trace still names the page after its end. */
    private readonly string $guid;

    /** The id of the frame, private as in 5.3.0, where a test reads it for `Client::execute()`. */
    private string $frameGuid {
        get => 'frame@'.$this->frame->id();
    }

    private readonly PageLog $pageLog;

    /**
     * The headers of `setExtraHttpHeaders()`, which go before those of the context.
     *
     * @var list<array{name: string, value: string}>
     */
    private array $headers = [];

    /**
     * The scripts of `addInitScript()` by their guid.
     *
     * @var array<string, PageScript>
     */
    private array $initScripts = [];

    private ?JsCoverage $jsCoverage = null;

    private ?CssCoverage $cssCoverage = null;

    /**
     * The handles of the tab, by the guid that a caller has read.
     *
     * @var ArrayObject<string, Handle>
     */
    private readonly ArrayObject $handles;

    /**
     * The media that `emulateMedia()` set, which go before the options of the context.
     *
     * @var array<string, string>
     */
    private array $media = [];

    /** Whether each file chooser goes to the test in place of the browser. */
    private bool $interceptsFileChooser = false;

    /**
     * The reports of each frame of the tab, by the id of the frame, as 5.3.0 keeps them by frame.
     *
     * @var array<string, list<array{message: string}>>
     */
    private array $javaScriptErrors = [];

    /** @var array<string, list<array{message: string}>> */
    private array $consoleLogs = [];

    /**
     * Needs `Inspector.enable` and the binding of `InitScript` on the page, which
     * `Context::newPage()` sends, and `Runtime.enable`, which chrome-php sends.
     *
     * @param  string|null  $host  the host of `withHost()`
     */
    public function __construct(
        private readonly CdpPage $page,
        private readonly Context $context,
        private readonly ?string $host = null,
    ) {
        $this->connection = $this->page->getSession()->getConnection();
        $this->guid = 'page@'.$this->page->getSession()->getTargetId();
        $this->frames = new FrameManager(
            $this->page,
            fn (Session $session): array => [...$this->context->frameSetup($session, $this), ...($this->interceptsFileChooser ? [self::FILE_CHOOSER] : []), ...array_map(static fn (PageScript $script): array => $script->setup($session), array_values($this->initScripts))],
            fn (Session $session): array => $this->context->workerSetup($session, $this),
        );
        $this->frame = $this->frames->main();
        $this->keyboard = new Keyboard($this);
        $this->mouse = new Mouse($this);
        // As Playwright: the crash is an event of the page, and ends each call of its frame.
        $this->page->getSession()->on('method:Inspector.targetCrashed', function (): void {
            $this->frame->markCrashed();
        });
        $this->pageLog = new PageLog($this->frames, function (string $id, array $remote): ?Handle {
            $frame = $this->frames->frame($id);

            $handle = $frame instanceof Frame ? $this->inFrame($frame)->handle($remote) : null;

            if ($handle instanceof Element) {
                $handle->askPreview();
            }

            return $handle;
        }, fn (string $session): ?WorkerThread => $this->context->events()->worker($this, $session));
        /** @var ArrayObject<string, Handle> $handles */
        $handles = new ArrayObject;
        $this->handles = $handles;
        $this->frames->on('Runtime.bindingCalled', function (array $params): void {
            match ($params['name'] ?? null) {
                Credentials::BINDING_NAME => $this->answerCredentials($params),
                WebSocketRoutes::BINDING_NAME => $this->context->webSocketRoutes()->answer($this, $params),
                Bindings::BINDING_NAME => $this->context->functions()->answer($this, $params),
                Recorder::BINDING_NAME => $this->context->recorder()->answer($this, $params),
                default => $this->report($params),
            };
        });
        $this->page->getSession()->on('method:Input.dragIntercepted', function (array $params): void {
            $data = $params['data'] ?? null;
            $this->mouse->intercepted(is_array($data) ? $data : []);
        });

        $scale = $this->context->options()['deviceScaleFactor'] ?? 1;
        $this->screenshotter = new Screenshotter($this->frames, (is_int($scale) || is_float($scale) ? (float) $scale : 0.0) ?: 1.0, ($this->context->options()['hasTouch'] ?? false) === true);
    }

    /**
     * This tab with the calls of a frame of Playwright in the frame, as `withinFrame()` gives it:
     * the locators, the scripts, the content, the URL, the navigation and its waits.
     */
    public function inFrame(Frame $frame): self
    {
        $page = clone $this->tab();
        $page->frame = $frame;
        $page->tab = $this->tab();

        return $page;
    }

    /** The frame that the calls of a frame of Playwright go to. */
    public function frame(): Frame
    {
        return $this->frame;
    }

    /** Whether the page is still open and has not crashed, so a call can reach it. */
    public function isOpen(): bool
    {
        return $this->frame->broken() === null;
    }

    /**
     * Closes the tab without its `beforeunload`, as `page.close()` of Playwright. The context and its
     * other pages stay. A page that is closed already stays so.
     */
    public function close(): void
    {
        if ($this->isClosed()) {
            return;
        }

        $this->trace('Page', 'close', [], function (): void {
            $this->context->videos()->settle($this);

            try {
                $this->page->close();
            } catch (OperationTimedOut $operationTimedOut) {
                throw TimeoutException::waiting('The end of the page', $this->tab()->frame->url(), Defaults::callTimeout(), $operationTimedOut);
            }

            $this->context->videos()->finishAll($this);
        });
    }

    /** Whether the page is closed: by `close()`, by itself, or with its context or its browser. */
    public function isClosed(): bool
    {
        // Reads the events that have arrived, such as the end of a page that closed itself.
        $this->connection->readData();

        try {
            $this->page->assertNotClosed();
        } catch (TargetDestroyed) {
            return true;
        }

        return ! $this->connection->isConnected();
    }

    /** The frames of the tab. */
    public function frames(): FrameManager
    {
        return $this->frames;
    }

    /**
     * Runs the callback with locators that take the first of several matches, as Playwright.
     *
     * @template T
     *
     * @param  callable(self): T  $callback
     * @return T
     */
    public function unstrict(callable $callback): mixed
    {
        try {
            $this->strictLocators = false;

            return $callback($this);
        } finally {
            $this->strictLocators = true;
        }
    }

    /** @param  string  $selector  a selector of Playwright, with its engines and `>>` */
    public function locator(string $selector): Locator
    {
        return new Locator($this, $selector, $this->strictLocators);
    }

    public function getByText(string $text, bool $exact = false): Locator
    {
        return $this->locator(Selector::getByTextSelector($text, $exact));
    }

    /** @param  array<string, string|bool>  $params */
    public function getByRole(string $role, array $params = []): Locator
    {
        return $this->locator(Selector::getByRoleSelector($role, $params));
    }

    public function getByTestId(string $testId): Locator
    {
        return $this->locator(Selector::getByTestIdSelector('data-testid', $testId));
    }

    public function getByAltText(string $text, bool $exact = false): Locator
    {
        return $this->locator(Selector::getByAltTextSelector($text, $exact));
    }

    public function getByLabel(string $text, bool $exact = false): Locator
    {
        return $this->locator(Selector::getByLabelSelector($text, $exact));
    }

    public function getByPlaceholder(string $text, bool $exact = false): Locator
    {
        return $this->locator(Selector::getByPlaceholderSelector($text, $exact));
    }

    public function getByTitle(string $text, bool $exact = false): Locator
    {
        return $this->locator(Selector::getByTitleSelector($text, $exact));
    }

    /** The element of the selector at once, without a wait; null without a match. */
    #[Deprecated(message: 'Use locator($selector)->elementHandle() instead for Element compatibility, or use locator($selector) for Locator-first approach')]
    public function querySelector(string $selector): ?Element
    {
        return $this->locator($selector)->elementHandle();
    }

    /**
     * Each element of the selector at once, in the order of the document.
     *
     * @return array<Element>
     */
    public function querySelectorAll(string $selector): array
    {
        return $this->locator($selector)->elementHandles();
    }

    /**
     * The errors that reached `window` of the frame since it opened, in each of its documents, as
     * pest-plugin-browser records them: those of the main frame for the tab.
     *
     * @return list<array{message: string}>
     */
    public function javaScriptErrors(): array
    {
        $this->readReports();

        return $this->tab()->javaScriptErrors[$this->frame->id()] ?? [];
    }

    /**
     * The `console.log()` calls of the frame since it opened, in each of its documents, as
     * pest-plugin-browser records them: those of the main frame for the tab.
     *
     * @return list<array{message: string}>
     */
    public function consoleLogs(): array
    {
        $this->readReports();

        return $this->tab()->consoleLogs[$this->frame->id()] ?? [];
    }

    /**
     * Takes a PNG of the viewport or of the whole page, one pixel for each CSS pixel, and saves it
     * through `Screenshot::save()`.
     *
     * @return string the name of the file
     */
    public function screenshot(bool $fullPage = true, ?string $filename = null): string
    {
        $picture = $this->picture($fullPage);

        // As the screenshot of a failure in pest-plugin-browser: the name comes after the capture.
        return Screenshot::save($picture, $filename ?? Screenshot::name());
    }

    /**
     * A PNG of the viewport or of the whole page with the options of pest-plugin-browser: no
     * caret, no animations, one pixel for each CSS pixel.
     *
     * @return string the PNG in base64
     */
    public function picture(bool $fullPage): string
    {
        return $this->trace('Page', 'screenshot', [...self::SCREENSHOT, 'fullPage' => $fullPage], fn (): string => $this->capture(new ScreenshotOptions(disableAnimations: true, css: true, fullPage: $fullPage)));
    }

    /**
     * A picture of the page with the options.
     *
     * @return string in base64
     */
    public function capture(ScreenshotOptions $options): string
    {
        return $this->screenshotter->page($options, $this->viewport(), $this->masks($options));
    }

    /** Removes each highlight and each mask of the page, as `hideHighlights()` of Playwright. */
    public function hideHighlights(): void
    {
        $this->screenshotter->hideHighlights();
    }

    /**
     * Takes a PNG of the element of the selector, as `screenshot()` of a locator of Playwright with
     * its defaults: once the element is visible and stable, scrolled into view, without a caret,
     * in device pixels. Saves it through `Screenshot::save()`.
     *
     * @return string the name of the file
     */
    public function screenshotElement(string $selector, ?string $filename = null): string
    {
        $locator = $this->locator($selector);

        $picture = $this->trace('ElementHandle', 'screenshot', [], function () use ($locator, $selector): string {
            // As 5.3.0, whose `querySelector()` finds no element: no wait.
            if ($locator->count() === 0) {
                throw new RuntimeException(sprintf('Element not found: no element matches the selector `%s` on %s.', $selector, $this->url()));
            }

            return $this->elementPicture($locator);
        });

        return Screenshot::save($picture, $filename ?? Screenshot::name());
    }

    /**
     * The picture of the element with the options of `screenshot()` of a handle of Playwright. Each
     * mask names a frame of the page, whose elements of the selector are covered.
     *
     * @return string in base64
     */
    public function elementPicture(Locator $locator, ScreenshotOptions $options = new ScreenshotOptions): string
    {
        return $this->screenshotter->element($locator->box(...), $this->viewport(), $locator->frame(...), $options, $this->masks($options));
    }

    /**
     * Adds a `style` element with the CSS to the head of the frame and waits for its `load`, as
     * `addStyleTag()` of Playwright with `content`, in the isolated world.
     */
    public function addStyleTag(string $content): self
    {
        $this->trace('Frame', 'addStyleTag', ['content' => $content], fn (): mixed => $this->frame->call(self::ADD_STYLE, [$content]));

        return $this;
    }

    /**
     * Asserts that the picture matches the snapshot of Pest; the first picture becomes it. A picture
     * with other bytes goes on to `matchScreenshot()`.
     *
     * @param  bool  $openDiff  opens the diff view of a failure
     *
     * @throws ExpectationFailedException with the message of Playwright
     */
    public function expectScreenshot(bool $fullPage, bool $openDiff): void
    {
        $picture = $this->picture($fullPage);

        // Pest fails a missing snapshot under CI with `Assert::fail()`, which this lets through.
        try {
            expect($picture)->toMatchSnapshot();
        } catch (ExpectationFailedException) {
            [$path, $snapshot] = TestSuite::getInstance()->snapshots->get();
            $this->matchScreenshot($fullPage, (string) base64_decode($snapshot, true), pathinfo($path, PATHINFO_FILENAME), $openDiff);
        }
    }

    /**
     * As `expectScreenshot()` of Playwright 1.65.1: pictures after 0, 100, 250, 500 ms, then each
     * 1000 ms. The first goes against the snapshot, each later one against the one before; once
     * two are equal, the last goes against the snapshot again.
     *
     * @param  string  $expected  the PNG of the snapshot
     * @param  string  $name  of the snapshot, for its diff view
     *
     * @throws ExpectationFailedException with the message of Playwright
     */
    public function matchScreenshot(bool $fullPage, string $expected, string $name, bool $openDiff = false, int $timeout = 30_000): void
    {
        $this->trace('Page', 'expectScreenshot', [...self::SCREENSHOT, 'fullPage' => $fullPage, 'timeout' => $timeout], function () use ($fullPage, $expected, $name, $openDiff, $timeout): void {
            $this->compareScreenshot($fullPage, $expected, $name, $openDiff, $timeout);
        });
    }

    /** Waits the seconds while the test server answers the page. */
    public function wait(float $seconds): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        $timeout = (int) ($seconds * 1_000) + 1;

        try {
            $this->frame->waitUntil('The wait', static fn (): bool => false, $deadline, $timeout);
        } catch (TimeoutException) {
            // The time has passed.
        }
    }

    /**
     * Waits until `$done` holds, within the call timeout.
     *
     * @param  Closure(): bool  $done
     * @param  int|null  $deadline  of `hrtime(true)`, for a wait that is the first step of an action with one timeout
     */
    public function waitFor(string $what, Closure $done, ?int $deadline = null): void
    {
        $timeout = Defaults::callTimeout();

        $this->frame->waitUntil($what, $done, $deadline ?? hrtime(true) + $timeout * 1_000_000, $timeout);
    }

    /**
     * Calls the function in an isolated world of the page, as Playwright runs its own code; see
     * `Frame::call()`. Gives the awaited value as JSON carries it.
     *
     * @param  list<mixed>  $arguments
     */
    public function call(string $function, array $arguments = []): mixed
    {
        return $this->frame->call($function, $arguments);
    }

    /**
     * The keyboard of the page, as `page.keyboard` of Playwright: its keys go to the element that
     * has the focus.
     */
    public function keyboard(): Keyboard
    {
        return $this->keyboard;
    }

    /** Holds the key down until `keyUp()`: a modifier counts for each key and each click after it. */
    public function keyDown(string $key): void
    {
        $this->keyboard->down($key);
    }

    public function keyUp(string $key): void
    {
        $this->keyboard->up($key);
    }

    /** The mouse of the page, as `page.mouse` of Playwright: a point in CSS pixels of the viewport. */
    public function mouse(): Mouse
    {
        return $this->mouse;
    }

    /** A touch at the point with the modifiers that are down, as `touchscreen.tap()` of Playwright. */
    public function tap(float $x, float $y): void
    {
        $modifiers = $this->keyboard->mask();
        $this->sendAll([
            ['Input.dispatchTouchEvent', ['type' => 'touchStart', 'touchPoints' => [['x' => $x, 'y' => $y]], 'modifiers' => $modifiers]],
            ['Input.dispatchTouchEvent', ['type' => 'touchEnd', 'touchPoints' => [], 'modifiers' => $modifiers]],
        ]);
    }

    /** The coverage of the scripts, as `page.coverage` of Playwright. */
    public function jsCoverage(): JsCoverage
    {
        $tab = $this->tab();

        return $tab->jsCoverage ??= new JsCoverage($tab);
    }

    /** The coverage of the styles, as `page.coverage` of Playwright. */
    public function cssCoverage(): CssCoverage
    {
        $tab = $this->tab();

        return $tab->cssCoverage ??= new CssCoverage($tab);
    }

    /**
     * Waits for a block of text on STDIN, such as a key and Enter on a terminal, as `waitForKey()` of
     * pest-plugin-browser. Meanwhile the app server answers the page. STDIN at its end goes on at
     * once; it stays open for the rest of the run.
     */
    public function waitForKey(): void
    {
        $output = Container::getInstance()->get(OutputInterface::class);
        assert($output instanceof OutputInterface);
        $output->writeln('  <info>Press any key to continue...</info>');

        $this->frame->waitUntil('The wait for a key', static function (): bool {
            $read = [STDIN];
            $write = null;
            $except = null;

            if (Quietly::run(static fn (): int|false => stream_select($read, $write, $except, 0)) !== 1) {
                return false;
            }

            fread(STDIN, 8_192);

            return true;
        }, PHP_INT_MAX, Defaults::NO_TIMEOUT);
    }

    /**
     * Runs the action, then waits the milliseconds of `Playwright::slowMo()` while the app answers
     * the page, also after a failure, as `_doSlowMo()` of Playwright after each call with `slowMo`
     * in `protocolMetainfo.ts`. An action inside another one does not wait. The trace has it as
     * the method of the protocol, as `trace()`.
     *
     * @template T
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): T  $action
     * @return T
     */
    public function action(string $class, string $method, array $params, Closure $action): mixed
    {
        self::$acting++;

        try {
            return $this->trace($class, $method, $params, $action);
        } finally {
            self::$acting--;
            $this->slowDown();
        }
    }

    /**
     * Opens the URL and waits for `load` of the document the page ends on, also after a redirect
     * by script. One timeout covers the navigation and the wait. A relative URL starts at the option
     * `baseURL` of the context.
     *
     * @param  array<string, mixed>  $options  `waitUntil`, `timeout` and `referer` of Playwright
     */
    public function goto(string $url, array $options = []): self
    {
        $params = ['url' => $url, 'waitUntil' => 'load', ...array_intersect_key($options, ['waitUntil' => true, 'referer' => true])];
        $this->action('Frame', 'goto', $params, fn () => $this->frame->goto(UrlGlob::absolute($url, $this->baseUrl() ?? ''), $this->withReferer($options)));

        return $this;
    }

    /** @param  string  $waitUntil  a load state of Playwright */
    public function reload(string $waitUntil = 'load'): self
    {
        $this->action('Page', 'reload', ['waitUntil' => $waitUntil], fn () => $this->tab()->frame->reload($waitUntil));

        return $this;
    }

    /**
     * Goes back in the history and waits as `goBack()` of Playwright; at the start of the history
     * it stays.
     *
     * @param  string  $waitUntil  a load state of Playwright
     */
    public function back(string $waitUntil = 'load'): self
    {
        $this->action('Page', 'goBack', [], fn () => $this->tab()->frame->back($waitUntil));

        return $this;
    }

    /**
     * Goes forward in the history and waits as `goForward()` of Playwright; at the end of the
     * history it stays.
     *
     * @param  string  $waitUntil  a load state of Playwright
     */
    public function forward(string $waitUntil = 'load'): self
    {
        $this->action('Page', 'goForward', [], fn () => $this->tab()->frame->forward($waitUntil));

        return $this;
    }

    /**
     * The number of new documents that a navigation of the page has waited for, so a caller can
     * tell whether its call, such as `back()`, brought one.
     */
    public function documents(): int
    {
        return $this->tab()->frame->documents();
    }

    /**
     * The number of steps in the history that the tab has sent, so a caller can tell whether its
     * call, such as `back()`, may have moved the page.
     */
    public function steps(): int
    {
        return $this->tab()->frame->steps();
    }

    /** Returns at once when the page has reached the state, as in Playwright. */
    public function waitForLoadState(string $state = 'load'): self
    {
        $this->frame->waitForLoadState($state);

        return $this;
    }

    /**
     * Waits until the frame is at the URL, a glob of Playwright such as `/orders/*`, and has loaded.
     * A relative URL starts at the option `baseURL` of the context, else at the current URL.
     */
    public function waitForURL(string $url): self
    {
        $this->frame->waitForURL($url, $this->baseUrl(), $this->context->watchNetwork());

        return $this;
    }

    /** @param  bool  $includeShadow  whether the HTML has the open shadow roots too */
    public function content(bool $includeShadow = false): string
    {
        $content = $this->trace('Frame', 'content', [], fn (): mixed => $this->frame->call(self::CONTENT, [$includeShadow]));

        return is_string($content) ? $content : '';
    }

    /**
     * Replaces the document of the frame by the HTML and waits for its load state.
     *
     * @param  string  $waitUntil  a load state of Playwright, or `commit`, which waits for nothing
     */
    public function setContent(string $html, string $waitUntil = 'load'): self
    {
        $this->trace('Frame', 'setContent', ['html' => $html], fn () => $this->frame->setContent($html, $waitUntil));

        return $this;
    }

    /** The text of the `body`, once the document has one. */
    public function textContent(): ?string
    {
        return $this->locator('body')->textContent();
    }

    /**
     * The source of each broken image of the document, as pest-plugin-browser reads it, in the
     * isolated world, as the locators read the page.
     *
     * @return list<string>
     */
    public function brokenImages(): array
    {
        $sources = $this->trace('Frame', 'evaluateExpression', ['expression' => self::BROKEN_IMAGES], fn (): mixed => $this->frame->evaluateRaw(self::BROKEN_IMAGES, isolated: true));

        return is_array($sources) ? array_values(array_filter($sources, is_string(...))) : [];
    }

    /**
     * Waits until the document is complete, in the isolated world: a `requestAnimationFrame` of the
     * page, such as one of fake timers, does not hold the wait. A navigation starts the check again
     * in the new document, as in Playwright.
     */
    public function waitForReadyState(): void
    {
        $this->poll('The ready state `complete`', fn (int $left): mixed => $this->frame->evaluateRaw(sprintf(self::READY, $left), isolated: true));
    }

    /**
     * Waits until the expression, or the function with the argument, gives a value that is true in
     * JavaScript, as `waitForFunction()` of Playwright. An error of it ends the wait at once.
     */
    public function waitForFunction(string $content, mixed $arg = null): self
    {
        $this->trace('Frame', 'waitForFunction', ['expression' => $content], fn (): Handle => new Evaluation($content, $arg)->wait($this));

        return $this;
    }

    /**
     * The element of the selector, once it is in the state of the option `state`, `visible` by
     * default; null for a state that holds without an element.
     *
     * @param  array<string, mixed>|null  $options  `state`, `strict` and `timeout` of Playwright
     */
    public function waitForSelector(string $selector, ?array $options = null): ?Element
    {
        $locator = $this->locator($selector);
        $locator->waitFor($options);

        return $locator->elementHandle();
    }

    /**
     * Loads axe-core into the frame and each frame inside it, where the page runs, as
     * pest-plugin-browser does: a frame that has `window.axe` keeps it. Each axe it loads takes the
     * answers of a frame of another origin too. Each frame waits for its document; as axe-core, it
     * skips a frame inside that the page removes meanwhile.
     */
    public function injectAxe(): void
    {
        foreach ($this->frames->inside($this->frame) as $frame) {
            try {
                $this->loadAxe($frame);
            } catch (BrowserException|GoneException $exception) {
                $frame === $this->frame || $this->frames->frame($frame->id()) instanceof Frame ? throw $exception : null;
            }
        }
    }

    /**
     * The violations of `axe.run()` in the frame, where the page runs, as pest-plugin-browser
     * asks for them: the run has the timeout, but at least 5000 ms.
     */
    public function axe(): mixed
    {
        $timeout = max(5_000, Playwright::timeout());

        try {
            return Playwright::usingTimeout($timeout, fn (): mixed => $this->evaluate('async () => ((await window.axe.run()).violations)'));
        } catch (TimeoutException $timeoutException) {
            throw TimeoutException::waiting('The run of `window.axe`', $this->frame->url(), $timeout, $timeoutException);
        }
    }

    /** As `title()` of Playwright: `document.title`, read in the isolated world. */
    public function title(): string
    {
        $title = $this->trace('Frame', 'title', [], fn (): mixed => $this->frame->evaluateRaw('document.title', isolated: true));

        return is_string($title) ? $title : '';
    }

    public function url(): string
    {
        // 5.3.0 evaluates `() => window.location.href`.
        $url = $this->trace('Frame', 'evaluateExpression', ['expression' => '() => window.location.href'], fn (): mixed => $this->frame->evaluateRaw('location.href', isolated: true));

        return is_string($url) ? $url : $this->frame->url();
    }

    /**
     * As Playwright: the code runs through `globalThis.eval`, so `const` stays inside it; a value
     * that is a function is called with the argument, a promise is awaited, and the value comes back
     * as the serializer of Playwright carries it.
     */
    public function evaluate(string $pageFunction, mixed $arg = null): mixed
    {
        return $this->trace('Frame', 'evaluateExpression', ['expression' => $pageFunction], fn (): mixed => $this->evaluateInPage($pageFunction, $arg));
    }

    /** As `evaluate()` with an argument for the function, but the value stays in the page. */
    public function evaluateHandle(string $pageFunction, mixed $arg = null): JSHandle
    {
        return $this->trace('Frame', 'evaluateExpressionHandle', ['expression' => $pageFunction], fn (): JSHandle => new JSHandle($this, new Evaluation($pageFunction, $arg)->remote($this)));
    }

    public function setViewportSize(int $width, int $height): self
    {
        $size = ['viewportSize' => ['width' => $width, 'height' => $height]];

        $this->trace('Page', 'setViewportSize', $size, function () use ($width, $height, $size): void {
            $this->emulateViewport($width, $height);
            Events::emit($this->guid, 'viewportSizeChanged', $size);
        });

        return $this;
    }

    /**
     * The inner size of the window in CSS pixels, as 5.3.0 reads it in the page.
     *
     * @return array{width: int, height: int}
     */
    public function viewportSize(): array
    {
        /** @var array{width: int, height: int} $size */
        $size = $this->evaluate('() => ({ width: window.innerWidth, height: window.innerHeight })');

        return $size;
    }

    /**
     * As `_updateViewport()` of Playwright. The screen is the option `screen` when the page opens;
     * after `setViewportSize()`, it is the viewport, as in Playwright.
     *
     * @param  array{width: int, height: int}|null  $screen  null for the size of the viewport
     */
    public function emulateViewport(int $width, int $height, ?array $screen = null): void
    {
        $options = $this->context->options();
        $scale = $options['deviceScaleFactor'] ?? 1;
        $mobile = ($options['isMobile'] ?? false) === true;
        $tab = $this->tab();

        $tab->send('Emulation.setDeviceMetricsOverride', [
            'width' => $width,
            'height' => $height,
            'deviceScaleFactor' => is_int($scale) || is_float($scale) ? $scale : 1,
            'mobile' => $mobile,
            'screenWidth' => $screen['width'] ?? $width,
            'screenHeight' => $screen['height'] ?? $height,
            'screenOrientation' => match (true) {
                ! $mobile => ['angle' => 0, 'type' => 'landscapePrimary'],
                ($screen['width'] ?? $width) > ($screen['height'] ?? $height) => ['angle' => 90, 'type' => 'landscapePrimary'],
                default => ['angle' => 0, 'type' => 'portraitPrimary'],
            },
        ]);
        $tab->viewport = [$width, $height];
    }

    /**
     * Sets the media of the page, as `emulateMedia()` of Playwright; one that is not named stays as
     * it is.
     *
     * @param  array<string, string>  $media  as `ContextOptions::media()` gives them
     */
    public function emulateMedia(array $media): void
    {
        $tab = $this->tab();
        $before = $tab->media;
        // First, so a frame of another site that attaches during the calls gets the new media.
        $tab->media = [...$before, ...$media];

        try {
            $this->context->updateMedia($tab);
        } catch (Throwable $throwable) {
            $tab->media = $before;
            $this->context->restoreMedia($tab);

            throw $throwable;
        }
    }

    /**
     * The headers of each request of the page, before those of the context with the same name, as
     * `setExtraHTTPHeaders()` of Playwright on a page.
     *
     * @param  list<array{name: string, value: string}>  $headers
     */
    public function setExtraHttpHeaders(array $headers): void
    {
        $tab = $this->tab();
        $before = $tab->headers;
        // First, so a frame of another site that attaches during the calls gets the new headers.
        $tab->headers = $headers;

        try {
            $this->context->updateHeaders($tab);
        } catch (Throwable $throwable) {
            $tab->headers = $before;
            $this->context->restoreHeaders($tab);

            throw $throwable;
        }
    }

    /** @return list<array{name: string, value: string}> the headers of `setExtraHttpHeaders()` */
    public function extraHttpHeaders(): array
    {
        return $this->tab()->headers;
    }

    /**
     * Runs the script in each new document of the page and of its frames from here on, as
     * `addInitScript()` of Playwright on a page.
     */
    public function addInitScript(string $source): PageScript
    {
        $tab = $this->tab();
        $script = new PageScript($source, static function (string $guid) use ($tab): void {
            unset($tab->initScripts[$guid]);
        });
        // First, so a frame of another site that attaches during the calls gets it with its setup.
        $tab->initScripts[$script->guid()] = $script;
        $tab->sendScript($script);

        return $script;
    }

    /** Gives the script to each session of the tab that does not have it yet. */
    public function sendScript(PageScript $script): void
    {
        try {
            $script->keep($this->page->getSession(), $this->send(...$script->call()));
        } catch (Throwable $throwable) {
            $script->dispose();

            throw $throwable;
        }

        $sessions = array_values(array_filter($this->frames->sessions(), static fn (Session $session): bool => ! $script->isIn($session)));
        $timeout = Defaults::callTimeout();
        $calls = array_map(static fn (Session $session): array => [$session, ...$script->call(), null, null], $sessions);

        foreach (Call::settleAll($calls, hrtime(true) + $timeout * 1_000_000, $timeout) as $index => $answer) {
            $script->keep($sessions[$index], is_array($answer) ? $answer : null);
        }
    }

    public function initScript(string $guid): ?PageScript
    {
        return $this->initScripts[$guid] ?? null;
    }

    /**
     * Gives each file chooser to the test as an event, as `setFileChooserInterceptedBy()` of
     * Playwright, or leaves it to the browser again.
     */
    public function interceptFileChooser(bool $enabled): void
    {
        $tab = $this->tab();

        if ($tab->interceptsFileChooser !== $enabled) {
            // First, so a frame of another site that attaches during the calls gets it with its setup.
            $tab->interceptsFileChooser = $enabled;
            $this->context->sendToFrames($tab, [[self::FILE_CHOOSER[0], ['enabled' => $enabled]]]);
        }
    }

    /** @return array{width: int, height: int}|null the size of the viewport that is set, null for that of the window */
    public function emulatedViewport(): ?array
    {
        $viewport = $this->tab()->viewport;

        return $viewport === null ? null : ['width' => $viewport[0], 'height' => $viewport[1]];
    }

    /** @return array<string, string> the media that `emulateMedia()` set */
    public function media(): array
    {
        return $this->tab()->media;
    }

    public function context(): Context
    {
        return $this->context;
    }

    /**
     * The host of `withHost()` that the page opened with, which a path of `navigate()` keeps; null
     * for the address of the app server.
     */
    public function host(): ?string
    {
        return $this->host;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>
     */
    public function send(string $method, array $params = [], ?int $timeout = null): array
    {
        return $this->tab()->frame->send($method, $params, $timeout);
    }

    /**
     * Sends the calls together, then waits for the answer to each, as Playwright sends the events
     * of a click.
     *
     * @param  non-empty-list<array{string, array<string, mixed>}>  $calls  method and params of each call
     * @return non-empty-list<array<array-key, mixed>> the `result` of each answer
     */
    public function sendAll(array $calls): array
    {
        return $this->tab()->frame->sendAll($calls);
    }

    /**
     * Runs the call as the method of the protocol that 5.3.0 sends for it: an action of the trace
     * of the context while it records.
     *
     * @template T
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): T  $call
     * @return T
     */
    public function trace(string $class, string $method, array $params, Closure $call): mixed
    {
        $overlay = $this->context->events()->overlay($this);

        return $this->context->tracing()->call($this, $class, $method, $params, $overlay instanceof Overlay ? static fn (): mixed => $overlay->during($class, $method, $params, $call) : $call);
    }

    /**
     * The action of the trace that runs reaches the page now, as `onBeforeInputAction()`: the event
     * `input` and the snapshot at the action, for a call of the class, or of the method of it. The
     * page then shows the action, if the test asked for it.
     *
     * @param  array{x: float, y: float}|null  $point  in CSS pixels of the viewport of the page
     * @param  (Closure(): (array{x: float, y: float, width: float, height: float}|null))|null  $box  gives the box of the element of the action
     */
    public function input(string $class, ?string $method = null, ?array $point = null, ?Closure $box = null): void
    {
        $this->context->tracing()->input($class, $method, $point);
        $this->context->events()->overlay($this)?->annotate($class, $method, $point, $box);
    }

    /** The messages of the console and the errors of the page. */
    public function pageLog(): PageLog
    {
        return $this->pageLog;
    }

    /**
     * Reads each event that the frame has sent, as 5.3.0 reads its reports: a call to the frame, whose
     * answer comes after them.
     */
    public function readReports(): void
    {
        $this->frame->send('Runtime.evaluate', ['expression' => '0']);
    }

    /**
     * The handle of a value in the frame, as `createHandle()` of Playwright: an `Element` for a node.
     *
     * @param  array<array-key, mixed>  $remote  the `RemoteObject` of the value
     */
    public function handle(array $remote): Handle
    {
        return ($remote['subtype'] ?? null) === 'node' ? new Element($this, Call::string($remote, 'objectId'), isolated: false) : new JSHandle($this, $remote);
    }

    /**
     * Keeps the handle for `keptHandle()`, unless the tab has one with the guid, and tells it.
     *
     * @param  Closure(): Handle  $handle
     * @return string the guid
     */
    public function keepHandle(string $guid, Closure $handle): string
    {
        if (! isset($this->handles[$guid])) {
            $this->handles[$guid] = $handle();
            Events::create('frame@'.$this->frame->id(), $this->handles[$guid] instanceof Element ? 'ElementHandle' : 'JSHandle', $guid, ['preview' => $this->handles[$guid]->preview()]);
        }

        return $guid;
    }

    public function keptHandle(string $guid): ?Handle
    {
        return $this->handles[$guid] ?? null;
    }

    public function dropHandle(string $guid): void
    {
        unset($this->handles[$guid]);
    }

    /** Adds the line to the log of the action of the trace that runs. */
    public function log(string $message): void
    {
        $this->context->tracing()->log($message);
    }

    /** The id of the tab in a trace, as the guid of a page of Playwright. */
    public function guid(): string
    {
        return $this->guid;
    }

    /** The id of the frame that the calls go to, as the guid of a frame of Playwright. */
    public function frameGuid(): string
    {
        return $this->frameGuid;
    }

    /**
     * Calls the listener with the parameters of each event of the method in the session of the tab.
     *
     * @param  Closure(array<array-key, mixed>): void  $listener
     */
    public function listen(string $method, Closure $listener): void
    {
        $this->tab()->page->getSession()->on('method:'.$method, $listener);
    }

    /** Calls the listener once the tab has closed. */
    public function onClose(Closure $listener): void
    {
        $this->page->getSession()->on('destroyed', $listener);
    }

    /**
     * Sends the call to the tab without a wait for its answer. A tab or a browser that has gone takes
     * none.
     *
     * @param  array<string, mixed>  $params
     */
    public function notify(string $method, array $params): void
    {
        $this->post(static fn (CdpConnection $connection, Session $session) => $connection->sendWithoutAnswer($session, new Message($method, $params)));
    }

    /**
     * Sends the call to the tab from inside a listener, and gives its answer to the callback.
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(array<array-key, mixed>|null): void  $callback  gets null for an error, but no call from a tab or a browser that has gone
     */
    public function ask(string $method, array $params, Closure $callback): void
    {
        $this->post(static fn (CdpConnection $connection, Session $session): int => $connection->sendWithCallback($session, new Message($method, $params), $callback));
    }

    /**
     * Repeats the check, which waits in the page, until it gives true. A navigation starts it again
     * in the new document, as in Playwright.
     *
     * @param  Closure(int): mixed  $check  gets the milliseconds left, so the wait ends at the timeout that it names
     */
    public function poll(string $what, Closure $check): void
    {
        $deadline = hrtime(true) + Defaults::callTimeout() * 1_000_000;

        $this->waitFor($what, static function () use ($check, $deadline): bool {
            $left = max(1, (int) ceil(($deadline - hrtime(true)) / 1_000_000));

            try {
                return Playwright::usingTimeout($left, static fn (): mixed => $check($left)) === true;
            } catch (BrowserException $browserException) {
                return preg_match(Frame::DOCUMENT_LEFT, $browserException->getMessage()) === 1 ? false : throw $browserException;
            }
        }, $deadline);
    }

    /**
     * Waits for two frames of the page and the milliseconds, as `rafrafTimeout()` of Playwright: both
     * at once, and no wait for 0.
     *
     * @param  int  $deadline  of `hrtime(true)`, which ends the wait
     */
    public function waitForFrames(int $milliseconds, int $deadline): void
    {
        if ($milliseconds > 0) {
            $end = min(hrtime(true) + $milliseconds * 1_000_000, $deadline);
            $this->tab()->frame->evaluateRaw(self::RAFRAF, isolated: true);
            $this->wait(max(0, $end - hrtime(true)) / 1e9);
        }
    }

    /** The comparison of `matchScreenshot()`, with the diff view of a failure. */
    private function compareScreenshot(bool $fullPage, string $expected, string $name, bool $openDiff, int $timeout): void
    {
        $capture = function (int $milliseconds, int $deadline) use ($fullPage): string {
            $this->waitForFrames($milliseconds, $deadline);

            return (string) base64_decode($this->picture($fullPage), true);
        };

        try {
            new ScreenshotExpectation($capture, new ImageComparator, $expected)->settle($timeout, $this->url());
        } catch (UnexpectedValueException $unexpectedValueException) {
            throw new ExpectationFailedException($unexpectedValueException->getMessage(), null, $unexpectedValueException);
        } catch (ScreenshotMismatchException $screenshotMismatchException) {
            throw $this->mismatch($screenshotMismatchException, $name, $openDiff);
        }
    }

    /**
     * Waits for `Playwright::slowMo()` after the outermost action. As the timer of Playwright, the
     * wait does not fail, so a failed action keeps its own error.
     */
    private function slowDown(): void
    {
        if (self::$acting > 0 || Playwright::slowMo() === 0) {
            return;
        }

        try {
            $this->pause(Playwright::slowMo());
        } catch (GoneException) {
            // The browser ended during the wait: the next call names it.
        }
    }

    /**
     * Waits the milliseconds while the app answers the page. The browser is read meanwhile, not the
     * page, which the action may have closed.
     */
    private function pause(int $milliseconds): void
    {
        $deadline = hrtime(true) + $milliseconds * 1_000_000;

        while (($left = $deadline - hrtime(true)) > 0) {
            $this->connection->readData();
            $this->connection->waitForData(min($left / 1e9, 0.05));
        }
    }

    /**
     * The failure of a comparison, once its diff view is written and, with `$openDiff`, opened:
     * the two pictures that were compared and their diff. A view that cannot be written leaves
     * the failure of the comparison, with the reason.
     */
    private function mismatch(ScreenshotMismatchException $mismatch, string $name, bool $openDiff): ExpectationFailedException
    {
        $message = $mismatch->getMessage();
        assert($mismatch->difference !== null);
        $diff = Png::write(['width' => $mismatch->difference['width'], 'height' => $mismatch->difference['height'], 'data' => $mismatch->difference['diff']]);
        $named = sprintf('[Tests/Browser/Screenshots/ImageDiffView/%s.html]', $name);

        try {
            $view = ImageDiffView::save($name, ImageDiffView::generate(base64_encode($mismatch->expected), base64_encode($mismatch->actual), base64_encode($diff), Screenshot::name()));
        } catch (BrowserException $browserException) {
            // The message carries the reason; a cause would show it twice.
            return new ExpectationFailedException(sprintf('%s The diff view %s could not be written: %s', $message, $named, $browserException->getMessage()));
        }

        if ($openDiff) {
            Shell::open($view);
        }

        return new ExpectationFailedException(sprintf('%s The diff has been saved to %s.', $message, $named));
    }

    /** The value of `evaluate()`. */
    private function evaluateInPage(string $pageFunction, mixed $arg): mixed
    {
        return Script::value($this->frame->evaluateRaw(Script::evaluation($pageFunction, JavaScriptSerializer::literal($arg), sprintf(Script::SERIALIZE, 'value'))), $this->frame->url());
    }

    /** @param  Closure(CdpConnection, Session): mixed  $send */
    private function post(Closure $send): void
    {
        try {
            $session = $this->tab()->page->getSession();
            $connection = $session->getConnection();
            assert($connection instanceof CdpConnection);
            $send($connection, $session);
        } catch (CommunicationException|TargetDestroyed) {
            // The listener of an event reads the last ones of a browser that has ended.
        }
    }

    /**
     * The locators of the masks: each names a frame of the page, whose elements of the selector are
     * covered.
     *
     * @return list<Locator>
     */
    private function masks(ScreenshotOptions $options): array
    {
        return array_map(function (int $index, array $mask): Locator {
            $guid = $mask['frame'];
            $frame = str_starts_with($guid, 'frame@') ? $this->frames->frame(substr($guid, strlen('frame@'))) : null;

            return $frame instanceof Frame
                ? new Locator($this->inFrame($frame), $mask['selector'], false)
                : throw new BrowserException(sprintf('mask[%d].frame: no object with guid %s', $index, $guid));
        }, array_keys($options->masks), $options->masks);
    }

    /**
     * As `gotoImpl()` of Playwright: the header `referer` of the page is that of the navigation.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function withReferer(array $options): array
    {
        $referer = array_find($this->tab()->headers, static fn (array $header): bool => strtolower($header['name']) === 'referer')['value'] ?? null;

        if ($referer !== null && ($options['referer'] ?? $referer) !== $referer) {
            throw new BrowserException('"referer" is already specified as extra HTTP header');
        }

        return $referer === null ? $options : [...$options, 'referer' => $referer];
    }

    /** Loads axe-core into the frame unless it has `window.axe`. */
    private function loadAxe(Frame $frame): void
    {
        if ($frame->evaluateRaw('typeof window.axe === "undefined"') === true) {
            $frame->evaluateRaw(self::$axe ??= (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/axe.min.js'));
            $frame->evaluateRaw(self::ALL_ORIGINS);
        }
    }

    /**
     * As `_originalViewportSize()` of Playwright.
     *
     * @return array{int, int}
     */
    private function viewport(): array
    {
        $tab = $this->tab();

        if ($tab->viewport !== null) {
            return $tab->viewport;
        }

        /** @var array{int, int} $size */
        $size = $tab->frame->evaluateRaw('[innerWidth, innerHeight]', isolated: true);

        return $size;
    }

    /** The option `baseURL` of the context. */
    private function baseUrl(): ?string
    {
        $base = $this->context->options()['baseURL'] ?? null;

        return is_string($base) ? $base : null;
    }

    /** The tab that the calls of the page of Playwright go to. */
    private function tab(): self
    {
        return $this->tab ?? $this;
    }

    /**
     * Answers `webAuthn.js` in the world that asked, without a wait: the call can come while the
     * test waits for the page.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.bindingCalled`, with the `frameId` of `FrameManager`
     */
    private function answerCredentials(array $params): void
    {
        $script = $this->context->credentials()->answer(Call::string($params, 'payload'));
        $session = $this->frames->session(Call::string($params, 'frameId'));

        if ($script !== null && $session instanceof Session) {
            assert($this->connection instanceof CdpConnection);
            $this->connection->sendWithoutAnswer($session, new Message('Runtime.evaluate', ['expression' => $script, 'contextId' => $params['executionContextId'] ?? null]));
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Runtime.bindingCalled`, with the `frameId` of `FrameManager` */
    private function report(array $params): void
    {
        $entry = json_decode(Json::wellFormed(Call::string($params, 'payload')), true);

        // Page code can call the binding too: a call that is not a report is dropped.
        if (! is_array($entry)) {
            return;
        }

        $message = ['message' => is_string($entry['message'] ?? null) ? $entry['message'] : ''];
        $frame = Call::string($params, 'frameId');

        match ($entry['kind'] ?? null) {
            'error' => $this->javaScriptErrors[$frame][] = $message,
            'log' => $this->consoleLogs[$frame][] = $message,
            default => null,
        };
    }
}
