<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * One call of a method of the protocol of Playwright 1.65.1 to an object of a page, for
 * `Client::execute()`. The parameters go through the validator in the order of the scheme, before
 * the call goes into the trace.
 *
 * @internal
 */
abstract readonly class Calls
{
    /** The methods with `slowMo` in `protocolMetainfo.ts`. */
    protected const array SLOW = [];

    /**
     * @param  Page  $page  with the frame of the call
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference  the object that a value names, by the path of the value and the type
     */
    public function __construct(
        protected Page $page,
        protected string $method,
        protected array $params,
        protected Closure $reference,
    ) {}

    /** @return array<string, mixed>|null the result of the protocol; null for a method that is not one of them */
    abstract public function result(): ?array;

    /** The class in the protocol of the object that gets the call. */
    abstract protected function type(): string;

    protected function required(string $key): string
    {
        return Validator::required($this->params, $key, '', 'string', Validator::string(...));
    }

    protected function string(string $key): ?string
    {
        return Validator::optional($this->params, $key, '', Validator::string(...));
    }

    protected function boolean(string $key): bool
    {
        return Validator::optional($this->params, $key, '', Validator::boolean(...)) ?? false;
    }

    /**
     * The options of a picture, whose masks name frames of the page.
     *
     * @param  bool  $ofPage  whether `fullPage` and `clip` are options too
     * @param  list<string>  $others  the parameters that are none of these options
     */
    protected function screenshotOptions(bool $ofPage = false, array $others = []): ScreenshotOptions
    {
        $options = ScreenshotOptions::from(array_diff_key($this->params, array_fill_keys(['timeout', ...$others], true)), $ofPage);

        foreach ($options->masks as $index => $mask) {
            ($this->reference)(['guid' => $mask['frame']], sprintf('mask[%d].frame', $index), 'Frame');
        }

        return $options;
    }

    /** The load state of the parameter `waitUntil`, or `load`. */
    protected function waitUntil(): string
    {
        return ContextOptions::goto(array_intersect_key($this->params, ['waitUntil' => true]))['waitUntil'] ?? 'load';
    }

    /** @return array<string, mixed> without the value for null, which JSON leaves out as `undefined` */
    protected function value(Closure $read): array
    {
        $value = $this->run(static fn (): mixed => $read());

        return $value === null ? [] : ['value' => $value];
    }

    /** @return array<string, mixed> */
    protected function done(Closure $call): array
    {
        $this->run(static fn (): mixed => $call());

        return [];
    }

    /**
     * Runs the call as the method in the trace, and an action with the wait for slowMo after it.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    protected function run(Closure $call): mixed
    {
        $params = $this->params;

        // As Playwright, the trace does not keep the bytes of a file or of a picture.
        if (is_array($params['payloads'] ?? null)) {
            $params['payloads'] = array_map(static fn (mixed $payload): array => [...Validator::object($payload, ''), 'buffer' => '<Buffer>'], $params['payloads']);
        }

        if (is_string($params['expected'] ?? null)) {
            $params['expected'] = '<Buffer>';
        }

        return in_array($this->method, static::SLOW, true)
            ? $this->page->action($this->type(), $this->method, $params, $call)
            : $this->page->trace($this->type(), $this->method, $params, $call);
    }
}
