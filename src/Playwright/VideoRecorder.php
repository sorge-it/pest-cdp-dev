<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Support\Files;

/**
 * A video of a page, as `VideoRecorder` of Playwright 1.65.1, but without ffmpeg: a hidden tab
 * encodes the pictures of the screencast.
 *
 * @internal
 */
final class VideoRecorder
{
    private const int FRAMES_PER_SECOND = 25;

    /** The milliseconds that the browser has to encode the last pictures and to write the file. */
    private const int END = 60_000;

    /** The function of `videoRecorder.js`, read once for the process. */
    private static ?string $source = null;

    private readonly HelperTab $tab;

    /** The time of the start in milliseconds, then that of the last picture. */
    private float $time;

    /** The time of the end in milliseconds; null while the video runs. */
    private ?float $end = null;

    /**
     * @param  string  $file  the path of the video
     * @param  array{width: int, height: int}|null  $size  null for that of the screencast
     */
    public function __construct(private readonly Chrome $chrome, private readonly Screencast $screencast, private readonly string $file, ?array $size, ?int $framesPerSecond)
    {
        Files::directoryOf($file);
        $size = Screencast::even($size ?? $screencast->size());
        self::$source ??= rtrim((string) file_get_contents(__DIR__.'/videoRecorder.js'));
        $options = json_encode([...$size, 'framesPerSecond' => $framesPerSecond ?? self::FRAMES_PER_SECOND], JSON_THROW_ON_ERROR);
        // The encoder needs a secure context, which `about:blank` is not.
        $this->tab = new HelperTab($chrome, sprintf('%s(%s)', self::$source, $options), url: 'file:///');
        $this->time = microtime(true) * 1_000;

        try {
            $screencast->add($file, $this->draw(...), $size, framesPerSecond: $framesPerSecond);
        } catch (RuntimeException $runtimeException) {
            $this->tab->close();

            throw $runtimeException;
        }
    }

    /** The page has no more pictures. The file comes with `finish()`, as a listener cannot wait for it. */
    public function end(): void
    {
        $this->end ??= microtime(true) * 1_000;
    }

    public function hasEnded(): bool
    {
        return $this->end !== null;
    }

    /** Waits for the last picture of the page while it is open. */
    public function settle(): void
    {
        if ($this->end === null) {
            $this->screencast->settle($this->chrome->connection());
        }
    }

    /** Ends the video and writes its file. */
    public function finish(): void
    {
        try {
            $this->settle();
            $this->end();
            $this->screencast->remove($this->file);
            $this->write();
        } catch (GoneException $goneException) {
            throw $this->unwritten($goneException);
        } finally {
            // Also when the test leaves the call.
            $this->screencast->remove($this->file);
            $this->tab->close();
        }
    }

    private function write(): void
    {
        // As Playwright: the last picture stays for a second at least.
        $time = max($this->time + 1_000, $this->end);

        $size = $this->tab->ask('finish', ['time' => $time], self::END);

        // A tab that has gone gives null.
        for ($offset = 0; $offset === 0 || $offset < $size; $offset += strlen($part)) {
            $answer = $this->tab->ask('read', ['offset' => $offset], self::END);
            $part = is_string($answer) ? (string) base64_decode($answer, true) : '';

            if ($part === '' || Quietly::run(fn (): int|false => file_put_contents($this->file, $part, $offset === 0 ? 0 : FILE_APPEND)) !== strlen($part)) {
                throw $this->unwritten();
            }
        }
    }

    private function unwritten(?GoneException $previous = null): BrowserException
    {
        return new BrowserException(sprintf('The video %s could not be written.', $this->file), previous: $previous);
    }

    /** @param  array<array-key, mixed>  $params  of `Page.screencastFrame` */
    private function draw(array $params): bool
    {
        if ($this->end === null) {
            // The first picture can be one from before the video, of a page that has not changed since.
            $this->time = max($this->time, Screencast::time($params));
            $this->tab->tell('write', ['data' => $params['data'] ?? '', 'time' => $this->time]);
        }

        return true;
    }
}
