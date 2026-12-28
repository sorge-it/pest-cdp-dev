<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the checks of the options of a context in PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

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
    /** As Playwright, before the scripts of each document of a context with `serviceWorkers: 'block'`. */
    public const string BLOCK_SERVICE_WORKERS = "\nif (self.ServiceWorkerContainer) ServiceWorkerContainer.prototype.register = async () => { console.warn('Service Worker registration blocked by Playwright'); };\n";

    /** The media that a context and `emulateMedia()` take, and the values of each. */
    private const array MEDIA = [
        'media' => ['screen', 'print', 'no-override'],
        'colorScheme' => ['dark', 'light', 'no-preference', 'no-override'],
        'reducedMotion' => ['reduce', 'no-preference', 'no-override'],
        'forcedColors' => ['active', 'none', 'no-override'],
        'contrast' => ['no-preference', 'more', 'no-override'],
    ];

    /** The engines that `Selectors` of Playwright keeps for itself. */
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

        if (isset($checked['proxy'])) {
            /** @var array{server: string, bypass: ?string, username: ?string, password: ?string} $proxy */
            $proxy = $checked['proxy'];
            $checked['proxy'] = self::normalizeProxy($proxy);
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
            self::verifyEngine($name, $names);
            $names[] = $name;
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
     * A cookie as the type `SetNetworkCookie` of the protocol: the fields it knows, in its order;
     * any other is dropped.
     *
     * @return array<string, string|float|bool>
     */
    public static function cookie(mixed $value, string $path): array
    {
        $cookie = Validator::object($value, $path);
        $string = Validator::string(...);
        $boolean = Validator::boolean(...);

        return array_filter([
            'name' => Validator::required($cookie, 'name', $path, 'string', $string),
            'value' => Validator::required($cookie, 'value', $path, 'string', $string),
            'url' => Validator::optional($cookie, 'url', $path, $string),
            'domain' => Validator::optional($cookie, 'domain', $path, $string),
            'path' => Validator::optional($cookie, 'path', $path, $string),
            'expires' => Validator::optional($cookie, 'expires', $path, Validator::float(...)),
            'httpOnly' => Validator::optional($cookie, 'httpOnly', $path, $boolean),
            'secure' => Validator::optional($cookie, 'secure', $path, $boolean),
            'sameSite' => Validator::optional($cookie, 'sameSite', $path, static fn (mixed $sameSite, string $at): string => Validator::enum($sameSite, $at, ['Strict', 'Lax', 'None'])),
            'partitionKey' => Validator::optional($cookie, 'partitionKey', $path, $string),
            '_crHasCrossSiteAncestor' => Validator::optional($cookie, '_crHasCrossSiteAncestor', $path, $boolean),
        ], static fn (string|float|bool|null $field): bool => $field !== null);
    }

    /**
     * An object at any depth as 5.3.0 sends it in JSON, such as a backed enum as its value. One
     * with properties stays an object, so an empty one does not become a list. One that JSON cannot
     * carry stays as it is, for the check of the option to name it.
     */
    public static function json(mixed $value): mixed
    {
        return match (true) {
            is_object($value) => json_decode((string) json_encode($value)) ?? $value,
            is_array($value) => array_map(self::json(...), $value),
            default => $value,
        };
    }

    /**
     * The scheme of `PageEmulateMediaParams`.
     *
     * @param  array<array-key, mixed>  $options
     * @return array<string, string>
     */
    public static function media(array $options): array
    {
        $media = [];

        foreach (self::MEDIA as $key => $values) {
            $media[$key] = Validator::optional($options, $key, '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, $values));
        }

        return array_filter($media, is_string(...));
    }

    /**
     * As the type of `geolocation` in the protocol, with the `accuracy` of `verifyGeolocation()`: 0
     * unless set.
     *
     * @return array{longitude: float, latitude: float, accuracy: float}
     */
    public static function geolocation(mixed $value, string $path): array
    {
        $position = Validator::object($value, $path);

        return [
            'longitude' => Validator::required($position, 'longitude', $path, 'float', Validator::float(...)),
            'latitude' => Validator::required($position, 'latitude', $path, 'float', Validator::float(...)),
            'accuracy' => Validator::optional($position, 'accuracy', $path, Validator::float(...)) ?? 0.0,
        ];
    }

    /** @param  array{longitude: float, latitude: float, accuracy: float}|null  $geolocation */
    public static function verifyGeolocation(?array $geolocation): void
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
     * As `register()` of `Selectors`.
     *
     * @param  list<string>  $registered  the names of the engines that the context has
     */
    public static function verifyEngine(string $name, array $registered): void
    {
        match (true) {
            preg_match('/^[a-zA-Z_0-9-]+$/D', $name) !== 1 => throw new BrowserException('Selector engine name may only contain [a-zA-Z0-9_] characters'),
            in_array($name, self::PREDEFINED_ENGINES, true) => throw new BrowserException(sprintf('"%s" is a predefined selector engine', $name)),
            in_array($name, $registered, true) => throw new BrowserException(sprintf('"%s" selector engine has been already registered', $name)),
            default => null,
        };
    }

    /** @return array{name: string, value: string} */
    public static function nameValue(mixed $value, string $path): array
    {
        $pair = Validator::object($value, $path);

        return [
            'name' => Validator::required($pair, 'name', $path, 'string', Validator::string(...)),
            'value' => Validator::required($pair, 'value', $path, 'string', Validator::string(...)),
        ];
    }

    /** @return array{name: string, source: string, contentScript: bool} */
    public static function selectorEngine(mixed $value, string $path): array
    {
        $engine = Validator::object($value, $path);

        return [
            'name' => Validator::required($engine, 'name', $path, 'string', Validator::string(...)),
            'source' => Validator::required($engine, 'source', $path, 'string', Validator::string(...)),
            'contentScript' => Validator::optional($engine, 'contentScript', $path, Validator::boolean(...)) ?? false,
        ];
    }

    /** @return array{username: string, password: string, origin: ?string, send: ?string} */
    public static function httpCredentials(mixed $value, string $path): array
    {
        $credentials = Validator::object($value, $path);

        return [
            'username' => Validator::required($credentials, 'username', $path, 'string', Validator::string(...)),
            'password' => Validator::required($credentials, 'password', $path, 'string', Validator::string(...)),
            'origin' => Validator::optional($credentials, 'origin', $path, Validator::string(...)),
            'send' => Validator::optional($credentials, 'send', $path, static fn (mixed $send, string $at): string => Validator::enum($send, $at, ['always', 'unauthorized'])),
        ];
    }

    /**
     * As the type of `storageState` in the protocol: the cookies, the storage of each origin and the
     * credentials of WebAuthn, each checked as in its order.
     *
     * @return array<string, list<mixed>>
     */
    public static function storageState(mixed $value, string $path): array
    {
        $state = Validator::object($value, $path);
        $list = static fn (callable $item): Closure => static fn (mixed $entries, string $at): array => Validator::array($entries, $at, $item);

        return array_filter([
            'cookies' => Validator::optional($state, 'cookies', $path, $list(self::cookie(...))),
            'origins' => Validator::optional($state, 'origins', $path, $list(self::originStorage(...))),
            'credentials' => Validator::optional($state, 'credentials', $path, $list(self::virtualCredential(...))),
        ], static fn (?array $field): bool => $field !== null);
    }

    /** @return array{width: int, height: int} */
    public static function size(mixed $value, string $path): array
    {
        $size = Validator::object($value, $path);

        return [
            'width' => Validator::required($size, 'width', $path, 'integer', Validator::integer(...)),
            'height' => Validator::required($size, 'height', $path, 'integer', Validator::integer(...)),
        ];
    }

    /** @return array{duration: ?float, position: ?string, fontSize: ?int, cursor: ?string, style: array{point: ?string, highlight: ?string, title: ?string}|null} */
    public static function showActions(mixed $value, string $path): array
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
     * The scheme of `BrowserNewContextParams`, in its order.
     *
     * @return array<string, Closure(mixed, string): mixed>
     */
    private static function contextScheme(): array
    {
        $boolean = Validator::boolean(...);
        $string = Validator::string(...);
        $size = self::size(...);
        $enum = static fn (string ...$values): Closure => static fn (mixed $value, string $path): string => Validator::enum($value, $path, array_values($values));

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
            'extraHTTPHeaders' => static fn (mixed $value, string $path): array => Validator::array($value, $path, self::nameValue(...)),
            'offline' => $boolean,
            'httpCredentials' => static fn (mixed $value, string $path): array => Validator::array($value, $path, self::httpCredentials(...)),
            'deviceScaleFactor' => Validator::float(...),
            'isMobile' => $boolean,
            'hasTouch' => $boolean,
            'colorScheme' => $enum(...self::MEDIA['colorScheme']),
            'reducedMotion' => $enum(...self::MEDIA['reducedMotion']),
            'forcedColors' => $enum(...self::MEDIA['forcedColors']),
            'acceptDownloads' => $enum('accept', 'deny', 'internal-browser-default'),
            'contrast' => $enum(...self::MEDIA['contrast']),
            'baseURL' => $string,
            'recordVideo' => self::recordVideo(...),
            'strictSelectors' => $boolean,
            'serviceWorkers' => $enum('allow', 'block'),
            'selectorEngines' => static fn (mixed $value, string $path): array => Validator::array($value, $path, self::selectorEngine(...)),
            'testIdAttributeName' => $string,
            'proxy' => self::proxy(...),
            'storageState' => self::storageState(...),
        ];
    }

    /** @return array<string, string> */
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

    /** @return array{dir: ?string, size: ?array{width: int, height: int}, fps: ?int, showActions: ?array<string, mixed>} */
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

    /** @return array{server: string, bypass: ?string, username: ?string, password: ?string} */
    private static function proxy(mixed $value, string $path): array
    {
        $proxy = Validator::object($value, $path);

        return [
            'server' => Validator::required($proxy, 'server', $path, 'string', Validator::string(...)),
            'bypass' => Validator::optional($proxy, 'bypass', $path, Validator::string(...)),
            'username' => Validator::optional($proxy, 'username', $path, Validator::string(...)),
            'password' => Validator::optional($proxy, 'password', $path, Validator::string(...)),
        ];
    }

    /**
     * As `normalizeProxySettings()` of Playwright: a server without a scheme is `http`, the server is
     * its scheme and its host, and each host of `bypass` loses its spaces. A proxy of SOCKS takes no
     * credentials.
     *
     * @param  array{server: string, bypass: ?string, username: ?string, password: ?string}  $proxy
     * @return array{server: string, bypass: ?string, username: ?string, password: ?string}
     */
    private static function normalizeProxy(array $proxy): array
    {
        $url = parse_url($proxy['server']);

        // As `new URL()`, which reads `localhost:8080` as the scheme `localhost` without a host.
        if (! is_array($url) || ! isset($url['scheme'], $url['host'])) {
            $url = parse_url('http://'.$proxy['server']);
        }

        if (! is_array($url) || ! isset($url['scheme'], $url['host'])) {
            throw new BrowserException('Invalid URL');
        }

        $scheme = strtolower($url['scheme']);
        $credentials = ($proxy['username'] ?? '') !== '' || ($proxy['password'] ?? '') !== '';

        match (true) {
            $scheme === 'socks4' && $credentials => throw new BrowserException('Socks4 proxy protocol does not support authentication'),
            $scheme === 'socks5' && $credentials => throw new BrowserException('Browser does not support socks5 proxy authentication'),
            default => null,
        };

        // A special scheme drops its default port and writes its host in lower case, as `url.host`.
        $special = ['http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443, 'ftp' => 21];
        $host = isset($special[$scheme]) ? strtolower($url['host']) : $url['host'];
        $port = isset($url['port']) && $url['port'] !== ($special[$scheme] ?? null) ? ':'.$url['port'] : '';
        $bypass = $proxy['bypass'] ?? '';

        return [
            ...$proxy,
            'server' => $scheme.'://'.$host.$port,
            'bypass' => $bypass === '' ? $proxy['bypass'] : implode(',', array_map(trim(...), explode(',', $bypass))),
        ];
    }

    /**
     * As `SetOriginStorage`: the origin, its `localStorage`, its databases of IndexedDB and the
     * entries of its OPFS.
     *
     * @return array<string, mixed>
     */
    private static function originStorage(mixed $value, string $path): array
    {
        $storage = Validator::object($value, $path);
        $list = static fn (callable $item): Closure => static fn (mixed $entries, string $at): array => Validator::array($entries, $at, $item);

        return array_filter([
            'origin' => Validator::required($storage, 'origin', $path, 'string', Validator::string(...)),
            'localStorage' => Validator::required($storage, 'localStorage', $path, 'array', $list(self::nameValue(...))),
            'indexedDB' => Validator::optional($storage, 'indexedDB', $path, $list(self::database(...))),
            'opfs' => Validator::optional($storage, 'opfs', $path, $list(self::opfsEntry(...))),
        ], static fn (mixed $field): bool => $field !== null);
    }

    /**
     * As `IndexedDBDatabase`: a record keeps each of its four fields that it has, of any value.
     *
     * @return array<string, mixed>
     */
    private static function database(mixed $value, string $path): array
    {
        $database = Validator::object($value, $path);
        $string = Validator::string(...);
        $boolean = Validator::boolean(...);
        $strings = static fn (mixed $entries, string $at): array => Validator::array($entries, $at, $string);
        $record = static fn (mixed $entry, string $at): array => array_intersect_key(Validator::object($entry, $at), array_flip(['key', 'keyEncoded', 'value', 'valueEncoded']));
        $index = static function (mixed $entry, string $at) use ($string, $strings, $boolean): array {
            $index = Validator::object($entry, $at);

            return [
                'name' => Validator::required($index, 'name', $at, 'string', $string),
                'keyPath' => Validator::optional($index, 'keyPath', $at, $string),
                'keyPathArray' => Validator::optional($index, 'keyPathArray', $at, $strings),
                'multiEntry' => Validator::required($index, 'multiEntry', $at, 'boolean', $boolean),
                'unique' => Validator::required($index, 'unique', $at, 'boolean', $boolean),
            ];
        };
        $store = static function (mixed $entry, string $at) use ($string, $strings, $boolean, $record, $index): array {
            $store = Validator::object($entry, $at);

            return [
                'name' => Validator::required($store, 'name', $at, 'string', $string),
                'autoIncrement' => Validator::required($store, 'autoIncrement', $at, 'boolean', $boolean),
                'keyPath' => Validator::optional($store, 'keyPath', $at, $string),
                'keyPathArray' => Validator::optional($store, 'keyPathArray', $at, $strings),
                'records' => Validator::required($store, 'records', $at, 'array', static fn (mixed $records, string $in): array => Validator::array($records, $in, $record)),
                'indexes' => Validator::required($store, 'indexes', $at, 'array', static fn (mixed $indexes, string $in): array => Validator::array($indexes, $in, $index)),
            ];
        };

        return [
            'name' => Validator::required($database, 'name', $path, 'string', $string),
            'version' => Validator::required($database, 'version', $path, 'integer', Validator::integer(...)),
            'stores' => Validator::required($database, 'stores', $path, 'array', static fn (mixed $stores, string $at): array => Validator::array($stores, $at, $store)),
        ];
    }

    /** @return array{path: string, type: string, base64: ?string} */
    private static function opfsEntry(mixed $value, string $path): array
    {
        $entry = Validator::object($value, $path);

        return [
            'path' => Validator::required($entry, 'path', $path, 'string', Validator::string(...)),
            // An enum fails with the same message without its key.
            'type' => Validator::enum($entry['type'] ?? null, $path.'.type', ['file', 'directory']),
            'base64' => Validator::optional($entry, 'base64', $path, Validator::string(...)),
        ];
    }

    /**
     * As `SetVirtualCredential`: a credential of WebAuthn, its keys in base64url.
     *
     * @return array{id: string, rpId: string, userHandle: string, privateKey: string, publicKey: string, signCount: ?int}
     */
    private static function virtualCredential(mixed $value, string $path): array
    {
        $credential = Validator::object($value, $path);
        $string = Validator::string(...);

        return [
            'id' => Validator::required($credential, 'id', $path, 'string', $string),
            'rpId' => Validator::required($credential, 'rpId', $path, 'string', $string),
            'userHandle' => Validator::required($credential, 'userHandle', $path, 'string', $string),
            'privateKey' => Validator::required($credential, 'privateKey', $path, 'string', $string),
            'publicKey' => Validator::required($credential, 'publicKey', $path, 'string', $string),
            'signCount' => Validator::optional($credential, 'signCount', $path, Validator::integer(...)),
        ];
    }
}
