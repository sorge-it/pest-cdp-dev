<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use stdClass;

/**
 * One call of a method of `BrowserContext` of the protocol of Playwright 1.65.1, for
 * `Client::execute()`. The parameters go through the validator in the order of the scheme, before
 * the call goes into the trace.
 *
 * @internal
 */
final readonly class ContextCalls
{
    /** The milliseconds from the epoch to the first and to the last `Date` of JavaScript. */
    private const float MAX_TIME = 8.64e15;

    /**
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference  the object that a value names, by the path of the value and the type
     */
    public function __construct(
        private Context $context,
        private string $method,
        private array $params,
        private Closure $reference,
    ) {}

    /** @return array<string, mixed>|null the result of the protocol; null for a method that is not one of them */
    public function result(): ?array
    {
        $context = $this->context;
        $clock = $context->clock();
        $credentials = $context->credentials();

        return match ($this->method) {
            'addCookies' => $this->done($context->addCookies(...), $this->array('cookies', ContextOptions::cookie(...))),
            'addInitScript' => $this->addInitScript(),
            'clearCookies' => $this->done($context->clearCookies(...), $this->filters()),
            'clearPermissions' => $this->done($context->clearPermissions(...)),
            'clockFastForward' => $this->moveClock($clock->fastForward(...)),
            'clockInstall' => $this->setClock($context->clock()->install(...)),
            'clockPauseAt' => $this->setClock(static fn (?float $time) => $clock->pauseAt($time ?? 0.0)),
            'clockResume' => $this->done($clock->resume(...)),
            'clockRunFor' => $this->moveClock($clock->runFor(...)),
            'clockSetFixedTime' => $this->setClock(static fn (?float $time) => $clock->setFixedTime($time ?? 0.0)),
            'clockSetSystemTime' => $this->setClock(static fn (?float $time) => $clock->setSystemTime($time ?? 0.0)),
            'close' => $this->close(),
            'cookies' => $this->cookies(),
            'createTempFiles' => $this->createTempFiles(),
            'credentialsCreate' => $this->createCredential(),
            'credentialsDelete' => $this->done($credentials->delete(...), $this->required('id')),
            'credentialsGet' => $this->credentials(),
            'credentialsInstall' => $this->done($credentials->inject(...)),
            'exposeConsoleApi' => $this->exposeConsoleApi(),
            'grantPermissions' => $this->done($context->grantPermissions(...), $this->array('permissions', Validator::string(...)), $this->string('origin')),
            'newCDPSession' => $this->newCdpSession(),
            'newPage' => ['page' => ['guid' => $this->run(static fn (): string => $context->newPage()->guid())]],
            // As the server of Playwright, whose debugger pauses the test.
            'pause' => $this->done(static fn (): null => null),
            'registerSelectorEngine' => $this->registerSelectorEngine(),
            'setExtraHTTPHeaders' => $this->done($context->setExtraHttpHeaders(...), $this->array('headers', ContextOptions::nameValue(...))),
            'setGeolocation' => $this->done($context->setGeolocation(...), $this->optional('geolocation', ContextOptions::geolocation(...))),
            'setHTTPCredentials' => $this->setHttpCredentials(),
            'setOffline' => $this->done($context->setOffline(...), Validator::required($this->params, 'offline', '', 'boolean', Validator::boolean(...))),
            'setStorageState' => $this->done($context->replaceStorageState(...), $this->optional('storageState', ContextOptions::storageState(...)) ?? []),
            'setTestIdAttributeName' => $this->setTestIdAttributeName(),
            'showRecorder' => $this->showRecorder(),
            'startRecording' => $this->startRecording(),
            'stopRecording' => $this->stopRecording(),
            'storageState' => $this->storageState(),
            default => null,
        };
    }

    private function required(string $key): string
    {
        return Validator::required($this->params, $key, '', 'string', Validator::string(...));
    }

    /**
     * @template T
     *
     * @param  callable(mixed, string): T  $check
     * @return T|null
     */
    private function optional(string $key, callable $check): mixed
    {
        return Validator::optional($this->params, $key, '', $check);
    }

    private function string(string $key): ?string
    {
        return $this->optional($key, Validator::string(...));
    }

    private function boolean(string $key): bool
    {
        return $this->optional($key, Validator::boolean(...)) ?? false;
    }

    /**
     * @template T
     *
     * @param  callable(mixed, string): T  $item
     * @return list<T>
     */
    private function array(string $key, callable $item): array
    {
        return Validator::required($this->params, $key, '', 'array', static fn (mixed $value, string $path): array => Validator::array($value, $path, $item));
    }

    /**
     * Runs the call as the method in the trace.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function run(Closure $call): mixed
    {
        return $this->context->tracing()->call(null, 'BrowserContext', $this->method, $this->params, fn (): mixed => $this->context->callOfTest($call));
    }

    /**
     * The call without a result, with its arguments, which are checked before it runs.
     *
     * @return array<string, mixed>
     */
    private function done(Closure $call, mixed ...$arguments): array
    {
        $this->run(static fn (): mixed => $call(...$arguments));

        return [];
    }

    /** @return array<string, mixed> */
    private function addInitScript(): array
    {
        $source = $this->required('source');

        return ['disposable' => ['guid' => $this->run(fn (): string => $this->context->addPageScript($source)->guid())]];
    }

    /** @return array<string, mixed> */
    private function cookies(): array
    {
        $urls = $this->array('urls', Validator::string(...));

        return ['cookies' => $this->run(fn (): array => $this->context->cookies($urls))];
    }

    /** @return array<string, mixed> */
    private function credentials(): array
    {
        [$rpId, $id] = [$this->string('rpId'), $this->string('id')];

        return ['credentials' => $this->run(fn (): array => $this->context->credentials()->get($rpId, $id))];
    }

    /** @return array<string, mixed> */
    private function storageState(): array
    {
        [$indexedDB, $opfs, $credentials] = [$this->boolean('indexedDB'), $this->boolean('opfs'), $this->boolean('credentials')];

        return $this->run(fn (): array => $this->context->storageState($indexedDB, $opfs, $credentials));
    }

    /** @return array<string, mixed> */
    private function close(): array
    {
        $this->string('reason');

        return $this->done($this->context->close(...));
    }

    /**
     * As `parseClearCookiesParams()`: a pattern needs its source and its flags, and goes before a
     * text.
     *
     * @return array<string, string|array{source: string, flags: string}>
     */
    private function filters(): array
    {
        $filters = [];

        foreach (['name', 'domain', 'path'] as $field) {
            [$text, $source, $flags] = [$this->string($field), $this->string($field.'RegexSource'), $this->string($field.'RegexFlags')];
            $filters[$field] = $source !== null && $flags !== null ? ['source' => $source, 'flags' => $flags] : $text;
        }

        return array_filter($filters, static fn (array|string|null $filter): bool => $filter !== null);
    }

    /** @return array<string, mixed> */
    private function createCredential(): array
    {
        $credential = [
            'rpId' => $this->required('rpId'),
            'id' => $this->string('id') ?? '',
            'userHandle' => $this->string('userHandle') ?? '',
            'privateKey' => $this->string('privateKey') ?? '',
            'publicKey' => $this->string('publicKey') ?? '',
            'signCount' => $this->optional('signCount', Validator::integer(...)),
        ];

        return ['credential' => $this->run(fn (): array => $this->context->credentials()->create($credential))];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function createTempFiles(): array
    {
        $root = $this->string('rootDirName') ?? '';
        $items = $this->array('items', static function (mixed $value, string $path): array {
            $item = Validator::object($value, $path);

            return [Validator::required($item, 'name', $path, 'string', Validator::string(...)), Validator::optional($item, 'lastModifiedMs', $path, Validator::float(...))];
        });
        $directory = $this->context->makeUploads();
        $rootDirectory = $root === '' ? null : WritableStream::directory(WritableStream::resolve($directory, basename($root)));
        $streams = array_map(static fn (array $item): WritableStream => WritableStream::file($rootDirectory?->path() ?? $directory, ...$item), $items);

        foreach (array_filter([$rootDirectory, ...$streams]) as $stream) {
            $this->context->events()->add($stream, $this->context->guid(), []);
        }

        return [
            ...$rootDirectory instanceof WritableStream ? ['rootDir' => ['guid' => $rootDirectory->guid()]] : [],
            'writableStreams' => array_map(static fn (WritableStream $stream): array => ['guid' => $stream->guid()], $streams),
        ];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function exposeConsoleApi(): array
    {
        $this->context->exposeConsole();

        return [];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function showRecorder(): array
    {
        $options = function (string $key): array {
            $value = $this->params[$key] ?? null;

            return is_array($value) || $value instanceof stdClass ? Validator::object($value, $key) : [];
        };
        // In the order of the validator, which takes any options.
        $settings = [
            'language' => $this->string('language'),
            'mode' => $this->optional('mode', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['inspecting', 'recording'])),
            'pauseOnNextStatement' => $this->boolean('pauseOnNextStatement'),
            'testIdAttributeName' => $this->string('testIdAttributeName'),
            'launchOptions' => $options('launchOptions'),
            'contextOptions' => $options('contextOptions'),
            'device' => $this->string('device'),
            'saveStorage' => $this->string('saveStorage'),
            'outputFile' => $this->string('outputFile'),
            'handleSIGINT' => $this->boolean('handleSIGINT'),
            'omitCallTracking' => $this->boolean('omitCallTracking'),
        ];
        $this->context->recorder()->show($settings);

        return [];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function startRecording(): array
    {
        $this->context->recorder()->start($this->string('language'));

        return [];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function stopRecording(): array
    {
        $this->context->recorder()->stop();

        return [];
    }

    /** @return array<string, mixed> */
    private function newCdpSession(): array
    {
        $page = $this->optional('page', fn (mixed $value, string $path): object => ($this->reference)($value, $path, 'Page'));
        $frame = $this->optional('frame', fn (mixed $value, string $path): object => ($this->reference)($value, $path, 'Frame'));

        return ['session' => ['guid' => $this->run(fn (): string => $this->context->newCdpSession(match (true) {
            $page instanceof Page && $frame === null => $page->frames()->main(),
            $frame instanceof Frame && $page === null => $frame,
            default => throw new BrowserException('CDP session must be initiated with either Page or Frame, not none or both'),
        })->guid())]];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function registerSelectorEngine(): array
    {
        $engine = Validator::required($this->params, 'selectorEngine', '', 'object', ContextOptions::selectorEngine(...));
        $this->context->registerSelectorEngine($engine);

        return [];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function setTestIdAttributeName(): array
    {
        $this->context->setTestIdAttributeName($this->required('testIdAttributeName'));

        return [];
    }

    /** @return array<string, mixed> */
    private function setHttpCredentials(): array
    {
        $credentials = $this->optional('httpCredentials', static fn (mixed $value, string $path): array => Validator::array($value, $path, ContextOptions::httpCredentials(...)));

        return $this->done($this->context->setHttpCredentials(...), $credentials ?? []);
    }

    /**
     * Sets the clock to the time of the parameters, as `parseTime()`: a text goes before a number.
     *
     * @param  Closure(float|null): void  $set  gets null without either
     * @return array<string, mixed>
     */
    private function setClock(Closure $set): array
    {
        $number = $this->optional('timeNumber', Validator::float(...));
        $text = $this->string('timeString');

        return $this->done(function () use ($set, $number, $text): void {
            $time = match (true) {
                $text === '' => 0.0,
                $text !== null => $this->context->parseTime($text),
                default => $number,
            };

            if ($time !== null && abs($time) > self::MAX_TIME) {
                throw new BrowserException(sprintf('Invalid date: %.0F', $time));
            }

            $set($time);
        });
    }

    /**
     * Moves the clock on by the time of the parameters, as `parseTicks()`: a text, such as `01:30`,
     * goes before a number.
     *
     * @param  Closure(float): void  $move
     * @return array<string, mixed>
     */
    private function moveClock(Closure $move): array
    {
        $number = $this->optional('ticksNumber', Validator::float(...));
        $text = $this->string('ticksString');

        return $this->done(static function () use ($move, $number, $text): void {
            if ($text === null || $text === '') {
                $move($text === '' ? 0.0 : $number ?? 0.0);

                return;
            }

            if (preg_match('/^(\d\d:){0,2}\d\d?$/D', $text) !== 1) {
                throw new BrowserException("Clock only understands numbers, 'mm:ss' and 'hh:mm:ss'");
            }

            $seconds = 0;

            foreach (explode(':', $text) as $part) {
                $seconds = $seconds * 60 + ((int) $part < 60 ? (int) $part : throw new BrowserException('Invalid time '.$text));
            }

            $move($seconds * 1_000.0);
        });
    }
}
