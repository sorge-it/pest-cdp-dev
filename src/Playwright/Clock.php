<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The clock of a context, as `Clock` of Playwright: `clock.js` replaces the time and the timers of
 * each document. The open documents get each change at once; a later one replays the log of all
 * changes, so its time is right although it starts later.
 *
 * @internal
 */
final class Clock
{
    private bool $installed = false;

    public function __construct(private readonly Context $context) {}

    /** @param  float|null  $time  milliseconds since the epoch; null for the time of PHP */
    public function install(?float $time = null): void
    {
        $this->change('install', $time ?? $this->now());
    }

    /** @param  float  $time  milliseconds since the epoch */
    public function setSystemTime(float $time): void
    {
        $this->change('setSystemTime', $time);
    }

    private function change(string $method, float $time): void
    {
        if (! $this->installed) {
            $script = sprintf('if (!globalThis.__pwClock) globalThis.__pwClock = (%s)(globalThis);', trim((string) file_get_contents(__DIR__.'/clock.js')));
            $this->context->addInitScript($script);
            $this->context->evaluateInFrames($script);
            $this->installed = true;
        }

        $time = json_encode($time, JSON_THROW_ON_ERROR);
        $this->context->addInitScript(sprintf("globalThis.__pwClock.controller.log('%s', %d, %s);", $method, $this->now(), $time));
        $this->context->evaluateInFrames(sprintf('globalThis.__pwClock.controller.%s(%s);', $method, $time));
    }

    private function now(): float
    {
        return floor(microtime(true) * 1_000);
    }
}
