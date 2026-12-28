<?php

declare(strict_types=1);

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

/**
 * A WebSocket of a page that the test takes, as `WebSocketRouteDispatcher` of Playwright 1.65.1.
 *
 * @internal
 */
final class WebSocketRoute implements ProtocolObject
{
    /** The methods that the client of Playwright sends by itself, which are no action of the trace. */
    private const array INTERNAL = ['ensureOpened', 'closePage', 'closeServer'];

    private static int $last = 0;

    private readonly string $guid;

    /**
     * @param  Session  $session  of the frame
     * @param  mixed  $world  the id of the world of its document
     * @param  string  $id  of the WebSocket in the document
     */
    public function __construct(
        private readonly Context $context,
        private readonly Session $session,
        private readonly mixed $world,
        private readonly string $frame,
        private readonly string $id,
    ) {
        $this->guid = 'web-socket-route@'.++self::$last;
    }

    /**
     * The expression of the page for a request to `webSocketMock.js`.
     *
     * @param  array<string, mixed>  $params
     */
    public static function request(string $id, string $type, array $params = []): string
    {
        return sprintf('globalThis.__pwWebSocketDispatch(%s)', json_encode(['id' => $id, 'type' => $type, ...$params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'WebSocketRoute';
    }

    /** The id of the frame of its document. */
    public function frame(): string
    {
        return $this->frame;
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        $request = match ($method) {
            'connect', 'ensureOpened' => [],
            'sendToPage', 'sendToServer' => ['data' => [
                'data' => Validator::required($params, 'message', '', 'string', Validator::string(...)),
                'isBase64' => Validator::required($params, 'isBase64', '', 'boolean', Validator::boolean(...)),
            ]],
            'closePage', 'closeServer' => array_filter([
                'code' => Validator::optional($params, 'code', '', Validator::integer(...)),
                'reason' => Validator::optional($params, 'reason', '', Validator::string(...)),
                'wasClean' => Validator::required($params, 'wasClean', '', 'boolean', Validator::boolean(...)),
            ], static fn (mixed $value): bool => $value !== null),
            default => null,
        };

        if ($request === null) {
            return null;
        }

        $run = fn () => $this->send(self::request($this->id, $method, $request));
        in_array($method, self::INTERNAL, true) ? $run() : $this->context->tracing()->call(null, 'WebSocketRoute', $method, $params, $run);

        return [];
    }

    /**
     * Waits for the page only if this call gives its own events: a listener of the page can open a
     * dialog, which the test then gets from the call around this one.
     */
    private function send(string $expression): void
    {
        $params = ['expression' => $expression, 'contextId' => $this->world];

        try {
            Events::isPausable() ? Call::send($this->session, 'Runtime.evaluate', $params) : Call::notify($this->session, 'Runtime.evaluate', $params);
        } catch (BrowserException|GoneException) {
            // As Playwright: the document can go meanwhile.
        }
    }
}
