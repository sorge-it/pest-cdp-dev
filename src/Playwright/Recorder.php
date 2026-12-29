<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Cdp\Json;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Selector;
use SorgeIt\PestPluginBrowserCdp\Support\Url;

/**
 * The recorder of a context and the picker of its pages, as `Recorder` of Playwright 1.65.1.
 * `recorder.js` runs in each document, `recorderApp.js` with the code in a `HelperTab`.
 *
 * @internal
 *
 * @phpstan-type Settings array{language: ?string, mode: ?string, testIdAttributeName: ?string, launchOptions: array<array-key, mixed>, contextOptions: array<array-key, mixed>, device: ?string, saveStorage: ?string, outputFile: ?string}
 */
final class Recorder
{
    public const string BINDING_NAME = '__playwright__recorder__';

    /** The property of a document with the functions of `recorder.js` for PHP. */
    private const string PROPERTY = '__playwright__recorder__page__';

    private const array RECORDING = ['recording', 'assertingText', 'assertingVisibility', 'assertingValue', 'assertingSnapshot'];

    private const array MODES = ['none', 'standby', 'inspecting', 'recording-inspecting', ...self::RECORDING];

    /** The modifiers of a recorded click by their bit, as `toKeyboardModifiers()`. */
    /** The milliseconds that a page has for an answer, as in `buildFullSelectorForFrame()`. */
    private const int PAGE_TIMEOUT = 2_000;

    private string $mode = 'none';

    /** The language of the locators beside the mouse. */
    private string $language = 'javascript';

    /** @var array<array-key, mixed> where the user has moved the toolbar to */
    private array $overlay = ['offsetX' => 0];

    private string $testId = '';

    private bool $isInstalled = false;

    /** Whether the code starts again with the URLs of the pages after the user cleared it. */
    private bool $startsWithUrls = false;

    private ?HelperTab $tab = null;

    /** The file that gets the code of the window. */
    private ?string $output = null;

    /** The page whose picker waits for the user, and what ends the wait. */
    private ?Page $picking = null;

    /** @var (Closure(?string): void)|null gets the selector, or null once another call has ended the wait */
    private ?Closure $picked = null;

    /**
     * The document of each frame by the id of the frame: its page, its session and its world.
     *
     * @var array<string, array{Page, Session, mixed}>
     */
    private array $documents = [];

    /**
     * What waits until the step before it has its answers.
     *
     * @var list<Closure(): mixed>
     */
    private array $steps = [];

    private bool $isStepping = false;

    /**
     * How many downloads and dialogs the pages have had, for the names in the code.
     *
     * @var array<string, int>
     */
    private array $numbers = [];

    /** @var Closure(array<array-key, mixed>): void */
    private readonly Closure $targetCreated;

    public function __construct(private readonly Context $context, private readonly Chrome $chrome)
    {
        $this->targetCreated = function (array $params): void {
            $target = is_array($params['targetInfo'] ?? null) ? $params['targetInfo'] : [];
            $opener = is_string($target['openerId'] ?? null) ? $this->context->page('page@'.$target['openerId']) : null;

            if ($opener instanceof Page && ($target['type'] ?? null) === 'page') {
                $this->signal($opener, ['name' => 'popup', 'popupPageGuid' => 'page@'.Call::string($target, 'targetId')]);
            }
        };
    }

    /**
     * Tells each action of the user and of the test with its code, as `startRecording`.
     *
     * @param  string|null  $language  the id of a generator, such as `python-pytest`; null for `playwright-test`
     */
    public function start(?string $language): void
    {
        $this->ensureIdle('Recording is already in progress.', 'Recorder is shown, close it before starting a recording.');
        $this->startsWithUrls = ! $this->isInstalled || $this->startsWithUrls;
        $this->inject(true, false, null);
        $this->tab = $this->open(false, $language, ['browserName' => 'chromium', 'launchOptions' => ['headless' => false], 'contextOptions' => (object) []]);
        $this->setMode('recording');
    }

    /** Ends the recording once its last action has come. */
    public function stop(): void
    {
        $tab = $this->tab;

        if ($tab instanceof HelperTab && ! $tab->isWindow) {
            $this->setMode('none');
            $this->end();
        }
    }

    /**
     * Opens the window with the code and the modes, as `showRecorder`.
     *
     * @param  Settings  $settings
     */
    public function show(array $settings): void
    {
        $this->ensureIdle('Recording is in progress, stop it before showing the recorder.');
        $this->startsWithUrls = ! $this->isInstalled && $settings['mode'] === 'recording' || $this->startsWithUrls;
        $this->inject(false, false, $settings['testIdAttributeName']);

        if ($this->tab?->isOpen() !== true) {
            $this->output = $settings['outputFile'];
            $this->tab = $this->open(true, $settings['language'] ?? 'playwright-test', [
                'browserName' => 'chromium',
                'launchOptions' => (object) array_diff_key([...['headless' => false], ...$settings['launchOptions']], ['tracesDir' => true]),
                'contextOptions' => (object) $settings['contextOptions'],
                ...array_filter(['deviceName' => $settings['device'], 'saveStorage' => $settings['saveStorage']], is_string(...)),
            ]);
            $this->showUrl();
        }

        if ($settings['mode'] !== null) {
            $this->setMode($settings['mode']);
        }
    }

    /**
     * Waits until the user clicks an element of the page, as `pickLocator` of Playwright.
     *
     * @param  int  $timeout  milliseconds
     * @return string its selector
     */
    public function pick(Page $page, int $timeout): string
    {
        // Ends the pick of another page.
        $this->setMode('none');
        $this->inject(false, true, null);
        $answers = [];
        $picked = static function (?string $selector) use (&$answers): void {
            $answers[] = $selector;
        };
        [$this->picking, $this->picked] = [$page, $picked];

        try {
            $this->setMode('inspecting');
            $page->frames()->main()->waitUntil('The pick of a locator', static function () use (&$answers): bool {
                return $answers !== [];
            }, hrtime(true) + $timeout * 1_000_000, $timeout);
        } finally {
            if ($this->picked === $picked) {
                [$this->picking, $this->picked] = [null, null];
                $this->setMode('none');
            }
        }

        return $answers[0] ?? throw new BrowserException('Locator picking was cancelled');
    }

    /** Ends the pick of a page, as `cancelPickLocator` of Playwright. */
    public function cancel(): void
    {
        $this->setMode('none');
    }

    /** The context closes: the last action comes, and the window goes. */
    public function close(): void
    {
        if (! $this->isInstalled) {
            return;
        }

        $this->connection()->removeListener(Connection::EVENT_TARGET_CREATED, $this->targetCreated);
        $this->end();
    }

    /** The context has a new page. */
    public function opened(Page $page): void
    {
        if ($this->isInstalled) {
            $this->listen($page);
            $this->tell('addAction', ['pageGuid' => $page->guid(), 'action' => ['name' => 'openPage', 'url' => $page->frames()->main()->url()]]);
            $this->showUrl();
        }
    }

    /**
     * A document has a message of `recorder.js`.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.bindingCalled`, with the `frameId` of `FrameManager`
     */
    public function answer(Page $page, array $params): void
    {
        $message = json_decode(Json::wellFormed(Call::string($params, 'payload')), true);
        $id = Call::string($params, 'frameId');
        $session = $page->frames()->session($id);
        $frame = $page->frames()->frame($id);

        // Page code can call the binding too.
        if (! is_array($message) || ! $session instanceof Session || ! $frame instanceof Frame) {
            return;
        }

        $values = is_array($message['params'] ?? null) ? $message['params'] : [];
        $isMain = $id === $page->frames()->main()->id();

        match ($message['method'] ?? null) {
            'ready' => $this->greet($page, $id, $session, $params['executionContextId'] ?? null),
            'setMode' => $isMain ? $this->change($values) : null,
            'setOverlayState' => $isMain ? $this->overlay = is_array($values['overlay'] ?? null) ? $values['overlay'] : $this->overlay : null,
            'elementPicked' => $this->step(fn () => $this->choose($page, $frame, $values)),
            'recordAction' => $this->step(fn () => $this->record($page, $frame, $values)),
            'performAction' => $this->step(fn () => $this->perform($page, $frame, $values)),
            default => null,
        };
    }

    /**
     * @param  string  $recording  the error while a recording runs
     * @param  string|null  $shown  the error while the window is open
     */
    private function ensureIdle(string $recording, ?string $shown = null): void
    {
        $error = match (true) {
            $this->tab?->isOpen() !== true => null,
            $this->tab->isWindow => $shown,
            default => $recording,
        };

        if ($error !== null) {
            throw new BrowserException($error);
        }
    }

    /**
     * Gives each document the recorder, once: as in Playwright, the first call says how it looks.
     *
     * @param  bool  $api  whether it tells the actions with their snapshot and does not make them itself
     */
    private function inject(bool $api, bool $hideToolbar, ?string $testId): void
    {
        if ($this->isInstalled) {
            return;
        }

        $this->isInstalled = true;
        $this->testId = $testId ?? '';
        $source = sprintf('(%s)(%s, %s, %s);', $this->read('recorder'), Locator::source(false, true), $this->read('locators'), json_encode([
            'binding' => self::BINDING_NAME, 'property' => self::PROPERTY, 'api' => $api, 'hideToolbar' => $hideToolbar,
        ], JSON_THROW_ON_ERROR));
        $this->connection()->on(Connection::EVENT_TARGET_CREATED, $this->targetCreated);

        foreach ($this->context->pages() as $page) {
            $this->listen($page);
        }

        $this->context->injectScript(self::BINDING_NAME, $source);

        foreach ($this->context->pages() as $page) {
            try {
                // The next action needs the recorder. Its message comes before this answer.
                Playwright::usingTimeout(self::PAGE_TIMEOUT, static fn (): mixed => $page->frames()->main()->evaluateRaw('1'));
            } catch (BrowserException|GoneException|LimitException|TimeoutException) {
                // The page gets the recorder once it goes on, such as after a dialog.
            }
        }
    }

    private function listen(Page $page): void
    {
        $page->onClose(function () use ($page): void {
            $this->documents = array_filter($this->documents, static fn (array $document): bool => $document[0] !== $page);
            $this->tell('addAction', ['pageGuid' => $page->guid(), 'action' => ['name' => 'closePage']]);
            $this->showUrl();
        });
        $page->listen('Page.javascriptDialogOpening', fn () => $this->signal($page, ['name' => 'dialog', 'dialogAlias' => $this->number('dialog')]));
        $page->listen('Page.downloadWillBegin', fn () => $this->signal($page, ['name' => 'download', 'downloadAlias' => $this->number('download')]));

        $main = $page->frames()->main()->id();
        $page->frames()->on('Page.frameNavigated', function (array $params) use ($page, $main): void {
            $frame = is_array($params['frame'] ?? null) ? $params['frame'] : [];

            if (($frame['id'] ?? null) === $main) {
                $this->navigated($page, Call::string($frame, 'url').(is_string($frame['urlFragment'] ?? null) ? $frame['urlFragment'] : ''));
            }
        });
        $page->frames()->on('Page.navigatedWithinDocument', function (array $params) use ($page, $main): void {
            if (($params['frameId'] ?? null) === $main) {
                $this->navigated($page, Call::string($params, 'url'));
            }
        });
    }

    private function navigated(Page $page, string $url): void
    {
        $this->signal($page, ['name' => 'navigation', 'url' => $url]);
        $this->showUrl();
    }

    /** The number of the event in the code: the first one has none. */
    private function number(string $event): string
    {
        $number = $this->numbers[$event] ?? 0;
        $this->numbers[$event] = $number + 1;

        return $number === 0 ? '' : (string) $number;
    }

    /** The last action comes, and the tab goes, also one that does not answer. */
    private function end(): void
    {
        [$tab, $this->tab] = [$this->tab, null];

        try {
            $tab?->ask('flush', []);
        } finally {
            $tab?->close();
        }
    }

    /** @param  array<string, mixed>  $options  of the generators */
    private function open(bool $isWindow, ?string $language, array $options): HelperTab
    {
        $device = $options['deviceName'] ?? null;
        $source = sprintf(
            '{ const asLocator = %s; (%s)((%s)(asLocator, %s), (%s)(asLocator, %s), asLocator, %s); }',
            ConsoleApi::asLocator(), $this->read('recorderApp'), $this->read('codegen'),
            // The options of a device that the generators do not know stay in the code.
            json_encode(is_string($device) ? [$device => (object) []] : (object) [], JSON_THROW_ON_ERROR),
            $this->read('pest'), json_encode($this->server(), JSON_THROW_ON_ERROR),
            json_encode(['binding' => self::BINDING_NAME, 'shows' => $isWindow, 'language' => $language, 'options' => $options, 'urls' => (object) $this->urls()], JSON_THROW_ON_ERROR),
        );

        $tab = new HelperTab($this->chrome, $source, $isWindow, binding: self::BINDING_NAME, message: $this->receive(...));
        // The mode stays when the user closes the window.
        $tab->tell('setMode', $this->described());

        return $tab;
    }

    /**
     * The server of the app, whose URLs a test for Pest gives as a path, and the host of the page.
     *
     * @return array{base: ?string, host: ?string}
     */
    private function server(): array
    {
        $host = ($this->context->pages()[0] ?? null)?->host();

        try {
            return ['base' => rtrim(Url::from('/', $host), '/'), 'host' => $host];
        } catch (BrowserException) {
            // No app serves the test.
            return ['base' => null, 'host' => null];
        }
    }

    /** @return array<string, string> the URL of each page by its guid */
    private function urls(): array
    {
        $urls = [];

        foreach ($this->context->pages() as $page) {
            $urls[$page->guid()] = $page->frames()->main()->url();
        }

        return $urls;
    }

    /**
     * A message of the tab.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function receive(string $method, array $params): void
    {
        match ($method) {
            'event' => $this->report($params),
            'output' => $this->output === null ? null : $this->write($this->output, Call::string($params, 'text')),
            'setMode' => $this->change($params),
            'setLanguage' => $this->speak(Call::string($params, 'language')),
            default => $this->clear(),
        };
    }

    /** @param  array<array-key, mixed>  $params  of an event, with the guid of its page */
    private function report(array $params): void
    {
        $this->context->events()->emit('recorderEvent', ['event' => $params['event'] ?? null, 'data' => $params['data'] ?? null, 'page' => ['guid' => $params['page'] ?? ''], 'code' => $params['code'] ?? '']);
    }

    private function write(string $file, string $text): void
    {
        Quietly::run(static fn (): int|false => file_put_contents($file, $text));
    }

    private function speak(string $language): void
    {
        $this->language = $language;
        $this->refresh();
    }

    /** The user has cleared the code. */
    private function clear(): void
    {
        foreach ($this->startsWithUrls ? $this->context->pages() : [] as $page) {
            $this->signal($page, ['name' => 'navigation', 'url' => $page->frames()->main()->url()]);
        }
    }

    /** @param  array<array-key, mixed>  $params  with the mode that the user chose */
    private function change(array $params): void
    {
        $mode = $params['mode'] ?? null;

        if (in_array($mode, self::MODES, true)) {
            $this->setMode($mode);
        }
    }

    private function setMode(string $mode): void
    {
        if ($mode === $this->mode) {
            return;
        }

        $this->mode = $mode;

        if ($mode !== 'inspecting' && $this->picked instanceof Closure) {
            $picked = $this->picked;
            [$this->picking, $this->picked] = [null, null];
            $picked(null);
        }

        $this->tab?->tell('setMode', $this->described());

        if (! in_array($mode, ['none', 'standby'], true)) {
            $pages = $this->context->pages();
            ($this->picking ?? (count($pages) === 1 ? $pages[0] : null))?->notify('Page.bringToFront', []);
        }

        $this->refresh();
    }

    /** @return array{mode: string, isRecording: bool} */
    private function described(): array
    {
        return ['mode' => $this->mode, 'isRecording' => in_array($this->mode, self::RECORDING, true)];
    }

    /** A document has the recorder now, and gets its state. */
    private function greet(Page $page, string $frame, Session $session, mixed $world): void
    {
        $this->documents[$frame] = [$page, $session, $world];
        $this->call($this->documents[$frame], 'refresh', $this->state($page));
    }

    private function refresh(): void
    {
        $this->documents = array_filter($this->documents, static fn (array $document, string $frame): bool => $document[0]->frames()->session($frame) === $document[1], ARRAY_FILTER_USE_BOTH);

        foreach ($this->documents as $document) {
            $this->call($document, 'refresh', $this->state($document[0]));
        }
    }

    /** @return array<string, mixed> */
    private function state(Page $page): array
    {
        return [
            'mode' => $this->picking instanceof Page && $this->picking !== $page ? 'none' : $this->mode,
            'language' => $this->language,
            'testIdAttributeName' => $this->testId(),
            'overlay' => $this->overlay,
        ];
    }

    private function testId(): string
    {
        $testId = $this->testId === '' ? $this->context->options()['testIdAttributeName'] ?? null : $this->testId;

        return is_string($testId) && $testId !== '' ? $testId : 'data-testid';
    }

    /**
     * Calls a function of `recorder.js` without a wait: a page with an open dialog gives no answer.
     *
     * @param  array{Page, Session, mixed}  $document
     */
    private function call(array $document, string $function, mixed $argument): void
    {
        [, $session, $world] = $document;
        $this->connection()->sendWithoutAnswer($session, new Message('Runtime.callFunctionOn', [
            'functionDeclaration' => sprintf('(argument) => globalThis.%s?.%s(argument)', self::PROPERTY, $function),
            'arguments' => [['value' => $argument]],
            'executionContextId' => $world,
        ]));
    }

    /**
     * Runs the step once those before it are done: a step in a frame asks the page for its selector,
     * and the next messages can come meanwhile.
     *
     * @param  Closure(): mixed  $step
     */
    private function step(Closure $step): void
    {
        $this->steps[] = $step;

        if ($this->isStepping) {
            return;
        }

        $this->isStepping = true;

        try {
            while ($this->steps !== []) {
                array_shift($this->steps)();
            }
        } finally {
            $this->isStepping = false;
        }
    }

    /** @param  array<string, mixed>  $argument  of the function of `recorderApp.js` */
    private function tell(string $function, array $argument): void
    {
        $this->step(fn () => $this->tab?->tell($function, $argument));
    }

    /** @param  array<string, mixed>  $signal */
    private function signal(Page $page, array $signal): void
    {
        $this->tell('addSignal', ['pageGuid' => $page->guid(), 'signal' => $signal]);
    }

    private function showUrl(): void
    {
        $page = $this->context->pages()[0] ?? null;

        if ($page instanceof Page) {
            $this->tell('navigate', ['url' => $page->frames()->main()->url()]);
        }
    }

    /** @param  array<array-key, mixed>  $params  with the element that the user picked */
    private function choose(Page $page, Frame $frame, array $params): void
    {
        $element = is_array($params['element'] ?? null) ? $params['element'] : [];
        $selector = $this->selector($page, $frame, Call::string($element, 'selector'));

        if ($this->picked instanceof Closure) {
            ($this->picked)($selector);
        }

        $this->tab?->tell('pick', ['element' => ['selector' => $selector, 'ariaSnapshot' => $element['ariaSnapshot'] ?? null]]);
        $this->tab?->show();
    }

    /** @param  array<array-key, mixed>  $params  with an action, and the selector of what must be there before it */
    private function record(Page $page, Frame $frame, array $params): void
    {
        $action = is_array($params['action'] ?? null) ? $params['action'] : [];

        if (is_string($params['preconditionSelector'] ?? null)) {
            $this->tab?->tell('addSignal', ['pageGuid' => $page->guid(), 'signal' => ['name' => 'expect', 'selector' => $this->selector($page, $frame, $params['preconditionSelector'])]]);
        }

        if (is_string($action['selector'] ?? null)) {
            $action['selector'] = $this->selector($page, $frame, $action['selector']);
        }

        $this->tab?->tell('addAction', ['pageGuid' => $page->guid(), 'action' => $action, 'element' => $this->named($params['names'] ?? null)]);
    }

    /**
     * The first name that a method of Pest does not read as a selector.
     *
     * @return array{name: string, value: ?string, isRadio: bool}|null
     */
    private function named(mixed $names): ?array
    {
        foreach (is_array($names) ? $names : [] as $each) {
            [$name, $value, $isRadio] = is_array($each) ? [$each['name'] ?? null, $each['value'] ?? null, $each['isRadio'] ?? null] : [null, null, null];

            // `GuessLocator` puts the name into a selector as it is.
            if (is_string($name) && ! Selector::isExplicit($name) && strpbrk($name, '"\\') === false) {
                return ['name' => $name, 'value' => is_string($value) ? $value : null, 'isRadio' => $isRadio === true];
            }
        }

        return null;
    }

    /** @param  array<array-key, mixed>  $params  with a click that the user chose in the menu of the recorder */
    private function perform(Page $page, Frame $frame, array $params): void
    {
        $action = is_array($params['action'] ?? null) ? $params['action'] : [];

        try {
            $main = $page->inFrame($page->frames()->main());
            new Locator($main, $this->selector($page, $frame, Call::string($action, 'selector')), true)->click(array_intersect_key($action, ['button' => true, 'clickCount' => true, 'position' => true]));
        } catch (BrowserException|GoneException|LimitException|TimeoutException) {
            // The code has only a click that the page got.
        }

        if (isset($this->documents[$frame->id()])) {
            $this->call($this->documents[$frame->id()], 'performed', $params['id'] ?? null);
        }
    }

    /** The selector from the page on. */
    private function selector(Page $page, Frame $frame, string $selector): string
    {
        $main = $page->inFrame($page->frames()->main());
        $testId = $this->testId();

        return Playwright::usingTimeout(self::PAGE_TIMEOUT, static fn (): string => new Locator($main, $selector, false)->throughFrames($frame, $testId));
    }

    private function connection(): Connection
    {
        return $this->chrome->connection();
    }

    private function read(string $name): string
    {
        return rtrim((string) file_get_contents(sprintf('%s/%s.js', __DIR__, $name)));
    }
}
