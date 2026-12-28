<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Support\MimeType;

/**
 * The files of `Frame.setInputFiles` and `Frame.drop`, as `prepareFilesForUpload()` of Playwright on
 * the machine of the browser: their bytes, or paths that the browser reads, such as those of streams.
 *
 * @internal
 *
 * @phpstan-type Payload array{name: string, mimeType: string, buffer: string, lastModifiedMs?: float}
 */
final readonly class FileUpload
{
    /**
     * @param  list<Payload>|null  $payloads  with the bytes in base64
     * @param  list<string>|null  $paths
     * @param  int  $sources  how many parameters give files
     */
    private function __construct(public ?array $payloads, public ?array $paths, public ?string $directory, private int $sources) {}

    /**
     * The files of the parameters, checked in the order of the scheme.
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference  finds the object that a value names
     */
    public static function from(array $params, Closure $reference): self
    {
        $stream = static function (mixed $value, string $path) use ($reference): string {
            $stream = $reference($value, $path, 'WritableStream');
            assert($stream instanceof WritableStream);

            return $stream->path();
        };
        $payloads = Validator::optional($params, 'payloads', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, self::payload(...)));
        $directory = Validator::optional($params, 'localDirectory', '', Validator::string(...));
        $directoryStream = Validator::optional($params, 'directoryStream', '', $stream);
        $paths = Validator::optional($params, 'localPaths', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, Validator::string(...)));
        $streams = Validator::optional($params, 'streams', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, $stream));

        $directory = $directory === '' ? null : $directory;
        $sources = count(array_filter([$payloads, $paths, $directory, $streams, $directoryStream], static fn (mixed $source): bool => $source !== null));

        return new self($payloads, $streams === null ? $paths : [...$streams, ...$paths ?? []], $directoryStream ?? $directory, $sources);
    }

    public function isEmpty(): bool
    {
        return ($this->payloads ?? []) === [] && ($this->paths ?? []) === [];
    }

    /** Fails unless the files come from one source, with whole paths. */
    public function assertOneSource(): void
    {
        if ($this->sources !== 1) {
            throw new BrowserException('Exactly one of payloads, localPaths and streams must be provided');
        }

        foreach ($this->paths ?? [] as $path) {
            // As `path.resolve()`: a whole path starts at the root and has no empty part and no dots.
            if ($path !== '/' && (! str_starts_with($path, '/') || array_intersect(explode('/', substr($path, 1)), ['', '.', '..']) !== [])) {
                throw new BrowserException('Paths provided to localPaths must be absolute and fully resolved.');
            }
        }
    }

    /**
     * The bytes of each file, also of a path.
     *
     * @return list<Payload>
     */
    public function contents(): array
    {
        $this->assertOneSource();

        return $this->payloads ?? array_map($this->read(...), $this->paths ?? []);
    }

    /** @return Payload */
    private static function payload(mixed $value, string $path): array
    {
        $payload = Validator::object($value, $path);
        $name = Validator::required($payload, 'name', $path, 'string', Validator::string(...));
        $mimeType = Validator::optional($payload, 'mimeType', $path, Validator::string(...)) ?? '';
        $buffer = Validator::required($payload, 'buffer', $path, 'base64-encoded buffer', Validator::binary(...));

        return ['name' => $name, 'mimeType' => $mimeType === '' ? MimeType::getType($name) : $mimeType, 'buffer' => $buffer];
    }

    /** @return Payload */
    private function read(string $path): array
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new BrowserException(sprintf("ENOENT: no such file or directory, open '%s'", $path));
        }

        return ['name' => basename($path), 'mimeType' => MimeType::getType(basename($path)), 'buffer' => base64_encode($contents), 'lastModifiedMs' => (float) filemtime($path) * 1_000];
    }
}
