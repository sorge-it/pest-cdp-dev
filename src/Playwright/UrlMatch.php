<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * A pattern of `setNetworkInterceptionPatterns` or `setWebSocketInterceptionPatterns`, as
 * `deserializeURLMatch()` and `urlMatches()` of Playwright 1.65.1.
 *
 * @internal
 */
final readonly class UrlMatch
{
    private function __construct(private string|UrlGlob|UrlPattern|null $pattern) {}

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
        $urlPattern = Validator::optional($match, 'urlPattern', $path, self::urlPattern(...));

        return match (true) {
            $source !== '' => new self(JavaScriptRegex::from($source, $flags)),
            $urlPattern instanceof UrlPattern => new self($urlPattern),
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

    private static function urlPattern(mixed $value, string $path): UrlPattern
    {
        $components = Validator::object($value, $path);
        $checked = [];

        foreach (UrlPattern::COMPONENTS as $name) {
            $checked[$name] = Validator::required($components, $name, $path, 'string', Validator::string(...));
        }

        return new UrlPattern($checked);
    }
}
