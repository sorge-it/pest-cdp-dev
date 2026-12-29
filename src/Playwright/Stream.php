<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The bytes of an `Artifact`, as `StreamDispatcher` of Playwright 1.65.1.
 *
 * @internal
 */
final class Stream implements ProtocolObject
{
    /** The most bytes of an answer, as `highWaterMark` of the stream there. */
    private const int MOST = 1_024 * 1_024;

    private readonly string $guid;

    /** @var resource|null null once it has closed */
    private mixed $file;

    public function __construct(string $path)
    {
        $this->guid = 'stream@'.bin2hex(random_bytes(16));
        $file = Quietly::run(static fn (): mixed => fopen($path, 'r'));
        $this->file = is_resource($file) ? $file : throw new BrowserException(sprintf('The file %s could not be read.', $path));
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'Stream';
    }

    /** As Playwright, neither is an action of the trace. */
    public function call(string $method, array $params, Closure $reference): ?array
    {
        return match ($method) {
            'read' => $this->read(Validator::optional($params, 'size', '', Validator::integer(...)) ?? 0),
            'close' => $this->close(),
            default => null,
        };
    }

    /**
     * @param  int  $size  0 for as many as there are
     * @return array<string, mixed> without bytes at the end
     */
    private function read(int $size): array
    {
        $length = $size > 0 ? min($size, self::MOST) : self::MOST;

        return ['binary' => $this->file === null ? '' : base64_encode((string) fread($this->file, $length))];
    }

    /** @return array<string, mixed> */
    private function close(): array
    {
        if ($this->file !== null) {
            fclose($this->file);
            $this->file = null;
        }

        return [];
    }
}
