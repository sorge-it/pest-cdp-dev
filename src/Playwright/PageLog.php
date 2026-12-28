<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * The messages of the console and the errors of a page, in each of its frames and dedicated
 * workers, as `Page` of Playwright keeps the last ones of each.
 *
 * @internal
 *
 * @phpstan-type Message array{type: string, text: string, args: list<array{preview: string, value: mixed, handle: ?Handle}>, worker: ?WorkerThread, location: array{url: string, lineNumber: int, columnNumber: int}, timestamp: float}
 * @phpstan-type Error array{error: array{message: string, name: string, stack: string}, location: array{url: string, line: int, column: int}}
 */
final class PageLog
{
    private const int LIMIT = 200;

    /** @var list<Message> */
    private array $messages = [];

    /** @var list<Error> */
    private array $errors = [];

    /** The number of messages from before the current document. */
    private int $oldMessages = 0;

    private int $oldErrors = 0;

    /** @var list<Closure(Message): void> */
    private array $onMessage = [];

    /** @var list<Closure(Error): void> */
    private array $onError = [];

    /**
     * Reads the messages, the errors and the documents of the page from each of its sessions.
     *
     * @param  Closure(string, array<array-key, mixed>): ?Handle  $handle  makes the handle of a value in the frame of the id, by its `RemoteObject`
     * @param  Closure(string): ?WorkerThread  $worker  finds the worker of the session
     */
    public function __construct(FrameManager $frames, private readonly Closure $handle, private readonly Closure $worker)
    {
        $frames->on('Runtime.consoleAPICalled', $this->console(...));
        $frames->on('Log.entryAdded', $this->entry(...));
        $frames->on('Runtime.exceptionThrown', $this->exception(...));
        $frames->on('Page.frameNavigated', function (array $params): void {
            // The frame without a parent is the main one, so the page has a new document.
            if (is_array($params['frame'] ?? null) && ! isset($params['frame']['parentId'])) {
                $this->oldMessages = count($this->messages);
                $this->oldErrors = count($this->errors);
            }
        });
    }

    /**
     * As `serializeConsoleMessage()`: an argument is the guid of its handle, and the text shows an
     * element with its tag, once the page has told it. The server of Playwright reads that of `debug`
     * before the tag is there.
     *
     * @param  Message  $message
     * @return array<string, mixed>
     */
    public static function serialize(array $message): array
    {
        $previews = array_map(static fn (array $argument): string => $argument['handle'] instanceof Element ? $argument['handle']->preview() : $argument['preview'], $message['args']);

        return [
            ...array_diff_key($message, ['worker' => true]),
            'text' => $previews === [] || $message['type'] === 'debug' ? $message['text'] : implode(' ', $previews),
            // The value of a frame or of a worker that has gone names nothing.
            'args' => array_map(static fn (array $argument): array => ['guid' => $argument['handle']?->guid() ?? 'handle@'.$argument['preview']], $message['args']),
            ...($message['worker'] instanceof WorkerThread ? ['worker' => ['guid' => $message['worker']->guid()]] : []),
        ];
    }

    /**
     * The message of a call of `console`.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.consoleAPICalled`
     * @param  (Closure(array<array-key, mixed>): ?Handle)|null  $handle  makes the handle of an argument; null for that of the worker
     * @return Message
     */
    public static function ofConsole(array $params, ?WorkerThread $worker, ?Closure $handle = null): array
    {
        $args = array_map(static fn (array $argument): array => [
            'preview' => self::preview($argument),
            'value' => $argument['value'] ?? null,
            'handle' => $handle instanceof Closure ? $handle($argument) : $worker?->handle($argument),
        ], array_values(array_filter(is_array($params['args'] ?? null) ? $params['args'] : [], is_array(...))));

        return [
            'type' => self::text($params, 'type') ?? 'log',
            'text' => implode(' ', array_column($args, 'preview')),
            'args' => $args,
            'worker' => $worker,
            'location' => self::location($params),
            'timestamp' => self::timestamp($params),
        ];
    }

    /**
     * The text of a value, as `renderPreview()`.
     *
     * @param  array<array-key, mixed>  $remote  a `RemoteObject`
     */
    public static function preview(array $remote): string
    {
        $value = $remote['value'] ?? null;
        $preview = is_array($remote['preview'] ?? null);
        $number = self::text($remote, 'unserializableValue');

        return match (true) {
            is_string($value) => $value,
            // A number: the text of JavaScript, such as `1e+21`.
            array_key_exists('value', $remote) => self::text($remote, 'description') ?? (string) json_encode($value),
            // As `parseUnserializableValue()`, which does not know a `BigInt`.
            $number !== null => match ($number) {
                'NaN', 'Infinity', '-Infinity' => $number,
                '-0' => '0',
                default => 'undefined',
            },
            ($remote['subtype'] ?? null) === 'node' => 'JSHandle@node',
            $preview && self::text($remote, 'description') === 'Object' => '{'.implode(', ', array_map(static fn (array $property): string => self::text($property, 'name').': '.(self::text($property, 'value') ?? 'undefined'), self::properties($remote))).'}',
            $preview && ($remote['subtype'] ?? null) === 'array' => self::sparseArray(self::properties($remote)),
            default => self::text($remote, 'description') ?? self::text($remote, 'type') ?? '',
        };
    }

    /**
     * Calls the listeners with each message and each error from here on.
     *
     * @param  Closure(Message): void  $message
     * @param  Closure(Error): void  $error
     */
    public function listen(Closure $message, Closure $error): void
    {
        $this->onMessage[] = $message;
        $this->onError[] = $error;
    }

    /**
     * @param  bool  $all  false for those of the current document of the page
     * @return list<Message>
     */
    public function messages(bool $all): array
    {
        return array_slice($this->messages, $all ? 0 : $this->oldMessages);
    }

    /**
     * @param  bool  $all  false for those of the current document of the page
     * @return list<Error>
     */
    public function errors(bool $all): array
    {
        return array_slice($this->errors, $all ? 0 : $this->oldErrors);
    }

    public function clearMessages(): void
    {
        [$this->messages, $this->oldMessages] = [[], 0];
    }

    public function clearErrors(): void
    {
        [$this->errors, $this->oldErrors] = [[], 0];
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
     * The items of an array with the number of the empty ones between them, as
     * `sparseArrayToString()`.
     *
     * @param  list<array<array-key, mixed>>  $properties
     */
    private static function sparseArray(array $properties): string
    {
        $items = [];

        foreach ($properties as $property) {
            $name = self::text($property, 'name') ?? '';

            if (ctype_digit($name)) {
                $items[(int) $name] = self::text($property, 'value') ?? 'undefined';
            }
        }

        ksort($items);
        $tokens = [];
        $last = -1;

        foreach ($items as $index => $value) {
            $empty = $index - $last - 1;
            $tokens = [...$tokens, ...($empty === 0 ? [] : [$empty === 1 ? 'empty' : 'empty x '.$empty]), $value];
            $last = $index;
        }

        return '['.implode(', ', $tokens).']';
    }

    /**
     * The properties of the preview of a `RemoteObject`.
     *
     * @param  array<array-key, mixed>  $object
     * @return list<array<array-key, mixed>>
     */
    private static function properties(array $object): array
    {
        $preview = is_array($object['preview'] ?? null) ? $object['preview'] : [];

        return array_values(array_filter(is_array($preview['properties'] ?? null) ? $preview['properties'] : [], is_array(...)));
    }

    /**
     * The innermost call of the stack of the event, as `stackTraceToLocation()`.
     *
     * @param  array<array-key, mixed>  $event
     * @return array{url: string, lineNumber: int, columnNumber: int}
     */
    private static function location(array $event): array
    {
        $trace = is_array($event['stackTrace'] ?? null) ? $event['stackTrace'] : [];
        $frames = is_array($trace['callFrames'] ?? null) ? $trace['callFrames'] : [];
        $frame = is_array($frames[0] ?? null) ? $frames[0] : [];

        return ['url' => self::text($frame, 'url') ?? '', 'lineNumber' => self::integer($frame, 'lineNumber'), 'columnNumber' => self::integer($frame, 'columnNumber')];
    }

    /** @param  array<array-key, mixed>  $values */
    private static function integer(array $values, string $key): int
    {
        return is_int($values[$key] ?? null) ? $values[$key] : 0;
    }

    /** @param  array<array-key, mixed>  $values */
    private static function timestamp(array $values): float
    {
        return is_numeric($values['timestamp'] ?? null) ? (float) $values['timestamp'] : 0.0;
    }

    /**
     * Drops the first tenth once the list is over the limit, as `ensureArrayLimit()`.
     *
     * @template T
     *
     * @param  list<T>  $entries
     *
     * @param-out list<T>  $entries
     *
     * @return int the number of entries that went
     */
    private function limit(array &$entries): int
    {
        return count($entries) > self::LIMIT ? count(array_splice($entries, 0, intdiv(self::LIMIT, 10))) : 0;
    }

    /**
     * A call of `console`, as `_onConsoleAPI()`.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.consoleAPICalled`, with the `frameId` of `FrameManager`
     */
    private function console(array $params): void
    {
        $frame = self::text($params, 'frameId');
        $worker = $frame === null ? ($this->worker)(self::text($params, 'sessionId') ?? '') : null;

        $this->message(self::ofConsole($params, $worker, $frame === null ? null : fn (array $argument): ?Handle => ($this->handle)($frame, $argument)));
    }

    /**
     * A message of the browser itself, such as a request that failed, as `_onLogEntryAdded()`. That
     * of a worker comes as an event of its console.
     *
     * @param  array<array-key, mixed>  $params  of `Log.entryAdded`
     */
    private function entry(array $params): void
    {
        $entry = is_array($params['entry'] ?? null) ? $params['entry'] : [];

        if (($entry['source'] ?? null) !== 'worker') {
            $this->message([
                'type' => self::text($entry, 'level') ?? '',
                'text' => self::text($entry, 'text') ?? '',
                'args' => [],
                'worker' => null,
                'location' => ['url' => self::text($entry, 'url') ?? '', 'lineNumber' => self::integer($entry, 'lineNumber'), 'columnNumber' => 0],
                'timestamp' => self::timestamp($entry),
            ]);
        }
    }

    /**
     * An error that reached the page, as `exceptionToError()`: the lines before the stack are the
     * name and the message.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.exceptionThrown`
     */
    private function exception(array $params): void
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
        $lines = explode("\n", $text);
        $stackStart = array_find_key($lines, static fn (string $line): bool => str_starts_with($line, '    at'));
        $named = implode("\n", array_slice($lines, 0, $stackStart));
        $colon = strpos($named, ':');
        // A `name` of the error itself goes before that of its class.
        $own = array_find(self::properties($exception ?? []), static fn (array $property): bool => ($property['name'] ?? null) === 'name');
        $location = self::location($details);
        $error = [
            'error' => [
                'message' => $colon === false || $colon + 2 > strlen($named) ? $named : substr($named, $colon + 2),
                'name' => $own === null ? ($colon === false ? '' : substr($named, 0, $colon)) : self::text($own, 'value') ?? 'Error',
                'stack' => $stackStart === null ? '' : $text,
            ],
            'location' => ['url' => $location['url'], 'line' => $location['lineNumber'], 'column' => $location['columnNumber']],
        ];
        $this->errors[] = $error;
        $this->oldErrors = max(0, $this->oldErrors - $this->limit($this->errors));

        foreach ($this->onError as $listener) {
            $listener($error);
        }
    }

    /** @param  Message  $message */
    private function message(array $message): void
    {
        $this->messages[] = $message;
        $this->oldMessages = max(0, $this->oldMessages - $this->limit($this->messages));

        foreach ($this->onMessage as $listener) {
            $listener($message);
        }
    }
}
