<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Cdp\Json;

/**
 * The WebSockets of the pages of a context that the test takes in place of the server, as
 * `WebSocketRouteDispatcher` of Playwright 1.65.1.
 *
 * @internal
 */
final class WebSocketRoutes
{
    public const string BINDING_NAME = '__pwWebSocketBinding';

    /** The events of the test by the messages of `webSocketMock.js`. */
    private const array EVENTS = [
        'onMessageFromPage' => 'messageFromPage', 'onMessageFromServer' => 'messageFromServer',
        'onClosePage' => 'closePage', 'onCloseServer' => 'closeServer',
    ];

    /** The function of `webSocketMock.js`, read once for the process. */
    private static ?string $source = null;

    /**
     * The patterns and the script by the guid of the context or of the page.
     *
     * @var array<string, array{list<UrlMatch>, PageScript}>
     */
    private array $patterns = [];

    /**
     * Those that the test has, by their id in the document.
     *
     * @var array<string, WebSocketRoute>
     */
    private array $routes = [];

    public function __construct(private readonly Context $context) {}

    /** @param  list<UrlMatch>  $patterns  none for the WebSockets of the browser in the next documents */
    public function route(Page|Context $owner, array $patterns): void
    {
        [, $script] = $this->patterns[$owner->guid()] ?? [null, null];

        if ($patterns === []) {
            unset($this->patterns[$owner->guid()]);
            $script?->dispose();

            return;
        }

        if ($script instanceof PageScript) {
            $this->patterns[$owner->guid()] = [$patterns, $script];

            return;
        }

        self::$source ??= rtrim((string) file_get_contents(__DIR__.'/webSocketMock.js'));
        $source = sprintf('(%s)(globalThis);', self::$source);
        $this->context->addBinding(self::BINDING_NAME);
        $this->patterns[$owner->guid()] = [$patterns, $owner instanceof Page ? $owner->addInitScript($source) : $owner->addPageScript($source)];
        $this->context->evaluateInFrames($source, false, $owner instanceof Page ? $owner : null);
    }

    /**
     * A document has made a WebSocket, or one of the test has a message or its end.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.bindingCalled`, with the `frameId` of `FrameManager`
     */
    public function answer(Page $page, array $params): void
    {
        $payload = json_decode(Json::wellFormed(Call::string($params, 'payload')), true);
        $frame = Call::string($params, 'frameId');
        $session = $page->frames()->session($frame);

        // Page code can call the binding too.
        if (! is_array($payload) || ! $session instanceof Session) {
            return;
        }

        $id = Call::string($payload, 'id');

        if (($payload['type'] ?? null) === 'onCreate') {
            $this->create($page, $session, $params['executionContextId'] ?? null, $frame, $id, $payload);

            return;
        }

        $event = self::EVENTS[Call::string($payload, 'type')] ?? null;
        $route = $this->routes[$id] ?? null;

        if ($event !== null && $route instanceof WebSocketRoute) {
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : null;
            Events::emit($route->guid(), $event, $data === null
                ? array_intersect_key($payload, ['code' => true, 'reason' => true, 'wasClean' => true])
                : ['message' => $data['data'] ?? '', 'isBase64' => $data['isBase64'] ?? false]);
        }
    }

    /** The document of the frame has gone: its WebSockets have closed, as `_executionContextGone()`. */
    public function forget(string $frame): void
    {
        foreach ($this->routes as $id => $route) {
            if ($route->frame() === $frame) {
                unset($this->routes[$id]);
                Events::emit($route->guid(), 'closePage', ['wasClean' => true]);
                Events::emit($route->guid(), 'closeServer', ['wasClean' => true]);
            }
        }
    }

    /** @param  array<array-key, mixed>  $payload  with `url` and `protocols` */
    private function create(Page $page, Session $session, mixed $world, string $frame, string $id, array $payload): void
    {
        $url = Call::string($payload, 'url');
        $owner = array_find([$page->guid(), $this->context->guid()], fn (string $guid): bool => array_any($this->patterns[$guid][0] ?? [], static fn (UrlMatch $pattern): bool => $pattern->matches($url)));

        if ($owner === null) {
            $connection = $session->getConnection();
            assert($connection instanceof Connection);
            $connection->sendWithoutAnswer($session, new Message('Runtime.evaluate', ['expression' => WebSocketRoute::request($id, 'passthrough'), 'contextId' => $world]));

            return;
        }

        $route = new WebSocketRoute($this->context, $session, $world, $frame, $id);
        $this->routes[$id] = $route;
        $this->context->events()->add($route, $owner, ['url' => $url, 'protocols' => $payload['protocols'] ?? []]);
        Events::emit($owner, 'webSocketRoute', ['webSocketRoute' => ['guid' => $route->guid()]]);
    }
}
