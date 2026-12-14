<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use LogicException;
use Pest\TestSuite;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SplFileInfo;
use SplFileObject;
use SplTempFileObject;

/**
 * Where the traces of failed tests go, as in pest-plugin-browser: `tests/Browser/Traces` of the
 * suite, one ZIP for each trace.
 *
 * @internal
 */
final class Trace
{
    public static function dir(): string
    {
        return TestSuite::getInstance()->rootPath.'/tests/Browser/Traces';
    }

    /**
     * The path of the trace of the test: its title with each run of other characters than letters,
     * digits, `_`, `-` and `.` as one `_`, and `-2`, `-3` for its second and third context. Each
     * URL of `visit()` opens a context of its own.
     */
    public static function path(string $title, int $index = 0): string
    {
        $filename = (string) preg_replace('/[^A-Za-z0-9_\-.]+/', '_', $title);

        return self::dir().'/'.$filename.($index > 0 ? '-'.($index + 1) : '').'.zip';
    }

    /**
     * The path below the root of the suite.
     */
    public static function relative(string $path): string
    {
        return mb_ltrim(str_replace(TestSuite::getInstance()->rootPath, '', $path), '/');
    }

    /**
     * The traces of the run, in the order the tests failed, so the first failure comes first.
     *
     * @return list<string>
     */
    public static function saved(): array
    {
        $files = glob(self::dir().'/*.zip') ?: [];
        usort($files, static fn (string $a, string $b): int => filemtime($a) <=> filemtime($b));

        return $files;
    }

    /**
     * Writes the ZIP of the trace with the call stacks of PHP and their sources: the trace viewer
     * pairs each `<name>.trace` entry with `<name>.stacks`, and shows a source stored as
     * `resources/src@<sha1 of its path>.txt`.
     *
     * @param  array<string, SplFileInfo>  $entries  the file of each entry of the trace by its name
     * @param  array<string, list<array{file: string, line: int, function: string}>>  $stacks  the frames of each call by its id
     */
    public static function save(string $path, array $entries, array $stacks): void
    {
        $files = [];
        $serialized = [];

        foreach ($stacks as $id => $frames) {
            $serialized[] = [$id, array_map(static function (array $frame) use (&$files): array {
                $files[$frame['file']] ??= count($files);

                return [$files[$frame['file']], $frame['line'], 0, $frame['function']];
            }, $frames)];
        }

        $contents = new SplTempFileObject;
        $contents->fwrite(json_encode(['files' => array_keys($files), 'stacks' => $serialized], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        foreach (array_keys($entries) as $name) {
            if (preg_match('/^(.+)\.trace$/', $name, $matches) === 1) {
                $entries[$matches[1].'.stacks'] = $contents;
            }
        }

        foreach (array_keys($files) as $file) {
            if (is_file($file) && is_readable($file)) {
                $entries['resources/src@'.sha1($file).'.txt'] = new SplFileInfo($file);
            }
        }

        Files::directoryOf($path);
        // The archive takes its name once it is whole, so a write that stops leaves no trace behind.
        // A short name of its own fits next to a trace whose name is as long as a name can be.
        $partial = dirname($path).'/.trace-'.bin2hex(random_bytes(6)).'.part';

        try {
            Zip::write(new SplFileObject($partial, 'wb'), $entries);
        } catch (LogicException|RuntimeException $exception) {
            Quietly::run(static fn (): bool => unlink($partial));

            throw new BrowserException(sprintf('The trace %s could not be written: %s', $path, $exception->getMessage()), previous: $exception);
        }

        $reason = '';
        set_error_handler(static function (int $level, string $warning) use (&$reason): bool {
            $reason = (string) preg_replace('/^\w+\(.*?\): /', '', $warning);

            return true;
        });

        try {
            $renamed = rename($partial, $path);
        } finally {
            restore_error_handler();
        }

        if (! $renamed) {
            Quietly::run(static fn (): bool => unlink($partial));

            throw new BrowserException(sprintf('The trace %s could not be written: %s.', $path, $reason));
        }
    }

    /**
     * Removes the traces of an earlier run, and their directory once it is empty, as
     * pest-plugin-browser does at the start. A part that a stopped run left goes too.
     */
    public static function cleanup(): void
    {
        foreach ([...(glob(self::dir().'/*.zip') ?: []), ...(glob(self::dir().'/*.part') ?: []), ...(glob(self::dir().'/.trace-*.part') ?: [])] as $file) {
            Quietly::run(static fn (): bool => unlink($file));
        }

        // A file the user put there stays, and so does the directory.
        Quietly::run(static fn (): bool => is_dir(self::dir()) && rmdir(self::dir()));
    }
}
