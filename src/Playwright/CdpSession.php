<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Connection;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;

/**
 * A CDP session of a test on a page or a frame of another site, as `CDPSession` of Playwright: a
 * session of its own, so a domain that the test turns on or off changes nothing for the package.
 *
 * @internal
 */
final class CdpSession
{
    private bool $open = true;

    private readonly Session $session;

    /** @var Closure(array<array-key, mixed>): void */
    private readonly Closure $detached;

    public function __construct(private readonly Chrome $chrome, string $targetId)
    {
        $id = Call::string($this->call($chrome->connection(), 'Target.attachToTarget', ['targetId' => $targetId, 'flatten' => true]), 'sessionId');
        $this->session = $chrome->connection()->createSession($targetId, $id);
        $this->detached = $this->detached(...);
        $chrome->connection()->on('method:Target.detachedFromTarget', $this->detached);
    }

    public function guid(): string
    {
        return 'cdp-session@'.$this->session->getSessionId();
    }

    /** Whether neither the test nor the end of the page has detached the session. */
    public function isOpen(): bool
    {
        // Reads the events that have arrived, such as the end of the page.
        $this->chrome->connection()->readData();

        return $this->open && $this->chrome->isRunning();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed> the result of the browser
     */
    public function send(string $method, array $params): array
    {
        return $this->call($this->session, $method, $params);
    }

    public function detach(): void
    {
        $this->call($this->chrome->connection(), 'Target.detachFromTarget', ['sessionId' => $this->session->getSessionId()]);
        $this->end();
    }

    /**
     * A call with the errors of Playwright. A timeout does not end the browser, because the test sets it.
     *
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>
     */
    private function call(Connection|Session $channel, string $method, array $params): array
    {
        try {
            return Call::send($channel, $method, $params);
        } catch (BrowserException|GoneException $exception) {
            // The end of the session can come right before an error as the answer.
            throw $exception instanceof GoneException || ! $this->open
                ? new GoneException('Target page, context or browser has been closed')
                : new BrowserException(sprintf('Protocol error (%s): %s', $method, $exception->answer ?? $exception->getMessage()));
        }
    }

    /** @param  array<array-key, mixed>  $params */
    private function detached(array $params): void
    {
        if (($params['sessionId'] ?? null) === $this->session->getSessionId()) {
            $this->end();
        }
    }

    private function end(): void
    {
        if ($this->open) {
            $this->open = false;
            $this->chrome->connection()->removeListener('method:Target.detachedFromTarget', $this->detached);
            $this->session->destroy();
        }
    }
}
