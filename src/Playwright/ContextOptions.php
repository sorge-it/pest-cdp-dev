<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the checks of the options of a context in PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use BackedEnum;
use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;

/**
 * The options of `visit()` as 5.3.0 sends them to Playwright 1.65.1, checked as the validator of
 * `Browser.newContext` and `Frame.goto` checks them: each key in its order, any other key dropped.
 *
 * @internal
 */
final class ContextOptions
{
    /**
     * As Playwright, before the scripts of each document of a context with `serviceWorkers: 'block'`.
     */
    public const string BLOCK_SERVICE_WORKERS = "\nif (self.ServiceWorkerContainer) ServiceWorkerContainer.prototype.register = async () => { console.warn('Service Worker registration blocked by Playwright'); };\n";

    /**
     * The engines that `Selectors` of Playwright keeps for itself.
     */
    private const array PREDEFINED_ENGINES = [
        'css', 'css:light', 'xpath', 'xpath:light', '_react', '_vue', 'text', 'text:light', 'id', 'id:light', 'data-testid', 'data-testid:light',
        'data-test-id', 'data-test-id:light', 'data-test', 'data-test:light', 'nth', 'visible', 'internal:control', 'internal:has', 'internal:has-not',
        'internal:has-text', 'internal:has-not-text', 'internal:and', 'internal:or', 'internal:chain', 'role', 'internal:attr', 'internal:label',
        'internal:text', 'internal:role', 'internal:testid', 'internal:describe', 'aria-ref', 'aria-template', 'zs', 'zs:light',
    ];

    /**
     * The options of a new context, after the validator through `validateBrowserContextOptions()`
     * and the registration of the selector engines. The first wrong value fails with the message of
     * Playwright, before the context exists.
     *
     * @param  array<array-key, mixed>  $options
     * @return array<string, mixed>
     */
    public static function context(array $options): array
    {
        $options = array_map(self::json(...), $options);
        $checked = [];

        foreach (self::contextScheme() as $key => $check) {
            $value = Validator::optional($options, $key, '', $check);

            if ($value !== null) {
                $checked[$key] = $value;
            }
        }

        $noViewport = ($checked['noDefaultViewport'] ?? false) === true;

        match (true) {
            $noViewport && isset($checked['deviceScaleFactor']) => throw new BrowserException('"deviceScaleFactor" option is not supported with null "viewport"'),
            $noViewport && ($checked['isMobile'] ?? false) === true => throw new BrowserException('"isMobile" option is not supported with null "viewport"'),
            default => null,
        };

        $checked['acceptDownloads'] ??= 'accept';

        if (! $noViewport) {
            $checked['viewport'] ??= ['width' => 1280, 'height' => 720];
        }

        /** @var array{fps: ?int}|null $video */
        $video = $checked['recordVideo'] ?? null;
        $fps = $video['fps'] ?? null;

        if ($fps !== null && $fps <= 0) {
            throw new BrowserException(sprintf('"recordVideo.fps" must be a positive number, got %d', $fps));
        }

        /** @var array{longitude: float, latitude: float, accuracy: float}|null $geolocation */
        $geolocation = $checked['geolocation'] ?? null;
        self::verifyGeolocation($geolocation);

        // Playwright sends them through a TLS proxy of its own, in Node.
        if (($checked['clientCertificates'] ?? []) !== []) {
            throw NotImplementedException::outOfScope('The option `clientCertificates` of `visit()`');
        }

        /** @var list<array{name: string, source: string, contentScript: bool}> $engines */
        $engines = $checked['selectorEngines'] ?? [];
        $names = [];

        foreach ($engines as ['name' => $name]) {
            match (true) {
                preg_match('/^[a-zA-Z_0-9-]+$/D', $name) !== 1 => throw new BrowserException('Selector engine name may only contain [a-zA-Z0-9_] characters'),
                in_array($name, self::PREDEFINED_ENGINES, true) => throw new BrowserException(sprintf('"%s" is a predefined selector engine', $name)),
                isset($names[$name]) => throw new BrowserException(sprintf('"%s" selector engine has been already registered', $name)),
                default => $names[$name] = true,
            };
        }

        // Playwright records each page with ffmpeg.
        if ($video !== null) {
            throw NotImplementedException::outOfScope('The option `recordVideo` of `visit()`');
        }

        return $checked;
    }

    /**
     * The options of a navigation. `timeout` stays as it is: the client of 5.3.0 sends it in the
     * metadata of the call, which `goto()` reads.
     *
     * @param  array<array-key, mixed>  $options
     * @return array{waitUntil?: string, referer?: string, timeout?: mixed}
     */
    public static function goto(array $options): array
    {
        $options = array_map(self::json(...), $options);

        return array_filter([
            'waitUntil' => Validator::optional($options, 'waitUntil', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['load', 'domcontentloaded', 'networkidle', 'commit'])),
            'referer' => Validator::optional($options, 'referer', '', Validator::string(...)),
            'timeout' => $options['timeout'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The scheme of `BrowserNewContextParams`, in its order. An option that is not built yet fails
     * at its place in the order.
     *
     * @return array<string, Closure(mixed, string): mixed>
     */
    private static function contextScheme(): array
    {
        $boolean = Validator::boolean(...);
        $string = Validator::string(...);
        $size = self::size(...);
        $enum = static fn (string ...$values): Closure => static fn (mixed $value, string $path): string => Validator::enum($value, $path, array_values($values));
        $notBuilt = static fn (string $option): Closure => static fn (): never => throw NotImplementedException::option($option, 'visit()');

        return [
            'noDefaultViewport' => $boolean,
            'viewport' => $size,
            'screen' => $size,
            'ignoreHTTPSErrors' => $boolean,
            'clientCertificates' => static fn (mixed $value, string $path): array => Validator::array($value, $path, self::clientCertificate(...)),
            'javaScriptEnabled' => $boolean,
            'bypassCSP' => $boolean,
            'userAgent' => $string,
            'locale' => $string,
            'timezoneId' => $string,
            'geolocation' => self::geolocation(...),
            'permissions' => static fn (mixed $value, string $path): array => Validator::array($value, $path, $string),
            'extraHTTPHeaders' => $notBuilt('extraHTTPHeaders'),
            'offline' => $boolean,
            'httpCredentials' => $notBuilt('httpCredentials'),
            'deviceScaleFactor' => Validator::float(...),
            'isMobile' => $boolean,
            'hasTouch' => $boolean,
            'colorScheme' => $enum('dark', 'light', 'no-preference', 'no-override'),
            'reducedMotion' => $enum('reduce', 'no-preference', 'no-override'),
            'forcedColors' => $enum('active', 'none', 'no-override'),
            'acceptDownloads' => $enum('accept', 'deny', 'internal-browser-default'),
            'contrast' => $enum('no-preference', 'more', 'no-override'),
            'baseURL' => $string,
            'recordVideo' => self::recordVideo(...),
            'strictSelectors' => $boolean,
            'serviceWorkers' => $enum('allow', 'block'),
            'selectorEngines' => static fn (mixed $value, string $path): array => Validator::array($value, $path, self::selectorEngine(...)),
            'testIdAttributeName' => $string,
            'proxy' => $notBuilt('proxy'),
            'storageState' => $notBuilt('storageState'),
        ];
    }

    /**
     * As `json_encode()` of 5.3.0: a backed enum is its value, at any depth.
     */
    private static function json(mixed $value): mixed
    {
        return match (true) {
            $value instanceof BackedEnum => $value->value,
            is_array($value) => array_map(self::json(...), $value),
            default => $value,
        };
    }

    /**
     * @return array{width: int, height: int}
     */
    private static function size(mixed $value, string $path): array
    {
        $size = Validator::object($value, $path);

        return [
            'width' => Validator::required($size, 'width', $path, 'integer', Validator::integer(...)),
            'height' => Validator::required($size, 'height', $path, 'integer', Validator::integer(...)),
        ];
    }

    /**
     * As the type of `geolocation` in the protocol, with the `accuracy` of `verifyGeolocation()`: 0
     * unless set.
     *
     * @return array{longitude: float, latitude: float, accuracy: float}
     */
    private static function geolocation(mixed $value, string $path): array
    {
        $position = Validator::object($value, $path);

        return [
            'longitude' => Validator::required($position, 'longitude', $path, 'float', Validator::float(...)),
            'latitude' => Validator::required($position, 'latitude', $path, 'float', Validator::float(...)),
            'accuracy' => Validator::optional($position, 'accuracy', $path, Validator::float(...)) ?? 0.0,
        ];
    }

    /**
     * @param  array{longitude: float, latitude: float, accuracy: float}|null  $geolocation
     */
    private static function verifyGeolocation(?array $geolocation): void
    {
        match (true) {
            $geolocation === null => null,
            $geolocation['longitude'] < -180 || $geolocation['longitude'] > 180 => throw new BrowserException('geolocation.longitude: precondition -180 <= LONGITUDE <= 180 failed.'),
            $geolocation['latitude'] < -90 || $geolocation['latitude'] > 90 => throw new BrowserException('geolocation.latitude: precondition -90 <= LATITUDE <= 90 failed.'),
            $geolocation['accuracy'] < 0 => throw new BrowserException('geolocation.accuracy: precondition 0 <= ACCURACY failed.'),
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    private static function clientCertificate(mixed $value, string $path): array
    {
        $certificate = Validator::object($value, $path);

        return array_filter([
            'origin' => Validator::required($certificate, 'origin', $path, 'string', Validator::string(...)),
            'cert' => Validator::optional($certificate, 'cert', $path, Validator::binary(...)),
            'key' => Validator::optional($certificate, 'key', $path, Validator::binary(...)),
            'passphrase' => Validator::optional($certificate, 'passphrase', $path, Validator::string(...)),
            'pfx' => Validator::optional($certificate, 'pfx', $path, Validator::binary(...)),
        ], static fn (?string $field): bool => $field !== null);
    }

    /**
     * @return array{dir: ?string, size: ?array{width: int, height: int}, fps: ?int, showActions: ?array<string, mixed>}
     */
    private static function recordVideo(mixed $value, string $path): array
    {
        $video = Validator::object($value, $path);

        return [
            'dir' => Validator::optional($video, 'dir', $path, Validator::string(...)),
            'size' => Validator::optional($video, 'size', $path, self::size(...)),
            'fps' => Validator::optional($video, 'fps', $path, Validator::integer(...)),
            'showActions' => Validator::optional($video, 'showActions', $path, self::showActions(...)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function showActions(mixed $value, string $path): array
    {
        $actions = Validator::object($value, $path);
        $string = Validator::string(...);

        return [
            'duration' => Validator::optional($actions, 'duration', $path, Validator::float(...)),
            'position' => Validator::optional($actions, 'position', $path, static fn (mixed $position, string $at): string => Validator::enum($position, $at, ['top-left', 'top', 'top-right', 'bottom-left', 'bottom', 'bottom-right'])),
            'fontSize' => Validator::optional($actions, 'fontSize', $path, Validator::integer(...)),
            'cursor' => Validator::optional($actions, 'cursor', $path, static fn (mixed $cursor, string $at): string => Validator::enum($cursor, $at, ['none', 'pointer'])),
            'style' => Validator::optional($actions, 'style', $path, static function (mixed $style, string $at) use ($string): array {
                $style = Validator::object($style, $at);

                return [
                    'point' => Validator::optional($style, 'point', $at, $string),
                    'highlight' => Validator::optional($style, 'highlight', $at, $string),
                    'title' => Validator::optional($style, 'title', $at, $string),
                ];
            }),
        ];
    }

    /**
     * @return array{name: string, source: string, contentScript: bool}
     */
    private static function selectorEngine(mixed $value, string $path): array
    {
        $engine = Validator::object($value, $path);

        return [
            'name' => Validator::required($engine, 'name', $path, 'string', Validator::string(...)),
            'source' => Validator::required($engine, 'source', $path, 'string', Validator::string(...)),
            'contentScript' => Validator::optional($engine, 'contentScript', $path, Validator::boolean(...)) ?? false,
        ];
    }
}
