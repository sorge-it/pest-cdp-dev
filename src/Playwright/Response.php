<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * The response to a request, as `Response` of Playwright 1.65.1.
 *
 * @internal
 *
 * @phpstan-import-type Headers from Request
 */
final class Response implements ProtocolObject
{
    public bool $isTold = false;

    private static int $last = 0;

    private readonly string $guid;

    /**
     * @param  Headers  $headers
     * @param  array<string, float>  $timing  the type `ResourceTiming` of the protocol
     */
    public function __construct(
        private readonly Request $request,
        public readonly int $status,
        private readonly string $statusText,
        private readonly array $headers,
        private array $timing,
        private readonly bool $isFromServiceWorker,
    ) {
        $this->guid = 'response@'.++self::$last;
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'Response';
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        return null;
    }

    /** The request has ended these milliseconds after its start, as `_requestFinished()`. */
    public function finish(float $end): void
    {
        $this->request->end = max($end, $this->timing['responseStart']);

        // One from the memory cache starts at its end.
        if ($this->timing['requestStart'] === -1.0) {
            $this->timing['requestStart'] = $this->request->end;
        }
    }

    /** @return array<string, mixed> */
    public function initializer(): array
    {
        return [
            'request' => ['guid' => $this->request->guid()],
            'url' => $this->request->url,
            'status' => $this->status,
            'statusText' => $this->statusText,
            'headers' => $this->headers,
            'timing' => $this->timing,
            'fromServiceWorker' => $this->isFromServiceWorker,
        ];
    }
}
