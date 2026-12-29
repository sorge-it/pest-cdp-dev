<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;

/**
 * The pictures of a page while a trace or the test reads them, as `Screencast` of Playwright 1.65.1.
 * Chrome gives them once, so their size and quality are those of the first reader.
 *
 * @internal
 */
final class Screencast
{
    private const string TRACE = 'trace';

    private const string TEST = 'test';

    /** The most milliseconds between answers that PHP sent at once, as the pictures had waited for it. */
    private const int AT_ONCE = 100;

    /** The most milliseconds that the end waits for the picture that Chrome held back. */
    private const int END = 500;

    /**
     * What gets each `Page.screencastFrame`, by a name: true if Chrome may send the next one at once.
     *
     * @var array<string, Closure(array<array-key, mixed>): bool>
     */
    private array $clients = [];

    /** The video that the test records. */
    private ?FileArtifact $video = null;

    /** The number of the last picture that the test got. */
    private int $last = 0;

    /** @var array<array-key, mixed>|null the parameters of the last `Page.screencastFrame` */
    private ?array $frame = null;

    /**
     * The most pixels of a picture; null before the first client.
     *
     * @var array{width: int, height: int}|null
     */
    private ?array $size = null;

    /**
     * The numbers of Chrome of the pictures that wait for the answer of the test, by its numbers.
     *
     * @var array<int, mixed>
     */
    private array $waiting = [];

    /** The pictures without an answer after which Chrome holds back the next one. */
    private int $most = 5;

    /** @var list<float> the times in milliseconds of the last answers, one for each picture that Chrome sends without one */
    private array $answers = [];

    public function __construct(private readonly Page $page)
    {
        $page->listen('Page.screencastFrame', $this->receive(...));
    }

    /**
     * As `_startScreencast()`: each side even.
     *
     * @param  array{width: int, height: int}  $size
     * @return array{width: int, height: int}
     */
    public static function even(array $size): array
    {
        return ['width' => $size['width'] & ~1, 'height' => $size['height'] & ~1];
    }

    /**
     * The time of the picture in milliseconds.
     *
     * @param  array<array-key, mixed>  $params  of `Page.screencastFrame`
     */
    public static function time(array $params): float
    {
        $time = is_array($params['metadata'] ?? null) ? $params['metadata']['timestamp'] ?? null : null;

        return (is_int($time) || is_float($time) ? $time : microtime(true)) * 1_000;
    }

    /** @param  Closure(array<array-key, mixed>): void  $receive  takes the parameters of each `Page.screencastFrame` */
    public function startTrace(Closure $receive): void
    {
        $this->add(self::TRACE, static function (array $params) use ($receive): bool {
            $receive($params);

            return true;
        });
    }

    public function stopTrace(): void
    {
        $this->remove(self::TRACE);
    }

    /**
     * @param  array{width: int, height: int}|null  $size  null for that of `size()`
     * @param  bool  $sendFrames  whether the test gets the pictures
     * @param  bool  $record  whether they go to a video
     * @return FileArtifact|null the video
     */
    public function start(?array $size, int $quality, ?int $framesPerSecond, bool $sendFrames, bool $record): ?FileArtifact
    {
        if (isset($this->clients[self::TEST]) || $this->video instanceof FileArtifact) {
            throw new BrowserException('Screencast is already running');
        }

        if ($framesPerSecond !== null && $framesPerSecond <= 0) {
            throw new BrowserException(sprintf('"fps" must be a positive number, got %d', $framesPerSecond));
        }

        if ($sendFrames) {
            $this->add(self::TEST, $this->tell(...), $size, $quality, $framesPerSecond);
        }

        return $this->video = $record ? $this->page->context()->videos()->start($this->page, $size, $framesPerSecond) : null;
    }

    public function stop(): void
    {
        [$video, $this->video] = [$this->video, null];

        try {
            if ($video instanceof FileArtifact) {
                $this->page->context()->videos()->finish($video);
            }
        } finally {
            $this->remove(self::TEST);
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

    /**
     * Gives each picture to the client, and the last one at once: the page may not change for a while.
     *
     * @param  Closure(array<array-key, mixed>): bool  $receive  true if Chrome may send the next one at once
     * @param  array{width: int, height: int}|null  $size  null for that of `size()`
     */
    public function add(string $name, Closure $receive, ?array $size = null, int $quality = 90, ?int $framesPerSecond = null): void
    {
        $isRunning = $this->clients !== [];
        $this->clients[$name] = $receive;

        if (! $isRunning) {
            $this->size = self::even($size ?? $this->size());
            $this->most = $framesPerSecond > 30 ? 10 : 5;
            $this->answers = [];

            try {
                $this->page->send('Page.startScreencast', [
                    'format' => 'jpeg',
                    'quality' => $quality,
                    'maxWidth' => $this->size['width'],
                    'maxHeight' => $this->size['height'],
                    'maxFramesInFlight' => $this->most,
                    // PHP answers late while the test does something else; the last state must not be lost.
                    'sendLastFrame' => true,
                ]);
            } catch (RuntimeException $runtimeException) {
                $this->remove($name);

                throw $runtimeException;
            }
        } elseif ($this->frame !== null) {
            $receive($this->frame);
        }
    }

    /** Reads the pictures that came while PHP was busy, and the one that Chrome held back for their answers. */
    public function settle(Connection $connection): void
    {
        $connection->readData();
        $answers = $this->answers;

        if (count($answers) === $this->most && microtime(true) * 1_000 - $answers[0] < self::AT_ONCE) {
            try {
                Call::waitUntil($connection, 'The last picture', $this->page->guid(), fn (): bool => $this->answers !== $answers, self::END);
            } catch (TimeoutException) {
                // Chrome held none back.
            }
        }
    }

    /** Nothing waits for the answer, so a page that gives none does not hold up the end. */
    public function remove(string $name): void
    {
        if (! isset($this->clients[$name])) {
            return;
        }

        unset($this->clients[$name]);

        if ($name === self::TEST) {
            array_map($this->acknowledge(...), array_keys($this->waiting));
        }

        if ($this->clients === []) {
            [$this->frame, $this->size] = [null, null];
            $this->page->notify('Page.stopScreencast', []);
        }
    }

    /**
     * The size of the pictures: that of the first client, or the viewport within 800 by 800.
     *
     * @return array{width: int, height: int}
     */
    public function size(): array
    {
        /** @var array{width: int, height: int} $viewport */
        $viewport = $this->page->context()->options()['viewport'] ?? ['width' => 800, 'height' => 600];
        $scale = min(1, 800 / max($viewport['width'], $viewport['height'], 1));

        return $this->size ?? ['width' => (int) floor($viewport['width'] * $scale), 'height' => (int) floor($viewport['height'] * $scale)];
    }

    /** @param  array<array-key, mixed>  $params  of `Page.screencastFrame` */
    private function receive(array $params): void
    {
        // One that comes after the end gets no answer.
        if ($this->clients === []) {
            return;
        }

        // Chrome encodes the pictures in parallel, so an older one can come after a newer one.
        if ($this->frame !== null && self::time($params) < self::time($this->frame)) {
            $this->answer($params['sessionId'] ?? 0);

            return;
        }

        $this->frame = $params;
        $isTaken = false;

        foreach ($this->clients as $receive) {
            $isTaken = $receive($params) || $isTaken;
        }

        if ($isTaken) {
            $this->answer($params['sessionId'] ?? 0);
        } else {
            $this->waiting[$this->last] = $params['sessionId'] ?? 0;
        }
    }

    /**
     * @param  array<array-key, mixed>  $params  of `Page.screencastFrame`
     * @return bool whether no call reads the events, so the test has none to answer
     */
    private function tell(array $params): bool
    {
        $metadata = is_array($params['metadata'] ?? null) ? $params['metadata'] : [];

        Events::emit($this->page->guid(), 'screencastFrame', [
            'frameId' => ++$this->last,
            'data' => $params['data'] ?? '',
            'timestamp' => self::time($params),
            'viewportWidth' => $metadata['deviceWidth'] ?? 0,
            'viewportHeight' => $metadata['deviceHeight'] ?? 0,
        ]);

        return ! Events::areRead();
    }

    private function answer(mixed $session): void
    {
        $this->answers = array_slice([...$this->answers, microtime(true) * 1_000], -$this->most);
        $this->page->notify('Page.screencastFrameAck', ['sessionId' => $session]);
    }
}
