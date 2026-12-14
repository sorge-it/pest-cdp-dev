<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017, 2019 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use Throwable;

/**
 * Takes a PNG of a page or of an element as the `Screenshotter` of Playwright: it prepares each
 * frame of the page, takes the picture, and cleans up after it.
 *
 * @internal
 */
final readonly class Screenshotter
{
    /**
     * Prepares a frame for a picture as Playwright does: no caret, and with `disableAnimations`
     * each finite animation at its end and each infinite one at its start. It leaves its own
     * cleanup in the world, one call that needs nothing defined first.
     */
    private const string BEFORE = <<<'JS'
        (disableAnimations) => {
            const style = document.createElement('style');
            style.id = '__cdp_screenshot';
            style.textContent = '*:not(#__cdp_none) { caret-color: transparent !important; }';
            document.documentElement.append(style);
            const cleanups = [() => style.remove()];
            if (disableAnimations) {
                const restart = [];
                for (const animation of document.getAnimations()) {
                    if (Number.isFinite(animation.effect?.getComputedTiming().endTime)) {
                        animation.finish();
                    } else {
                        animation.cancel();
                        restart.push(animation);
                    }
                }
                cleanups.push(() => restart.forEach((animation) => animation.play()));
            }
            window.__cdpScreenshotCleanup = () => {
                cleanups.forEach((cleanup) => cleanup());
                delete window.__cdpScreenshotCleanup;
            };
        }
        JS;

    private const string AFTER = '() => window.__cdpScreenshotCleanup?.()';

    /**
     * @param  float  $deviceScaleFactor  the device pixels of one CSS pixel in the context; not 0
     */
    public function __construct(
        private FrameManager $frames,
        private float $deviceScaleFactor,
    ) {}

    /**
     * The page with the options of pest-plugin-browser: no caret, no animations, one pixel for each
     * CSS pixel.
     *
     * @param  array{int, int}  $viewport  the size of the viewport in CSS pixels
     * @return string the PNG in base64
     */
    public function capture(bool $fullPage, array $viewport): string
    {
        return $this->around(true, $this->frames->main(...), function () use ($fullPage, $viewport): string {
            $metrics = $this->frames->main()->send('Page.getLayoutMetrics');
            $visual = $metrics['cssVisualViewport'] ?? null;
            $content = $metrics['cssContentSize'] ?? null;

            if (! is_array($visual) || ! is_array($content)) {
                throw new BrowserException(sprintf('The browser gave no layout metrics for %s.', $this->frames->main()->url()));
            }

            $number = static fn (mixed $value): float => is_int($value) || is_float($value) ? (float) $value : 0.0;
            $zoom = $number($visual['scale'] ?? 1) ?: 1.0;
            $ratio = $this->deviceScaleFactor;

            // As Playwright: a phone page wider than its viewport is zoomed out, and the picture
            // shows what the viewport shows, one pixel for each pixel of the viewport.
            return $this->take($fullPage
                ? ['x' => 0, 'y' => 0, 'width' => $number($content['width'] ?? 0), 'height' => $number($content['height'] ?? 0), 'scale' => 1 / $ratio]
                : [
                    'x' => $number($visual['pageX'] ?? 0),
                    'y' => $number($visual['pageY'] ?? 0),
                    'width' => ceil($viewport[0] / $zoom),
                    'height' => ceil($viewport[1] / $zoom),
                    'scale' => $zoom / $ratio,
                ], $fullPage);
        });
    }

    /**
     * An element with the defaults of Playwright: no caret, the animations on, in device pixels.
     * As `screenshotElement()`, a box larger than the viewport is taken beyond it.
     *
     * @param  Closure(): array{float, float, float, float}  $box  waits for the element and gives its box in the viewport: x, y, width and height
     * @param  array{int, int}  $viewport  the size of the viewport in CSS pixels
     * @param  Closure(): Frame  $frame  the frame of the element, once found
     * @return string the PNG in base64
     */
    public function element(Closure $box, array $viewport, Closure $frame): string
    {
        return $this->around(false, $frame, function () use ($box, $viewport): string {
            [$x, $y, $width, $height] = $box();
            $scroll = $this->frames->main()->evaluateRaw('[scrollX, scrollY]', isolated: true);
            $x += is_array($scroll) && is_numeric($scroll[0] ?? null) ? (float) $scroll[0] : 0.0;
            $y += is_array($scroll) && is_numeric($scroll[1] ?? null) ? (float) $scroll[1] : 0.0;
            // As `enclosingIntRect()` of Playwright.
            $left = floor($x + 1e-3);
            $top = floor($y + 1e-3);

            return $this->take([
                'x' => $left,
                'y' => $top,
                'width' => ceil($x + $width - 1e-3) - $left,
                'height' => ceil($y + $height - 1e-3) - $top,
                'scale' => 1,
            ], $width > $viewport[0] || $height > $viewport[1]);
        });
    }

    /**
     * Prepares each frame, waits for the fonts of the frame of the picture, takes the picture, and
     * cleans up each frame, as Playwright. Each frame is prepared and cleaned up at once within one
     * timeout; a frame inside the page that fails, or gives no answer in time, fails no picture.
     *
     * @param  Closure(): Frame  $fonts  the frame whose fonts the picture waits for, as Playwright: the frame of the element, or the main frame
     * @param  Closure(): string  $take
     */
    private function around(bool $disableAnimations, Closure $fonts, Closure $take): string
    {
        $failure = null;
        $picture = '';

        try {
            $prepared = Frame::callEach($this->frames->all(), self::BEFORE, [$disableAnimations]);

            if ($prepared[0] instanceof Throwable) {
                throw $prepared[0];
            }

            try {
                $fonts()->evaluateRaw('document.fonts.ready.then(() => undefined)', isolated: true);
            } catch (BrowserException|GoneException) {
                // As Playwright: only the timeout of the wait fails the picture.
            }

            $picture = $take();
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        // As Playwright: a failed cleanup fails no picture, and hides no failure of one.
        Frame::callEach($this->frames->all(), self::AFTER, []);

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return $picture;
    }

    /**
     * @param  array{x: float, y: float, width: float, height: float, scale: float|int}  $clip  in CSS pixels of the page
     */
    private function take(array $clip, bool $beyondViewport): string
    {
        $result = $this->frames->main()->send('Page.captureScreenshot', [
            'format' => 'png',
            'clip' => $clip,
            'captureBeyondViewport' => $beyondViewport,
            'fromSurface' => true,
        ]);

        return Call::string($result, 'data');
    }
}
