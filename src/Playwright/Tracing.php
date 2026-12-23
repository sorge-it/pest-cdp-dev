<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP and PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Session;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Files;
use SorgeIt\PestPluginBrowserCdp\Support\Trace;
use SplFileInfo;
use SplFileObject;
use stdClass;
use Throwable;

/**
 * The trace of a context in the format 10 of Playwright, as `tracing.ts` 1.65.1 records it with a
 * screencast and snapshots: the calls, the groups, the log, the console, the events, the frames,
 * the DOM of each frame around each call, and the requests.
 *
 * Public API are the methods that `Tracing` of pest-plugin-browser 5.3.0 has.
 */
final class Tracing
{
    private const int VERSION = 10;

    /** The milliseconds between two frames of the screencast while no call runs, as `throttledRate`. */
    private const int THROTTLED_RATE = 200;

    /**
     * The milliseconds after the start and the end of a call in which each frame counts, as
     * `unthrottleDuration`.
     */
    private const int UNTHROTTLE_DURATION = 500;

    /** The milliseconds of the snapshot after a call, as the timeout of `onAfterCall()`. */
    private const int AFTER_TIMEOUT = 3_000;

    /**
     * The most milliseconds of the snapshot before a call. The call then has its own full timeout,
     * so a page that does not answer delays it by this much at most.
     */
    private const int BEFORE_TIMEOUT = 1_000;

    /**
     * The methods with the flag `input` in `protocolMetainfo.ts`, true for those that also wait
     * for the element (`isAutoWaiting`) and so have a snapshot before the call too.
     */
    private const array INPUT = [
        'ElementHandle.tap' => true, 'Frame.dblclick' => true,
        'Frame.check' => true, 'Frame.click' => true, 'Frame.dragAndDrop' => true, 'Frame.fill' => true,
        'Frame.hover' => true, 'Frame.press' => true, 'Frame.selectOption' => true, 'Frame.setInputFiles' => true,
        'Frame.type' => true, 'Frame.uncheck' => true, 'Page.keyboardDown' => false, 'Page.keyboardUp' => false,
        'Page.keyboardInsertText' => false, 'Page.keyboardType' => false, 'Page.keyboardPress' => false,
        'Page.mouseMove' => false, 'Page.mouseDown' => false, 'Page.mouseUp' => false, 'Page.mouseClick' => false,
    ];

    /** The methods without the flag `snapshot` in `protocolMetainfo.ts`. */
    private const array WITHOUT_SNAPSHOT = ['ElementHandle.contentFrame', 'ElementHandle.ownerFrame', 'Frame.title', 'JSHandle.jsonValue', 'Page.close', 'Tracing.tracingGroup'];

    /**
     * As `_captureFrameSnapshot()`: the streamer of `snapshotter.js` in the frame, from its first
     * snapshot on, gives the snapshot; its HTML stays a text of JSON, so `{}` stays an object.
     */
    private const string CAPTURE = <<<'SCRIPT'
        (name, removeNoScript, reset) => {
            if (!window[name])
                (%s)(name, removeNoScript);
            const data = window[name].captureSnapshot(reset);
            return { ...data, html: JSON.stringify(data.html) };
        }
        SCRIPT;

    /**
     * As `_annotateFrameHierarchy()`, on the `iframe` of a frame: the snapshot of its parent links
     * to the snapshot of the frame.
     */
    private const string MARK = <<<'JS'
        function (name, removeNoScript, frameId) {
            if (!window[name])
                (%s)(name, removeNoScript);
            window[name].markIframe(this, frameId);
        }
        JS;

    /**
     * The traces that record, in the order their contexts opened.
     *
     * @var list<self>
     */
    private static array $recording = [];

    /** The number of the last call or group, for the ids of the process. */
    private static int $ordinal = 0;

    /**
     * Where the temporary directory of each trace goes; empty for that of the system. A test sets
     * a path that cannot be written.
     */
    private static string $temporary = '';

    /** The source of `snapshotter.js`, read once for the process. */
    private static ?string $snapshotter = null;

    /** The path of the ZIP if the test fails; null while no trace records. */
    private ?string $path = null;

    /** The directory of the files of the trace until it stops, as `tracesDir` of Playwright. */
    private string $directory = '';

    /** The events, each as a line of JSON; null while no trace records. */
    private ?SplFileObject $events = null;

    /** The requests, each as a line of JSON; null while no trace records. */
    private ?SplFileObject $network = null;

    /** The record of the requests; null while no trace records. */
    private ?HarTracer $harTracer = null;

    /** The global of the streamer of the snapshots in each frame, as `_snapshotStreamer`. */
    private string $streamer = '';

    /**
     * The pages whose console, errors and screencast it listens to, by their guid.
     *
     * @var array<string, true>
     */
    private array $heard = [];

    /**
     * The frames whose `iframe` their parent has marked, by their id.
     *
     * @var array<string, true>
     */
    private array $marked = [];

    /**
     * The frames whose last snapshot did not reach the trace, as `kNeedsResetSymbol`: their next
     * snapshot starts a new history.
     *
     * @var array<string, true>
     */
    private array $needsReset = [];

    /**
     * The file of each frame of the screencast by its name in the ZIP.
     *
     * @var array<string, string>
     */
    private array $resources = [];

    /**
     * The ids of the open groups, the innermost last.
     *
     * @var list<string>
     */
    private array $groups = [];

    /**
     * The id of the call that runs. A call inside it is part of it, as a call of the server of
     * Playwright inside a call of its client.
     */
    private ?string $call = null;

    /**
     * The page of the call that runs, the name of its method, and its deadline of `hrtime(true)`.
     *
     * @var array{Page, string, int}|null
     */
    private ?array $running = null;

    /**
     * The frames of PHP of each call and group, by its id.
     *
     * @var array<string, list<array{file: string, line: int, function: string}>>
     */
    private array $stacks = [];

    /** Until when each frame of the screencast counts, in the milliseconds of `now()`. */
    private float $unthrottledUntil = 0.0;

    private float $lastFrame = 0.0;

    /**
     * @param  array<string, mixed>  $options  of the context, as `ContextOptions::context()` gives them
     * @param  (Closure(): void)|null  $onStart  runs when the trace starts
     * @param  (Closure(): void)|null  $onStop  runs when the trace stops
     */
    public function __construct(private readonly array $options, private readonly ?Closure $onStart = null, private readonly ?Closure $onStop = null) {}

    /** Whether the trace of any context records. */
    public static function isRecording(): bool
    {
        return self::$recording !== [];
    }

    /**
     * Stops each trace, and saves those of a failed test, as `stopAll()` of 5.3.0. A trace that
     * cannot be saved keeps none of the others from being saved; the first error comes after them.
     *
     * @return list<string> the paths of the saved traces
     */
    public static function stopAll(bool $save): array
    {
        $recording = self::$recording;
        self::$recording = [];

        $paths = [];
        $error = null;

        foreach ($recording as $tracing) {
            try {
                $paths[] = $tracing->stop($save);
            } catch (Throwable $throwable) {
                $error ??= $throwable;
            }
        }

        if ($error instanceof Throwable) {
            throw $error;
        }

        return array_values(array_filter($paths));
    }

    /**
     * The frames of the call stack of PHP outside this package and outside `vendor`, the innermost
     * first, as 5.3.0 records them.
     *
     * @return list<array{file: string, line: int, function: string}>
     */
    public static function frames(): array
    {
        $source = dirname(__DIR__);
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $frames = [];

        foreach ($backtrace as $index => $frame) {
            $file = $frame['file'] ?? null;

            if ($file === null || str_starts_with($file, $source) || str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            $frames[] = ['file' => $file, 'line' => $frame['line'] ?? 0, 'function' => $backtrace[$index + 1]['function'] ?? ''];
        }

        return $frames;
    }

    /**
     * Starts the trace of the context under the title, which names its file, as `tracingStart` and
     * `tracingStartChunk` of 5.3.0.
     */
    public function start(string $title): void
    {
        if ($this->path !== null) {
            throw new BrowserException('Tracing has been already started');
        }

        $this->directory = (self::$temporary === '' ? sys_get_temp_dir() : self::$temporary).'/cdp-trace-'.bin2hex(random_bytes(8));

        try {
            Files::directoryOf($this->directory.'/trace.trace');
            $this->events = new SplFileObject($this->directory.'/trace.trace', 'wb');
            $this->network = new SplFileObject($this->directory.'/trace.network', 'wb');
        } catch (RuntimeException) {
            Files::remove($this->directory);

            throw new BrowserException(sprintf('The trace of the test could not be started: its temporary directory %s could not be written.', $this->directory));
        }

        $this->path = Trace::path($title, count(self::$recording));
        // A streamer of its own starts a new history of the snapshots in each frame.
        $this->streamer = '__playwright_snapshot_streamer_'.bin2hex(random_bytes(16));
        [$this->marked, $this->needsReset] = [[], []];
        // As `onEntryFinished()`: each request as the event `resource-snapshot` in `trace.network`.
        $this->harTracer = new HarTracer($this->storedResource(...), function (array $entry): void {
            Quietly::run(fn (): int|false|null => $this->network?->fwrite($this->json(['type' => 'resource-snapshot', 'snapshot' => $entry])."\n"));
        }, $this->now(...), $this->appendResource(...));

        $this->append([
            'version' => self::VERSION,
            'type' => 'context-options',
            'origin' => 'library',
            'browserName' => 'chromium',
            // The name of the system as Node.js gives it.
            'platform' => ['Darwin' => 'darwin', 'Windows' => 'win32'][PHP_OS_FAMILY] ?? strtolower(PHP_OS_FAMILY),
            'wallTime' => floor(microtime(true) * 1_000),
            'monotonicTime' => $this->now(),
            'title' => $title,
            'options' => array_filter([
                'viewport' => $this->options['viewport'] ?? null,
                'deviceScaleFactor' => $this->options['deviceScaleFactor'] ?? null,
                'isMobile' => $this->options['isMobile'] ?? null,
                'userAgent' => $this->options['userAgent'] ?? null,
            ], static fn (mixed $value): bool => $value !== null),
            'sdkLanguage' => 'javascript',
            'testIdAttributeName' => 'data-testid',
        ]);

        try {
            $this->onStart?->__invoke();
        } catch (Throwable $throwable) {
            $this->stop(false);

            throw $throwable;
        }

        self::$recording[] = $this;
    }

    /** The path where the trace goes if the test fails, or null while no trace records. */
    public function path(): ?string
    {
        return $this->path;
    }

    /**
     * Records the call as an action, as `onBeforeCall()` and `onAfterCall()`, with a snapshot of
     * the page before and after it. While no trace records, it only runs the call.
     *
     * @template T
     *
     * @param  Page  $page  the page of the call
     * @param  string  $class  the class of the protocol, such as `Frame`
     * @param  string  $method  the method of the protocol, such as `click`
     * @param  array<string, mixed>  $params  the parameters as 5.3.0 sends them
     * @param  Closure(): T  $call
     * @return T
     */
    public function call(Page $page, string $class, string $method, array $params, Closure $call): mixed
    {
        if ($this->path === null || $this->call !== null) {
            return $call();
        }

        $timeout = $params['timeout'] ?? Defaults::callTimeout();
        $id = $this->begin(['class' => $class, 'method' => $method, 'params' => [...$params, 'timeout' => $timeout]]);
        $name = $class.'.'.$method;
        $snapshot = ! in_array($name, self::WITHOUT_SNAPSHOT, true);
        $this->call = $id;
        $this->running = [$page, $name, hrtime(true) + (is_int($timeout) && $timeout > 0 ? $timeout : Defaults::NO_TIMEOUT) * 1_000_000];
        $error = null;

        // As `_shouldCaptureAtPhase()`: before an action only if it waits for its element.
        if ($snapshot && (self::INPUT[$name] ?? true)) {
            $this->snapshot($page, $id, 'before', min($this->running[2], hrtime(true) + self::BEFORE_TIMEOUT * 1_000_000));
        }

        try {
            return $call();
        } catch (Throwable $throwable) {
            $error = ['message' => $throwable->getMessage(), 'name' => $throwable instanceof TimeoutException ? 'TimeoutError' : 'Error'];

            throw $throwable;
        } finally {
            [$this->call, $this->running] = [null, null];
            $this->unthrottledUntil = $this->now() + self::UNTHROTTLE_DURATION;
            $this->append(['type' => 'after', 'callId' => $id, 'endTime' => $this->now(), ...($error === null ? [] : ['error' => $error])]);

            // A call that timed out has waited for the page long enough.
            if ($snapshot && ($error['name'] ?? null) !== 'TimeoutError') {
                $this->snapshot($page, $id, 'after', hrtime(true) + self::AFTER_TIMEOUT * 1_000_000);
            }
        }
    }

    /**
     * The action reaches the page, as `onBeforeInputAction()`: the event `input` with the point,
     * and the snapshot at the action. Only the call of the class, or of the method of it, counts:
     * a call inside it is part of it.
     *
     * @param  array{x: float, y: float}|null  $point
     */
    public function input(string $class, ?string $method, ?array $point): void
    {
        // A page acts only inside a call, so a call runs.
        [$page, $name, $deadline] = $this->running ?? [null, '', 0];

        if (! $page instanceof Page || ! isset(self::INPUT[$name]) || ! str_starts_with($name, $class.'.') || ($method !== null && $name !== $class.'.'.$method)) {
            return;
        }

        $id = (string) $this->call;
        $this->unthrottledUntil = $this->now() + self::UNTHROTTLE_DURATION;
        // As `roundPoint()`.
        $this->append(['type' => 'input', 'callId' => $id, ...($point === null ? [] : ['point' => ['x' => (int) ($point['x'] * 100) / 100, 'y' => (int) ($point['y'] * 100) / 100]])]);
        $this->snapshot($page, $id, 'action', $deadline);
    }

    /**
     * Records the requests of the session while a trace records, as the `HarTracer` of `tracing.ts`.
     *
     * @param  Page|null  $page  the tab of the session; null for a service worker
     * @param  string|null  $workerFrame  for a dedicated worker, the frame that its requests belong to
     * @param  string|null  $serviceWorker  for a service worker, its id in the trace
     */
    public function listenNetwork(Session $session, ?Page $page, ?string $workerFrame = null, ?string $serviceWorker = null): void
    {
        $this->harTracer?->listen($session, $page, $workerFrame, $serviceWorker);
    }

    /**
     * Groups the calls of the callback under the name, with the file and the line of the test, as
     * `group()` and `groupEnd()`. While no trace records, it only runs the callback.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function group(string $name, ?string $file, ?int $line, callable $callback): mixed
    {
        if ($this->path === null) {
            return $callback();
        }

        $this->groups[] = $this->begin([
            'title' => $name,
            'class' => 'Tracing',
            'method' => 'tracingGroup',
            'params' => [],
            ...($file === null ? [] : ['stack' => [['file' => $file, 'line' => $line ?? 0, 'column' => 0]]]),
        ]);

        try {
            return $callback();
        } finally {
            $this->end();
        }
    }

    /** Adds the line to the log of the call that runs, as `onCallLog()`. */
    public function log(string $message): void
    {
        if ($this->call !== null) {
            $this->append(['type' => 'log', 'callId' => $this->call, 'time' => $this->now(), 'message' => $message]);
        }
    }

    /**
     * Records the page while a trace records: the event `page`, its console, its errors and its
     * screencast, as `onPageOpen()` and `_startScreencastInPage()`.
     */
    public function onPageOpen(Page $page): void
    {
        if ($this->path === null) {
            return;
        }

        $this->event('page', ['pageId' => $page->guid()]);

        // The listeners stay on the page for the next trace of the context.
        if (! isset($this->heard[$page->guid()])) {
            $this->heard[$page->guid()] = true;
            // An event after the end of the trace counts for nothing, and a frame gets no answer.
            $page->frames()->on('Runtime.consoleAPICalled', function (array $params) use ($page): void {
                if ($this->path !== null) {
                    $this->console($page, $params);
                }
            });
            $page->frames()->on('Runtime.exceptionThrown', function (array $params) use ($page): void {
                if ($this->path !== null) {
                    $this->pageError($page, $params);
                }
            });
            $page->listen('Page.screencastFrame', function (array $params) use ($page): void {
                if ($this->path !== null) {
                    $this->frame($page, $params);
                }
            });
        }

        // As `_startScreencast()`: the viewport scaled into 800 by 800 pixels, each side even.
        /** @var array{width: int, height: int} $viewport */
        $viewport = $this->options['viewport'] ?? ['width' => 800, 'height' => 600];
        $scale = min(1, 800 / max($viewport['width'], $viewport['height'], 1));
        $page->send('Page.startScreencast', [
            'format' => 'jpeg',
            'quality' => 90,
            'maxWidth' => (int) floor($viewport['width'] * $scale) & ~1,
            'maxHeight' => (int) floor($viewport['height'] * $scale) & ~1,
            'maxFramesInFlight' => 5,
        ]);
    }

    /**
     * The value of the key if it is a string.
     *
     * @param  array<array-key, mixed>  $values
     */
    private static function text(array $values, string $key): ?string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : null;
    }

    /**
     * Stops the trace; for a failed test it writes the ZIP, as `_stopChunk()` with `archive`. The
     * files of the trace go in either case.
     *
     * @return string|null the path of the ZIP, or null for a test that passed
     */
    private function stop(bool $save): ?string
    {
        $path = $this->path;
        $this->harTracer?->stop($save && $path !== null);
        $entries = [
            'trace.trace' => new SplFileInfo($this->directory.'/trace.trace'),
            'trace.network' => new SplFileInfo($this->directory.'/trace.network'),
            ...array_map(static fn (string $file): SplFileInfo => new SplFileInfo($file), $this->resources),
        ];
        $stacks = $this->stacks;
        // The context may live on after its test; the trace does not.
        [$this->path, $this->events, $this->network, $this->harTracer, $this->resources, $this->stacks] = [null, null, null, null, [], []];

        try {
            if (! $save || $path === null) {
                return null;
            }

            Trace::save($path, $entries, $stacks);

            return $path;
        } finally {
            Files::remove($this->directory);
            $this->onStop?->__invoke();
        }
    }

    /**
     * Writes the event `before` of a call or a group, in the innermost group, with the stack.
     *
     * @param  array<string, mixed>  $event
     * @return string the id of the call
     */
    private function begin(array $event): string
    {
        $id = 'call@'.++self::$ordinal;
        $frames = self::frames();

        if ($frames !== []) {
            $this->stacks[$id] = $frames;
        }

        $parent = $this->groups === [] ? [] : ['parentId' => $this->groups[array_key_last($this->groups)]];
        $this->unthrottledUntil = $this->now() + self::UNTHROTTLE_DURATION;
        $this->append(['type' => 'before', 'callId' => $id, 'startTime' => $this->now(), ...$event, ...$parent]);

        return $id;
    }

    /** Ends the innermost group. */
    private function end(): void
    {
        $this->append(['type' => 'after', 'callId' => (string) array_pop($this->groups), 'endTime' => $this->now()]);
    }

    /** @param  array<string, mixed>  $params */
    private function event(string $method, array $params, ?Page $page = null): void
    {
        $this->append(['type' => 'event', 'time' => $this->now(), 'class' => 'BrowserContext', 'method' => $method, 'params' => $params, ...($page instanceof Page ? ['pageId' => $page->guid()] : [])]);
    }

    /**
     * A message of the console, as `_onConsoleMessage()`: each argument with its preview as
     * `renderPreview()` of Playwright writes it, and with its value if it is a primitive.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.consoleAPICalled`
     */
    private function console(Page $page, array $params): void
    {
        $args = [];

        foreach (is_array($params['args'] ?? null) ? $params['args'] : [] as $arg) {
            $arg = is_array($arg) ? $arg : [];
            $value = $arg['value'] ?? null;
            $properties = is_array($arg['preview'] ?? null) && is_array($arg['preview']['properties'] ?? null) ? $arg['preview']['properties'] : null;
            $preview = match (true) {
                is_string($value) => $value,
                array_key_exists('value', $arg) => (string) json_encode($value),
                self::text($arg, 'description') === 'Object' && $properties !== null => '{'.implode(', ', array_map(static fn (mixed $property): string => is_array($property) ? self::text($property, 'name').': '.(self::text($property, 'value') ?? 'undefined') : '', $properties)).'}',
                default => self::text($arg, 'description') ?? self::text($arg, 'type') ?? '',
            };
            $args[] = ['preview' => $preview, 'value' => $value];
        }

        $trace = is_array($params['stackTrace'] ?? null) ? $params['stackTrace'] : [];
        $frames = is_array($trace['callFrames'] ?? null) ? $trace['callFrames'] : [];
        $frame = is_array($frames[0] ?? null) ? $frames[0] : [];

        $this->append([
            'type' => 'console',
            'time' => $this->now(),
            'pageId' => $page->guid(),
            'messageType' => self::text($params, 'type') ?? 'log',
            'text' => implode(' ', array_column($args, 'preview')),
            'args' => $args,
            'location' => [
                'url' => self::text($frame, 'url') ?? '',
                'lineNumber' => is_int($frame['lineNumber'] ?? null) ? $frame['lineNumber'] : 0,
                'columnNumber' => is_int($frame['columnNumber'] ?? null) ? $frame['columnNumber'] : 0,
            ],
        ]);
    }

    /**
     * An error that reached the page, as `_onPageError()`.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.exceptionThrown`
     */
    private function pageError(Page $page, array $params): void
    {
        $details = is_array($params['exceptionDetails'] ?? null) ? $params['exceptionDetails'] : [];
        $exception = is_array($details['exception'] ?? null) ? $details['exception'] : null;
        $value = $exception['value'] ?? null;
        // As `getExceptionMessage()`: a thrown value without a description, such as `throw 'boom'`,
        // is its value, as `String()` of JavaScript writes it.
        $text = $exception === null ? self::text($details, 'text') ?? '' : self::text($exception, 'description') ?? match (true) {
            is_string($value) => $value,
            array_key_exists('value', $exception) => (string) json_encode($value),
            default => self::text($exception, 'unserializableValue') ?? 'undefined',
        };
        // As `exceptionToError()`: the lines before the stack are the name and the message.
        $lines = explode("\n", $text);
        $stackStart = array_find_key($lines, static fn (string $line): bool => str_starts_with($line, '    at'));
        $named = implode("\n", array_slice($lines, 0, $stackStart));
        $colon = strpos($named, ':');

        $this->event('pageError', [
            'error' => ['error' => [
                'message' => $colon === false || $colon + 2 > strlen($named) ? $named : substr($named, $colon + 2),
                'name' => $colon === false ? '' : substr($named, 0, $colon),
                'stack' => $stackStart === null ? '' : $text,
            ]],
            'location' => [
                'url' => self::text($details, 'url') ?? '',
                'line' => is_int($details['lineNumber'] ?? null) ? $details['lineNumber'] : 0,
                'column' => is_int($details['columnNumber'] ?? null) ? $details['columnNumber'] : 0,
            ],
        ], $page);
    }

    /**
     * A frame of the screencast, as `ScreencastTracingRecorder`: each frame near a call, else one in
     * 200 ms. PHP has no timer to hold the answer, so it goes at once, and a frame in between drops.
     *
     * @param  array<array-key, mixed>  $params  of `Page.screencastFrame`
     */
    private function frame(Page $page, array $params): void
    {
        $page->notify('Page.screencastFrameAck', ['sessionId' => $params['sessionId'] ?? 0]);
        $now = $this->now();

        if ($now < $this->unthrottledUntil || $now >= $this->lastFrame + self::THROTTLED_RATE) {
            $this->screencastFrame($page, $params, $now);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Page.screencastFrame` */
    private function screencastFrame(Page $page, array $params, float $now): void
    {
        $this->lastFrame = $now;
        $metadata = is_array($params['metadata'] ?? null) ? $params['metadata'] : [];
        $swap = $metadata['timestamp'] ?? null;
        $file = sprintf('screencast/%s-%d.jpeg', $page->guid(), floor(microtime(true) * 1_000));

        // As `_appendResource()`: a second frame in the same millisecond keeps the first file. The
        // frame goes to disk at once, so a long test does not hold its screencast in memory.
        if (! isset($this->resources[$file]) && Quietly::run(fn (): int|false => file_put_contents($this->directory.'/'.basename($file), (string) base64_decode(self::text($params, 'data') ?? '', true))) !== false) {
            $this->resources[$file] = $this->directory.'/'.basename($file);
        }

        $this->append([
            'type' => 'screencast-frame',
            'pageId' => $page->guid(),
            'file' => $file,
            'width' => is_int($metadata['deviceWidth'] ?? null) ? $metadata['deviceWidth'] : 0,
            'height' => is_int($metadata['deviceHeight'] ?? null) ? $metadata['deviceHeight'] : 0,
            'timestamp' => $now,
            'frameSwapWallTime' => is_int($swap) || is_float($swap) ? $swap * 1_000 : floor(microtime(true) * 1_000),
        ]);
    }

    /**
     * A snapshot of each frame of the page, as `captureSnapshot()` of `snapshotter.ts`, within the
     * time to the deadline, as `progress.race()`. A frame that fails gets a new history next time;
     * a snapshot never fails the call.
     */
    private function snapshot(Page $page, string $callId, string $phase, int $deadline): void
    {
        $left = static fn (): int => intdiv($deadline - hrtime(true), 1_000_000);
        $source = self::$snapshotter ??= (string) file_get_contents(__DIR__.'/snapshotter.js');
        [$mark, $capture] = [str_replace('%s', $source, self::MARK), str_replace('%s', $source, self::CAPTURE)];
        $removeNoScript = ($this->options['javaScriptEnabled'] ?? true) !== false;

        try {
            $frames = $page->frames()->all();
            $groups = [];

            foreach ($frames as $frame) {
                $id = $frame->id();

                try {
                    if (! isset($this->marked[$id]) && $left() > 0) {
                        Defaults::usingCallTimeout($left(), fn (): mixed => $frame->callOnOwner($mark, [$this->streamer, $removeNoScript, 'frame@'.$id]));
                        $this->marked[$id] = true;
                    }
                } catch (Throwable) {
                    // The next snapshot marks the frame again; until then its parent shows it empty.
                }

                $groups[isset($this->needsReset[$id]) ? 'history' : ($phase === 'before' ? 'targets' : '')][] = $frame;
            }

            foreach ($groups as $reset => $group) {
                $results = $left() > 0 ? Defaults::usingCallTimeout($left(), fn (): array => Frame::callEach($group, $capture, [$this->streamer, $removeNoScript, $reset === '' ? null : $reset], userGesture: false)) : [];

                foreach ($group as $index => $frame) {
                    $data = $results[$index] ?? null;
                    unset($this->needsReset[$frame->id()]);

                    if (is_array($data) && is_string($data['html'] ?? null)) {
                        $this->frameSnapshot($page, $frame, $callId, $phase, $data);
                    } else {
                        $this->needsReset[$frame->id()] = true;
                    }
                }
            }
        } catch (Throwable) {
            // The page or a frame went; its next snapshot starts a new history.
        }
    }

    /**
     * The event `frame-snapshot`, as `onFrameSnapshot()`; each style sheet that the page changed
     * goes to `resources/`, as `onSnapshotterBlob()`.
     *
     * @param  array<array-key, mixed>  $data  the answer of `captureSnapshot()`
     */
    private function frameSnapshot(Page $page, Frame $frame, string $callId, string $phase, array $data): void
    {
        $overrides = [];

        foreach (is_array($data['resourceOverrides'] ?? null) ? $data['resourceOverrides'] : [] as $override) {
            $override = is_array($override) ? $override : [];
            $content = $override['content'] ?? null;
            $overrides[] = ['url' => self::text($override, 'url') ?? '', ...(is_string($content) ? ['file' => $this->resource(sha1($content).'.css', $content)] : (is_int($content) ? ['ref' => $content] : []))];
        }

        $number = static fn (string $key): mixed => is_int($data[$key] ?? null) || is_float($data[$key] ?? null) ? $data[$key] : 0;
        $viewport = is_array($data['viewport'] ?? null) ? $data['viewport'] : [];
        $doctype = self::text($data, 'doctype');
        $this->append(['type' => 'frame-snapshot', 'snapshot' => [
            'callId' => $callId,
            'phase' => $phase,
            'pageId' => $page->guid(),
            'frameId' => 'frame@'.$frame->id(),
            'frameUrl' => self::text($data, 'url') ?? '',
            ...($doctype === null ? [] : ['doctype' => $doctype]),
            'viewport' => ['width' => $viewport['width'] ?? 0, 'height' => $viewport['height'] ?? 0],
            'timestamp' => $this->now(),
            'wallTime' => $number('wallTime'),
            'collectionTime' => $number('collectionTime'),
            'resourceOverrides' => $overrides,
            'isMainFrame' => $frame === $page->frames()->main(),
        ]], self::text($data, 'html'));
    }

    /**
     * Keeps the bytes as the file of the name in `resources/` of the ZIP, once, as
     * `_appendResource()`. The file goes to disk at once.
     *
     * @return string the name in the ZIP
     */
    private function resource(string $name, string $bytes): string
    {
        $file = 'resources/'.$name;

        if (! isset($this->resources[$file]) && Quietly::run(fn (): int|false => file_put_contents($this->directory.'/'.$name, $bytes)) !== false) {
            $this->resources[$file] = $this->directory.'/'.$name;
        }

        return $file;
    }

    /**
     * Keeps the bytes as `resource()` does, for a body of `trace.network`.
     *
     * @return string|null the name in the ZIP, or null while the file could not be written
     */
    private function storedResource(string $name, string $bytes): ?string
    {
        $file = $this->resource($name, $bytes);

        return isset($this->resources[$file]) ? $file : null;
    }

    /**
     * Appends the line of JSON to the file of the name in `resources/` of the ZIP, as
     * `onContentBlobAppend()`. The line goes to disk at once.
     *
     * @param  array<string, mixed>  $line
     * @return string|null the name in the ZIP, or null while the file could not be written
     */
    private function appendResource(string $name, array $line): ?string
    {
        $file = 'resources/'.$name;

        if (Quietly::run(fn (): int|false => file_put_contents($this->directory.'/'.$name, $this->json($line)."\n", FILE_APPEND)) !== false) {
            $this->resources[$file] = $this->directory.'/'.$name;
        }

        return isset($this->resources[$file]) ? $file : null;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  string|null  $html  the HTML of a snapshot as JSON, which goes last into `snapshot`
     */
    private function append(array $event, ?string $html = null): void
    {
        // An empty object of JSON, not an empty list.
        foreach (['params', 'options'] as $key) {
            if (($event[$key] ?? null) === []) {
                $event[$key] = new stdClass;
            }
        }

        $json = $this->json($event);

        // A call after the end of the trace, and an event that cannot be written, count for nothing.
        Quietly::run(fn (): int|false|null => $this->events?->fwrite(($html === null ? $json : substr($json, 0, -2).',"html":'.$html.'}}')."\n"));
    }

    /**
     * A value that JSON cannot carry, such as INF, becomes 0.
     *
     * @param  array<string, mixed>  $event
     */
    private function json(array $event): string
    {
        return (string) json_encode($event, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Milliseconds of a monotonic clock to the microsecond, as `monotonicTime()`. */
    private function now(): float
    {
        return floor(hrtime(true) / 1_000) / 1_000;
    }
}
