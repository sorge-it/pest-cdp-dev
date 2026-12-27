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

    /** The time stands still at this one, while the timers go on. */
    public function setFixedTime(float $time): void
    {
        $this->change('setFixedTime', $time);
    }

    /**
     * The clock goes on to the time and stops there, with its timers.
     *
     * @param  float  $time  milliseconds since the epoch
     */
    public function pauseAt(float $time): void
    {
        $this->change('pauseAt', $time);
    }

    public function resume(): void
    {
        $this->change('resume');
    }

    /** Moves the time on by the milliseconds and fires each timer that is due once. */
    public function fastForward(float $ticks): void
    {
        $this->change('fastForward', $ticks);
    }

    /** Moves the time on by the milliseconds and fires each timer as often as it is due. */
    public function runFor(float $ticks): void
    {
        $this->change('runFor', $ticks);
    }

    private function change(string $method, ?float $value = null): void
    {
        if (! $this->installed) {
            $script = sprintf('if (!globalThis.__pwClock) globalThis.__pwClock = (%s)(globalThis);', trim((string) file_get_contents(__DIR__.'/clock.js')));
            $this->context->addInitScript($script);
            $this->context->evaluateInFrames($script);
            $this->installed = true;
        }

        $value = $value === null ? 'undefined' : json_encode($value, JSON_THROW_ON_ERROR);
        $this->context->addInitScript(sprintf("globalThis.__pwClock.controller.log('%s', %d, %s);", $method, $this->now(), $value));
        $this->context->evaluateInFrames(sprintf('globalThis.__pwClock.controller.%s(%s);', $method, $value));
    }

    private function now(): float
    {
        return floor(microtime(true) * 1_000);
    }
}
