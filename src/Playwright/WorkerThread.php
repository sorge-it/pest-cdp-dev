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
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use stdClass;

/**
 * A dedicated worker of a page or a service worker of a context, as `Worker` and `WorkerDispatcher`
 * of Playwright 1.65.1.
 *
 * @internal
 */
final class WorkerThread implements ProtocolObject
{
    /** The id of the world of the worker; null before its start. */
    private ?int $world = null;

    /** Whether the script of the worker has run, so its functions are there. */
    private bool $isLoaded = false;

    private bool $isClosed = false;

    /** Whether the test asked for the console of the worker. */
    private bool $isSubscribed = false;

    /** @param  Page|null  $page  null for a service worker */
    public function __construct(private readonly Session $session, private readonly string $url, private readonly Context $context, private readonly ?Page $page)
    {
        $session->on('method:Runtime.executionContextCreated', function (array $params): void {
            $world = is_array($params['context'] ?? null) ? $params['context']['id'] ?? null : null;
            $this->world = is_int($world) ? $world : null;
        });
        $session->on('method:Inspector.workerScriptLoaded', function (): void {
            $this->isLoaded = true;
        });
        // Chrome starts a service worker again after a crash.
        $session->on('method:Inspector.targetCrashed', function (): void {
            [$this->world, $this->isLoaded] = [null, false];
        });
    }

    public function guid(): string
    {
        return 'worker@'.$this->session->getTargetId();
    }

    public function type(): string
    {
        return 'Worker';
    }

    public function url(): string
    {
        return $this->url;
    }

    /** @return array<string, mixed> */
    public function initializer(): array
    {
        return ['url' => $this->url];
    }

    public function isSubscribed(): bool
    {
        return $this->isSubscribed;
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        return match ($method) {
            'disconnect' => $this->disconnect($params),
            'evaluateExpression' => $this->evaluate($method, $params, Evaluation::from($params, $reference), fn (Evaluation $code): array => ['value' => SerializedValue::fromPage($code->valueIn($this))]),
            'evaluateExpressionHandle' => $this->evaluate($method, $params, Evaluation::from($params, $reference), fn (Evaluation $code): array => ['handle' => ['guid' => $this->handle($code->remoteIn($this))->guid()]]),
            'updateSubscription' => $this->updateSubscription($params),
            default => null,
        };
    }

    /** @param  array<array-key, mixed>  $remote  a `RemoteObject` of the worker */
    public function handle(array $remote): WorkerHandle
    {
        return new WorkerHandle($this, $remote);
    }

    /** Keeps the value for the calls of the test. */
    public function keep(WorkerHandle $handle): void
    {
        $this->context->events()->add($handle, $this->guid(), ['preview' => $handle->preview()]);
    }

    public function drop(WorkerHandle $handle): void
    {
        $this->context->events()->drop($handle);
    }

    /**
     * Calls the function in the worker once its script has run.
     *
     * @param  list<array<string, mixed>>  $arguments  each a `CallArgument` of CDP
     * @param  bool  $byValue  false for an object of the worker as the answer
     * @return array<array-key, mixed> the `RemoteObject` of the answer
     */
    public function callWithObjects(string $function, array $arguments, bool $byValue = true): array
    {
        $world = $this->waitForWorld();

        return Script::remote($this->send('Runtime.callFunctionOn', [
            'functionDeclaration' => sprintf('function (...args) { return (%s)(...args); }', trim($function)),
            'executionContextId' => $world,
            'arguments' => array_map(static fn (array $argument): array|stdClass => $argument === [] ? new stdClass : $argument, $arguments),
            'awaitPromise' => true,
            'returnByValue' => $byValue,
            'userGesture' => true,
        ]), $this->url);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>
     */
    public function send(string $method, array $params): array
    {
        try {
            return Call::send($this->session, $method, $params, page: $this->url);
        } catch (GoneException $goneException) {
            throw $this->isClosed ? new GoneException('Worker was closed') : $goneException;
        }
    }

    /** The worker has ended. */
    public function close(): void
    {
        if (! $this->isClosed) {
            $this->isClosed = true;
            Events::emit($this->guid(), 'close', []);
            $this->context->events()->drop($this);
        }
    }

    /**
     * Runs the call of the test as an action of the trace.
     *
     * @template T
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): T  $call
     * @return T
     */
    public function run(string $type, string $method, array $params, Closure $call): mixed
    {
        return $this->context->tracing()->call($this->page, $type, $method, $params, $call);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  Closure(Evaluation): array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function evaluate(string $method, array $params, Evaluation $code, Closure $result): array
    {
        return $this->run('Worker', $method, $params, static fn (): array => $result($code));
    }

    /**
     * Only a worker that a client has connected to can disconnect.
     *
     * @param  array<string, mixed>  $params
     */
    private function disconnect(array $params): never
    {
        Validator::optional($params, 'reason', '', Validator::string(...));

        throw new BrowserException('Cannot disconnect from this worker');
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function updateSubscription(array $params): array
    {
        Validator::enum($params['event'] ?? null, 'event', ['console']);
        $this->isSubscribed = Validator::required($params, 'enabled', '', 'boolean', Validator::boolean(...));

        return [];
    }

    private function waitForWorld(): int
    {
        $connection = $this->session->getConnection();
        $timeout = Defaults::callTimeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;

        while (true) {
            $connection->readData();

            if ($this->isClosed) {
                throw new GoneException('Target page, context or browser has been closed');
            }

            if ($this->isLoaded && $this->world !== null) {
                return $this->world;
            }

            $left = $deadline - hrtime(true);

            if ($left <= 0) {
                throw TimeoutException::waiting('The start of the worker', $this->url, $timeout);
            }

            $connection->waitForData(min($left / 1e9, 0.05));
        }
    }
}
