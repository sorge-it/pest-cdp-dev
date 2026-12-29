<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported from TypeScript to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The URL that a call of Playwright takes, with `absolute()` for a navigation. For a wait, as
 * `urlMatches()` reads a string: a glob for the whole URL, where `*` stays between two slashes, `**`
 * crosses them, and `{a,b}` is one of its parts.
 *
 * @internal
 */
final readonly class UrlGlob
{
    private string $regex;

    /** @param  string  $base  the absolute URL that a relative one starts from, such as `/login` */
    public function __construct(string $glob, string $base)
    {
        $this->regex = $glob === '' ? '~~' : '~^'.$this->pattern($this->resolve($glob, $base)).'$~Ds';
    }

    /**
     * As `constructURLBasedOnBaseURL()`, then `completeUserURL()`: a relative URL on the base, and a
     * local host without a scheme with `http://`.
     */
    public static function absolute(string $url, string $base): string
    {
        $url = preg_match('~^[a-z][a-z0-9+.-]*:~i', $url) === 1 ? $url : self::join($url, $base);

        return str_starts_with($url, 'localhost') || str_starts_with($url, '127.0.0.1') ? 'http://'.$url : $url;
    }

    /** As `new URL()`, each character outside of ASCII and each space by its code. */
    public static function encode(string $text): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7E]+/', static fn (array $match): string => rawurlencode($match[0]), $text);
    }

    public function matches(string $url): bool
    {
        return preg_match($this->regex, $url) === 1;
    }

    /** The relative URL on the base, or as it is if the base has no origin, such as `about:blank`. */
    private static function join(string $url, string $base): string
    {
        if (preg_match('~^(([^/?#]+:)//[^/?#]*)([^?#]*)([^#]*)~', $base, $parts) !== 1) {
            return $url;
        }

        [, $origin, $scheme, $path, $query] = $parts;

        return match (true) {
            str_starts_with($url, '//') => $scheme.$url,
            str_starts_with($url, '/') => $origin.$url,
            str_starts_with($url, '?') => $origin.$path.$url,
            $url === '', str_starts_with($url, '#') => $origin.$path.$query.$url,
            default => $origin.substr($path, 0, (int) strrpos($path, '/')).'/'.$url,
        };
    }

    private static function invalid(string $glob, string $why): BrowserException
    {
        return new BrowserException(sprintf('Invalid glob pattern "%s": %s', $glob, $why));
    }

    /**
     * As `resolveGlobBase()`: the glob as an absolute URL in the form that `new URL()` gives it,
     * unless it starts with `*` or with a scheme such as `about:`. An international host needs its
     * ASCII form, such as `xn--mnchen-3ya.de`.
     */
    private function resolve(string $glob, string $base): string
    {
        if (str_starts_with($glob, '*')) {
            return $glob;
        }

        // `\\?` is `?`, as there.
        $glob = str_replace('\\\\?', '?', $glob);

        if (preg_match('~^(?:about|data|chrome|edge|file):~', $glob) === 1) {
            return $glob;
        }

        $glob = self::encode($glob);

        if (preg_match('~^[^/?#]+://~', $glob) !== 1) {
            $glob = self::join($glob, $base);
        }

        // Only a web scheme, or a glob in its place, gives the URL an origin and a path.
        return (string) preg_replace_callback('~^((?:https?|wss?|ftp|[^/?#]*[*{][^/?#]*)://[^/?#]*)([^?#]*)~i', function (array $match): string {
            $origin = strtolower($match[1]);

            // The default port goes.
            return preg_replace('~^(http://[^*{]*):80$|^(https://[^*{]*):443$~', '$1$2', $origin).$this->path($match[2]);
        }, $glob);
    }

    /** The path from its first slash on, without the segments `.` and `..`. */
    private function path(string $path): string
    {
        $segments = explode('/', substr($path, 1));
        $kept = [];

        if (in_array(end($segments), ['.', '..'], true)) {
            $segments[] = '';
        }

        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '.') {
                $kept[] = $segment;
            }
        }

        return '/'.implode('/', $kept);
    }

    /** As `globToRegexPattern()`, without the anchors. */
    private function pattern(string $glob): string
    {
        $inGroup = false;

        $pattern = preg_replace_callback('~(?<=/)(\*{2,}/)|\*{2,}/?|\\\\.|.~s', static function (array $match) use (&$inGroup, $glob): string {
            $token = $match[0];

            if (($token === '{' && $inGroup) || ($token === '}' && ! $inGroup)) {
                throw self::invalid($glob, $token === '{' ? "nested '{' is not supported" : "unmatched '}'");
            }

            $inGroup = $token === '{' || ($inGroup && $token !== '}');

            return match (true) {
                isset($match[1]) => '((.+/)|)',
                $token === '*' => '([^/]*)',
                $token === '{' => '(',
                $token === '}' => ')',
                $token === ',' && $inGroup => '|',
                str_starts_with($token, '**') => str_ends_with($token, '/') ? '(.*/)' : '(.*)',
                default => preg_quote(strlen($token) === 2 ? $token[1] : $token, '~'),
            };
        }, $glob);

        return $inGroup ? throw self::invalid($glob, "unmatched '{'") : (string) $pattern;
    }
}
