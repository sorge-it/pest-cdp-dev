<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Files;

/**
 * A file that the browser writes, a download or a video, as `Artifact` and `ArtifactDispatcher` of
 * Playwright 1.65.1.
 *
 * @internal
 */
final class FileArtifact implements ProtocolObject
{
    private readonly string $guid;

    private bool $isFinished = false;

    /** Why there is no file. */
    private ?string $failure = null;

    /**
     * @param  string|null  $inaccessible  why the test cannot have the file; null if it can
     * @param  (Closure(): mixed)|null  $cancel  null for a file that cannot be canceled
     * @param  (Closure(): mixed)|null  $progress  runs before each look at the state
     * @param  bool  $isOfBrowser  whether it stays after the end of its context
     */
    public function __construct(
        private readonly ContextEvents $events,
        private readonly Connection $connection,
        private readonly string $path,
        private readonly ?string $inaccessible = null,
        private readonly ?Closure $cancel = null,
        private readonly ?Closure $progress = null,
        public readonly bool $isOfBrowser = false,
    ) {
        $this->guid = 'artifact@'.bin2hex(random_bytes(16));
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'Artifact';
    }

    /** @return array<string, mixed> */
    public function initializer(): array
    {
        return ['absolutePath' => $this->path];
    }

    /** The file is complete, or does not come. */
    public function finish(?string $failure = null): void
    {
        if (! $this->isFinished) {
            $this->isFinished = true;
            $this->failure = $failure;
        }
    }

    /** As Playwright, none is an action of the trace. */
    public function call(string $method, array $params, Closure $reference): ?array
    {
        return match ($method) {
            'pathAfterFinished' => ['value' => $this->file()],
            'saveAs' => $this->saveAs(Validator::required($params, 'path', '', 'string', Validator::string(...))),
            'saveAsStream' => $this->stream($this->file()),
            'stream' => $this->stream($this->file()),
            'failure' => $this->failure(),
            'cancel' => $this->cancel(),
            'delete' => $this->delete(),
            default => null,
        };
    }

    /** The path of the complete file. */
    private function file(): string
    {
        if ($this->inaccessible !== null) {
            throw new BrowserException($this->inaccessible);
        }

        $this->wait();

        return $this->failure === null ? $this->path : throw new BrowserException($this->failure);
    }

    /** @return array<string, mixed> */
    private function saveAs(string $path): array
    {
        $file = $this->file();
        Files::directoryOf($path);

        if (! Quietly::run(static fn (): bool => copy($file, $path))) {
            throw new BrowserException(sprintf('The file %s could not be saved as %s.', $file, $path));
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function stream(string $file): array
    {
        $stream = new Stream($file);
        $this->events->add($stream, $this->guid, []);

        return ['stream' => ['guid' => $stream->guid()]];
    }

    /** @return array<string, mixed> */
    private function failure(): array
    {
        if ($this->inaccessible === null) {
            $this->wait();
        }

        $failure = $this->inaccessible ?? $this->failure;

        return $failure === null ? [] : ['error' => $failure];
    }

    /** @return array<string, mixed> */
    private function cancel(): array
    {
        $this->cancel instanceof Closure ? ($this->cancel)() : throw new BrowserException('Assertion error');

        return [];
    }

    /** @return array<string, mixed> */
    private function delete(): array
    {
        if ($this->inaccessible === null) {
            $file = $this->file();
            Quietly::run(static fn (): bool => unlink($file));
        }

        $this->events->drop($this);

        return [];
    }

    private function wait(): void
    {
        $timeout = Defaults::callTimeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;

        while (true) {
            $this->connection->readData();
            $this->progress?->__invoke();

            if ($this->isFinished) {
                return;
            }

            $left = $deadline - hrtime(true);

            if ($left <= 0) {
                throw TimeoutException::waiting('The end of the file', $this->path, $timeout);
            }

            $this->connection->waitForData(min($left / 1e9, 0.05));
        }
    }
}
