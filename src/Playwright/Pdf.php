<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The options of `page.pdf()` of Playwright as those of `Page.printToPDF`.
 *
 * @internal
 */
final readonly class Pdf
{
    /** The width and the height of each paper in inches. */
    private const array FORMATS = [
        'letter' => [8.5, 11.0],
        'legal' => [8.5, 14.0],
        'tabloid' => [11.0, 17.0],
        'ledger' => [17.0, 11.0],
        'a0' => [33.1, 46.8],
        'a1' => [23.4, 33.1],
        'a2' => [16.54, 23.4],
        'a3' => [11.7, 16.54],
        'a4' => [8.27, 11.7],
        'a5' => [5.83, 8.27],
        'a6' => [4.13, 5.83],
    ];

    /** The pixels of each unit, of which an inch has 96. */
    private const array UNITS = ['px' => 1.0, 'in' => 96.0, 'cm' => 37.8, 'mm' => 3.78];

    /**
     * @param  array<string, mixed>  $params  of `Page.pdf`, checked in the order of the scheme
     * @return array<string, mixed>
     */
    public static function options(array $params): array
    {
        $string = static fn (array $values, string $key, string $path = ''): ?string => Validator::optional($values, $key, $path, Validator::string(...));
        $boolean = static fn (string $key): bool => Validator::optional($params, $key, '', Validator::boolean(...)) ?? false;
        $scale = Validator::optional($params, 'scale', '', Validator::float(...)) ?? 1.0;
        $displayHeaderFooter = $boolean('displayHeaderFooter');
        $headerTemplate = $string($params, 'headerTemplate') ?? '';
        $footerTemplate = $string($params, 'footerTemplate') ?? '';
        $printBackground = $boolean('printBackground');
        $landscape = $boolean('landscape');
        $pageRanges = $string($params, 'pageRanges') ?? '';
        $format = $string($params, 'format') ?? '';
        $width = $string($params, 'width');
        $height = $string($params, 'height');
        $preferCssPageSize = $boolean('preferCSSPageSize');
        $margin = Validator::optional($params, 'margin', '', static fn (mixed $value, string $path): array => array_map(
            static fn (string $side): ?string => $string(Validator::object($value, $path), $side, $path),
            ['top' => 'top', 'bottom' => 'bottom', 'left' => 'left', 'right' => 'right'],
        )) ?? [];
        [$tagged, $outline] = [$boolean('tagged'), $boolean('outline')];

        [$paperWidth, $paperHeight] = $format === ''
            ? [self::inches($width) ?: 8.5, self::inches($height) ?: 11.0]
            : self::FORMATS[strtolower($format)] ?? throw new BrowserException('Unknown paper format: '.$format);

        return [
            'landscape' => $landscape,
            'displayHeaderFooter' => $displayHeaderFooter,
            'headerTemplate' => $headerTemplate,
            'footerTemplate' => $footerTemplate,
            'printBackground' => $printBackground,
            'scale' => $scale,
            'paperWidth' => $paperWidth,
            'paperHeight' => $paperHeight,
            'marginTop' => self::inches($margin['top'] ?? null),
            'marginBottom' => self::inches($margin['bottom'] ?? null),
            'marginLeft' => self::inches($margin['left'] ?? null),
            'marginRight' => self::inches($margin['right'] ?? null),
            'pageRanges' => $pageRanges,
            'preferCSSPageSize' => $preferCssPageSize,
            'generateTaggedPDF' => $tagged,
            'generateDocumentOutline' => $outline,
        ];
    }

    /** As `convertPrintParameterToInches()`: a number without a unit is one of pixels, and none is 0. */
    private static function inches(?string $text): float
    {
        $unit = strtolower(substr($text ?? '', -2));
        $value = trim(isset(self::UNITS[$unit]) ? substr((string) $text, 0, -2) : (string) $text);

        if ($value !== '' && ! is_numeric($value)) {
            throw new BrowserException('Failed to parse parameter value: '.$text);
        }

        return (float) $value * (self::UNITS[$unit] ?? 1.0) / 96;
    }
}
