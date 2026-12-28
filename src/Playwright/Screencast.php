<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The pictures of a page while a trace or the test reads them, as `Screencast` of Playwright 1.65.1.
 * Chrome gives them once, so their size and quality are those of the first reader.
 *
 * @internal
 */
final class Screencast
{
    /** @var (Closure(array<array-key, mixed>): void)|null gets each picture for the trace */
    private ?Closure $trace = null;

    /** Whether the test gets the pictures. */
    private bool $isRead = false;

    /** The number of the last picture that the test got. */
    private int $last = 0;

    /** @var array<array-key, mixed>|null the parameters of the last `Page.screencastFrame` */
    private ?array $frame = null;

    /**
     * The numbers of Chrome of the pictures that wait for the answer of the test, by its numbers.
     *
     * @var array<int, mixed>
     */
    private array $waiting = [];

    public function __construct(private readonly Page $page)
    {
        $page->listen('Page.screencastFrame', $this->receive(...));
    }

    /** @param  Closure(array<array-key, mixed>): void  $receive  takes the parameters of each `Page.screencastFrame` */
    public function startTrace(Closure $receive): void
    {
        $isRunning = $this->isRunning();
        $this->trace = $receive;

        if (! $isRunning) {
            $this->begin(null, 90, null);
        } elseif ($this->frame !== null) {
            // The page may not change for a while.
            $receive($this->frame);
        }
    }

    public function stopTrace(): void
    {
        $this->trace = null;
        $this->end();
    }

    /**
     * @param  array{width: int, height: int}|null  $size  the most pixels; null for the viewport within 800 by 800
     * @param  bool  $sendFrames  whether the test gets the pictures; as in Playwright, nothing starts without them
     */
    public function start(?array $size, int $quality, ?int $framesPerSecond, bool $sendFrames): void
    {
        if ($this->isRead) {
            throw new BrowserException('Screencast is already running');
        }

        if ($framesPerSecond !== null && $framesPerSecond <= 0) {
            throw new BrowserException(sprintf('"fps" must be a positive number, got %d', $framesPerSecond));
        }

        $isRunning = $this->isRunning();
        $this->isRead = $sendFrames;

        if (! $sendFrames) {
            return;
        }

        if (! $isRunning) {
            $this->begin($size, $quality, $framesPerSecond);
        } elseif ($this->frame !== null) {
            $this->tell($this->frame);
        }
    }

    public function stop(): void
    {
        if ($this->isRead) {
            $this->isRead = false;
            array_map($this->acknowledge(...), array_keys($this->waiting));
            $this->end();
        }
    }

    /** The test has the picture of the number, so Chrome may send another one. */
    public function acknowledge(int $number): void
    {
        if (array_key_exists($number, $this->waiting)) {
            $this->answer($this->waiting[$number]);
            unset($this->waiting[$number]);
        }
    }

    private function isRunning(): bool
    {
        return $this->trace instanceof Closure || $this->isRead;
    }

    /** @param  array{width: int, height: int}|null  $size */
    private function begin(?array $size, int $quality, ?int $framesPerSecond): void
    {
        /** @var array{width: int, height: int} $viewport */
        $viewport = $this->page->context()->options()['viewport'] ?? ['width' => 800, 'height' => 600];
        $scale = min(1, 800 / max($viewport['width'], $viewport['height'], 1));
        $size ??= ['width' => (int) floor($viewport['width'] * $scale), 'height' => (int) floor($viewport['height'] * $scale)];
        // As `_startScreencast()`: each side even.
        $this->page->send('Page.startScreencast', [
            'format' => 'jpeg',
            'quality' => $quality,
            'maxWidth' => $size['width'] & ~1,
            'maxHeight' => $size['height'] & ~1,
            'maxFramesInFlight' => $framesPerSecond > 30 ? 10 : 5,
        ]);
    }

    /** Nothing waits for the answer, so a page that gives none does not hold up the end. */
    private function end(): void
    {
        if (! $this->isRunning()) {
            $this->frame = null;
            $this->page->notify('Page.stopScreencast', []);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Page.screencastFrame` */
    private function receive(array $params): void
    {
        // One that comes after the end gets no answer.
        if (! $this->isRunning()) {
            return;
        }

        $this->frame = $params;
        $session = $params['sessionId'] ?? 0;

        if ($this->isRead) {
            $this->tell($params);
        }

        // The trace takes each at once. Without a call that reads the events, the test has none to answer.
        if ($this->trace instanceof Closure || ! Events::areRead()) {
            $this->answer($session);
        } else {
            $this->waiting[$this->last] = $session;
        }

        if ($this->trace instanceof Closure) {
            ($this->trace)($params);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Page.screencastFrame` */
    private function tell(array $params): void
    {
        $metadata = is_array($params['metadata'] ?? null) ? $params['metadata'] : [];
        $time = $metadata['timestamp'] ?? null;
        Events::emit($this->page->guid(), 'screencastFrame', [
            'frameId' => ++$this->last,
            'data' => $params['data'] ?? '',
            'timestamp' => (is_int($time) || is_float($time) ? $time : microtime(true)) * 1_000,
            'viewportWidth' => $metadata['deviceWidth'] ?? 0,
            'viewportHeight' => $metadata['deviceHeight'] ?? 0,
        ]);
    }

    private function answer(mixed $session): void
    {
        $this->page->notify('Page.screencastFrameAck', ['sessionId' => $session]);
    }
}
