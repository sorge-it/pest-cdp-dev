<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;

/**
 * A pattern of `setNetworkInterceptionPatterns` or `setWebSocketInterceptionPatterns`, as
 * `deserializeURLMatch()` and `urlMatches()` of Playwright 1.65.1.
 *
 * @internal
 */
final readonly class UrlMatch
{
    private function __construct(private string|UrlGlob|null $pattern) {}

    /**
     * @param  string  $base  the option `baseURL` of the context, or empty
     * @param  bool  $ofWebSocket  whether a `baseURL` of HTTP stands for its URL of a WebSocket
     */
    public static function from(mixed $value, string $path, string $base, bool $ofWebSocket): self
    {
        $match = Validator::object($value, $path);
        $glob = Validator::optional($match, 'glob', $path, Validator::string(...)) ?? '';
        $source = Validator::optional($match, 'regexSource', $path, Validator::string(...)) ?? '';
        $flags = Validator::optional($match, 'regexFlags', $path, Validator::string(...)) ?? '';

        return match (true) {
            $source !== '' => new self(self::regex($source, $flags)),
            isset($match['urlPattern']) => throw NotImplementedException::outOfScope(sprintf('`%s.urlPattern` of `Playwright\Client::execute()`', $path)),
            $glob === '' => new self(null),
            default => new self(new UrlGlob($glob, $ofWebSocket ? (string) preg_replace_callback('~^http(s?)(?=://)~i', static fn (array $scheme): string => 'ws'.strtolower($scheme[1]), $base) : $base)),
        };
    }

    public function matches(string $url): bool
    {
        return match (true) {
            $this->pattern === null => true,
            is_string($this->pattern) => preg_match($this->pattern, $url) === 1,
            default => $this->pattern->matches($url),
        };
    }

    /** The regular expression of JavaScript for PCRE. The flags `g` and `d` do not change a test. */
    private static function regex(string $source, string $flags): string
    {
        $pattern = (string) preg_replace_callback('~\\\\u\{([0-9a-f]+)\}|\\\\u([0-9a-f]{4})|\\\\.|\[\^\]|\~~is', static fn (array $match): string => match (true) {
            ($match[2] ?? '') !== '' => '\x{'.$match[2].'}',
            ($match[1] ?? '') !== '' => '\x{'.$match[1].'}',
            $match[0] === '[^]' => '[\s\S]',
            $match[0] === '~' => '\~',
            default => $match[0],
        }, $source);
        $regex = '~'.$pattern.'~Du'.implode('', array_intersect(['i', 'm', 's'], str_split($flags))).(str_contains($flags, 'y') ? 'A' : '');

        return Quietly::run(static fn (): int|false => preg_match($regex, '')) === false ? throw new BrowserException(sprintf('Invalid regular expression: /%s/%s', $source, $flags)) : $regex;
    }
}
