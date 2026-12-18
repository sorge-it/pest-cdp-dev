<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP and PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use stdClass;
use Throwable;

/**
 * Each request of the pages and the service workers of a context, with its response, and each
 * WebSocket of a page with its frames, as `harTracer.ts` of Playwright 1.65.1 records them for a
 * trace, with the parts of `crNetworkManager.ts` that it reads. The bodies and the frames go to
 * disk at once.
 *
 * @internal
 *
 * @phpstan-type Header array{name: string, value: string}
 * @phpstan-type Socket array{url: string, page: Page, entry: array{started: string, frame: string, monotonic: float}|null, baseline: float, oldest: float, newest: float, file: string, written: string|null, serial: int, requestHeaders: list<Header>|null, response: array{status: int, statusText: string, headers: list<Header>}|null, transfer: int, failure: string|null}
 */
final class HarTracer
{
    private const string FALLBACK_HTTP_VERSION = 'HTTP/1.1';

    /**
     * As `toResourceType()`; any other type is `other`.
     */
    private const array RESOURCE_TYPES = [
        'Document' => 'document', 'Stylesheet' => 'stylesheet', 'Image' => 'image', 'Media' => 'media', 'Font' => 'font',
        'Script' => 'script', 'TextTrack' => 'texttrack', 'XHR' => 'xhr', 'Fetch' => 'fetch', 'EventSource' => 'eventsource',
        'WebSocket' => 'websocket', 'Manifest' => 'manifest', 'Ping' => 'ping', 'CSPViolationReport' => 'cspreport',
    ];

    /**
     * The extension of a file of each common type, as `mime.getExtension()`; any other is `dat`.
     */
    private const array EXTENSIONS = [
        'text/html' => 'html', 'text/css' => 'css', 'text/javascript' => 'js', 'application/javascript' => 'js',
        'application/json' => 'json', 'text/plain' => 'txt', 'text/xml' => 'xml', 'application/xml' => 'xml',
        'image/png' => 'png', 'image/jpeg' => 'jpeg', 'image/gif' => 'gif', 'image/svg+xml' => 'svg', 'image/webp' => 'webp',
        'image/avif' => 'avif', 'image/x-icon' => 'ico', 'font/woff' => 'woff', 'font/woff2' => 'woff2',
        'application/pdf' => 'pdf', 'application/octet-stream' => 'bin',
    ];

    /**
     * The most bytes of a body that the trace keeps. Chrome gives a body whole, and PHP holds it
     * several times while it decodes it; a larger body stays out. A test sets a smaller limit.
     */
    private static int $maxBodySize = 5_242_880;

    private bool $stopped = false;

    /**
     * Whether the frames of a WebSocket stay out of the record, as `setOmitWebSocketFrames()` with
     * `PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES` in `tracing.ts`.
     */
    private readonly bool $omitFrames;

    private int $serial = 0;

    /**
     * Each step of a request that has not reached the trace: the current step by its scope and its
     * id, a step that a redirect or the same id again ended by the same key with `#` and its serial.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $exchanges = [];

    /**
     * The headers that Chrome sent on the wire for each step of a request, as `ResponseExtraInfoTracker`.
     *
     * @var array<string, array{request: list<list<Header>>, response: list<array{list<Header>, int|null}>, cache: bool}>
     */
    private array $extra = [];

    /**
     * The connection of each message whose answer has not come, by its id.
     *
     * @var array<int, Connection>
     */
    private array $waiting = [];

    /**
     * Each WebSocket of a page that has not closed, by its scope and its id, as `_webSockets` of
     * `frames.ts`: its URL, its entry once the page has asked for it, the wall time of its
     * timestamps, the time of its oldest and its newest frame, the file of its frames and its name
     * in the ZIP once a frame has come, its request and its response.
     *
     * @var array<string, Socket>
     */
    private array $sockets = [];

    /**
     * The WebSockets that a navigation of the main frame of their page left, as `_clearWebSockets()`:
     * they get no more events, and their entries go at the end of the record.
     *
     * @var list<Socket>
     */
    private array $left = [];

    /**
     * The frames of each page whose navigations this record follows, with its listener, by the
     * scope of the page.
     *
     * @var array<string, array{FrameManager, Closure(array<array-key, mixed>): void}>
     */
    private array $followed = [];

    /**
     * @param  Closure(string, string): ?string  $store  keeps the bytes under the name and gives the name in the ZIP, or null for a file that could not be written
     * @param  Closure(array<string, mixed>): void  $write  writes the entry to `trace.network`
     * @param  Closure(): float  $now  the clock of the trace, in milliseconds
     * @param  Closure(string, array<string, mixed>): ?string  $append  appends the line to the file of the name and gives the name in the ZIP, or null for a file that could not be written
     */
    public function __construct(private readonly Closure $store, private readonly Closure $write, private readonly Closure $now, private readonly Closure $append)
    {
        $omit = getenv('PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES');
        $this->omitFrames = $omit !== false && $omit !== '';
    }

    /**
     * Records the requests of the session: of a page, of a frame of another site in it, of a
     * dedicated worker of the page, whose requests belong to its main frame, or of a service worker.
     */
    public function listen(Session $session, ?Page $page, ?string $workerFrame = null, ?string $serviceWorker = null): void
    {
        $scope = $page?->guid() ?? (string) $serviceWorker;
        $handlers = [
            'requestWillBeSent' => fn (array $params) => $this->requestWillBeSent($scope, $session, $page, $workerFrame, $serviceWorker, $params),
            'requestWillBeSentExtraInfo' => fn (array $params) => $this->extraInfo($scope, $params, 'request'),
            'responseReceivedExtraInfo' => fn (array $params) => $this->extraInfo($scope, $params, 'response'),
            'requestServedFromCache' => fn (array $params) => $this->extraInfo($scope, $params, 'cache'),
            'responseReceived' => fn (array $params) => $this->responseReceived($scope, $params),
            'dataReceived' => fn (array $params) => $this->dataReceived($scope, $params),
            'loadingFinished' => fn (array $params) => $this->loadingFinished($scope, $session, $params),
            'loadingFailed' => fn (array $params) => $this->loadingFailed($scope, $params),
        ];

        // As `crNetworkManager.ts`: a WebSocket belongs to a page, not to a service worker.
        if ($page instanceof Page) {
            $handlers = [
                ...$handlers,
                'webSocketCreated' => fn (array $params) => $this->webSocketCreated($scope, $page, $params),
                'webSocketWillSendHandshakeRequest' => fn (array $params) => $this->webSocketRequest($scope, $params),
                'webSocketHandshakeResponseReceived' => fn (array $params) => $this->webSocketResponse($scope, $params),
                'webSocketFrameSent' => fn (array $params) => $this->webSocketFrame($scope, 'send', $params),
                'webSocketFrameReceived' => fn (array $params) => $this->webSocketFrame($scope, 'receive', $params),
                'webSocketFrameError' => fn (array $params) => $this->webSocketError($scope.' '.$this->text($params, 'requestId'), $this->text($params, 'errorMessage')),
                'webSocketClosed' => fn (array $params) => $this->webSocketClosed($scope, $params),
            ];
        }

        foreach ($handlers as $method => $handler) {
            $session->on('method:Network.'.$method, function (array $params) use ($handler): void {
                if (! $this->stopped) {
                    $handler($params);
                }
            });
        }

        // As `_onFrameNavigated()` of `crPage.ts`: a new document of the main frame leaves the
        // WebSockets of the page, as `frameCommittedNewDocumentNavigation()` of `frames.ts` does.
        if ($page instanceof Page && ! isset($this->followed[$scope])) {
            $frames = $page->frames();
            $listener = function (array $params) use ($scope, $frames): void {
                if ($this->text($this->object($params, 'frame'), 'id') === $frames->main()->id()) {
                    $this->clearWebSockets($scope);
                }
            };
            $frames->on('Page.frameNavigated', $listener);
            $this->followed[$scope] = [$frames, $listener];
        }
    }

    /**
     * Ends the record. To save it, the answers on their way get a second, as Node.js reads them
     * meanwhile; then each request that has not ended goes as it is, as `flushHarEntries()`.
     */
    public function stop(bool $save): void
    {
        $deadline = hrtime(true) + 1_000_000_000;

        // An answer of a browser that has ended does not come.
        while ($save && hrtime(true) < $deadline && ($connection = $this->waiting[array_key_first($this->waiting) ?? 0] ?? null) instanceof Connection && $connection->isConnected()) {
            if ($connection->waitForData(0.05)) {
                $connection->readData();
            }
        }

        $this->stopped = true;

        foreach ($this->followed as [$frames, $listener]) {
            $frames->off('Page.frameNavigated', $listener);
        }

        foreach ($this->waiting as $id => $connection) {
            $connection->abandon($id);
        }

        // As `flushHarEntries()`: each entry that has not ended goes as it is, a request or a
        // WebSocket, in the order of their start, as `onEntryStarted()` added them.
        $pending = $save ? [
            ...array_map(fn (array $exchange): array => [$this->integer($exchange, 'serial'), $this->entry($exchange)], array_values($this->exchanges)),
            ...array_map(fn (array $socket): array => [$socket['serial'], $this->socketEntry($socket)], [...$this->left, ...array_values($this->sockets)]),
        ] : [];
        usort($pending, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
        [$this->exchanges, $this->extra, $this->waiting, $this->sockets, $this->left, $this->followed] = [[], [], [], [], [], []];

        foreach ($pending as [, $entry]) {
            if ($entry !== null) {
                ($this->write)($entry);
            }
        }
    }

    /**
     * As `parseCookie()`.
     *
     * @return array<string, string|bool>
     */
    private static function cookie(string $text): array
    {
        $pairs = preg_split('/; */', $text) ?: [];
        $first = (string) array_shift($pairs);
        $equals = strpos($first, '=');
        $cookie = $equals === false ? ['name' => '', 'value' => trim($first)] : ['name' => trim(substr($first, 0, $equals)), 'value' => trim(substr($first, $equals + 1))];

        foreach ($pairs as $pair) {
            [$name, $value] = [...array_map(trim(...), explode('=', $pair, 2)), ''];

            match (strtolower($name)) {
                'domain' => $cookie['domain'] = $value,
                'expires' => $cookie['expires'] = self::date($value),
                'httponly' => $cookie['httpOnly'] = true,
                'max-age' => $cookie['expires'] = self::iso(microtime(true) * 1_000 + (float) $value * 1_000),
                'path' => $cookie['path'] = $value,
                'samesite' => $cookie['sameSite'] = $value,
                'secure' => $cookie['secure'] = true,
                default => null,
            };
        }

        return array_filter($cookie, static fn (string|bool|null $value): bool => $value !== null);
    }

    /**
     * As `toISOString()` of JavaScript.
     */
    private static function iso(float $milliseconds): string
    {
        $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', floor($milliseconds) / 1_000));

        return $date === false ? '' : $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * As `safeDateToISOString()` of a date in a cookie: null when the text is not a date.
     */
    private static function date(string $text): ?string
    {
        $time = strtotime($text);

        return $time === false ? null : self::iso($time * 1_000.0);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private static function number(array $values, string $key, float $default = 0.0): float
    {
        $value = $values[$key] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : $default;
    }

    /**
     * As `_onRequest()`: a request of a frame of the page, or of the service worker. The step
     * before a redirect ends without a body of its response.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function requestWillBeSent(string $scope, Session $session, ?Page $page, ?string $workerFrame, ?string $serviceWorker, array $params): void
    {
        $request = $this->object($params, 'request');
        $url = $this->text($request, 'url');
        $key = $scope.' '.$this->text($params, 'requestId');

        if (str_starts_with($url, 'data:')) {
            return;
        }

        $from = is_array($params['redirectResponse'] ?? null) ? $this->exchanges[$key] ?? null : null;
        $ended = $key.'#'.$this->integer($from ?? [], 'serial');

        // The same id again without a redirect: the steps before get no more events, so they go at
        // the end of the record, as `flushHarEntries()`, with their own headers on the wire.
        $chain = ! is_array($params['redirectResponse'] ?? null) ? array_keys(array_filter($this->exchanges, static fn (array $step): bool => $step['key'] === $key)) : [];

        if ($chain !== []) {
            $moved = isset($this->exchanges[$key]) ? $key.'#'.$this->integer($this->exchanges[$key], 'serial') : $chain[0];

            foreach ($chain as $slot) {
                $this->exchanges[$slot === $key ? $moved : $slot] = [...$this->exchanges[$slot], 'key' => $moved];
            }

            if (isset($this->extra[$key])) {
                $this->extra[$moved] = $this->extra[$key];
            }

            unset($this->exchanges[$key], $this->extra[$key]);
        }

        // The step before the redirect keeps its own key until the body of its request has come.
        if ($from !== null) {
            unset($this->exchanges[$key]);
            $this->exchanges[$ended] = [
                ...$from,
                'response' => $params['redirectResponse'],
                'extraInfo' => ($params['redirectHasExtraInfo'] ?? null) === true,
                'redirectURL' => $url,
                'ended' => true,
                'complete' => true,
                'finished' => true,
                'responseEnd' => (self::number($params, 'timestamp') - self::number($from, 'timestamp')) * 1_000,
            ];
        }

        $frame = is_string($params['frameId'] ?? null) ? $params['frameId'] : $workerFrame;

        if ($serviceWorker !== null || ($frame !== null && $page?->frames()->frame($frame) instanceof Frame)) {
            $wallTime = self::number($params, 'wallTime') * 1_000;
            $type = $params['type'] ?? null;
            $this->exchanges[$key] = [
                'key' => $key,
                'requestId' => $this->text($params, 'requestId'),
                'session' => $session,
                'serial' => ++$this->serial,
                'page' => $page?->guid(),
                'frame' => $serviceWorker === null ? 'frame@'.$frame : null,
                'worker' => $serviceWorker,
                'started' => self::iso($wallTime),
                // The event may wait in the pipe a moment: the time of the trace when Chrome sent it.
                'monotonic' => ($this->now)() - max(0.0, microtime(true) * 1_000 - $wallTime),
                'timestamp' => self::number($params, 'timestamp'),
                'type' => self::RESOURCE_TYPES[is_string($type) ? $type : ''] ?? 'other',
                'hop' => $from === null ? 0 : $this->integer($from, 'hop') + 1,
                'method' => $this->text($request, 'method'),
                'url' => $url,
                'headers' => $this->headers($request['headers'] ?? null, false),
                'awaitsBody' => ($request['hasPostData'] ?? null) === true,
                'postData' => null,
                'bodySize' => 0,
                'response' => null,
                'extraInfo' => false,
                'redirectURL' => '',
                'ended' => false,
                'complete' => false,
                'finished' => false,
                'responseEnd' => -1.0,
                'encoded' => null,
                'decoded' => 0,
                'failure' => null,
                'body' => null,
                'asking' => 0,
            ];
            $this->requestBody($key);
        } else {
            $this->forget($key);
        }

        if ($from !== null) {
            $this->settle($ended);
        }
    }

    /**
     * As `postDataBuffer()`: the body of the request, once the headers on the wire give its size.
     * The events carry no body: `Network.enable` limits it to one byte. Else the headers of the
     * event give it. As `_checkFinished()`, a step whose response or redirect has headers on the
     * wire waits for them, also after the end, until the trace ends. A body above the limit stays out.
     *
     * @param  string  $slot  the key of the step
     * @param  bool  $ended  the request has ended
     */
    private function requestBody(string $slot, bool $ended = false): void
    {
        $exchange = $this->exchanges[$slot] ?? [];

        if (($exchange['awaitsBody'] ?? null) !== true || ! $exchange['session'] instanceof Session) {
            return;
        }

        $wire = $this->extra[$this->text($exchange, 'key')]['request'][$this->integer($exchange, 'hop')] ?? null;
        $length = $this->header($wire ?? [], 'content-length')
            ?? ($ended || $wire !== null ? $this->header($this->headerList($exchange['headers']), 'content-length') : null);

        if (! is_numeric($length)) {
            $this->exchanges[$slot]['awaitsBody'] = $wire === null && (! $ended || $exchange['extraInfo'] === true);

            return;
        }

        $this->exchanges[$slot]['awaitsBody'] = false;
        $this->exchanges[$slot]['bodySize'] = (int) $length;

        if ((int) $length > self::$maxBodySize) {
            return;
        }

        $this->ask($slot, $exchange['session'], 'Network.getRequestPostData', ['requestId' => $this->text($exchange, 'requestId')], function (string $slot, array $result): void {
            $data = $this->text($result, 'postData');
            $bytes = ($result['base64Encoded'] ?? null) === true ? (string) base64_decode($data, true) : $data;
            $type = $this->header($this->headerList($this->exchanges[$slot]['headers'] ?? null), 'content-type') ?? 'application/octet-stream';
            $file = $bytes === '' ? null : ($this->store)(sha1($bytes).'.'.$this->extension($type), $bytes);
            $this->exchanges[$slot]['bodySize'] = strlen($bytes);
            $this->exchanges[$slot]['postData'] = $bytes === '' ? null : [
                'mimeType' => $type,
                'text' => '',
                'params' => $type === 'application/x-www-form-urlencoded' ? $this->params($bytes) : [],
                ...($file === null ? [] : ['_file' => $file]),
            ];
        });
    }

    /**
     * As `ResponseExtraInfoTracker`: the headers on the wire of each step, in their order. Chrome
     * may send them before the request, so they stay until the request ends.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function extraInfo(string $scope, array $params, string $kind): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');
        $this->extra[$key] ??= ['request' => [], 'response' => [], 'cache' => false];
        $text = $this->text($params, 'headersText');

        match ($kind) {
            'request' => $this->extra[$key]['request'][] = $this->headers($params['headers'] ?? null, true),
            'response' => $this->extra[$key]['response'][] = [$this->headers($params['headers'] ?? null, true), $text === '' ? null : strlen($text)],
            default => $this->extra[$key]['cache'] = true,
        };

        // The headers of a step may come after the redirect that ended it, or after the end.
        foreach ($kind === 'request' ? array_keys($this->exchanges) : [] as $slot) {
            if ($this->exchanges[$slot]['key'] === $key && $this->exchanges[$slot]['hop'] === count($this->extra[$key]['request']) - 1) {
                $this->requestBody($slot);
                $this->settle($slot);
            }
        }
    }

    /**
     * As `_onResponse()`.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function responseReceived(string $scope, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');

        if (isset($this->exchanges[$key]) && $this->exchanges[$key]['ended'] === false) {
            $this->exchanges[$key]['response'] = $this->object($params, 'response');
            $this->exchanges[$key]['extraInfo'] = ($params['hasExtraInfo'] ?? null) === true;
        }
    }

    /**
     * The bytes of the body as the page reads them, to know its size before it is fetched.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function dataReceived(string $scope, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');

        if (isset($this->exchanges[$key])) {
            $this->exchanges[$key]['decoded'] = $this->integer($this->exchanges[$key], 'decoded') + $this->integer($params, 'dataLength');
        }
    }

    /**
     * As `_onRequestFinished()`: the body of the response, except of a script, a redirect or a body
     * above the limit, then the entry. A request without a response waits for the end of the trace.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function loadingFinished(string $scope, Session $session, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');
        $this->endSteps($key);
        $exchange = $this->exchanges[$key] ?? null;

        if ($exchange === null) {
            $this->forget($key);

            return;
        }

        if ($exchange['ended'] === true) {
            return;
        }

        $response = is_array($exchange['response']) ? $exchange['response'] : null;
        $encoded = $this->integer($params, 'encodedDataLength');
        $this->exchanges[$key] = [
            ...$exchange,
            'ended' => true,
            'complete' => $response !== null,
            'finished' => $response !== null,
            'encoded' => $encoded,
            'responseEnd' => (int) ((self::number($params, 'timestamp') - self::number($exchange, 'timestamp')) * 1_000_000) / 1_000,
        ];
        $this->requestBody($key, true);

        // A call on a session that has gone fails at once: the step went with what it knew.
        if (! isset($this->exchanges[$key])) {
            return;
        }

        $status = $response === null ? 0 : $this->integer($response, 'status');
        // The size before the body comes: the bytes the page read, else the length in the headers of
        // a body that is plain or empty. Without either, a body compressed or from the cache has
        // none. A HEAD or a 204 has no body, whatever its headers say.
        $decoded = $this->integer($exchange, 'decoded');
        $headers = $this->responseHeaders($this->exchanges[$key]);
        $length = $this->header($headers, 'content-length');
        $length = $exchange['method'] === 'HEAD' || $status === 204 ? 0 : (is_numeric($length) ? (int) $length : null);

        $compressed = $this->header($headers, 'content-encoding') !== null;
        $known = $decoded > 0 ? $decoded : ($length !== null && (! $compressed || $length === 0) ? $length : null);
        $unknown = $known === null && ($compressed || ($this->extra[$key]['cache'] ?? false));
        $large = $unknown || ($decoded > 0 ? $decoded : max($encoded, $length ?? 0)) > self::$maxBodySize;
        // As `internalBody()` and `omitScripts`: a status of 3xx or a script gives no body, and no size.
        $bodiless = $response === null || $exchange['type'] === 'script' || ($status >= 300 && $status <= 399);

        if ($bodiless || $large) {
            $this->exchanges[$key]['body'] = ! $bodiless && $known !== null ? ['size' => $known] : null;
            $this->settle($key);

            return;
        }

        $this->ask($key, $session, 'Network.getResponseBody', ['requestId' => $this->text($params, 'requestId')], function (string $slot, array $result): void {
            $body = $this->text($result, 'body');
            $bytes = ($result['base64Encoded'] ?? null) === true ? (string) base64_decode($body, true) : $body;
            $type = $this->header($this->responseHeaders($this->exchanges[$slot]), 'content-type') ?? 'x-unknown';
            $this->exchanges[$slot]['body'] = ['size' => strlen($bytes), 'file' => ($this->store)(sha1($bytes).'.'.$this->extension($type), $bytes)];
        });
    }

    /**
     * As `_onRequestFailed()`.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function loadingFailed(string $scope, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');
        $this->endSteps($key);

        if (! isset($this->exchanges[$key])) {
            $this->forget($key);

            return;
        }

        if ($this->exchanges[$key]['ended'] === true) {
            return;
        }

        $error = $this->text($params, 'errorText');
        $this->exchanges[$key]['failure'] = $error !== '' ? $error : $this->text($params, 'blockedReason');
        $this->exchanges[$key]['ended'] = true;
        $this->exchanges[$key]['complete'] = true;
        $this->requestBody($key, true);
        $this->settle($key);
    }

    /**
     * The request has ended: a step before its redirect that waits for the headers on the wire
     * takes the size of its body from the headers of its event. Without one, a step whose redirect
     * had headers on the wire (`redirectHasExtraInfo`) waits on, as `requestBody()` says.
     */
    private function endSteps(string $key): void
    {
        foreach (array_keys($this->exchanges) as $slot) {
            if ($slot !== $key && $this->exchanges[$slot]['key'] === $key) {
                $this->requestBody($slot, true);
                $this->settle($slot);
            }
        }
    }

    /**
     * Sends the call for the step of the request; its answer comes to the callback with the key
     * of the step, an error counts for nothing. The step waits for the answer either way.
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(string, array<array-key, mixed>): void  $then
     */
    private function ask(string $key, Session $session, string $method, array $params, Closure $then): void
    {
        $serial = $this->integer($this->exchanges[$key], 'serial');
        $this->exchanges[$key]['asking'] = $this->integer($this->exchanges[$key], 'asking') + 1;
        $id = 0;
        $answer = function (?array $result) use (&$id, $key, $serial, $then): void {
            unset($this->waiting[$id]);
            // A redirect, or a request again under the same id, has moved the step to a key of its own.
            $slot = $this->integer($this->exchanges[$key] ?? [], 'serial') === $serial ? $key : $key.'#'.$serial;
            $this->exchanges[$slot]['asking'] = $this->integer($this->exchanges[$slot], 'asking') - 1;

            if ($result !== null) {
                $then($slot, $result);
            }

            $this->settle($slot);
        };

        try {
            $connection = $session->getConnection();
            assert($connection instanceof Connection);
            $id = $connection->sendWithCallback($session, new Message($method, $params), $answer);
            $this->waiting[$id] = $connection;
        } catch (Throwable) {
            // The session has gone with its frame or its worker.
            $answer(null);
        }
    }

    /**
     * Writes the entry of the step once it has ended, knows whether it has a body of the request,
     * and no answer for it is on its way.
     */
    private function settle(string $slot): void
    {
        $exchange = $this->exchanges[$slot] ?? [];

        if (($exchange['complete'] ?? null) === true && $exchange['asking'] === 0 && $exchange['awaitsBody'] === false) {
            unset($this->exchanges[$slot]);
            ($this->write)($this->entry($exchange));
            $this->forget($this->text($exchange, 'key'));
        }
    }

    /**
     * Drops the headers on the wire of a request once no step of it waits, as the tracker stops
     * tracking it.
     */
    private function forget(string $key): void
    {
        if (! in_array($key, array_column($this->exchanges, 'key'), true)) {
            unset($this->extra[$key]);
        }
    }

    /**
     * As `onWebSocketCreated()`: the WebSocket of the page, without its fragment.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function webSocketCreated(string $scope, Page $page, array $params): void
    {
        $this->sockets[$scope.' '.$this->text($params, 'requestId')] = [
            'url' => explode('#', $this->text($params, 'url'), 2)[0],
            'page' => $page,
            'entry' => null,
            'baseline' => 0.0,
            'oldest' => INF,
            'newest' => -INF,
            'file' => bin2hex(random_bytes(16)).'.jsonl',
            'written' => null,
            'serial' => 0,
            'requestHeaders' => null,
            'response' => null,
            'transfer' => -1,
            'failure' => null,
        ];
    }

    /**
     * As `_onWebSocketWillSendHandshakeRequest()` and `onWebSocketRequest()`: the entry of the
     * WebSocket on its first request, then the headers of the request.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function webSocketRequest(string $scope, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');

        if (! isset($this->sockets[$key])) {
            return;
        }

        $wallTime = self::number($params, 'wallTime') * 1_000;
        $this->sockets[$key]['baseline'] = $wallTime - self::number($params, 'timestamp') * 1_000;
        $this->notify($key, $wallTime);
        $this->sockets[$key]['requestHeaders'] = $this->headers($this->object($params, 'request')['headers'] ?? null, true);
    }

    /**
     * As `onWebSocketResponse()`: the status and the headers of the response; a status of 400 or
     * more is the error of the WebSocket.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function webSocketResponse(string $scope, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');

        if (! isset($this->sockets[$key]['entry'])) {
            return;
        }

        $response = $this->object($params, 'response');
        $status = $this->integer($response, 'status');
        $statusText = $this->text($response, 'statusText');
        $headers = $this->headers($response['headers'] ?? null, true);
        $this->sockets[$key]['response'] = ['status' => $status, 'statusText' => $statusText, 'headers' => $headers];
        $this->sockets[$key]['transfer'] = max(0, $this->sockets[$key]['transfer']) + $this->responseHeadersSize($headers, $statusText);

        if ($status >= 400) {
            $this->webSocketError($key, $statusText.': '.$status);
        }
    }

    /**
     * As `recordMessage()` and `updateTime()` of `_onWebSocket()`: the frame as a line of the file
     * of the WebSocket, and the time from its oldest to its newest frame. A frame that the page
     * receives adds its size on the wire. A frame without data counts for nothing, as in
     * `crNetworkManager.ts`.
     *
     * @param  'send'|'receive'  $type
     * @param  array<array-key, mixed>  $params
     */
    private function webSocketFrame(string $scope, string $type, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');
        $frame = $this->object($params, 'response');
        $data = $this->text($frame, 'payloadData');

        if (! isset($this->sockets[$key]['entry']) || $data === '') {
            return;
        }

        $socket = $this->sockets[$key];
        $opcode = $this->integer($frame, 'opcode');
        $wallTime = $socket['baseline'] + self::number($params, 'timestamp') * 1_000;
        // As `PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES` of `tracing.ts`: no frame, but the time and the size.
        if (! $this->omitFrames) {
            $socket['written'] = ($this->append)($socket['file'], ['type' => $type, 'time' => $wallTime, 'opcode' => $opcode, 'data' => $data]) ?? $socket['written'];
        }

        $socket['oldest'] = min($socket['oldest'], $wallTime);
        $socket['newest'] = max($socket['newest'], $wallTime);

        if ($type === 'receive') {
            // As `base64ByteLength()` for a frame that is not text.
            $length = $opcode === 1 ? strlen($data) : max(0, intdiv(strlen($data) * 3, 4) - match (true) {
                ($data[-2] ?? '') === '=' => 2,
                $data[-1] === '=' => 1,
                default => 0,
            });
            // RFC 6455: 2 bytes of the frame, 4 of the mask, and 2 or 8 more for a longer payload.
            $header = 6 + match (true) {
                $length >= 65_536 => 8,
                $length > 125 => 2,
                default => 0,
            };
            $socket['transfer'] = max(0, $socket['transfer']) + $header + $length;
        }

        $this->sockets[$key] = $socket;
    }

    /**
     * As `webSocketError()` of `frames.ts`: a WebSocket that the page has not asked for, such as one
     * whose connection was refused, gets its entry now, then the error.
     */
    private function webSocketError(string $key, string $message): void
    {
        if (isset($this->sockets[$key])) {
            $this->notify($key, null);
            $this->sockets[$key]['failure'] = $message;
        }
    }

    /**
     * As `webSocketClosed()` and the event `Close` of `_onWebSocket()`: a WebSocket that the page
     * has not asked for gets its entry now, and the entry goes to the trace.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function webSocketClosed(string $scope, array $params): void
    {
        $key = $scope.' '.$this->text($params, 'requestId');

        if (! isset($this->sockets[$key])) {
            return;
        }

        $this->notify($key, null);
        $entry = $this->socketEntry($this->sockets[$key]);
        unset($this->sockets[$key]);

        if ($entry !== null) {
            ($this->write)($entry);
        }
    }

    /**
     * As `_clearWebSockets()`: the WebSockets of the page get no more events. One that the page has
     * asked for keeps its entry until the end of the record.
     */
    private function clearWebSockets(string $scope): void
    {
        foreach ($this->sockets as $key => $socket) {
            if (str_starts_with($key, $scope.' ')) {
                unset($this->sockets[$key]);

                if ($socket['entry'] !== null) {
                    $this->left[] = $socket;
                }
            }
        }
    }

    /**
     * As `_onWebSocket()`, once for each WebSocket: the parts of its entry that `createHarEntry()`
     * fills at once, for the main frame of the page, with the wall time of its first request,
     * else the time now.
     */
    private function notify(string $key, ?float $wallTime): void
    {
        $socket = $this->sockets[$key];

        // The serial orders it among the requests, as `onEntryStarted()`.
        if ($socket['entry'] === null) {
            $socket['serial'] = ++$this->serial;
            $socket['entry'] = [
                'started' => self::iso($wallTime !== null && $wallTime > 0 ? $wallTime : microtime(true) * 1_000),
                'frame' => 'frame@'.$socket['page']->frames()->main()->id(),
                'monotonic' => ($this->now)(),
            ];
            $this->sockets[$key] = $socket;
        }
    }

    /**
     * The entry of the WebSocket, as `createHarEntry()` and the handlers of `_onWebSocket()` fill
     * it, or null before the page asked for it.
     *
     * @param  Socket  $socket
     * @return array<string, mixed>|null
     */
    private function socketEntry(array $socket): ?array
    {
        $created = $socket['entry'];

        if ($created === null) {
            return null;
        }

        $url = $socket['url'];
        $query = parse_url($url, PHP_URL_QUERY);
        $requestHeaders = $socket['requestHeaders'];
        $response = $socket['response'];
        $responseHeaders = $response['headers'] ?? [];

        return [
            'pageref' => $socket['page']->guid(),
            'startedDateTime' => $created['started'],
            'time' => $socket['newest'] >= $socket['oldest'] ? $socket['newest'] - $socket['oldest'] : -1,
            'request' => [
                'method' => 'GET',
                'url' => $url,
                'httpVersion' => self::FALLBACK_HTTP_VERSION,
                'cookies' => $this->cookies($requestHeaders ?? []),
                'headers' => $requestHeaders ?? [],
                'queryString' => $this->params(is_string($query) ? $query : ''),
                'headersSize' => $requestHeaders === null ? -1 : $this->requestHeadersSize($requestHeaders, $url, 'GET'),
                'bodySize' => -1,
            ],
            'response' => [
                'status' => $response['status'] ?? -1,
                'statusText' => $response['statusText'] ?? '',
                'httpVersion' => self::FALLBACK_HTTP_VERSION,
                'cookies' => array_map(static fn (array $header): array => self::cookie($header['value']), $this->named($responseHeaders, 'set-cookie')),
                'headers' => $responseHeaders,
                'content' => [
                    'size' => -1,
                    'mimeType' => $this->header($responseHeaders, 'content-type') ?? 'x-unknown',
                    ...($socket['written'] === null ? [] : ['_file' => $socket['written']]),
                ],
                'headersSize' => $response === null ? -1 : $this->responseHeadersSize($responseHeaders, $response['statusText']),
                'bodySize' => -1,
                'redirectURL' => '',
                '_transferSize' => $socket['transfer'],
                ...($socket['failure'] === null ? [] : ['_failureText' => $socket['failure']]),
            ],
            'cache' => new stdClass,
            'timings' => ['send' => -1, 'wait' => -1, 'receive' => -1],
            '_frameref' => $created['frame'],
            '_monotonicTime' => $created['monotonic'],
            '_resourceType' => 'websocket',
        ];
    }

    /**
     * The cookies of the headers of a request, as `_recordRequestHeadersAndCookies()`.
     *
     * @param  list<Header>  $headers
     * @return list<array<string, string|bool>>
     */
    private function cookies(array $headers): array
    {
        return array_merge([], ...array_map(static fn (array $header): array => array_map(self::cookie(...), explode(';', $header['value'])), $this->named($headers, 'cookie')));
    }

    /**
     * The entry of HAR, as `createHarEntry()` and the handlers of `HarTracer` fill it.
     *
     * @param  array<string, mixed>  $exchange
     * @return array<string, mixed>
     */
    private function entry(array $exchange): array
    {
        $response = is_array($exchange['response']) ? $exchange['response'] : null;
        $finished = $exchange['finished'] === true;
        $extra = $this->extra[$this->text($exchange, 'key')] ?? null;
        $wire = $response !== null && $exchange['extraInfo'] === true && $extra !== null && ! $extra['cache'];
        $hop = $this->integer($exchange, 'hop');
        $method = $this->text($exchange, 'method');
        $url = $this->text($exchange, 'url');
        $requestHeaders = ($wire ? $extra['request'][$hop] ?? null : null) ?? $this->headerList($exchange['headers']);
        $responseHeaders = $this->responseHeaders($exchange);
        $headersText = $wire ? $extra['response'][$hop][1] ?? null : null;
        $timing = $response !== null && ! ($extra['cache'] ?? false) ? $this->object($response, 'timing') : [];
        $at = static fn (string $name): float => self::number($timing, $name, -1.0);
        $responseEnd = self::number($exchange, 'responseEnd');
        $timings = $response === null ? ['send' => -1, 'wait' => -1, 'receive' => -1] : [
            'dns' => $at('dnsEnd') !== -1.0 ? $this->millis($at('dnsEnd') - $at('dnsStart')) : -1,
            'connect' => $at('connectEnd') !== -1.0 ? $this->millis($at('connectEnd') - $at('connectStart')) : -1,
            'ssl' => $at('connectEnd') !== -1.0 ? $this->millis($at('connectEnd') - $at('sslStart')) : -1,
            'send' => 0,
            'wait' => $at('receiveHeadersEnd') !== -1.0 ? $this->millis($at('receiveHeadersEnd') - $at('sendStart')) : -1,
            'receive' => $finished && $responseEnd !== -1.0 ? $this->millis($responseEnd - $at('receiveHeadersEnd')) : -1,
        ];
        $time = match (true) {
            $response !== null => array_sum(array_filter($timings, static fn (int|float $value): bool => $value > 0)),
            $exchange['failure'] !== null => ($this->now)() - self::number($exchange, 'monotonic'),
            default => -1,
        };
        $statusText = $response === null ? '' : $this->text($response, 'statusText', '');
        $headersSize = $headersText ?? $this->responseHeadersSize($responseHeaders, $statusText);
        $encoded = is_int($exchange['encoded']) ? $exchange['encoded'] : null;
        $contentLength = $this->header($responseHeaders, 'content-length');
        $bodySize = $encoded !== null ? $encoded - $headersSize : (is_numeric($contentLength) ? (int) $contentLength : 0);
        $body = is_array($exchange['body']) ? $exchange['body'] : [];
        $version = $finished ? $this->version($response['protocol'] ?? null) : self::FALLBACK_HTTP_VERSION;
        $query = parse_url($url, PHP_URL_QUERY);
        $security = $response === null ? [] : $this->object($response, 'securityDetails');
        $address = $response['remoteIPAddress'] ?? null;
        $port = $response['remotePort'] ?? null;
        $failure = is_string($exchange['failure']) ? ['_failureText' => $exchange['failure']] : [];

        return [
            ...(is_string($exchange['page']) ? ['pageref' => $exchange['page']] : []),
            'startedDateTime' => $exchange['started'],
            'time' => $time,
            'request' => [
                'method' => $method,
                'url' => $url,
                'httpVersion' => $version,
                'cookies' => $this->cookies($requestHeaders),
                'headers' => $requestHeaders,
                'queryString' => $this->params(is_string($query) ? $query : ''),
                ...(is_array($exchange['postData']) ? ['postData' => $exchange['postData']] : []),
                'headersSize' => $finished ? $this->requestHeadersSize($requestHeaders, $url, $method) : -1,
                'bodySize' => $exchange['bodySize'],
            ],
            'response' => $response === null ? [
                'status' => -1, 'statusText' => '', 'httpVersion' => self::FALLBACK_HTTP_VERSION, 'cookies' => [], 'headers' => [],
                'content' => ['size' => -1, 'mimeType' => 'x-unknown'], 'headersSize' => -1, 'bodySize' => -1, 'redirectURL' => '', '_transferSize' => -1, ...$failure,
            ] : [
                'status' => $this->integer($response, 'status'),
                'statusText' => $statusText,
                'httpVersion' => $version,
                'cookies' => array_map(static fn (array $header): array => self::cookie($header['value']), $this->named($responseHeaders, 'set-cookie')),
                'headers' => $responseHeaders,
                'content' => [
                    'size' => $body['size'] ?? -1,
                    'mimeType' => $this->header($responseHeaders, 'content-type') ?? 'x-unknown',
                    ...($finished ? ['compression' => max(0, $this->integer($body, 'size') - $bodySize)] : []),
                    ...(isset($body['file']) ? ['_file' => $body['file']] : []),
                ],
                'headersSize' => $finished ? $headersSize : -1,
                'bodySize' => $finished ? $bodySize : -1,
                'redirectURL' => $exchange['redirectURL'],
                '_transferSize' => $finished ? $encoded ?? $headersSize + $bodySize : -1,
                ...$failure,
            ],
            'cache' => new stdClass,
            'timings' => $timings,
            ...(is_string($exchange['frame']) ? ['_frameref' => $exchange['frame']] : []),
            '_monotonicTime' => $exchange['monotonic'],
            ...(is_string($exchange['worker']) ? ['_serviceWorkerRef' => $exchange['worker']] : []),
            '_resourceType' => $exchange['type'],
            ...($finished && is_string($address) && $address !== '' && is_int($port) ? ['serverIPAddress' => $address, '_serverPort' => $port] : []),
            ...($finished ? ['_securityDetails' => (object) array_intersect_key($security, array_flip(['protocol', 'subjectName', 'issuer', 'validFrom', 'validTo']))] : []),
        ];
    }

    /**
     * The headers of the response: those on the wire once they came, else those of the event.
     *
     * @param  array<string, mixed>  $exchange
     * @return list<Header>
     */
    private function responseHeaders(array $exchange): array
    {
        $response = is_array($exchange['response'] ?? null) ? $exchange['response'] : [];
        $extra = $this->extra[$this->text($exchange, 'key')] ?? null;
        $wire = ($exchange['extraInfo'] ?? null) === true && $extra !== null && ! $extra['cache'] ? $extra['response'][$this->integer($exchange, 'hop')][0] ?? null : null;

        return $wire ?? $this->headers($response['headers'] ?? null, false);
    }

    /**
     * As `headersObjectToArray()`: with `$split`, a value of several lines is a header per line.
     *
     * @return list<Header>
     */
    private function headers(mixed $object, bool $split): array
    {
        $headers = [];

        foreach (is_array($object) ? $object : [] as $name => $value) {
            foreach ($split ? explode("\n", is_string($value) ? $value : '') : [is_string($value) ? $value : ''] as $line) {
                $headers[] = ['name' => (string) $name, 'value' => $split ? trim($line) : $line];
            }
        }

        return $headers;
    }

    /**
     * @return list<Header>
     */
    private function headerList(mixed $headers): array
    {
        /** @var list<Header> $headers the headers that `headers()` gave */
        $headers = is_array($headers) ? $headers : [];

        return $headers;
    }

    /**
     * @param  list<Header>  $headers
     * @return list<Header>
     */
    private function named(array $headers, string $name): array
    {
        return array_values(array_filter($headers, static fn (array $header): bool => strtolower($header['name']) === $name));
    }

    /**
     * @param  list<Header>  $headers
     */
    private function header(array $headers, string $name): ?string
    {
        return $this->named($headers, $name)[0]['value'] ?? null;
    }

    /**
     * As `URLSearchParams`: each pair of the query or the form.
     *
     * @return list<Header>
     */
    private function params(string $query): array
    {
        $params = [];

        foreach (explode('&', $query) as $pair) {
            if ($pair !== '') {
                [$name, $value] = [...explode('=', $pair, 2), ''];
                $params[] = ['name' => urldecode($name), 'value' => urldecode($value)];
            }
        }

        return $params;
    }

    /**
     * As `requestHeadersSize()`.
     *
     * @param  list<Header>  $headers
     */
    private function requestHeadersSize(array $headers, string $url, string $method): int
    {
        $path = parse_url($url, PHP_URL_PATH);

        return 4 + strlen($method) + (is_string($path) && $path !== '' ? strlen($path) : 1) + 8 + $this->headersSize($headers);
    }

    /**
     * As `responseHeadersSize()`.
     *
     * @param  list<Header>  $headers
     */
    private function responseHeadersSize(array $headers, string $statusText): int
    {
        return 4 + 8 + 3 + strlen($statusText) + $this->headersSize($headers) + 2;
    }

    /**
     * @param  list<Header>  $headers
     */
    private function headersSize(array $headers): int
    {
        return array_sum(array_map(static fn (array $header): int => strlen($header['name']) + strlen($header['value']) + 4, $headers));
    }

    /**
     * As `internalHttpVersion()`.
     */
    private function version(mixed $protocol): string
    {
        return match ($protocol) {
            null, '', 'http/1.1' => self::FALLBACK_HTTP_VERSION,
            'h2' => 'HTTP/2.0',
            default => is_string($protocol) ? $protocol : self::FALLBACK_HTTP_VERSION,
        };
    }

    private function extension(string $type): string
    {
        return self::EXTENSIONS[strtolower(trim(explode(';', $type)[0]))] ?? 'dat';
    }

    /**
     * As `millisToRoundishMillis()`.
     */
    private function millis(float $value): float
    {
        return (int) ($value * 1_000) / 1_000;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function object(array $values, string $key): array
    {
        return is_array($values[$key] ?? null) ? $values[$key] : [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function text(array $values, string $key, string $default = ''): string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : $default;
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function integer(array $values, string $key): int
    {
        $value = $values[$key] ?? null;

        return is_int($value) || is_float($value) ? (int) $value : 0;
    }
}
