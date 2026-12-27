<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2019 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the schema of the options of a picture in PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The options of a picture, checked as the validator of `ElementHandle.screenshot` and
 * `validateScreenshotOptions()` in Playwright 1.65.1 check them: any other key is dropped.
 *
 * @internal
 */
final readonly class ScreenshotOptions
{
    /**
     * @param  string  $type  `png`, `jpeg` or `webp`
     * @param  int|null  $quality  from 0 to 100; null for the default of the type
     * @param  bool  $css  one pixel for each CSS pixel, not for each pixel of the device
     * @param  list<array{frame: string, selector: string}>  $masks  the guid of a frame, and the selector of the elements to cover in it
     * @param  string  $style  CSS for each document and each open shadow root of the page
     * @param  int|null  $timeout  milliseconds for the picture; null for the timeout of `Playwright`
     * @param  bool  $fullPage  the whole page, not only the viewport
     * @param  array{x: float, y: float, width: float, height: float}|null  $clip  the part of the page or of the viewport, in CSS pixels
     */
    public function __construct(
        public string $type = 'png',
        public ?int $quality = null,
        public bool $omitBackground = false,
        public bool $hideCaret = true,
        public bool $disableAnimations = false,
        public bool $css = false,
        public array $masks = [],
        public string $maskColor = '#F0F',
        public string $style = '',
        public ?int $timeout = null,
        public bool $fullPage = false,
        public ?array $clip = null,
    ) {}

    /**
     * The options that match the scheme; `validated()` checks their values.
     *
     * @param  array<array-key, mixed>  $options
     * @param  bool  $ofPage  whether `fullPage` and `clip` are options too
     */
    public static function from(array $options, bool $ofPage = false): self
    {
        $enum = static fn (string $key, string ...$values): ?string => Validator::optional($options, $key, '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, array_values($values)));

        $type = $enum('type', 'png', 'jpeg', 'webp') ?? 'png';
        $quality = Validator::optional($options, 'quality', '', Validator::integer(...));
        $fullPage = $ofPage ? Validator::optional($options, 'fullPage', '', Validator::boolean(...)) : null;
        $clip = $ofPage ? Validator::optional($options, 'clip', '', Validator::rect(...)) : null;
        $omitBackground = Validator::optional($options, 'omitBackground', '', Validator::boolean(...));
        $caret = $enum('caret', 'hide', 'initial');
        $animations = $enum('animations', 'disabled', 'allow');
        $scale = $enum('scale', 'css', 'device');
        $masks = Validator::optional($options, 'mask', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, self::mask(...)));
        $maskColor = Validator::optional($options, 'maskColor', '', Validator::string(...));
        $style = Validator::optional($options, 'style', '', Validator::string(...));

        return new self(
            type: $type,
            quality: $quality,
            omitBackground: $omitBackground ?? false,
            hideCaret: $caret !== 'initial',
            disableAnimations: $animations === 'disabled',
            css: $scale === 'css',
            masks: $masks ?? [],
            maskColor: ($maskColor ?? '') ?: '#F0F',
            style: $style ?? '',
            timeout: Validator::timeout($options),
            fullPage: $fullPage ?? false,
            clip: $clip,
        );
    }

    /** As `validateScreenshotOptions()` of Playwright. */
    public function validated(): self
    {
        if ($this->quality !== null && $this->type === 'png') {
            throw new BrowserException('options.quality is unsupported for the png screenshots');
        }

        if ($this->quality !== null && ($this->quality < 0 || $this->quality > 100)) {
            throw new BrowserException(sprintf('Expected options.quality to be between 0 and 100 (inclusive), got %d', $this->quality));
        }

        foreach (['width', 'height'] as $side) {
            if ($this->clip !== null && $this->clip[$side] <= 0) {
                throw new BrowserException(sprintf('Expected options.clip.%s to be greater than 0.', $side));
            }
        }

        return $this;
    }

    /**
     * A frame is the object of `ownerFrame()` or `contentFrame()`, or an array with its `guid`.
     *
     * @return array{frame: string, selector: string}
     */
    private static function mask(mixed $value, string $path): array
    {
        $mask = Validator::object($value, $path);
        $frame = $mask['frame'] ?? null;
        $guid = match (true) {
            $frame instanceof Frame => 'frame@'.$frame->id(),
            is_object($frame) => get_object_vars($frame)['guid'] ?? null,
            is_array($frame) => $frame['guid'] ?? null,
            default => null,
        };

        return [
            'frame' => is_string($guid) ? $guid : throw new BrowserException(sprintf('%s.frame: expected guid for Frame', $path)),
            'selector' => Validator::required($mask, 'selector', $path, 'string', Validator::string(...)),
        ];
    }
}
