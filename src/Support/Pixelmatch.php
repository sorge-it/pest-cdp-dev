<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2019 Mapbox
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: ISC
// Changed: ported from JavaScript to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Support;

/**
 * `pixelmatch()` of Playwright 1.65.1 with the defaults it keeps: anti-aliasing is not a
 * difference; the diff is the first picture in light grey, red for a difference, yellow for
 * anti-aliasing. A row with the same bytes in both is grey at once.
 *
 * @internal
 */
final class Pixelmatch
{
    /**
     * The largest square YIQ distance between two colours.
     */
    private const float MAX_DELTA = 35215.0;

    /**
     * The opacity of the first picture in the diff.
     */
    private const float ALPHA = 0.1;

    private const string DIFF_COLOUR = "\xFF\x00\x00\xFF";

    private const string AA_COLOUR = "\xFF\xFF\x00\xFF";

    /**
     * The colours that the grey keeps at most: a photo has a colour for nearly each pixel.
     */
    private const int GREYS = 1 << 16;

    /**
     * The grey of each pixel that the diff drew, by its RGBA.
     *
     * @var array<string, string>
     */
    private array $greys = [];

    private function __construct(
        private readonly string $first,
        private readonly string $second,
        private readonly int $width,
        private readonly int $height,
    ) {}

    /**
     * @param  float  $threshold  0 to 1, smaller is more sensitive
     * @return array{int, string} the number of different pixels and the RGBA of the diff
     */
    public static function compare(string $first, string $second, int $width, int $height, float $threshold): array
    {
        return new self($first, $second, $width, $height)->run(self::MAX_DELTA * $threshold * $threshold);
    }

    /**
     * @return array{int, string}
     */
    private function run(float $maxDelta): array
    {
        $count = 0;
        $diff = '';
        $bytes = $this->width * 4;

        for ($y = 0; $y < $this->height; $y++) {
            $row = substr($this->first, $y * $bytes, $bytes);

            if ($row === substr($this->second, $y * $bytes, $bytes)) {
                $diff .= implode('', array_map($this->grey(...), str_split($row, 4)));

                continue;
            }

            for ($x = 0; $x < $this->width; $x++) {
                $position = ($y * $this->width + $x) * 4;
                $pixel = substr($row, $x * 4, 4);
                $delta = $pixel === substr($this->second, $position, 4) ? 0.0 : $this->delta($this->first, $this->second, $position, $position);

                if (abs($delta) <= $maxDelta) {
                    $diff .= $this->grey($pixel);
                } elseif ($this->antialiased($this->first, $this->second, $x, $y) || $this->antialiased($this->second, $this->first, $x, $y)) {
                    $diff .= self::AA_COLOUR;
                } else {
                    $diff .= self::DIFF_COLOUR;
                    $count++;
                }
            }
        }

        return [$count, $diff];
    }

    /**
     * Whether the pixel is likely a part of anti-aliasing, after "Anti-aliased Pixel and Intensity
     * Slope Detector" by V. Vysniauskas, 2009.
     */
    private function antialiased(string $image, string $other, int $x1, int $y1): bool
    {
        $x0 = max($x1 - 1, 0);
        $y0 = max($y1 - 1, 0);
        $x2 = min($x1 + 1, $this->width - 1);
        $y2 = min($y1 + 1, $this->height - 1);
        $position = ($y1 * $this->width + $x1) * 4;
        $zeroes = $x1 === $x0 || $x1 === $x2 || $y1 === $y0 || $y1 === $y2 ? 1 : 0;
        $min = 0.0;
        $max = 0.0;
        $darkest = [0, 0];
        $brightest = [0, 0];

        for ($x = $x0; $x <= $x2; $x++) {
            for ($y = $y0; $y <= $y2; $y++) {
                if ($x === $x1 && $y === $y1) {
                    continue;
                }

                $delta = $this->delta($image, $image, $position, ($y * $this->width + $x) * 4, true);

                if ($delta === 0.0) {
                    // More than 2 equal neighbours: no anti-aliasing.
                    if (++$zeroes > 2) {
                        return false;
                    }
                } elseif ($delta < $min) {
                    $min = $delta;
                    $darkest = [$x, $y];
                } elseif ($delta > $max) {
                    $max = $delta;
                    $brightest = [$x, $y];
                }
            }
        }

        // Without both a darker and a brighter neighbour, no anti-aliasing.
        if ($min === 0.0 || $max === 0.0) {
            return false;
        }

        return ($this->manySiblings($image, ...$darkest) && $this->manySiblings($other, ...$darkest))
            || ($this->manySiblings($image, ...$brightest) && $this->manySiblings($other, ...$brightest));
    }

    /**
     * Whether the pixel has 3 or more neighbours of the same colour.
     */
    private function manySiblings(string $image, int $x1, int $y1): bool
    {
        $x0 = max($x1 - 1, 0);
        $y0 = max($y1 - 1, 0);
        $x2 = min($x1 + 1, $this->width - 1);
        $y2 = min($y1 + 1, $this->height - 1);
        $pixel = substr($image, ($y1 * $this->width + $x1) * 4, 4);
        $zeroes = $x1 === $x0 || $x1 === $x2 || $y1 === $y0 || $y1 === $y2 ? 1 : 0;

        for ($x = $x0; $x <= $x2; $x++) {
            for ($y = $y0; $y <= $y2; $y++) {
                if (($x !== $x1 || $y !== $y1) && substr($image, ($y * $this->width + $x) * 4, 4) === $pixel && ++$zeroes > 2) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The square YIQ distance after "Measuring perceived color difference using YIQ NTSC
     * transmission color space in mobile applications" by Y. Kotsarenko and F. Ramos: negative
     * when the second pixel is darker; with `$brightness`, the difference of brightness alone.
     */
    private function delta(string $first, string $second, int $at, int $other, bool $brightness = false): float
    {
        [$r1, $g1, $b1, $a1] = $this->rgba($first, $at);
        [$r2, $g2, $b2, $a2] = $this->rgba($second, $other);

        if ($a1 === $a2 && $r1 === $r2 && $g1 === $g2 && $b1 === $b2) {
            return 0.0;
        }

        [$r1, $g1, $b1] = $this->overWhite($r1, $g1, $b1, $a1);
        [$r2, $g2, $b2] = $this->overWhite($r2, $g2, $b2, $a2);
        $y1 = $this->brightness($r1, $g1, $b1);
        $y2 = $this->brightness($r2, $g2, $b2);
        $y = $y1 - $y2;

        if ($brightness) {
            return $y;
        }

        $i = ($r1 * 0.59597799 - $g1 * 0.27417610 - $b1 * 0.32180189) - ($r2 * 0.59597799 - $g2 * 0.27417610 - $b2 * 0.32180189);
        $q = ($r1 * 0.21147017 - $g1 * 0.52261711 + $b1 * 0.31114694) - ($r2 * 0.21147017 - $g2 * 0.52261711 + $b2 * 0.31114694);
        $delta = 0.5053 * $y * $y + 0.299 * $i * $i + 0.1957 * $q * $q;

        return $y1 > $y2 ? -$delta : $delta;
    }

    /**
     * @return array{int, int, int, int}
     */
    private function rgba(string $image, int $at): array
    {
        /** @var array{1: int, 2: int, 3: int, 4: int} $pixel */
        $pixel = unpack('C4', $image, $at);

        return [$pixel[1], $pixel[2], $pixel[3], $pixel[4]];
    }

    /**
     * A colour that is not opaque, blended with white.
     *
     * @return array{float, float, float}
     */
    private function overWhite(int $r, int $g, int $b, int $alpha): array
    {
        if ($alpha === 255) {
            return [(float) $r, (float) $g, (float) $b];
        }

        $opacity = $alpha / 255;

        return [255 + ($r - 255) * $opacity, 255 + ($g - 255) * $opacity, 255 + ($b - 255) * $opacity];
    }

    private function brightness(float $r, float $g, float $b): float
    {
        return $r * 0.29889531 + $g * 0.58662247 + $b * 0.11448223;
    }

    /**
     * The pixel of the first picture as its brightness blended with white, cut to a whole byte as
     * JavaScript stores it.
     */
    private function grey(string $pixel): string
    {
        if (! isset($this->greys[$pixel])) {
            if (count($this->greys) === self::GREYS) {
                $this->greys = [];
            }

            [$r, $g, $b, $a] = $this->rgba($pixel, 0);
            // Between 229 and 255, so the mask changes nothing.
            $value = chr((int) (255 + ($this->brightness($r, $g, $b) - 255) * (self::ALPHA * $a / 255)) & 0xFF);
            $this->greys[$pixel] = $value.$value.$value."\xFF";
        }

        return $this->greys[$pixel];
    }
}
