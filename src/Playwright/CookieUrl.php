<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * A URL that takes cookies, as `cookieMatchesURL()` of Playwright.
 *
 * @internal
 */
final readonly class CookieUrl
{
    private string $scheme;

    private string $host;

    private string $path;

    public function __construct(string $url)
    {
        $parts = parse_url($url);

        // As `new URL()`: a URL such as `about:blank` has no host, and takes no cookie.
        if (! is_array($parts) || ! isset($parts['scheme'])) {
            throw new BrowserException('Invalid URL');
        }

        $this->scheme = strtolower($parts['scheme']);
        $this->host = strtolower($parts['host'] ?? '');
        $this->path = $parts['path'] ?? '/';
    }

    /**
     * Whether the browser sends the cookie with a request to the URL.
     *
     * @param  array{domain: string, path: string, secure: bool, ...<string, mixed>}  $cookie
     */
    public function takes(array $cookie): bool
    {
        return $this->isInDomain($cookie['domain'])
            && $this->isInPath($cookie['path'])
            && (! $cookie['secure'] || $this->scheme === 'https' || $this->isLocal());
    }

    /** A domain without a leading dot is a host alone. */
    private function isInDomain(string $domain): bool
    {
        return $this->host === $domain || (str_starts_with($domain, '.') && str_ends_with('.'.$this->host, $domain));
    }

    private function isInPath(string $path): bool
    {
        return $this->path === $path || str_starts_with($this->path, str_ends_with($path, '/') ? $path : $path.'/');
    }

    /** Chrome sends a secure cookie to these hosts also without TLS. */
    private function isLocal(): bool
    {
        return $this->host === 'localhost' || str_ends_with($this->host, '.localhost') || $this->host === '[::1]' || preg_match('/^127\.\d+\.\d+\.\d+$/D', $this->host) === 1;
    }
}
