<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;

/**
 * The requests of a page, or of a service worker, since the test asked for some, as
 * `CRNetworkManager` and `FrameManager` of Playwright 1.65.1: tells them, and gives those of a
 * pattern to the test.
 *
 * @internal
 *
 * @phpstan-import-type Headers from Request
 *
 * @phpstan-type Paused array{Session, array<array-key, mixed>}
 */
final class Requests
{
    /** The most requests that `requests()` gives, as `addNetworkRequest()`: then the first tenth goes. */
    private const int LIMIT = 100;

    /**
     * The requests that run, by their id.
     *
     * @var array<string, Request>
     */
    private array $running = [];

    /**
     * The `Network.requestWillBeSent` of each request that has not paused yet, by its id, with the
     * frame of a worker.
     *
     * @var array<string, array{array<array-key, mixed>, ?string}>
     */
    private array $sent = [];

    /**
     * What paused before its `Network.requestWillBeSent`, by the id of the request.
     *
     * @var array<string, Paused>
     */
    private array $paused = [];

    /**
     * The ids of those that the cache answers.
     *
     * @var array<string, true>
     */
    private array $cached = [];

    /** @var list<Request> */
    private array $last = [];

    /**
     * @param  Page|null  $page  null for a service worker of the context
     * @param  string|null  $serviceWorker  its guid
     */
    public function __construct(private readonly ContextEvents $events, private readonly Context $context, private readonly ?Page $page, private readonly ?string $serviceWorker = null) {}

    /** @param  string|null  $workerFrame  for a dedicated worker, the frame that its requests belong to */
    public function listen(Session $session, ?string $workerFrame = null): void
    {
        foreach ([
            'requestWillBeSent' => fn (array $params) => $this->willBeSent($params, $workerFrame),
            'requestServedFromCache' => function (array $params): void {
                $this->cached[Call::string($params, 'requestId')] = true;
            },
            'responseReceived' => fn (array $params) => $this->received($params, $workerFrame),
            'loadingFinished' => $this->finished(...),
            'loadingFailed' => fn (array $params) => $this->failed($params, $workerFrame),
        ] as $method => $listener) {
            $session->on('method:Network.'.$method, function (array $params) use ($listener): void {
                if ($this->events->isListening()) {
                    $listener($params);
                }
            });
        }
    }

    /** @return list<Request> the last requests, each of which the test knows from now on */
    public function last(): array
    {
        array_map($this->tell(...), $this->last);

        return $this->last;
    }

    /** The request of the document that the loader brings; null while the test asks for none. */
    public function navigation(string $loader): ?Request
    {
        return array_find(array_reverse($this->last), static fn (Request $request): bool => $request->id === $loader && $request->isTold);
    }

    /**
     * A request waits at its start, as `_onRequestPaused()`.
     *
     * @param  array<array-key, mixed>  $params  of `Fetch.requestPaused`
     * @return bool false for one that only has to go on
     */
    public function pause(Session $session, array $params): bool
    {
        $id = $params['networkId'] ?? null;

        if (! is_string($id) || (! isset($this->sent[$id]) && ! $this->events->isRouting($this->page))) {
            return false;
        }

        if (isset($this->sent[$id])) {
            [$event, $workerFrame] = $this->sent[$id];
            unset($this->sent[$id]);
            $this->start($event, $workerFrame, [$session, $params]);

            return true;
        }

        $request = $this->running[$id] ?? null;

        // A redirect has the id of the request before it.
        if ($request instanceof Request && ! isset($params['redirectedRequestId'])) {
            // Chrome can start a request again by itself: it goes on as before.
            $this->continue($session, $params, $request->continued ?? []);

            return true;
        }

        $this->paused[$id] = [$session, $params];

        return true;
    }

    /**
     * The frame has a new document of the loader, or is gone: the requests of the document before
     * end, as `_failInflightRequests()`.
     *
     * @param  string|null  $loader  null for a frame that is gone
     */
    public function leave(string $frame, ?string $loader = null): void
    {
        foreach ($this->running as $request) {
            if ($request->frame !== $frame) {
                continue;
            }

            if ($request->id === $loader) {
                $request->isCommitted = true;
            } elseif ($loader === null || ! $request->isNavigation || $request->isCommitted) {
                // A navigation that has no document yet goes on.
                $this->abort($request, 'net::ERR_ABORTED');
            }
        }
    }

    /** @param  array<array-key, mixed>  $values */
    private function number(array $values, string $key): float
    {
        return is_int($values[$key] ?? null) || is_float($values[$key] ?? null) ? (float) $values[$key] : -1.0;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function array(array $values, string $key): array
    {
        return is_array($values[$key] ?? null) ? $values[$key] : [];
    }

    /**
     * As `headersObjectToArray()`.
     *
     * @param  array<array-key, mixed>  $values
     * @return Headers
     */
    private function headers(array $values): array
    {
        $headers = array_filter($this->array($values, 'headers'), is_string(...));

        return array_map(static fn (int|string $name, string $value): array => ['name' => (string) $name, 'value' => $value], array_keys($headers), $headers);
    }

    /** @param  array<array-key, mixed>  $params  of `Network.requestWillBeSent` */
    private function willBeSent(array $params, ?string $workerFrame): void
    {
        $id = Call::string($params, 'requestId');

        // A request of `data:` does not pause.
        if (isset($this->paused[$id])) {
            $paused = $this->paused[$id];
            unset($this->paused[$id]);
            $this->start($params, $workerFrame, $paused);
        } elseif (! $this->events->isRouting($this->page) || str_starts_with($this->url($params), 'data:')) {
            $this->start($params, $workerFrame, null);
        } else {
            $this->sent[$id] = [$params, $workerFrame];
        }
    }

    /** @param  array<array-key, mixed>  $event  with a `request` */
    private function url(array $event): string
    {
        return Call::string($this->array($event, 'request'), 'url');
    }

    /**
     * As `_onRequest()` and `requestStarted()`.
     *
     * @param  array<array-key, mixed>  $event  of `Network.requestWillBeSent`
     * @param  Paused|null  $paused
     */
    private function start(array $event, ?string $workerFrame, ?array $paused): void
    {
        if (str_starts_with($this->url($event), 'data:')) {
            return;
        }

        $id = Call::string($event, 'requestId');
        $from = isset($event['redirectResponse']) ? $this->running[$id] ?? null : null;

        if ($from instanceof Request) {
            $this->respond($from, $this->array($event, 'redirectResponse'));
            $from->response?->finish(($this->number($event, 'timestamp') - $from->timestamp) * 1_000);
            $this->end($from);
        }

        if ($paused !== null && $this->answerPreflight($event, ...$paused)) {
            return;
        }

        $ids = array_filter([$event['frameId'] ?? $workerFrame, $paused[1]['frameId'] ?? null], is_string(...));
        $frame = array_find($ids, fn (string $frame): bool => $this->page?->frames()->frame($frame) instanceof Frame);

        // As Playwright: a request of a frame that is gone is not told.
        if ($frame === null && $this->page instanceof Page) {
            if ($paused !== null) {
                $this->continue($paused[0], $paused[1], []);
            }

            return;
        }

        $source = $this->array($paused[1] ?? $event, 'request');
        $headers = $this->headers($source);
        $continued = [];

        // Chrome does not keep the changed headers for a redirect.
        if ($paused !== null && isset($from->continued['headers'])) {
            /** @var Headers $overrides */
            $overrides = $from->continued['headers'];
            $headers = Route::withoutCookie(Route::headers($headers, $overrides));
            $continued = ['headers' => $headers];
        }

        $type = is_string($event['type'] ?? null) ? $event['type'] : 'Other';
        $request = new Request(
            $id,
            $frame,
            explode('#', Call::string($source, 'url'))[0],
            HarTracer::RESOURCE_TYPES[$type] ?? 'other',
            Call::string($source, 'method'),
            $this->body($source),
            $headers,
            $id === ($event['loaderId'] ?? null) && $type === 'Document',
            $from,
            $this->number($event, 'timestamp'),
            $this->number($event, 'wallTime'),
            $this->serviceWorker,
        );
        $this->running[$id] = $request;
        $route = null;

        if ($paused !== null && $from instanceof Request) {
            // As Playwright: only the first request of a chain has a route.
            $this->continue($paused[0], $paused[1], $continued);
        } elseif ($paused !== null) {
            $route = new Route($this->context, $this->page, $request, $paused[0], Call::string($paused[1], 'requestId'));
        }

        // As Playwright: the icon of the site is not told, and does not go out behind a route.
        if ($request->isFavicon()) {
            $route instanceof Route ? $route->drop() : null;

            return;
        }

        $this->last[] = $request;

        if (count($this->last) > self::LIMIT) {
            $this->last = array_slice($this->last, intdiv(self::LIMIT, 10));
        }

        if ($from?->isTold === true || $request->isNavigation || $this->events->isSubscribed($this->page, 'request')) {
            $this->tell($request);
            $this->emit('request', ['request' => ['guid' => $request->guid()]]);
        }

        if ($route instanceof Route) {
            $this->route($request, $route);
        }
    }

    /** The first pattern of the page, then of the context, takes the request; without one it goes on. */
    private function route(Request $request, Route $route): void
    {
        $owner = $this->events->routeOwner($this->page, $request->url);

        if ($owner === null) {
            $route->pass();

            return;
        }

        $this->tell($request);
        $route->owner = $owner;
        $this->events->add($route, $request->guid(), ['request' => ['guid' => $request->guid()]]);
        Events::emit($owner, 'route', ['route' => ['guid' => $route->guid()]]);
    }

    /**
     * The network stack asks before a request to another origin; behind a route each may go.
     *
     * @param  array<array-key, mixed>  $event  of `Network.requestWillBeSent`
     * @param  array<array-key, mixed>  $params  of `Fetch.requestPaused`
     */
    private function answerPreflight(array $event, Session $session, array $params): bool
    {
        $request = $this->array($params, 'request');

        if (($request['method'] ?? null) !== 'OPTIONS' || ($this->array($event, 'initiator')['type'] ?? null) !== 'preflight') {
            return false;
        }

        $headers = array_column($this->headers($request), 'value', 'name');
        $asked = $headers['Access-Control-Request-Headers'] ?? '';
        $this->post($session, 'Fetch.fulfillRequest', [
            'requestId' => $params['requestId'] ?? null,
            'responseCode' => 204,
            'responsePhrase' => Route::statusText(204),
            'responseHeaders' => [
                ['name' => 'Access-Control-Allow-Origin', 'value' => $headers['Origin'] ?? '*'],
                ['name' => 'Access-Control-Allow-Methods', 'value' => $headers['Access-Control-Request-Method'] ?? 'GET, POST, OPTIONS, DELETE'],
                ['name' => 'Access-Control-Allow-Credentials', 'value' => 'true'],
                ...($asked === '' ? [] : [['name' => 'Access-Control-Allow-Headers', 'value' => $asked]]),
            ],
            'body' => '',
        ]);

        return true;
    }

    /**
     * The body in base64; null for a request without one.
     *
     * @param  array<array-key, mixed>  $request
     */
    private function body(array $request): ?string
    {
        $entries = array_filter(array_column($this->array($request, 'postDataEntries'), 'bytes'), is_string(...));

        return $entries === [] ? null : base64_encode(implode('', array_map(base64_decode(...), $entries)));
    }

    /**
     * Lets the request go on, with the changes.
     *
     * @param  array<array-key, mixed>  $params  of `Fetch.requestPaused`
     * @param  array<string, mixed>  $changes
     */
    private function continue(Session $session, array $params, array $changes): void
    {
        $this->post($session, 'Fetch.continueRequest', ['requestId' => $params['requestId'] ?? null, ...$changes]);
    }

    /** @param  array<string, mixed>  $params */
    private function post(Session $session, string $method, array $params): void
    {
        $connection = $session->getConnection();
        assert($connection instanceof Connection);
        $connection->sendWithoutAnswer($session, new Message($method, $params));
    }

    /** The test knows the request and its response from now on, with the requests before it. */
    private function tell(Request $request): void
    {
        if ($request->isTold) {
            return;
        }

        $request->isTold = true;

        if ($request->from instanceof Request) {
            $this->tell($request->from);
        }

        $this->events->add($request, $this->page?->guid() ?? $this->context->guid(), $request->initializer());
        $this->tellResponse($request);
    }

    private function tellResponse(Request $request): void
    {
        if ($request->response instanceof Response && ! $request->response->isTold) {
            $request->response->isTold = true;
            $this->events->add($request->response, $request->guid(), $request->response->initializer());
        }
    }

    /** @param  array<string, mixed>  $params */
    private function emit(string $event, array $params): void
    {
        $this->events->emit($event, [...$params, ...($this->page instanceof Page ? ['page' => ['guid' => $this->page->guid()]] : [])]);
    }

    /**
     * Tells the event of a request that the test knows, or that it asked for.
     *
     * @param  array<string, mixed>  $params
     */
    private function report(Request $request, string $event, array $params): void
    {
        if (! $request->isFavicon() && ($request->isTold || $this->events->isSubscribed($this->page, $event))) {
            $this->tell($request);
            $this->tellResponse($request);
            $this->emit($event, $params);
        }
    }

    /**
     * As `_createResponse()`.
     *
     * @param  array<array-key, mixed>  $response  the type `Network.Response`
     */
    private function respond(Request $request, array $response): void
    {
        $timing = isset($this->cached[$request->id]) ? [] : $this->array($response, 'timing');
        $start = $timing === [] ? 0.0 : $this->number($timing, 'requestTime') - $request->timestamp;
        $status = $response['status'] ?? null;
        $text = $response['statusText'] ?? null;
        $request->response = new Response($request, is_int($status) ? $status : 0, is_string($text) ? $text : '', $this->headers($response), [
            'startTime' => ($start + $request->wallTime) * 1_000,
            'domainLookupStart' => $this->number($timing, 'dnsStart'),
            'domainLookupEnd' => $this->number($timing, 'dnsEnd'),
            'connectStart' => $this->number($timing, 'connectStart'),
            'secureConnectionStart' => $this->number($timing, 'sslStart'),
            'connectEnd' => $this->number($timing, 'connectEnd'),
            'requestStart' => $this->number($timing, 'sendStart'),
            'responseStart' => $this->number($timing, 'receiveHeadersEnd'),
        ], ($response['fromServiceWorker'] ?? null) === true);
        $this->report($request, 'response', ['response' => ['guid' => $request->response->guid()]]);
    }

    /** The request of the id; one that never paused starts now. */
    private function request(string $id, ?string $workerFrame): ?Request
    {
        if (! isset($this->running[$id]) && isset($this->sent[$id])) {
            [$event] = $this->sent[$id];
            unset($this->sent[$id]);
            $this->start($event, $workerFrame, null);
        }

        return $this->running[$id] ?? null;
    }

    /** @param  array<array-key, mixed>  $params  of `Network.responseReceived` */
    private function received(array $params, ?string $workerFrame): void
    {
        $id = Call::string($params, 'requestId');
        $response = $this->array($params, 'response');
        // A request that a service worker answers never pauses.
        $request = ($response['fromServiceWorker'] ?? null) === true ? $this->request($id, $workerFrame) : $this->running[$id] ?? null;

        if ($request instanceof Request) {
            $this->respond($request, $response);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Network.loadingFinished` */
    private function finished(array $params): void
    {
        $request = $this->running[Call::string($params, 'requestId')] ?? null;

        if ($request instanceof Request) {
            $this->stop($request, $params);
            $this->end($request);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Network.loadingFailed` */
    private function failed(array $params, ?string $workerFrame): void
    {
        $request = $this->request(Call::string($params, 'requestId'), $workerFrame);

        if (! $request instanceof Request) {
            return;
        }

        $this->stop($request, $params);

        // As Playwright: Chrome fails a subresource with the status 204, which other browsers finish.
        if ($request->response?->status === 204 && ! $request->isNavigation) {
            $this->end($request);

            return;
        }

        $this->abort($request, array_find([$params['errorText'] ?? null, $params['blockedReason'] ?? null], static fn (mixed $text): bool => is_string($text) && $text !== ''));
    }

    private function abort(Request $request, ?string $text): void
    {
        unset($this->running[$request->id], $this->cached[$request->id]);
        $this->report($request, 'requestFailed', [
            'request' => ['guid' => $request->guid()],
            ...($text === null ? [] : ['failureText' => $text]),
            'responseEndTiming' => $request->end,
        ]);
    }

    /**
     * As `secondsToRoundishMillis()`.
     *
     * @param  array<array-key, mixed>  $params  with the `timestamp` of the end
     */
    private function stop(Request $request, array $params): void
    {
        $request->response?->finish((int) (($this->number($params, 'timestamp') - $request->timestamp) * 1_000_000) / 1_000);
    }

    /** The request has finished, as `reportRequestFinished()`. */
    private function end(Request $request): void
    {
        unset($this->running[$request->id], $this->cached[$request->id]);
        $this->report($request, 'requestFinished', [
            'request' => ['guid' => $request->guid()],
            ...($request->response instanceof Response ? ['response' => ['guid' => $request->response->guid()]] : []),
            'responseEndTiming' => $request->end,
        ]);
    }
}
