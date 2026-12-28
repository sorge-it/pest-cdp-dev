<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Each;

/**
 * The videos of the pages of a context: those of the option `recordVideo`, and those that a test
 * starts itself.
 *
 * @internal
 *
 * @phpstan-import-type Actions from Overlay
 */
final class Videos
{
    /**
     * Those that have no file yet, by the guid of their artifact, with their page.
     *
     * @var array<string, array{VideoRecorder, FileArtifact, string}>
     */
    private array $running = [];

    /** @var array<string, FileArtifact> those of the option, by the guid of their page */
    private array $automatic = [];

    public function __construct(private readonly Context $context, private readonly Chrome $chrome) {}

    /** Records the new page if the option `recordVideo` asks for it, as `startAutomaticVideoRecording()`. */
    public function open(Page $page): void
    {
        /** @var array{dir: ?string, size: ?array{width: int, height: int}, fps: ?int, showActions: Actions|null}|null $options */
        $options = $this->context->options()['recordVideo'] ?? null;

        if ($options === null) {
            return;
        }

        if ($options['showActions'] !== null) {
            $this->context->events()->overlay($page)?->showActions($options['showActions']);
        }

        $this->automatic[$page->guid()] = $this->start($page, $options['size'], $options['fps'], ($options['dir'] ?? $this->directory()).'/'.$page->guid().'.webm');
    }

    /** The video of the option `recordVideo`. */
    public function of(Page $page): ?FileArtifact
    {
        return $this->automatic[$page->guid()] ?? null;
    }

    /**
     * @param  array{width: int, height: int}|null  $size  null for that of the screencast
     * @param  string|null  $file  null for a file that goes with the browser
     */
    public function start(Page $page, ?array $size, ?int $framesPerSecond, ?string $file = null): FileArtifact
    {
        $screencast = $this->context->events()->screencast($page);
        assert($screencast instanceof Screencast);
        $file ??= sprintf('%s/%s.webm', $this->directory(), bin2hex(random_bytes(16)));
        $recorder = new VideoRecorder($this->chrome, $screencast, $file, $size, $framesPerSecond);
        $artifact = new FileArtifact($this->context->events(), $this->chrome->connection(), $file, progress: $this->finishEnded(...), isOfBrowser: true);
        $this->running[$artifact->guid()] = [$recorder, $artifact, $page->guid()];
        // As Playwright, it belongs to the browser: a test can save it after the end of the context.
        $this->context->events()->add($artifact, 'browser', $artifact->initializer());

        return $artifact;
    }

    /** Writes the file of the video. */
    public function finish(FileArtifact $artifact): void
    {
        [$recorder] = $this->running[$artifact->guid()] ?? [null];

        if ($recorder instanceof VideoRecorder) {
            unset($this->running[$artifact->guid()]);

            try {
                $recorder->finish();
                $artifact->finish();
            } catch (RuntimeException $runtimeException) {
                $artifact->finish($runtimeException->getMessage());

                throw $runtimeException;
            }
        }
    }

    /** The page has closed. */
    public function end(Page $page): void
    {
        foreach ($this->running as [$recorder, , $guid]) {
            if ($guid === $page->guid()) {
                $recorder->end();
            }
        }
    }

    /** Writes the file of each video whose page has closed. */
    public function finishEnded(): void
    {
        foreach ($this->running as [$recorder, $artifact]) {
            if ($recorder->hasEnded()) {
                $this->finish($artifact);
            }
        }
    }

    /** The context closes. One that fails does not keep the others. */
    public function close(): void
    {
        Each::run($this->running, fn (array $video) => $this->finish($video[1]));
    }

    private function directory(): string
    {
        return $this->chrome->profile().'/artifacts';
    }
}
