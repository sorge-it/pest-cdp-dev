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
use SorgeIt\PestPluginBrowserCdp\Exceptions\ScreenshotMismatchException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\ImageComparator;

/**
 * The loop of `expectScreenshot()` of Playwright 1.65.1: pictures after 0, 100, 250, 500 ms, then
 * each 1000 ms. The first goes against the expected one, each later one against the one before;
 * once two are equal, the last goes against the expected one again.
 *
 * @internal
 */
final readonly class ScreenshotExpectation
{
    /**
     * @param  Closure(int, int): string  $capture  waits the milliseconds until the deadline of `hrtime(true)` at most, and gives the picture
     * @param  string|null  $expected  the picture; null for the first picture that is stable
     * @param  bool  $isNot  whether the picture should differ from the expected one
     */
    public function __construct(
        private Closure $capture,
        private ImageComparator $comparator,
        private ?string $expected,
        private bool $isNot = false,
    ) {}

    /**
     * @param  int  $timeout  milliseconds
     * @param  string  $url  of the page, for the messages
     * @return string|null the stable picture without an expected one, else null
     *
     * @throws ScreenshotMismatchException with the message of Playwright
     */
    public function settle(int $timeout, string $url): ?string
    {
        if ($this->expected === null && $this->isNot) {
            throw new BrowserException('"not" matcher requires expected result');
        }

        $deadline = hrtime(true) + $timeout * 1_000_000;
        $intervals = [0, 100, 250, 500];
        $actual = null;

        do {
            $previous = $actual;
            $actual = ($this->capture)(array_shift($intervals) ?? 1_000, $deadline);
            $other = $previous ?? $this->expected;
            $difference = $other === null ? null : $this->comparator->compare($actual, $other);
            $isDone = $other !== null && ($difference !== null) === $this->isNot;

            if (! $isDone && hrtime(true) >= $deadline) {
                throw $previous === null || $difference === null
                    ? TimeoutException::waiting(($this->isNot ? 'A difference from' : 'A match with').' the snapshot', $url, $timeout)
                    : new ScreenshotMismatchException('Failed to take two consecutive stable screenshots.', $previous, $actual, $difference);
            }
        } while (! $isDone);

        if ($this->expected === null) {
            return $actual;
        }

        if ($previous === null) {
            return null;
        }

        $difference = $this->comparator->compare($actual, $this->expected);

        if (($difference !== null) !== $this->isNot) {
            throw new ScreenshotMismatchException($difference['message'] ?? 'The pictures are equal.', $this->expected, $actual, $difference);
        }

        return null;
    }
}
