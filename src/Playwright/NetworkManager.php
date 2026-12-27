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
use stdClass;

/**
 * The network of a context in each of its sessions, as `CRNetworkManager` of Playwright 1.65.1:
 * offline, extra headers and credentials. The domain `Network` is on only offline, with extra
 * headers, which Chrome sends only then (P1), or while a trace records the requests. Once a page
 * has headers of its own, it stays on.
 *
 * @internal
 */
final class NetworkManager
{
    /**
     * The domain `Network` without the bodies of the requests in its events: nothing reads them,
     * and a form post would take its size twice in each event. 0 would mean no limit.
     */
    private const array NETWORK = ['Network.enable', ['maxPostDataSize' => 1]];

    private const array INTERCEPTION = [
        ['Network.setCacheDisabled', ['cacheDisabled' => true]],
        ['Fetch.enable', ['handleAuthRequests' => true, 'patterns' => [['urlPattern' => '*', 'requestStage' => 'Request']]]],
    ];

    /** The body of each request of the page of the storage state, as Playwright fulfills it. */
    private const string BLANK = '<html></html>';

    /**
     * The requests that got credentials once: a second ask cancels, as in Playwright, and ends the
     * entry. Playwright also ends it with the request, which needs the domain `Network`; here an
     * entry stays only for credentials that the server took, and Chrome then sends them to its
     * space itself.
     *
     * @var array<string, true>
     */
    private array $attempts = [];

    private bool $traced = false;

    /** Whether a page has got headers of its own, which end with the domain `Network`. */
    private bool $pageHeaders = false;

    /**
     * @param  list<array{name: string, value: string}>  $headers  the option `extraHTTPHeaders`
     * @param  list<array{username: string, password: string, origin: ?string, send: ?string}>  $credentials  the option `httpCredentials`
     * @param  array{username: string, password: string}|null  $proxyCredentials  those of the option `proxy`
     */
    public function __construct(
        private array $headers,
        private array $credentials,
        private readonly ?array $proxyCredentials,
        private bool $offline,
    ) {}

    /**
     * The calls that set up the network of a new session, as `addSession()`.
     *
     * @param  bool  $merged  for a page: one header per name in any case, the last wins; a service worker takes them as they are
     * @param  bool  $blank  for the page of the storage state: each request gets an empty page
     * @param  list<array{name: string, value: string}>  $headers  those of the page
     * @return list<array{string, array<string, mixed>}>
     */
    public function setup(bool $merged = true, bool $blank = false, array $headers = []): array
    {
        $calls = $this->offline || $this->headers !== [] || $headers !== [] || ($this->traced && ! $blank) ? [self::NETWORK] : [];

        if ($blank || $this->isIntercepting()) {
            $calls = [...$calls, ...self::INTERCEPTION];
        }

        if ($this->offline) {
            $calls[] = $this->conditions();
        }

        if ($this->headers !== [] || $headers !== []) {
            $calls[] = ['Network.setExtraHTTPHeaders', ['headers' => $this->headerObject($merged, $headers)]];
        }

        return $calls;
    }

    /** The `origin` of `new URL()`; null for a URL without a scheme or a host. */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;

        return $scheme.'://'.strtolower($parts['host']).($port === null || $port === (['http' => 80, 'https' => 443][$scheme] ?? null) ? '' : ':'.$port);
    }

    /**
     * A trace records the requests of each session, as `tracing.ts` of Playwright does with the
     * events of the domain `Network`: the calls that turn it on in each session, unless the context
     * is offline or sends extra headers, which already did.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    public function trace(): array
    {
        $this->traced = true;

        return $this->offline || $this->headers !== [] ? [] : [self::NETWORK];
    }

    /**
     * The trace has stopped: the calls that turn the domain `Network` off again in each session,
     * unless the context is offline or sends extra headers, also those of a page.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    public function untrace(): array
    {
        $this->traced = false;

        return $this->offline || $this->headers !== [] || $this->pageHeaders ? [] : [['Network.disable', []]];
    }

    /**
     * The calls that turn the domain `Network` on in a session for a wait that reads a failed
     * request, and those that turn it off again, unless an option or a trace needs the domain.
     *
     * @return array{list<array{string, array<string, mixed>}>, list<array{string, array<string, mixed>}>}
     */
    public function watch(): array
    {
        return [[self::NETWORK], $this->setup() === [] && ! $this->pageHeaders ? [['Network.disable', []]] : []];
    }

    /**
     * The calls that give each session of a page its headers after those of the context, as
     * `updateExtraHTTPHeaders()`.
     *
     * @param  list<array{name: string, value: string}>  $headers
     * @return list<array{string, array<string, mixed>}>
     */
    public function setPageHeaders(array $headers): array
    {
        $this->pageHeaders = true;

        return $this->headerCalls($headers);
    }

    /**
     * @param  list<array{name: string, value: string}>  $headers
     * @return list<array{name: string, value: string}> those before
     */
    public function setHeaders(array $headers): array
    {
        [$before, $this->headers] = [$this->headers, $headers];

        return $before;
    }

    /**
     * The calls that give a session the headers of the context, and after them those of its page.
     *
     * @param  list<array{name: string, value: string}>|null  $headers  null for a service worker, which takes those of the context as they are
     * @return list<array{string, array<string, mixed>}>
     */
    public function headerCalls(?array $headers): array
    {
        return [self::NETWORK, ['Network.setExtraHTTPHeaders', ['headers' => $this->headerObject($headers !== null, $headers ?? [])]]];
    }

    /** @return list<array{username: string, password: string, origin: ?string, send: ?string}> */
    public function credentials(): array
    {
        return $this->credentials;
    }

    /**
     * Takes the credentials of HTTP authentication, as `authenticate()`, and gives the calls for
     * each session: none while the requests pause already, or do not need to.
     *
     * @param  list<array{username: string, password: string, origin: ?string, send: ?string}>  $credentials
     * @return list<array{string, array<string, mixed>}>
     */
    public function setCredentials(array $credentials): array
    {
        $before = $this->isIntercepting();
        $this->credentials = $credentials;

        return match (true) {
            $before === $this->isIntercepting() => [],
            $before => [['Network.setCacheDisabled', ['cacheDisabled' => false]], ['Fetch.disable', []]],
            default => self::INTERCEPTION,
        };
    }

    /**
     * The calls that clear the cache for a session, as `clearCache()`: the cache in the memory goes
     * once it is turned off. A worker refuses the last one.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    public function clearCache(): array
    {
        return [
            ['Network.setCacheDisabled', ['cacheDisabled' => true]],
            ...($this->isIntercepting() ? [] : [['Network.setCacheDisabled', ['cacheDisabled' => false]]]),
            ['Network.clearBrowserCache', []],
        ];
    }

    public function isOffline(): bool
    {
        return $this->offline;
    }

    /**
     * Sets the state and gives the calls for each session, as `setOffline()`. Chrome stops a
     * `fetch()` of the page only while the domain `Network` is on; with extra headers or a trace it
     * stays on.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    public function setOffline(bool $offline): array
    {
        $this->offline = $offline;
        $domain = $this->headers === [] && ! $this->traced;

        return match (true) {
            $offline && $domain => [self::NETWORK, $this->conditions()],
            $domain && ! $this->pageHeaders => [$this->conditions(), ['Network.disable', []]],
            default => [$this->conditions()],
        };
    }

    /**
     * Lets each paused request go on, or gives it an empty page for the storage state. A request for
     * credentials gets those of its origin or of the proxy, once, as `_onAuthRequired()`; without
     * them, it ends at the answer of the server or the proxy.
     */
    public function listen(Session $session, bool $blank = false): void
    {
        $connection = $session->getConnection();
        assert($connection instanceof Connection);

        $session->on('method:Fetch.requestPaused', static function (array $params) use ($connection, $session, $blank): void {
            $connection->sendWithoutAnswer($session, $blank
                ? new Message('Fetch.fulfillRequest', ['requestId' => $params['requestId'] ?? null, 'responseCode' => 200, 'responsePhrase' => 'OK', 'responseHeaders' => [], 'body' => base64_encode(self::BLANK)])
                : new Message('Fetch.continueRequest', ['requestId' => $params['requestId'] ?? null]));
        });
        $session->on('method:Fetch.authRequired', function (array $params) use ($connection, $session): void {
            $challenge = is_array($params['authChallenge'] ?? null) ? $params['authChallenge'] : [];
            $request = is_array($params['request'] ?? null) ? $params['request'] : [];
            // The credentials of the proxy answer only the proxy, never the site; a challenge without
            // its source gets none.
            $proxy = ($challenge['source'] ?? null) === 'Proxy';
            $credentials = match ($challenge['source'] ?? null) {
                'Proxy' => $this->proxyCredentials,
                'Server' => $this->matching(Call::string($request, 'url')),
                default => null,
            };
            $attempt = sprintf('%s %s %d', $session->getSessionId(), Call::string($params, 'requestId'), $proxy);
            // Where Playwright answers `Default`, this cancels: the headless shell then shows the
            // answer 401 or 407 either way, but Chromium fails a navigation and holds a `fetch()`.
            $response = $credentials !== null && ! isset($this->attempts[$attempt]) ? 'ProvideCredentials' : 'CancelAuth';

            if ($response === 'ProvideCredentials') {
                $this->attempts[$attempt] = true;
            } else {
                unset($this->attempts[$attempt]);
            }

            $connection->sendWithoutAnswer($session, new Message('Fetch.continueWithAuth', [
                'requestId' => $params['requestId'],
                'authChallengeResponse' => ['response' => $response, ...($credentials === null ? [] : ['username' => $credentials['username'], 'password' => $credentials['password']])],
            ]));
        });
    }

    /** Whether each request pauses, for the credentials of the server or of the proxy. */
    private function isIntercepting(): bool
    {
        return $this->credentials !== [] || $this->proxyCredentials !== null;
    }

    /**
     * As `crNetworkManager.ts`: a latency of 0 and a throughput of -1 remove any throttling.
     *
     * @return array{string, array<string, mixed>}
     */
    private function conditions(): array
    {
        return ['Network.emulateNetworkConditions', ['offline' => $this->offline, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]];
    }

    /**
     * As `headersArrayToObject()`, for a page after `mergeHeaders()`.
     *
     * @param  list<array{name: string, value: string}>  $more  the headers of the page
     */
    private function headerObject(bool $merged, array $more): stdClass
    {
        $headers = [];

        foreach ([...$this->headers, ...$more] as ['name' => $name, 'value' => $value]) {
            $headers[$merged ? strtolower($name) : $name] = [$name, $value];
        }

        return (object) array_column($headers, 1, 0);
    }

    /**
     * As `findMatchingHttpCredentials()`: the first without an origin, or with the origin of the URL
     * in any case.
     *
     * @return array{username: string, password: string, origin: ?string, send: ?string}|null
     */
    private function matching(string $url): ?array
    {
        $origin = self::origin($url);

        foreach ($this->credentials as $credentials) {
            if (($credentials['origin'] ?? '') === '' || strtolower((string) $credentials['origin']) === $origin) {
                return $credentials;
            }
        }

        return null;
    }
}
