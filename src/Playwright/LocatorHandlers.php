<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The elements that the test takes out of the way of an action, such as a banner, as
 * `registerLocatorHandler()` of `Page` of Playwright 1.65.1.
 *
 * @internal
 */
final class LocatorHandlers
{
    private int $last = 0;

    /**
     * The selector of each handler, and whether the action goes on while its element is visible, by
     * the number of the handler.
     *
     * @var array<int, array{string, bool}>
     */
    private array $handlers = [];

    /** The number of the handler that an action waits for; null for none. */
    private ?int $running = null;

    private bool $resolved = false;

    public function __construct(private readonly Page $page) {}

    /** @return int its number */
    public function register(string $selector, bool $noWaitAfter): int
    {
        $this->handlers[++$this->last] = [$selector, $noWaitAfter];

        return $this->last;
    }

    /** The test has handled the element. */
    public function resolve(int $number, bool $remove): void
    {
        if ($remove) {
            $this->unregister($number);
        }

        $this->resolved = $this->resolved || $number === $this->running;
    }

    public function unregister(int $number): void
    {
        unset($this->handlers[$number]);
    }

    /**
     * Before an attempt of an action: tells the test each element that is visible, and waits until
     * it has handled it. An action of the test meanwhile does not, as `_performLocatorHandlersCheckpoint()`.
     *
     * @param  int  $deadline  of `hrtime(true)`, the one of the action
     */
    public function check(int $deadline): void
    {
        // Without a reader of the events, nobody would answer.
        if ($this->running !== null || ! Events::isPausable()) {
            return;
        }

        foreach (array_keys($this->handlers) as $number) {
            // An earlier one can remove it.
            [$selector, $noWaitAfter] = $this->handler($number);
            $locator = $this->page->locator($selector);

            if ($selector === '' || ! $locator->isShown()) {
                continue;
            }

            [$this->running, $this->resolved] = [$number, false];
            Events::emit($this->page->guid(), 'locatorHandlerTriggered', ['uid' => $number]);
            $this->page->log(sprintf('  found locator(%s), intercepting action to run the handler', $selector));

            try {
                $this->page->waitFor(sprintf('The locator handler of `%s`', $selector), fn (): bool => $this->resolved, $deadline);

                if (! $noWaitAfter) {
                    $this->page->log(sprintf('  locator handler has finished, waiting for locator(%s) to be hidden', $selector));
                    $locator->with(null, false)->waitForElement('hidden', $deadline);
                }
            } finally {
                $this->running = null;
            }
        }
    }

    /** @return array{string, bool} an empty selector for one that is gone */
    private function handler(int $number): array
    {
        return $this->handlers[$number] ?? ['', false];
    }
}
