<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * A WebSocket of a page, as `WebSocketDispatcher` of Playwright 1.65.1: it has events, but no method.
 *
 * @internal
 */
final readonly class WebSocketObject implements ProtocolObject
{
    private string $guid;

    public function __construct(public string $url)
    {
        $this->guid = 'ws@'.bin2hex(random_bytes(16));
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'WebSocket';
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        return null;
    }
}
