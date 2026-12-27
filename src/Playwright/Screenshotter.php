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
 * Takes a picture of a page or of an element as the `Screenshotter` of Playwright: it prepares each
 * frame of the page, takes the picture, and cleans up after it.
 *
 * @internal
 */
final readonly class Screenshotter
{
    /**
     * Prepares a frame for a picture as Playwright does: `css` goes into the document and each open
     * shadow root, and `disableAnimations` puts each finite animation there at its end and each
     * infinite one at its start, also one that starts later. It leaves its cleanup in the world.
     */
    private const string BEFORE = <<<'JS'
        (css, hideCaret, disableAnimations) => {
            const cleanups = [];
            const add = (root, id, content) => {
                const style = document.createElement('style');
                style.id = id;
                style.textContent = content;
                root.append(style);
                cleanups.push(() => style.remove());
            };
            const rootsIn = (root) => [root, ...[...root.querySelectorAll('*')].flatMap((element) => element.shadowRoot ? rootsIn(element.shadowRoot) : [])];
            const roots = css !== '' || disableAnimations ? rootsIn(document) : [];
            if (css !== '') {
                roots.forEach((root) => add(root === document ? document.documentElement : root, '', css));
            }
            if (hideCaret) {
                add(document.documentElement, '__cdp_screenshot', '*:not(#__cdp_none) { caret-color: transparent !important; }');
            }
            if (disableAnimations) {
                const restart = new Set();
                const settle = (root) => {
                    for (const animation of root.getAnimations()) {
                        if (!animation.effect || animation.playbackRate === 0 || restart.has(animation)) {
                            continue;
                        }
                        if (Number.isFinite(animation.effect.getComputedTiming().endTime)) {
                            animation.finish();
                        } else {
                            animation.cancel();
                            restart.add(animation);
                        }
                    }
                };
                for (const root of roots) {
                    const again = () => settle(root);
                    again();
                    for (const type of ['transitionrun', 'animationstart']) {
                        root.addEventListener(type, again);
                        cleanups.push(() => root.removeEventListener(type, again));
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

    /** Removes the panes of the masks, as `hideHighlights()` of Playwright. */
    private const string UNMASK = "() => document.querySelectorAll('x-pw-glass').forEach((pane) => pane.remove())";

    /**
     * @param  float  $deviceScaleFactor  the device pixels of one CSS pixel in the context; not 0
     * @param  bool  $hasTouch  whether the context emulates touch
     */
    public function __construct(
        private FrameManager $frames,
        private float $deviceScaleFactor,
        private bool $hasTouch,
    ) {}

    /**
     * The viewport, the whole page, or the part of the option `clip`, as `screenshotPage()`.
     *
     * @param  array{int, int}  $viewport  the size of the viewport in CSS pixels
     * @param  list<Locator>  $masks  the elements to cover
     * @return string the picture in base64
     */
    public function page(ScreenshotOptions $options, array $viewport, array $masks): string
    {
        return $this->around($options, $this->frames->main(...), function () use ($options, $viewport, $masks): string {
            $metrics = $this->frames->main()->send('Page.getLayoutMetrics');
            $visual = $metrics['cssVisualViewport'] ?? null;
            $content = $metrics['cssContentSize'] ?? null;

            if (! is_array($visual) || ! is_array($content)) {
                throw new BrowserException(sprintf('The browser gave no layout metrics for %s.', $this->frames->main()->url()));
            }

            $number = static fn (mixed $value): float => is_int($value) || is_float($value) ? (float) $value : 0.0;
            $zoom = $number($visual['scale'] ?? 1) ?: 1.0;
            $ratio = $options->css ? $this->deviceScaleFactor : 1.0;

            if ($options->fullPage) {
                return $this->take([...$this->clip($options->clip, $number($content['width'] ?? 0), $number($content['height'] ?? 0)), 'scale' => 1 / $ratio], true, $options, $masks);
            }

            // As Playwright: a phone page wider than its viewport is zoomed out, and the picture
            // shows what the viewport shows, one pixel for each pixel of the viewport.
            $clip = $this->clip($options->clip, $viewport[0], $viewport[1]);

            return $this->take([
                'x' => $number($visual['pageX'] ?? 0) + $clip['x'],
                'y' => $number($visual['pageY'] ?? 0) + $clip['y'],
                'width' => ceil($clip['width'] / $zoom),
                'height' => ceil($clip['height'] / $zoom),
                'scale' => $zoom / $ratio,
            ], false, $options, $masks);
        });
    }

    /** Removes the panes of the masks and of the highlights in each frame. */
    public function hideHighlights(): void
    {
        Frame::callEach($this->frames->all(), self::UNMASK, []);
    }

    /**
     * An element with the options. As `screenshotElement()`, a box larger than the viewport is
     * taken beyond it.
     *
     * @param  Closure(): array{float, float, float, float}  $box  waits for the element and gives its box in the viewport: x, y, width and height
     * @param  array{int, int}  $viewport  the size of the viewport in CSS pixels
     * @param  Closure(): Frame  $frame  the frame of the element, once found
     * @param  list<Locator>  $masks  the elements to cover
     * @return string the picture in base64
     */
    public function element(Closure $box, array $viewport, Closure $frame, ScreenshotOptions $options, array $masks): string
    {
        return $this->around($options, $frame, function () use ($box, $viewport, $options, $masks): string {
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
                'scale' => $options->css ? 1 / $this->deviceScaleFactor : 1,
            ], $width > $viewport[0] || $height > $viewport[1], $options, $masks);
        });
    }

    /**
     * The part inside the size, as `trimClipToSize()`; all of it without a clip.
     *
     * @param  array{x: float, y: float, width: float, height: float}|null  $clip
     * @return array{x: float, y: float, width: float, height: float}
     */
    private function clip(?array $clip, float $width, float $height): array
    {
        if ($clip === null) {
            return ['x' => 0.0, 'y' => 0.0, 'width' => $width, 'height' => $height];
        }

        $x = max(0.0, min($clip['x'], $width));
        $y = max(0.0, min($clip['y'], $height));
        $inside = [
            'x' => $x,
            'y' => $y,
            'width' => max(0.0, min($clip['x'] + $clip['width'], $width)) - $x,
            'height' => max(0.0, min($clip['y'] + $clip['height'], $height)) - $y,
        ];

        return $inside['width'] > 0 && $inside['height'] > 0 ? $inside : throw new BrowserException('Clipped area is either empty or outside the resulting image');
    }

    /**
     * Prepares each frame, waits for the fonts of the frame of the picture, takes the picture, and
     * cleans up each frame, as Playwright. Each frame is prepared and cleaned up at once within one
     * timeout; a frame inside the page that fails, or gives no answer in time, fails no picture.
     *
     * @param  Closure(): Frame  $fonts  the frame whose fonts the picture waits for, as Playwright: the frame of the element, or the main frame
     * @param  Closure(): string  $take
     */
    private function around(ScreenshotOptions $options, Closure $fonts, Closure $take): string
    {
        $failure = null;
        $picture = '';

        try {
            $prepared = Frame::callEach($this->frames->all(), self::BEFORE, [$options->style, $options->hideCaret, $options->disableAnimations]);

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
     * The picture without the background of the page and with the masks, as the options say.
     *
     * @param  array{x: float, y: float, width: float, height: float, scale: float|int}  $clip  in CSS pixels of the page
     * @param  list<Locator>  $masks
     */
    private function take(array $clip, bool $beyondViewport, ScreenshotOptions $options, array $masks = []): string
    {
        $main = $this->frames->main();
        // As Playwright: JPEG has no transparency.
        $transparent = $options->omitBackground && $options->type !== 'jpeg';
        $quality = $options->quality ?? ['jpeg' => 80, 'webp' => 100][$options->type] ?? null;

        try {
            if ($transparent) {
                $main->send('Emulation.setDefaultBackgroundColorOverride', ['color' => ['r' => 0, 'g' => 0, 'b' => 0, 'a' => 0]]);
            }

            foreach ($masks as $mask) {
                $mask->mask($options->maskColor);
            }

            $result = $main->send('Page.captureScreenshot', [
                'format' => $options->type,
                ...($quality === null ? [] : ['quality' => $quality]),
                'clip' => $clip,
                'captureBeyondViewport' => $beyondViewport,
                'fromSurface' => true,
            ]);

            // As Playwright: Chrome ends the emulation of touch with a picture beyond the viewport.
            if ($beyondViewport && $this->hasTouch) {
                $main->send('Emulation.setTouchEmulationEnabled', ['enabled' => true]);
            }
        } finally {
            if ($masks !== []) {
                $this->hideHighlights();
            }

            if ($transparent) {
                $main->send('Emulation.setDefaultBackgroundColorOverride');
            }
        }

        return Call::string($result, 'data');
    }
}
