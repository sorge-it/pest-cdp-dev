<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;

/**
 * A request that waits for the answer of the test, as `Route` of Playwright 1.65.1.
 *
 * @internal
 *
 * @phpstan-import-type Headers from Request
 */
final class Route implements ProtocolObject
{
    /** The reasons of Chrome by the error codes of `abort`. */
    private const array ERRORS = [
        'aborted' => 'Aborted', 'accessdenied' => 'AccessDenied', 'addressunreachable' => 'AddressUnreachable', 'blockedbyclient' => 'BlockedByClient',
        'blockedbyresponse' => 'BlockedByResponse', 'connectionaborted' => 'ConnectionAborted', 'connectionclosed' => 'ConnectionClosed',
        'connectionfailed' => 'ConnectionFailed', 'connectionrefused' => 'ConnectionRefused', 'connectionreset' => 'ConnectionReset',
        'internetdisconnected' => 'InternetDisconnected', 'namenotresolved' => 'NameNotResolved', 'timedout' => 'TimedOut', 'failed' => 'Failed',
    ];

    /** The headers that a page cannot set, so the test cannot change them. */
    private const array FORBIDDEN_HEADERS = [
        'accept-charset', 'accept-encoding', 'access-control-request-headers', 'access-control-request-method', 'connection', 'content-length',
        'cookie', 'date', 'dnt', 'expect', 'host', 'keep-alive', 'origin', 'referer', 'set-cookie', 'te', 'trailer', 'transfer-encoding', 'upgrade', 'via',
    ];

    private const array STATUS_TEXTS = [
        100 => 'Continue', 101 => 'Switching Protocols', 102 => 'Processing', 103 => 'Early Hints',
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 203 => 'Non-Authoritative Information', 204 => 'No Content', 205 => 'Reset Content',
        206 => 'Partial Content', 207 => 'Multi-Status', 208 => 'Already Reported', 226 => 'IM Used',
        300 => 'Multiple Choices', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified', 305 => 'Use Proxy',
        306 => 'Switch Proxy', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed',
        406 => 'Not Acceptable', 407 => 'Proxy Authentication Required', 408 => 'Request Timeout', 409 => 'Conflict', 410 => 'Gone',
        411 => 'Length Required', 412 => 'Precondition Failed', 413 => 'Payload Too Large', 414 => 'URI Too Long', 415 => 'Unsupported Media Type',
        416 => 'Range Not Satisfiable', 417 => 'Expectation Failed', 418 => "I'm a teapot", 421 => 'Misdirected Request', 422 => 'Unprocessable Entity',
        423 => 'Locked', 424 => 'Failed Dependency', 425 => 'Too Early', 426 => 'Upgrade Required', 428 => 'Precondition Required',
        429 => 'Too Many Requests', 431 => 'Request Header Fields Too Large', 451 => 'Unavailable For Legal Reasons',
        500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout',
        505 => 'HTTP Version Not Supported', 506 => 'Variant Also Negotiates', 507 => 'Insufficient Storage', 508 => 'Loop Detected',
        510 => 'Not Extended', 511 => 'Network Authentication Required',
    ];

    /** The guid of the page or of the context whose pattern took the request. */
    public ?string $owner = null;

    private static int $last = 0;

    private readonly string $guid;

    private bool $handled = false;

    /**
     * @param  Page|null  $page  null for a service worker of the context
     * @param  Session  $session  that holds the request
     * @param  string  $id  of the request in the domain `Fetch`
     */
    public function __construct(private readonly Context $context, private readonly ?Page $page, private readonly Request $request, private readonly Session $session, private readonly string $id)
    {
        $this->guid = 'route@'.++self::$last;
    }

    /**
     * As `applyHeadersOverrides()`: a header that a page cannot set keeps its value.
     *
     * @param  Headers  $original
     * @param  Headers  $overrides
     * @return Headers
     */
    public static function headers(array $original, array $overrides): array
    {
        $headers = [];

        foreach ([...array_filter($overrides, static fn (array $header): bool => ! self::isForbidden($header)), ...array_filter($original, self::isForbidden(...))] as $header) {
            $headers[strtolower($header['name'])] = $header;
        }

        return array_values($headers);
    }

    /**
     * Without `cookie`: Chrome would send its value from here in place of the one in its store.
     *
     * @param  Headers  $headers
     * @return Headers
     */
    public static function withoutCookie(array $headers): array
    {
        return array_values(array_filter($headers, static fn (array $header): bool => strtolower($header['name']) !== 'cookie'));
    }

    public static function statusText(int $status): string
    {
        return self::STATUS_TEXTS[$status] ?? 'Unknown';
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'Route';
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        $answer = match ($method) {
            'abort' => $this->abort($params),
            'continue' => $this->continue($params),
            'fulfill' => $this->fulfill($params),
            'redirectNavigationRequest' => $this->redirect($params),
            default => null,
        };

        if (! $answer instanceof Closure) {
            return null;
        }

        $run = function () use ($answer): void {
            if ($this->handled) {
                throw new BrowserException('Route is already handled!');
            }

            $this->handled = true;
            $answer();
        };
        // As Playwright, a redirect is no action of the trace.
        $method === 'redirectNavigationRequest' ? $run() : $this->context->tracing()->call(null, 'Route', $method, $params, $run);

        return [];
    }

    /** The owner has no pattern any more, so its request goes on, as `removeHandler()`. */
    public function release(string $owner): void
    {
        if ($this->owner === $owner && ! $this->handled) {
            $this->pass();
        }
    }

    /** Lets the request go on as it is, as no pattern takes it. It waits for no answer. */
    public function pass(): void
    {
        $this->request->continued = [];
        $this->notify('Fetch.continueRequest', []);
    }

    /** Ends the request before it goes out. It waits for no answer. */
    public function drop(): void
    {
        $this->notify('Fetch.failRequest', ['errorReason' => self::ERRORS['aborted']]);
    }

    /** @param  array{name: string, value: string}  $header */
    private static function isForbidden(array $header): bool
    {
        $name = strtolower($header['name']);

        return in_array($name, self::FORBIDDEN_HEADERS, true)
            || str_starts_with($name, 'proxy-')
            || str_starts_with($name, 'sec-')
            || (in_array($name, ['x-http-method', 'x-http-method-override', 'x-method-override'], true) && in_array(strtoupper($header['value']), ['CONNECT', 'TRACE', 'TRACK'], true));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Headers|null
     */
    private function headersOf(array $params): ?array
    {
        return Validator::optional($params, 'headers', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, ContextOptions::nameValue(...)));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Closure(): void
     */
    private function abort(array $params): Closure
    {
        $code = Validator::optional($params, 'errorCode', '', Validator::string(...)) ?? '';
        $code = $code === '' ? 'failed' : $code;

        return fn () => $this->answer('Fetch.failRequest', ['errorReason' => self::ERRORS[$code] ?? throw new BrowserException('Unknown error code: '.$code)]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Closure(): void
     */
    private function continue(array $params): Closure
    {
        $url = Validator::optional($params, 'url', '', Validator::string(...)) ?? '';
        $method = Validator::optional($params, 'method', '', Validator::string(...));
        $headers = $this->headersOf($params);
        $body = Validator::optional($params, 'postData', '', Validator::binary(...)) ?? '';
        Validator::required($params, 'isFallback', '', 'boolean', Validator::boolean(...));

        return function () use ($url, $method, $headers, $body): void {
            if ($url !== '') {
                $scheme = parse_url($url, PHP_URL_SCHEME);

                match (true) {
                    ! is_string($scheme) => throw new BrowserException('Invalid URL'),
                    strtolower($scheme) !== parse_url($this->request->url, PHP_URL_SCHEME) => throw new BrowserException('New URL must have same protocol as overridden URL'),
                    default => null,
                };
            }

            $headers = $headers === null ? null : self::headers($this->request->headers, $headers);
            $this->request->override($url, $method, $body, $headers);
            $this->request->continued = [
                ...($url === '' ? [] : ['url' => $url]),
                ...($method === null ? [] : ['method' => $method]),
                ...($body === '' ? [] : ['postData' => $body]),
                ...($headers === null ? [] : ['headers' => self::withoutCookie($headers)]),
            ];
            $this->answer('Fetch.continueRequest', $this->request->continued);
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Closure(): void
     */
    private function fulfill(array $params): Closure
    {
        $status = Validator::optional($params, 'status', '', Validator::integer(...)) ?? 0;
        $status = $status === 0 ? 200 : $status;

        $headers = $this->headersOf($params) ?? [];
        $body = Validator::optional($params, 'body', '', Validator::string(...));
        $isBase64 = Validator::optional($params, 'isBase64', '', Validator::boolean(...)) ?? false;
        $uid = Validator::optional($params, 'fetchResponseUid', '', Validator::string(...)) ?? '';

        return function () use ($status, $headers, $body, $isBase64, $uid): void {
            // No context has an `APIRequestContext`, so none keeps the response of an uid.
            if ($body === null && $uid !== '') {
                throw new BrowserException('Fetch response has been disposed');
            }

            $this->answer('Fetch.fulfillRequest', [
                'responseCode' => $status,
                'responsePhrase' => self::statusText($status),
                'responseHeaders' => $this->responseHeaders($headers),
                'body' => $isBase64 ? $body ?? '' : base64_encode($body ?? ''),
            ]);
        };
    }

    /**
     * As `_maybeAddCorsHeaders()`: a page of another origin may read the answer, unless the test says
     * who may. Each line of a `set-cookie` is a header, as `splitSetCookieHeader()`.
     *
     * @param  Headers  $headers
     * @return Headers
     */
    private function responseHeaders(array $headers): array
    {
        $origin = $this->request->header('origin') ?? '';

        if ($origin !== '' && str_starts_with($this->request->url, 'http') && NetworkManager::origin($this->request->url) !== trim($origin) && ! in_array('access-control-allow-origin', array_column($headers, 'name'), true)) {
            $headers = [...$headers, ['name' => 'access-control-allow-origin', 'value' => $origin], ['name' => 'access-control-allow-credentials', 'value' => 'true'], ['name' => 'vary', 'value' => 'Origin']];
        }

        return array_merge(...array_map(static fn (array $header): array => strtolower($header['name']) === 'set-cookie'
            ? array_map(static fn (string $value): array => ['name' => 'set-cookie', 'value' => $value], explode("\n", $header['value']))
            : [$header], $headers));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Closure(): void
     */
    private function redirect(array $params): Closure
    {
        $url = Validator::required($params, 'url', '', 'string', Validator::string(...));

        return fn () => $this->page instanceof Page && $this->request->isNavigation && $this->request->frame !== null
            ? $this->page->frames()->redirect($this->request->frame, $this->request->id, $url, $this->request->header('referer'))
            : throw new BrowserException('Assertion error');
    }

    /** @param  array<string, mixed>  $params */
    private function notify(string $method, array $params): void
    {
        $this->handled = true;
        $connection = $this->session->getConnection();
        assert($connection instanceof Connection);
        $connection->sendWithoutAnswer($this->session, new Message($method, ['requestId' => $this->id, ...$params]));
    }

    /**
     * Gives Chrome the answer. As `catchDisallowedErrors()`, a request that the page gave up meanwhile
     * takes any.
     *
     * @param  array<string, mixed>  $params
     */
    private function answer(string $method, array $params): void
    {
        try {
            Call::send($this->session, $method, ['requestId' => $this->id, ...$params]);
        } catch (BrowserException $browserException) {
            if (str_contains($browserException->getMessage(), 'Invalid http status code or phrase') || str_contains($browserException->getMessage(), 'Unsafe header')) {
                throw $browserException;
            }
        } catch (GoneException) {
            // The page has closed, and its request with it.
        }
    }
}
