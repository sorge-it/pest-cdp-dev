<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * A request that a page or a service worker has sent, or one step of its redirects, as `Request` of
 * Playwright 1.65.1.
 *
 * @internal
 *
 * @phpstan-type Headers list<array{name: string, value: string}>
 */
final class Request implements ProtocolObject
{
    public ?Response $response = null;

    /** The milliseconds from the start of the request to its end, -1 without them. */
    public float $end = -1.0;

    /** Whether the test knows the request. */
    public bool $isTold = false;

    /** Whether its document is the one of the frame, which can still load. */
    public bool $isCommitted = false;

    /**
     * The parameters of the `Fetch.continueRequest` that answered the route of the first step, for a
     * restart by Chrome and for each redirect.
     *
     * @var array<string, mixed>|null
     */
    public ?array $continued;

    private static int $last = 0;

    /**
     * The headers that the test gave it.
     *
     * @var Headers|null
     */
    private ?array $overrides = null;

    private readonly string $guid;

    /**
     * @param  string|null  $frame  the id of the frame; null for a service worker
     * @param  string  $url  without its fragment
     * @param  string  $type  the resource type of Playwright
     * @param  string|null  $body  in base64
     * @param  Headers  $headers
     * @param  float  $timestamp  the seconds of the browser at the start
     * @param  float  $wallTime  the seconds from the epoch at the start
     * @param  string|null  $serviceWorker  the guid of the service worker; null for a frame
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $frame,
        public private(set) string $url,
        private readonly string $type,
        private string $method,
        private ?string $body,
        public readonly array $headers,
        public readonly bool $isNavigation,
        public readonly ?self $from,
        public readonly float $timestamp,
        public readonly float $wallTime,
        private readonly ?string $serviceWorker = null,
    ) {
        $this->guid = 'request@'.++self::$last;
        $this->continued = $from?->continued;
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'Request';
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        return null;
    }

    /** Whether a frame asks for the icon of the site, which Playwright does not tell. */
    public function isFavicon(): bool
    {
        return ($this->frame !== null && str_ends_with($this->url, '/favicon.ico')) || $this->from?->isFavicon() === true;
    }

    /**
     * Takes what the answer of the test to its route changes, as `_applyOverrides()`.
     *
     * @param  string|null  $body  in base64
     * @param  Headers|null  $headers
     */
    public function override(?string $url, ?string $method, ?string $body, ?array $headers): void
    {
        $this->url = in_array($url, [null, ''], true) ? $this->url : $url;
        $this->method = in_array($method, [null, ''], true) ? $this->method : $method;
        $this->body = in_array($body, [null, ''], true) ? $this->body : $body;
        $this->overrides = $headers ?? $this->overrides;
    }

    /** The value of the header in any case, also of one that the test changed. */
    public function header(string $name): ?string
    {
        return array_find($this->overrides ?? $this->headers, static fn (array $header): bool => strtolower($header['name']) === $name)['value'] ?? null;
    }

    /** @return array<string, mixed> */
    public function initializer(): array
    {
        return [
            ...($this->frame === null ? ['serviceWorker' => ['guid' => $this->serviceWorker]] : ['frame' => ['guid' => 'frame@'.$this->frame]]),
            'url' => $this->url,
            'resourceType' => $this->type,
            'method' => $this->method,
            ...($this->body === null ? [] : ['postData' => $this->body]),
            'headers' => $this->overrides ?? $this->headers,
            'isNavigationRequest' => $this->isNavigation,
            ...($this->from instanceof self ? ['redirectedFrom' => ['guid' => $this->from->guid]] : []),
        ];
    }
}
