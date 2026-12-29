<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported from TypeScript to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Cdp\Memory;
use UnexpectedValueException;

/**
 * Compares two files as `compareImages()` of Playwright 1.65.1: pictures of other sizes are padded
 * with transparent black and always differ. The same bytes are the same picture without a decode.
 *
 * @phpstan-import-type Image from Png
 *
 * @internal
 */
final class ImageComparator
{
    /**
     * The bytes of a comparison at its peak for each pixel of the larger size, besides 4 times the
     * inflated bytes of a pixel while a picture decodes: 4 for each of the two pictures, 8 for the
     * two of the comparison before, 8 for the padding and 4 for the diff.
     */
    private const int PEAK = 28;

    /** The bytes of the greys of the diff, at most 65536 colours, rounded up. */
    private const int GREYS = 16 << 20;

    /**
     * The pictures of the last comparison, by their bytes: the next one in the loop of
     * `expectScreenshot()` has one of them again.
     *
     * @var array<string, Image>
     */
    private array $decoded = [];

    /**
     * The PNG files of the last comparison, by the bytes of their WebP files.
     *
     * @var array<string, string>
     */
    private array $converted = [];

    /**
     * The defaults are the options of pest-plugin-browser 5.3.0 that the validator of Playwright
     * 1.65.1 keeps.
     *
     * @param  float  $threshold  of pixelmatch, 0 to 1
     * @param  int|null  $maxDiffPixels  the different pixels allowed; null for no limit of its own
     * @param  float|null  $maxDiffPixelRatio  the part of the pixels that may differ, or null; the lower limit counts, and without one none may differ
     * @param  (Closure(string): string)|null  $toPng  makes a PNG file of a WebP file; null when the files are PNG
     * @param  (Closure(string, string): int)|null  $count  the different pixels of the actual and of the expected PNG file; null for pixelmatch
     */
    public function __construct(
        private readonly float $threshold = 0.3,
        private readonly ?int $maxDiffPixels = 300,
        private readonly ?float $maxDiffPixelRatio = 0.01,
        private readonly ?Closure $toPng = null,
        private readonly ?Closure $count = null,
    ) {}

    /**
     * Null when the pictures match, or the message of Playwright and the RGBA of its diff, which is
     * empty for a count of its own.
     *
     * @return array{message: string, width: int, height: int, diff: string}|null
     *
     * @throws UnexpectedValueException when a picture does not decode
     */
    public function compare(string $actual, string $expected): ?array
    {
        if (! $this->toPng instanceof Closure && ! str_starts_with($expected, Png::SIGNATURE)) {
            throw new UnexpectedValueException('Could not decode expected image as PNG.');
        }

        if ($this->toPng instanceof Closure && preg_match('/^RIFF.{4}WEBP/s', $expected) !== 1) {
            throw new UnexpectedValueException('Could not decode expected image as WEBP.');
        }

        if ($actual === $expected) {
            return null;
        }

        if ($this->toPng instanceof Closure) {
            [$actual, $expected] = $this->converted($this->toPng, $actual, $expected);
        }

        [$actualSize, $expectedSize, $count, $diff] = $this->count instanceof Closure
            ? [array_slice(Png::size($actual), 0, 2), array_slice(Png::size($expected), 0, 2), ($this->count)($actual, $expected), '']
            : $this->pixelmatch($actual, $expected);
        $sizes = $actualSize === $expectedSize ? '' : sprintf('Expected an image %dpx by %dpx, received %dpx by %dpx. ', ...$expectedSize, ...$actualSize);
        [$width, $height] = [max($actualSize[0], $expectedSize[0]), max($actualSize[1], $expectedSize[1])];
        // As Playwright: the size of the padded snapshot counts.
        $pixels = $width * $height;
        $ratio = ceil(fdiv($count, $pixels) * 100) / 100;
        $limits = [...($this->maxDiffPixels === null ? [] : [$this->maxDiffPixels]), ...($this->maxDiffPixelRatio === null ? [] : [$pixels * $this->maxDiffPixelRatio])];
        $pixelsMessage = $count > ($limits === [] ? 0 : min($limits))
            ? sprintf('%d pixels (ratio %.2f of all image pixels) are different.', $count, $ratio)
            : '';

        return $sizes === '' && $pixelsMessage === '' ? null : ['message' => $sizes.$pixelsMessage, 'width' => $width, 'height' => $height, 'diff' => $diff];
    }

    /**
     * The PNG files of the two, each made once for the loop of `expectScreenshot()`.
     *
     * @param  Closure(string): string  $toPng
     * @return array{string, string}
     */
    private function converted(Closure $toPng, string $actual, string $expected): array
    {
        [$actualKey, $expectedKey] = [hash('xxh128', $actual), hash('xxh128', $expected)];
        $this->converted = [
            $actualKey => $this->converted[$actualKey] ?? $toPng($actual),
            $expectedKey => $this->converted[$expectedKey] ?? $toPng($expected),
        ];

        return [$this->converted[$actualKey], $this->converted[$expectedKey]];
    }

    /**
     * The sizes of both pictures, the different pixels and the RGBA of the diff.
     *
     * @return array{array{int, int}, array{int, int}, int, string}
     */
    private function pixelmatch(string $actual, string $expected): array
    {
        [$actualWidth, $actualHeight, $actualBytes] = Png::size($actual);
        [$expectedWidth, $expectedHeight, $expectedBytes] = Png::size($expected);
        $width = max($actualWidth, $expectedWidth);
        $height = max($actualHeight, $expectedHeight);
        $peak = $width * $height * (4 * max($actualBytes, $expectedBytes) + self::PEAK) + self::GREYS;
        $why = Memory::over((int) min($peak, PHP_INT_MAX), 'to compare');

        if ($why !== null) {
            throw new UnexpectedValueException(sprintf('Two PNG files of up to %d × %d pixels %s', $width, $height, $why));
        }

        $actualImage = $this->decoded[$actualKey = hash('xxh128', $actual)] ?? Png::read($actual);
        $expectedImage = $this->decoded[$expectedKey = hash('xxh128', $expected)] ?? Png::read($expected);
        $this->decoded = [$actualKey => $actualImage, $expectedKey => $expectedImage];
        $width = max($expectedImage['width'], $actualImage['width']);
        $height = max($expectedImage['height'], $actualImage['height']);
        [$count, $diff] = Pixelmatch::compare($this->padded($expectedImage, $width, $height), $this->padded($actualImage, $width, $height), $width, $height, $this->threshold);

        return [[$actualImage['width'], $actualImage['height']], [$expectedImage['width'], $expectedImage['height']], $count, $diff];
    }

    /**
     * The RGBA of the picture in a larger size, as `padImageToSize()`: transparent black to the
     * right and below.
     *
     * @param  Image  $image
     */
    private function padded(array $image, int $width, int $height): string
    {
        $data = $image['data'];

        if ($image['width'] !== $width) {
            $data = implode('', array_map(static fn (string $row): string => str_pad($row, $width * 4, "\0"), str_split($data, max(1, $image['width'] * 4))));
        }

        return str_pad($data, $width * $height * 4, "\0");
    }
}
