<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported from TypeScript to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The URL that a wait of Playwright takes, as `urlMatches()` reads a string: a glob for the whole
 * URL, where `*` stays between two slashes, `**` crosses them, and `{a,b}` is one of its parts.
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

    public function matches(string $url): bool
    {
        return preg_match($this->regex, $url) === 1;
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

        $glob = (string) preg_replace_callback('/[^\x21-\x7E]+/', static fn (array $match): string => rawurlencode($match[0]), $glob);

        if (preg_match('~^[^/?#]+://~', $glob) !== 1 && preg_match('~^([^/?#]+://[^/?#]*)([^?#]*)([^#]*)~', $base, $parts) === 1) {
            [, $origin, $path, $query] = $parts;
            $glob = $origin.match ($glob[0]) {
                '/' => $glob,
                '?' => $path.$glob,
                '#' => $path.$query.$glob,
                default => substr($path, 0, (int) strrpos($path, '/')).'/'.$glob,
            };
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
