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
 * The options of `page.pdf()` of Playwright as those of `Page.printToPDF`. A text is empty for an option that is not there.
 *
 * @internal
 *
 * @phpstan-type PdfOptions array{scale: float, displayHeaderFooter: bool, headerTemplate: string, footerTemplate: string, printBackground: bool, landscape: bool, pageRanges: string, format: string, width: string, height: string, preferCSSPageSize: bool, margin: array<string, string>, tagged: bool, outline: bool}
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
     * @return PdfOptions
     */
    public static function params(array $params): array
    {
        $string = static fn (array $values, string $key, string $path = ''): string => Validator::optional($values, $key, $path, Validator::string(...)) ?? '';
        $boolean = static fn (string $key): bool => Validator::optional($params, $key, '', Validator::boolean(...)) ?? false;

        return [
            'scale' => Validator::optional($params, 'scale', '', Validator::float(...)) ?? 1.0,
            'displayHeaderFooter' => $boolean('displayHeaderFooter'),
            'headerTemplate' => $string($params, 'headerTemplate'),
            'footerTemplate' => $string($params, 'footerTemplate'),
            'printBackground' => $boolean('printBackground'),
            'landscape' => $boolean('landscape'),
            'pageRanges' => $string($params, 'pageRanges'),
            'format' => $string($params, 'format'),
            'width' => $string($params, 'width'),
            'height' => $string($params, 'height'),
            'preferCSSPageSize' => $boolean('preferCSSPageSize'),
            'margin' => Validator::optional($params, 'margin', '', static function (mixed $value, string $path) use ($string): array {
                $margin = Validator::object($value, $path);

                return array_map(static fn (string $side): string => $string($margin, $side, $path), ['Top' => 'top', 'Bottom' => 'bottom', 'Left' => 'left', 'Right' => 'right']);
            }) ?? [],
            'tagged' => $boolean('tagged'),
            'outline' => $boolean('outline'),
        ];
    }

    /**
     * @param  PdfOptions  $params  of `params()`
     * @return array<string, mixed> of `Page.printToPDF`
     */
    public static function options(array $params): array
    {
        [$width, $height] = $params['format'] === ''
            ? [self::inches($params['width']) ?: 8.5, self::inches($params['height']) ?: 11.0]
            : self::FORMATS[strtolower($params['format'])] ?? throw new BrowserException('Unknown paper format: '.$params['format']);
        $margins = [];

        // The first margin that is wrong gives the message, in the order of Playwright.
        foreach (['Top', 'Left', 'Bottom', 'Right'] as $side) {
            $margins['margin'.$side] = self::inches($params['margin'][$side] ?? '');
        }

        return [
            ...array_diff_key($params, array_fill_keys(['format', 'width', 'height', 'margin', 'tagged', 'outline'], true)),
            'paperWidth' => $width,
            'paperHeight' => $height,
            ...$margins,
            'generateTaggedPDF' => $params['tagged'],
            'generateDocumentOutline' => $params['outline'],
        ];
    }

    /** As `convertPrintParameterToInches()`: a number without a unit is one of pixels, and none is 0. */
    private static function inches(string $text): float
    {
        $unit = strtolower(substr($text, -2));
        $value = trim(isset(self::UNITS[$unit]) ? substr($text, 0, -2) : $text);

        if ($value !== '' && ! is_numeric($value)) {
            throw new BrowserException('Failed to parse parameter value: '.$text);
        }

        return (float) $value * (self::UNITS[$unit] ?? 1.0) / 96;
    }
}
