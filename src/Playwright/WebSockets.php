<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;

/**
 * The WebSockets of a page and of its workers, as `frames.ts` of Playwright 1.65.1 keeps them. The
 * browser tells them while the domain `Network` is on, from the first call of `Client::execute()`.
 *
 * @internal
 */
final class WebSockets
{
    /**
     * By their id in the browser, with whether the test knows them.
     *
     * @var array<string, array{WebSocketObject, bool}>
     */
    private array $sockets = [];

    public function __construct(private readonly Page $page, private readonly ContextEvents $events) {}

    public function listen(Session $session): void
    {
        foreach ([
            'webSocketCreated' => function (string $id, array $params): void {
                $this->sockets[$id] = [new WebSocketObject(explode('#', Call::string($params, 'url'))[0]), false];
            },
            'webSocketWillSendHandshakeRequest' => $this->tell(...),
            'webSocketHandshakeResponseReceived' => $this->answered(...),
            'webSocketFrameSent' => fn (string $id, array $params) => $this->frame($id, 'frameSent', $params),
            'webSocketFrameReceived' => fn (string $id, array $params) => $this->frame($id, 'frameReceived', $params),
            'webSocketFrameError' => function (string $id, array $params): void {
                $this->tell($id);
                $this->emit($id, 'socketError', ['error' => Call::string($params, 'errorMessage')]);
            },
            'webSocketClosed' => function (string $id): void {
                $this->tell($id);
                $this->emit($id, 'close', []);
                unset($this->sockets[$id]);
            },
        ] as $method => $listener) {
            $session->on('method:Network.'.$method, static function (array $params) use ($listener): void {
                $listener(Call::string($params, 'requestId'), $params);
            });
        }
    }

    /** The page has a new document: its WebSockets have gone without an event. */
    public function clear(): void
    {
        $this->sockets = [];
    }

    /** The page has the WebSocket, once: the browser can send its request twice. */
    private function tell(string $id): void
    {
        if (isset($this->sockets[$id]) && ! $this->sockets[$id][1]) {
            $this->sockets[$id][1] = true;
            [$socket] = $this->sockets[$id];
            $this->events->add($socket, $this->page->guid(), ['url' => $socket->url]);
            Events::emit($this->page->guid(), 'webSocket', ['webSocket' => ['guid' => $socket->guid()]]);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Network.webSocketHandshakeResponseReceived` */
    private function answered(string $id, array $params): void
    {
        $response = is_array($params['response'] ?? null) ? $params['response'] : [];
        $status = is_int($response['status'] ?? null) ? $response['status'] : 0;

        if ($status >= 400) {
            $this->emit($id, 'socketError', ['error' => Call::string($response, 'statusText').': '.$status]);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Network.webSocketFrameSent` or `Network.webSocketFrameReceived` */
    private function frame(string $id, string $event, array $params): void
    {
        $frame = is_array($params['response'] ?? null) ? $params['response'] : [];

        // As Playwright: a frame without data counts for nothing.
        if (($frame['payloadData'] ?? '') !== '') {
            $this->emit($id, $event, ['opcode' => $frame['opcode'] ?? 0, 'data' => $frame['payloadData']]);
        }
    }

    /** @param  array<string, mixed>  $params */
    private function emit(string $id, string $event, array $params): void
    {
        if (isset($this->sockets[$id])) {
            Events::emit($this->sockets[$id][0]->guid(), $event, $params);
        }
    }
}
