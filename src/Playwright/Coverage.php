<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use Throwable;

/**
 * What a page runs between `start()` and `stop()`, as `page.coverage` of Playwright.
 *
 * @internal
 */
abstract class Coverage
{
    private bool $isOn = false;

    private bool $resets = true;

    /** @param  Page  $page  the tab */
    public function __construct(protected readonly Page $page)
    {
        $page->listen('Runtime.executionContextsCleared', function (): void {
            if ($this->resets) {
                $this->clear();
            }
        });
    }

    /** The name in the message of Playwright. */
    abstract protected function name(): string;

    /** Drops the scripts or the style sheets of the page. */
    abstract protected function clear(): void;

    /** @return non-empty-list<array{string, array<string, mixed>}> */
    abstract protected function startCalls(): array;

    /** @return non-empty-list<array{string, array<string, mixed>}> the first gives the coverage */
    abstract protected function stopCalls(): array;

    /**
     * @param  array<array-key, mixed>  $answer  of the first of `stopCalls()`
     * @return list<array<string, mixed>>
     */
    abstract protected function entries(array $answer): array;

    /**
     * The entries as the protocol of Playwright writes them; none before `start()`.
     *
     * @return list<array<string, mixed>>
     */
    final public function stop(): array
    {
        if (! $this->isOn) {
            return [];
        }

        // It reads the events until now, so each source is asked for before the domains go off.
        $this->page->send('Runtime.evaluate', ['expression' => '0']);

        try {
            return $this->entries($this->page->sendAll($this->stopCalls())[0]);
        } finally {
            // Chrome turns the domains off also after a call that fails.
            $this->isOn = false;
        }
    }

    protected function assertOff(): void
    {
        if ($this->isOn) {
            throw new BrowserException($this->name().' is already enabled');
        }
    }

    /** @param  bool  $resets  whether a navigation of the page drops what came before it */
    protected function begin(bool $resets): void
    {
        $this->clear();
        $this->resets = $resets;
        $this->isOn = true;

        try {
            $this->page->sendAll($this->startCalls());
        } catch (Throwable $throwable) {
            $this->isOn = false;

            foreach ($this->stopCalls() as [$method, $params]) {
                $this->page->notify($method, $params);
            }

            throw $throwable;
        }
    }
}
