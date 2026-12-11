<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017, 2019 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use Throwable;

/**
 * Takes a PNG of a page as the `Screenshotter` of Playwright: it prepares the page, takes the
 * picture, one pixel for each CSS pixel, and cleans up after it.
 *
 * @internal
 */
final readonly class Screenshotter
{
    /**
     * Prepares the page for a picture as Playwright does: no caret, each finite animation at its
     * end and each infinite one at its start, then the fonts loaded. It leaves its own cleanup in
     * the world, so the cleanup is one call that needs nothing defined first.
     */
    private const string BEFORE = <<<'JS'
        async () => {
            const style = document.createElement('style');
            style.id = '__cdp_screenshot';
            style.textContent = '*:not(#__cdp_none) { caret-color: transparent !important; }';
            document.documentElement.append(style);
            const restart = [];
            for (const animation of document.getAnimations()) {
                if (Number.isFinite(animation.effect?.getComputedTiming().endTime)) {
                    animation.finish();
                } else {
                    animation.cancel();
                    restart.push(animation);
                }
            }
            window.__cdpScreenshotCleanup = () => {
                style.remove();
                for (const animation of restart) animation.play();
                delete window.__cdpScreenshotCleanup;
            };
            await document.fonts.ready;
        }
        JS;

    private const string AFTER = 'window.__cdpScreenshotCleanup?.()';

    /**
     * @param  float  $deviceScaleFactor  the device pixels of one CSS pixel in the context; not 0
     */
    public function __construct(
        private Frame $frame,
        private float $deviceScaleFactor,
    ) {}

    /**
     * @param  array{int, int}  $viewport  the size of the viewport in CSS pixels
     * @return string the PNG in base64
     */
    public function capture(bool $fullPage, array $viewport): string
    {
        $failure = null;

        try {
            $this->frame->call(self::BEFORE);
            $metrics = $this->frame->send('Page.getLayoutMetrics');
            $visual = $metrics['cssVisualViewport'] ?? null;
            $content = $metrics['cssContentSize'] ?? null;

            if (! is_array($visual) || ! is_array($content)) {
                throw new BrowserException(sprintf('The browser gave no layout metrics for %s.', $this->frame->url()));
            }

            $number = static fn (mixed $value): float => is_int($value) || is_float($value) ? (float) $value : 0.0;
            $zoom = $number($visual['scale'] ?? 1) ?: 1.0;
            $ratio = $this->deviceScaleFactor;
            // As Playwright: a phone page wider than its viewport is zoomed out, and the picture
            // shows what the viewport shows, one pixel for each pixel of the viewport.
            $clip = $fullPage
                ? ['x' => 0, 'y' => 0, 'width' => $number($content['width'] ?? 0), 'height' => $number($content['height'] ?? 0), 'scale' => 1 / $ratio]
                : [
                    'x' => $number($visual['pageX'] ?? 0),
                    'y' => $number($visual['pageY'] ?? 0),
                    'width' => ceil($viewport[0] / $zoom),
                    'height' => ceil($viewport[1] / $zoom),
                    'scale' => $zoom / $ratio,
                ];
            $result = $this->frame->send('Page.captureScreenshot', [
                'format' => 'png',
                'clip' => $clip,
                'captureBeyondViewport' => $fullPage,
                'fromSurface' => true,
            ]);
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        try {
            $this->frame->evaluateRaw(self::AFTER, isolated: true);
        } catch (Throwable) {
            // As Playwright: a failed cleanup fails no picture, and hides no failure of one.
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return Call::string($result, 'data');
    }
}
