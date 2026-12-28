<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Support\Files;

/**
 * A file that the test writes for an upload, or the directory of such files, as
 * `WritableStreamDispatcher` of Playwright 1.65.1.
 *
 * @internal
 */
final class WritableStream implements ProtocolObject
{
    private static int $last = 0;

    private readonly string $guid;

    private bool $isClosed = false;

    /**
     * @param  string  $path  whole, without dots
     * @param  float|null  $lastModified  the milliseconds from the epoch that `close()` sets
     */
    private function __construct(private readonly string $path, private readonly bool $isDirectory, private readonly ?float $lastModified = null)
    {
        $this->guid = 'stream@'.++self::$last;
    }

    public static function directory(string $path): self
    {
        Files::directoryOf($path.'/.');

        return new self($path, true);
    }

    /** The new file of the name in the directory, as `throwingResolveWithinRoot()` finds it. */
    public static function file(string $root, string $name, ?float $lastModified): self
    {
        $root = self::resolve($root, '');
        $path = self::resolve($root, $name);

        if (str_starts_with($name, '/') || ! str_starts_with($path.'/', $root.'/')) {
            throw new BrowserException(sprintf("Path '%s' escapes root directory", $name));
        }

        if ($path === $root) {
            throw new BrowserException(sprintf("EISDIR: illegal operation on a directory, open '%s'", $path));
        }

        Files::directoryOf($path);
        $stream = new self($path, false, $lastModified);
        $stream->append('');

        return $stream;
    }

    /** The path in the directory without empty parts and dots, as `path.resolve()`. */
    public static function resolve(string $root, string $name): string
    {
        $parts = [];

        foreach (explode('/', $root.'/'.$name) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return '/'.implode('/', $parts);
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'WritableStream';
    }

    public function path(): string
    {
        return $this->path;
    }

    /** As Playwright, neither is an action of the trace. */
    public function call(string $method, array $params, Closure $reference): ?array
    {
        if ($method === 'write') {
            $this->write((string) base64_decode(Validator::required($params, 'binary', '', 'base64-encoded buffer', Validator::binary(...)), true));
        } elseif ($method === 'close') {
            $this->close();
        } else {
            return null;
        }

        return [];
    }

    private function write(string $bytes): void
    {
        if ($this->isDirectory) {
            throw new BrowserException('Cannot write to a directory');
        }

        if ($this->isClosed) {
            throw new BrowserException('write after end');
        }

        $this->append($bytes);
    }

    private function append(string $bytes): void
    {
        if (Quietly::run(fn (): int|false => file_put_contents($this->path, $bytes, FILE_APPEND)) !== strlen($bytes)) {
            throw new BrowserException(sprintf('The file %s could not be written.', $this->path));
        }
    }

    private function close(): void
    {
        if ($this->isDirectory) {
            throw new BrowserException('Cannot close a directory');
        }

        $this->isClosed = true;
        $time = $this->lastModified ?? 0.0;

        if ($time !== 0.0 && ! Quietly::run(fn (): bool => touch($this->path, (int) floor($time / 1_000)))) {
            throw new BrowserException(sprintf('The time of the file %s could not be set.', $this->path));
        }
    }
}
