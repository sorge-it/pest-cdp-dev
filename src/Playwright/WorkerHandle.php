<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * A value that stays in a worker, as `JSHandle` of Playwright 1.65.1.
 *
 * @internal
 */
final class WorkerHandle implements Handle, ProtocolObject
{
    /** The number of the handles of a primitive value, which has no id in the browser. */
    private static int $primitives = 0;

    private readonly string $guid;

    /** Whether the test knows the handle: from the first time that a caller reads its guid. */
    private bool $isTold = false;

    /** The id of the object in the worker; null for a primitive value. */
    private readonly ?string $object;

    /** @param  array<array-key, mixed>  $remote  the `RemoteObject` of the value */
    public function __construct(private readonly WorkerThread $worker, private readonly array $remote)
    {
        $this->object = is_string($remote['objectId'] ?? null) ? $remote['objectId'] : null;
        $this->guid = 'handle@'.($this->object === null ? 'worker-primitive-'.++self::$primitives : $worker->guid().'-'.$this->object);
    }

    public function guid(): string
    {
        if (! $this->isTold) {
            $this->isTold = true;
            $this->worker->keep($this);
        }

        return $this->guid;
    }

    public function type(): string
    {
        return 'JSHandle';
    }

    public function preview(): string
    {
        return PageLog::preview($this->remote);
    }

    public function argument(Frame|WorkerThread $world, bool $isolated): array
    {
        return match (true) {
            $this->object === null => array_intersect_key($this->remote, ['value' => true, 'unserializableValue' => true]),
            $world === $this->worker => ['objectId' => $this->object],
            default => throw new BrowserException(Frame::OTHER_WORLD),
        };
    }

    public function dispose(): void
    {
        $this->isTold = true;
        $this->worker->drop($this);

        if ($this->object !== null) {
            $this->worker->send('Runtime.releaseObject', ['objectId' => $this->object]);
        }
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        return match ($method) {
            'dispose' => $this->end(),
            'evaluateExpression' => $this->evaluate($method, $params, $reference, fn (Evaluation $code): array => ['value' => SerializedValue::fromPage($code->valueIn($this->worker, $this))]),
            'evaluateExpressionHandle' => $this->evaluate($method, $params, $reference, fn (Evaluation $code): array => ['handle' => $this->reference($code->remoteIn($this->worker, $this))]),
            'getProperty' => $this->getProperty($params),
            'getPropertyList' => $this->run($method, $params, fn (): array => ['properties' => $this->properties()]),
            'jsonValue' => $this->run($method, $params, fn (): array => ['value' => SerializedValue::fromPage(new Evaluation('(value) => value', isFunction: true)->valueIn($this->worker, $this))]),
            default => null,
        };
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function end(): array
    {
        $this->dispose();

        return [];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference
     * @param  Closure(Evaluation): array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function evaluate(string $method, array $params, Closure $reference, Closure $result): array
    {
        $code = Evaluation::from($params, $reference);

        return $this->run($method, $params, static fn (): array => $result($code));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function getProperty(array $params): array
    {
        $name = Validator::required($params, 'name', '', 'string', Validator::string(...));

        // In an object of its own, a promise stays one.
        return $this->run('getProperty', $params, fn (): array => ['handle' => $this->reference($this->own(
            $this->worker->callWithObjects('(object, name) => ({ value: object[name] })', [$this->argument($this->worker, false), ['value' => $name]], false),
        )['value'] ?? [])]);
    }

    /** @return list<array{name: string, value: array{guid: string}}> the enumerable ones without a getter */
    private function properties(): array
    {
        $properties = $this->own($this->remote);

        return array_map(fn (int|string $name, array $value): array => ['name' => (string) $name, 'value' => $this->reference($value)], array_keys($properties), $properties);
    }

    /**
     * @param  array<array-key, mixed>  $remote  a `RemoteObject`
     * @return array<array-key, array<array-key, mixed>> the `RemoteObject` of each own property
     */
    private function own(array $remote): array
    {
        return is_string($remote['objectId'] ?? null) ? Script::properties($this->worker->send('Runtime.getProperties', ['objectId' => $remote['objectId'], 'ownProperties' => true]), false) : [];
    }

    /**
     * @param  array<array-key, mixed>  $remote
     * @return array{guid: string}
     */
    private function reference(array $remote): array
    {
        return ['guid' => $this->worker->handle($remote)->guid()];
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): T  $call
     * @return T
     */
    private function run(string $method, array $params, Closure $call): mixed
    {
        return $this->worker->run('JSHandle', $method, $params, $call);
    }
}
