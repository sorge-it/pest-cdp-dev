<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use Generator;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Failure;
use stdClass;

/**
 * The calls to the Node server of 5.3.0 that a test makes for what the API of 5.3.0 does not have,
 * such as those of the clock of a context, with the results of its protocol. They run in PHP.
 *
 * @internal
 */
final class Client
{
    /** The milliseconds from the epoch to the first and to the last `Date` of JavaScript. */
    private const float MAX_TIME = 8.64e15;

    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    /**
     * Runs the method on the page, the frame, the element, the value, the context or the CDP session
     * of the id. As in 5.3.0, it runs once the generator is read.
     *
     * @param  string  $guid  the private `$guid` of a `Page`, a `Context`, an `Element` or a `JSHandle`, the private `$frameGuid` of a `Page`, or the one in a result
     * @param  array<string, mixed>  $params  as the validator of Playwright takes them; `timeout` holds for each message to the browser
     * @param  array<string, mixed>  $meta  `timeout`, which goes before that of `$params`; any other key has no effect
     * @return Generator<int, array<string, mixed>>
     */
    public function execute(string $guid, string $method, array $params = [], array $meta = []): Generator
    {
        // As the client of 5.3.0 sends them.
        $params = array_map(ContextOptions::json(...), $params);

        try {
            $timeout = Validator::timeout($meta) ?? Validator::timeout($params) ?? Defaults::callTimeout();
            $result = Playwright::usingTimeout($timeout, fn (): array => $this->run($guid, $method, $params));
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            throw Failure::from($exception);
        }

        yield ['id' => uniqid(), 'result' => $result];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the result of the protocol
     */
    private function run(string $guid, string $method, array $params): array
    {
        // As the server of Playwright answers a call to an object that it does not have.
        [$object, $context, $page] = $this->find($guid) ?? throw new GoneException('Target page, context or browser has been closed');

        $calls = match (true) {
            $object instanceof Handle => new HandleCalls($object, $method, $params, $this->reference(...)),
            $object instanceof Page => new PageCalls($object, $method, $params, $this->reference(...)),
            $page instanceof Page => new FrameCalls($page, $method, $params, $this->reference(...)),
            default => null,
        };

        if ($calls instanceof Calls) {
            return $calls->result() ?? throw $this->outOfScope($object, $method);
        }

        return match (true) {
            $object instanceof Context => $this->onContext($object, $method, $params),
            $object instanceof CdpSession => $this->onSession($object, $method, $params),
            $object instanceof PageScript => $this->onScript($object, $method),
            default => throw $this->outOfScope($object, $method),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function onContext(Context $context, string $method, array $params): array
    {
        $result = [];
        // The arguments are checked before the call goes into the trace.
        $run = static fn (Closure $call, mixed ...$arguments): mixed => $context->tracing()->call(null, 'BrowserContext', $method, $params, static fn (): mixed => $call(...$arguments));

        match ($method) {
            'setOffline' => $run($context->setOffline(...), Validator::required($params, 'offline', '', 'boolean', Validator::boolean(...))),
            'grantPermissions' => $run($context->grantPermissions(...),
                Validator::required($params, 'permissions', '', 'array', static fn (mixed $value, string $path): array => Validator::array($value, $path, Validator::string(...))),
                Validator::optional($params, 'origin', '', Validator::string(...)),
            ),
            'setGeolocation' => $run($context->setGeolocation(...), Validator::optional($params, 'geolocation', '', ContextOptions::geolocation(...))),
            'credentialsInstall' => $run($context->credentials()->inject(...)),
            'credentialsGet' => $result = ['credentials' => $run($context->credentials()->get(...), Validator::optional($params, 'rpId', '', Validator::string(...)), Validator::optional($params, 'id', '', Validator::string(...)))],
            'newCDPSession' => $result = ['session' => ['guid' => $run(fn (?Page $page, ?Frame $frame): string => $this->newCdpSession($context, $page, $frame)->guid(), $this->channel($params, 'page', Page::class), $this->channel($params, 'frame', Frame::class))]],
            'clockInstall' => $run($context->clock()->install(...), $this->time($method, $params)),
            'clockSetSystemTime' => $run($context->clock()->setSystemTime(...), $this->time($method, $params) ?? 0.0),
            default => throw $this->outOfScope($context, $method),
        };

        return $result;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function onSession(CdpSession $session, string $method, array $params): array
    {
        $result = [];

        match ($method) {
            'send' => $result = ['result' => $session->send(Validator::required($params, 'method', '', 'string', Validator::string(...)), $this->object($params, 'params') ?? [])],
            'detach' => $session->detach(),
            default => throw $this->outOfScope($session, $method),
        };

        return $result;
    }

    private function outOfScope(Page|Context|CdpSession|Frame|Handle|PageScript $object, string $method): NotImplementedException
    {
        return NotImplementedException::outOfScope(sprintf('`%s.%s` of `Playwright\Client::execute()`', $this->type($object), $method));
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function onScript(PageScript $script, string $method): array
    {
        $method === 'dispose' ? $script->dispose() : throw $this->outOfScope($script, $method);

        return [];
    }

    private function newCdpSession(Context $context, ?Page $page, ?Frame $frame): CdpSession
    {
        return match (true) {
            $page instanceof Page && ! $frame instanceof Frame => $context->newCdpSession($page->frames()->main()),
            $frame instanceof Frame && ! $page instanceof Page => $context->newCdpSession($frame),
            default => throw new BrowserException('CDP session must be initiated with either Page or Frame, not none or both'),
        };
    }

    /**
     * The object that the parameter names, as `tChannelImplFromWire()` reads it.
     *
     * @param  array<string, mixed>  $params
     * @param  class-string<Page|Frame>  $class
     */
    private function channel(array $params, string $key, string $class): Page|Frame|null
    {
        $type = $class === Page::class ? 'Page' : 'Frame';

        return Validator::optional($params, $key, '', function (mixed $value, string $path) use ($class, $type): Page|Frame {
            $object = $this->reference($value, $path, $type);
            assert($object instanceof $class);

            return $object;
        });
    }

    /**
     * The object of the type that the value names.
     *
     * @param  string  $type  the class in the protocol; `*` for any
     */
    private function reference(mixed $value, string $path, string $type): Page|Context|CdpSession|Frame|Handle|PageScript
    {
        $guid = is_array($value) || $value instanceof stdClass ? Validator::object($value, $path)['guid'] ?? null : null;

        if (! is_string($guid)) {
            throw new BrowserException(sprintf('%s: expected guid for %s', $path, $type));
        }

        [$object] = $this->find($guid) ?? throw new BrowserException(sprintf('%s: no object with guid %s', $path, $guid));

        return in_array($type, ['*', $this->type($object)], true) ? $object : throw new BrowserException(sprintf('%s: object with guid %s has type %s, expected %s', $path, $guid, $this->type($object), $type));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function object(array $params, string $key): ?array
    {
        /** @var array<string, mixed>|null $object */
        $object = Validator::optional($params, $key, '', Validator::object(...));

        return $object;
    }

    /** @param  array<string, mixed>  $params */
    private function time(string $method, array $params): ?float
    {
        if (isset($params['timeString'])) {
            throw NotImplementedException::outOfScope(sprintf('`timeString` of `%s` of `Playwright\Client::execute()`', $method));
        }

        $time = Validator::optional($params, 'timeNumber', '', Validator::float(...));

        if ($time !== null && abs($time) > self::MAX_TIME) {
            throw new BrowserException(sprintf('Invalid date: %.0F', $time));
        }

        return $time;
    }

    /**
     * The open object of the id, with its context, and for a frame the page with its calls in it.
     *
     * @return array{Page|Context|CdpSession|Frame|Handle|PageScript, Context, ?Page}|null
     */
    private function find(string $guid): ?array
    {
        foreach (array_filter(Worker::contexts(), static fn (Context $context): bool => ! $context->isClosed()) as $context) {
            $page = $context->pageInFrame($guid);
            $object = $context->guid() === $guid ? $context : $context->page($guid) ?? $context->cdpSession($guid) ?? $page?->frame() ?? $context->handle($guid) ?? $context->pageScript($guid);

            if ($object !== null) {
                return [$object, $context, $page];
            }
        }

        return null;
    }

    /** The name of the class in the protocol. */
    private function type(Page|Context|CdpSession|Frame|Handle|PageScript $object): string
    {
        return match (true) {
            $object instanceof Page => 'Page',
            $object instanceof Context => 'BrowserContext',
            $object instanceof CdpSession => 'CDPSession',
            $object instanceof Frame => 'Frame',
            $object instanceof Element => 'ElementHandle',
            $object instanceof Handle => 'JSHandle',
            $object instanceof PageScript => 'Disposable',
        };
    }
}
