<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: translated from TypeScript; sources in THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Support\JavaScriptSerializer;

/**
 * Code of a test for the world where the page runs, as `evaluateExpression()` of Playwright runs it:
 * a function gets the subject, if there is one, and the argument, which may hold handles.
 *
 * @internal
 */
final class Evaluation
{
    /** The function of `evaluation.js`, read once for the process. */
    private static ?string $source = null;

    /**
     * @param  bool|null  $isFunction  null for code that is a function if its value is one
     * @param  list<Handle>|null  $handles  those that the argument, then a `SerializedValue`, names by their index; null for an argument of PHP
     */
    public function __construct(
        private readonly string $expression,
        private readonly mixed $argument = null,
        private readonly ?bool $isFunction = null,
        private readonly ?array $handles = null,
    ) {}

    /**
     * The code of the parameters `expression`, `isFunction` and `arg`.
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference  finds the object that a value names
     */
    public static function from(array $params, Closure $reference): self
    {
        $expression = Validator::required($params, 'expression', '', 'string', Validator::string(...));
        $isFunction = Validator::optional($params, 'isFunction', '', Validator::boolean(...));
        [$argument, $handles] = Validator::required($params, 'arg', '', 'object', static fn (mixed $value, string $path): array => SerializedValue::argument($value, $path, $reference));

        return new self($expression, $argument, $isFunction, $handles);
    }

    /** The value of the handle, a `SerializedValue`, as `jsonValue()` of Playwright. */
    public static function json(Element|JSHandle $handle): mixed
    {
        $page = $handle->page();

        return ($handle instanceof JSHandle ? $handle->primitive() : null)
            ?? Script::decode(self::callOn($handle, sprintf('(value) => (%s)(value)', JavaScriptSerializer::SERIALIZE), [])['value'] ?? null, $page->frame()->url());
    }

    /**
     * Calls the function where the page runs, with the value of the handle and the arguments.
     *
     * @param  list<array<string, mixed>>  $arguments  each a `CallArgument` of CDP
     * @param  bool  $byValue  false for an object of the page as the answer
     * @return array<array-key, mixed> the `RemoteObject` of the answer
     */
    public static function callOn(Element|JSHandle $handle, string $function, array $arguments, bool $byValue = true): array
    {
        $frame = $handle->page()->frame();
        $handle->assertAlive();

        try {
            return $frame->callWithObjects($function, [$handle->argument($frame, false), ...$arguments], $byValue);
        } catch (BrowserException $browserException) {
            // The document can go during the call: then the browser may name only the world.
            $handle->assertAlive();

            throw preg_match(Frame::DOCUMENT_LEFT, $browserException->getMessage()) === 1 ? $frame->left($browserException) : $browserException;
        }
    }

    /** The value of the code, a `SerializedValue`, once a promise has it. */
    public function value(Page $page, Element|JSHandle|null $subject = null): mixed
    {
        return Script::decode($this->call($page, $subject, ['asJson' => true])['value'] ?? null, $page->frame()->url());
    }

    /** The value of the code, once a promise has it, which stays in the page. */
    public function handle(Page $page, Element|JSHandle|null $subject = null): Handle
    {
        return $page->handle($this->remote($page, $subject));
    }

    /** @return array<array-key, mixed> the `RemoteObject` of the value */
    public function remote(Page $page, Element|JSHandle|null $subject = null): array
    {
        return $this->call($page, $subject, [], false);
    }

    /** The value of the code in the worker, as `value()`. */
    public function valueIn(WorkerThread $worker, ?WorkerHandle $subject = null): mixed
    {
        return Script::decode($this->callIn($worker, $subject, ['asJson' => true], true)['value'] ?? null, $worker->url());
    }

    /** @return array<array-key, mixed> the `RemoteObject` of the value of the code in the worker */
    public function remoteIn(WorkerThread $worker, ?WorkerHandle $subject = null): array
    {
        return $this->callIn($worker, $subject, [], false);
    }

    /**
     * Runs the code until its value is true in JavaScript, as `waitForFunctionExpression()` of
     * Playwright. An error of it ends the wait at once.
     *
     * @param  float|null  $interval  the milliseconds between two runs; null for a run at each frame
     */
    public function wait(Page $page, ?float $interval = null): Handle
    {
        if ($interval !== null && $interval <= 0) {
            throw new BrowserException(sprintf('Cannot poll with non-positive interval: %s', $interval));
        }

        $remote = [];
        $page->poll('The wait for the function', function (int $left) use ($page, $interval, &$remote): bool {
            $found = $this->call($page, null, ['polling' => $interval, 'milliseconds' => $left], false)['objectId'] ?? null;

            if (is_string($found)) {
                $remote = $page->frame()->read($found);
                $page->frame()->release($found);
            }

            return is_string($found);
        });

        return $page->handle($remote);
    }

    /**
     * The code as a function of the page that gets the subject and the list of the handles, for the
     * engine of a `Locator`.
     *
     * @param  bool  $asJson  for the value as `SerializedValue`, else as it is
     */
    public function source(bool $asJson): string
    {
        return sprintf('(subject, objects) => (%s)(%s, subject, ...objects)', $this->script(), json_encode([...$this->options(), 'hasSubject' => true, 'asJson' => $asJson], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return list<Handle> */
    public function handles(): array
    {
        return $this->handles ?? [];
    }

    private function script(): string
    {
        return self::$source ??= sprintf('(%s)(%s, %s)', rtrim((string) file_get_contents(__DIR__.'/evaluation.js')), JavaScriptSerializer::SERIALIZE, JavaScriptSerializer::REVIVE);
    }

    /**
     * @param  array<string, mixed>  $options  of `evaluation.js`, beside the code
     * @return array<array-key, mixed>
     */
    private function call(Page $page, Element|JSHandle|null $subject, array $options, bool $byValue = true): array
    {
        $frame = $page->frame();
        $code = ['value' => [...$this->options(), 'hasSubject' => $subject !== null, ...$options]];
        $handles = array_map(static fn (Handle $handle): array => $handle->argument($frame, false), $this->handles());

        return $subject !== null
            ? self::callOn($subject, sprintf('(subject, options, ...objects) => (%s)(options, subject, ...objects)', $this->script()), [$code, ...$handles], $byValue)
            : $frame->callWithObjects($this->script(), [$code, [], ...$handles], $byValue);
    }

    /**
     * @param  array<string, mixed>  $options  of `evaluation.js`, beside the code
     * @return array<array-key, mixed>
     */
    private function callIn(WorkerThread $worker, ?WorkerHandle $subject, array $options, bool $byValue): array
    {
        return $worker->callWithObjects($this->script(), [
            ['value' => [...$this->options(), 'hasSubject' => $subject instanceof WorkerHandle, ...$options]],
            $subject instanceof WorkerHandle ? $subject->argument($worker, false) : [],
            ...array_map(static fn (Handle $handle): array => $handle->argument($worker, false), $this->handles()),
        ], $byValue);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'expression' => $this->expression,
            'isFunction' => $this->isFunction,
            'argument' => $this->handles === null ? '('.JavaScriptSerializer::literal($this->argument).')' : $this->argument,
        ];
    }
}
