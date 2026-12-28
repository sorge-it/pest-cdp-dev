<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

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
    /** The methods of a page that answer an event, as those of the objects in an event do. */
    private const array ANSWERS = ['resolveLocatorHandlerNoReply', 'screencastFrameAck'];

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
     * @return Generator<int, array<string, mixed>> each event until the answer, then the answer
     */
    public function execute(string $guid, string $method, array $params = [], array $meta = []): Generator
    {
        $call = function () use ($guid, $method, $params, $meta): array {
            // As the client of 5.3.0 sends them.
            $params = array_map(ContextOptions::json(...), $params);

            try {
                if (Validator::timeout($meta) !== null) {
                    $params['timeout'] = $meta['timeout'];
                }

                $result = Playwright::usingTimeout(Validator::timeout($params) ?? Defaults::callTimeout(), fn (): array => $this->run($guid, $method, $params));
            } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
                throw Failure::from($exception);
            }

            return ['id' => uniqid(), 'result' => $result];
        };

        // The answer to an event leaves the next ones to the call that waits for it.
        yield from Events::areRead() && $this->isAnswer($guid, $method) ? [$call()] : Events::read($call);
    }

    /** Whether the call answers an event. */
    private function isAnswer(string $guid, string $method): bool
    {
        return in_array($method, self::ANSWERS, true) || preg_match('/^(?:binding-call|dialog|route|web-socket-route)@/', $guid) === 1;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the result of the protocol
     */
    private function run(string $guid, string $method, array $params): array
    {
        // As the server of Playwright answers a call to an object that it does not have.
        [$object, $context, $page] = $this->find($guid) ?? throw new GoneException('Target page, context or browser has been closed');

        if (! $context->isClosed()) {
            $context->observe();
        }

        if ($object instanceof Page || $object instanceof Context) {
            $result = new EventCalls($object, $method, $params)->result();

            if ($result !== null) {
                return $result;
            }
        }

        $calls = match (true) {
            $object instanceof Element || $object instanceof JSHandle => new HandleCalls($object, $method, $params, $this->reference(...)),
            $object instanceof Page => new PageCalls($object, $method, $params, $this->reference(...)),
            $page instanceof Page => new FrameCalls($page, $method, $params, $this->reference(...)),
            $object instanceof Context => new ContextCalls($object, $method, $params, $this->reference(...)),
            default => null,
        };

        if ($calls !== null) {
            return $calls->result() ?? throw $this->outOfScope($object, $method);
        }

        return match (true) {
            $object instanceof CdpSession => $this->onSession($object, $method, $params),
            $object instanceof PageScript => $this->onScript($object, $method),
            $object instanceof ProtocolObject => $object->call($method, $params, $this->reference(...)) ?? throw $this->outOfScope($object, $method),
            default => throw $this->outOfScope($object, $method),
        };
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

    private function outOfScope(Page|Context|CdpSession|Frame|Handle|PageScript|ProtocolObject $object, string $method): NotImplementedException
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

    /**
     * The object of the type that the value names.
     *
     * @param  string  $type  the class in the protocol; `*` for any
     */
    private function reference(mixed $value, string $path, string $type): Page|Context|CdpSession|Frame|Handle|PageScript|ProtocolObject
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

    /**
     * The open object of the id, or a file that stays after the end of its context, with its context, and for a frame the page with its calls in it.
     *
     * @return array{Page|Context|CdpSession|Frame|Handle|PageScript|ProtocolObject, Context, ?Page}|null
     */
    private function find(string $guid): ?array
    {
        foreach (Worker::contexts() as $context) {
            if ($context->isClosed()) {
                $object = $context->events()->lasting($guid);

                if ($object instanceof ProtocolObject) {
                    return [$object, $context, null];
                }

                continue;
            }

            $page = $context->pageInFrame($guid);
            $object = $context->guid() === $guid ? $context : $context->page($guid) ?? $context->cdpSession($guid) ?? $page?->frame() ?? $context->handle($guid) ?? $context->pageScript($guid) ?? $context->events()->object($guid);

            if ($object !== null) {
                return [$object, $context, $page];
            }
        }

        return null;
    }

    /** The name of the class in the protocol. */
    private function type(Page|Context|CdpSession|Frame|Handle|PageScript|ProtocolObject $object): string
    {
        return match (true) {
            $object instanceof Page => 'Page',
            $object instanceof Context => 'BrowserContext',
            $object instanceof CdpSession => 'CDPSession',
            $object instanceof Frame => 'Frame',
            $object instanceof ProtocolObject => $object->type(),
            $object instanceof Element => 'ElementHandle',
            $object instanceof Handle => 'JSHandle',
            $object instanceof PageScript => 'Disposable',
        };
    }
}
