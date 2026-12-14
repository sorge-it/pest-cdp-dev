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
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Files;
use SorgeIt\PestPluginBrowserCdp\Support\Trace;
use SplFileInfo;
use SplFileObject;
use SplTempFileObject;
use stdClass;
use Throwable;

/**
 * The trace of a context in the format 10 of Playwright, as `tracing.ts` 1.65.1 records it with a
 * screencast: the calls of the protocol, the groups of the test, the log, the console, the events
 * and the frames.
 *
 * @internal
 */
final class Tracing
{
    private const int VERSION = 10;

    /**
     * The milliseconds between two frames of the screencast while no call runs, as `throttledRate`.
     */
    private const int THROTTLED_RATE = 200;

    /**
     * The milliseconds after the start and the end of a call in which each frame counts, as
     * `unthrottleDuration`.
     */
    private const int UNTHROTTLE_DURATION = 500;

    /**
     * The traces that record, in the order their contexts opened.
     *
     * @var list<self>
     */
    private static array $recording = [];

    /**
     * The number of the last call or group, for the ids of the process.
     */
    private static int $ordinal = 0;

    /**
     * Where the temporary directory of each trace goes; empty for that of the system. A test sets
     * a path that cannot be written.
     */
    private static string $temporary = '';

    /**
     * The path of the ZIP if the test fails; null once the trace has stopped.
     */
    private ?string $path;

    /**
     * The directory of the files of the trace until it stops, as `tracesDir` of Playwright.
     */
    private readonly string $directory;

    /**
     * The events, each as a line of JSON; null once the trace has stopped.
     */
    private ?SplFileObject $events;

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
     * The frames of PHP of each call and group, by its id.
     *
     * @var array<string, list<array{file: string, line: int, function: string}>>
     */
    private array $stacks = [];

    /**
     * Until when each frame of the screencast counts, in the milliseconds of `now()`.
     */
    private float $unthrottledUntil = 0.0;

    private float $lastFrame = 0.0;

    /**
     * @param  array<string, mixed>  $options  of the context, as `ContextOptions::context()` gives them
     */
    private function __construct(string $title, private readonly array $options)
    {
        $this->path = Trace::path($title, count(self::$recording));
        $this->directory = (self::$temporary === '' ? sys_get_temp_dir() : self::$temporary).'/cdp-trace-'.bin2hex(random_bytes(8));

        try {
            Files::directoryOf($this->directory.'/trace.trace');
            $this->events = new SplFileObject($this->directory.'/trace.trace', 'wb');
        } catch (RuntimeException) {
            Files::remove($this->directory);

            throw new BrowserException(sprintf('The trace of the test could not be started: its temporary directory %s could not be written.', $this->directory));
        }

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
                'viewport' => $options['viewport'] ?? null,
                'deviceScaleFactor' => $options['deviceScaleFactor'] ?? null,
                'isMobile' => $options['isMobile'] ?? null,
                'userAgent' => $options['userAgent'] ?? null,
            ], static fn (mixed $value): bool => $value !== null),
            'sdkLanguage' => 'javascript',
            'testIdAttributeName' => 'data-testid',
        ]);
    }

    /**
     * Starts the trace of a context, named after the test, as `tracingStart` and
     * `tracingStartChunk` of 5.3.0.
     *
     * @param  array<string, mixed>  $options  of the context
     */
    public static function start(string $title, array $options): self
    {
        $tracing = new self($title, $options);
        self::$recording[] = $tracing;

        return $tracing;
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
     * The path where the trace goes if the test fails, or null once it has stopped.
     */
    public function path(): ?string
    {
        return $this->path;
    }

    /**
     * Records the call as an action, as `onBeforeCall()` and `onAfterCall()`.
     *
     * @template T
     *
     * @param  string  $class  the class of the protocol, such as `Frame`
     * @param  string  $method  the method of the protocol, such as `click`
     * @param  array<string, mixed>  $params  the parameters as 5.3.0 sends them
     * @param  Closure(): T  $call
     * @return T
     */
    public function call(string $class, string $method, array $params, Closure $call): mixed
    {
        if ($this->call !== null) {
            return $call();
        }

        $id = $this->begin(['class' => $class, 'method' => $method, 'params' => [...$params, 'timeout' => $params['timeout'] ?? Defaults::callTimeout()]]);
        $this->call = $id;
        $error = null;

        try {
            return $call();
        } catch (Throwable $throwable) {
            $error = ['message' => $throwable->getMessage(), 'name' => $throwable instanceof TimeoutException ? 'TimeoutError' : 'Error'];

            throw $throwable;
        } finally {
            $this->call = null;
            $this->unthrottledUntil = $this->now() + self::UNTHROTTLE_DURATION;
            $this->append(['type' => 'after', 'callId' => $id, 'endTime' => $this->now(), ...($error === null ? [] : ['error' => $error])]);
        }
    }

    /**
     * Groups the calls of the callback under the name, with the file and the line of the test, as
     * `group()` and `groupEnd()`.
     *
     * @template T
     *
     * @param  array{file: string, line: int}|null  $location
     * @param  Closure(): T  $callback
     * @return T
     */
    public function group(string $name, ?array $location, Closure $callback): mixed
    {
        $this->groups[] = $this->begin([
            'title' => $name,
            'class' => 'Tracing',
            'method' => 'tracingGroup',
            'params' => [],
            ...($location === null ? [] : ['stack' => [['file' => $location['file'], 'line' => $location['line'], 'column' => 0]]]),
        ]);

        try {
            return $callback();
        } finally {
            $this->end();
        }
    }

    /**
     * Adds the line to the log of the call that runs, as `onCallLog()`.
     */
    public function log(string $message): void
    {
        if ($this->call !== null) {
            $this->append(['type' => 'log', 'callId' => $this->call, 'time' => $this->now(), 'message' => $message]);
        }
    }

    /**
     * Records the page from its start: the event `page`, its console, its errors and its
     * screencast, as `onPageOpen()` and `_startScreencastInPage()`.
     */
    public function onPageOpen(Page $page): void
    {
        $this->event('page', ['pageId' => $page->guid()]);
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
        $entries = [
            'trace.trace' => new SplFileInfo($this->directory.'/trace.trace'),
            'trace.network' => new SplTempFileObject,
            ...array_map(static fn (string $file): SplFileInfo => new SplFileInfo($file), $this->resources),
        ];
        $stacks = $this->stacks;
        // The context may live on after its test; the trace does not.
        [$this->path, $this->events, $this->resources, $this->stacks] = [null, null, [], []];

        try {
            if (! $save || $path === null) {
                return null;
            }

            Trace::save($path, $entries, $stacks);

            return $path;
        } finally {
            Files::remove($this->directory);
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

    /**
     * Ends the innermost group.
     */
    private function end(): void
    {
        $this->append(['type' => 'after', 'callId' => (string) array_pop($this->groups), 'endTime' => $this->now()]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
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

    /**
     * @param  array<array-key, mixed>  $params  of `Page.screencastFrame`
     */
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
     * @param  array<string, mixed>  $event
     */
    private function append(array $event): void
    {
        // An empty object of JSON, not an empty list.
        foreach (['params', 'options'] as $key) {
            if (($event[$key] ?? null) === []) {
                $event[$key] = new stdClass;
            }
        }

        // A value that JSON cannot carry, such as INF, becomes 0. A call after the end of the trace,
        // and an event that cannot be written, count for nothing.
        Quietly::run(fn (): int|false|null => $this->events?->fwrite(json_encode($event, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION)."\n"));
    }

    /**
     * Milliseconds of a monotonic clock to the microsecond, as `monotonicTime()`.
     */
    private function now(): float
    {
        return floor(hrtime(true) / 1_000) / 1_000;
    }
}
