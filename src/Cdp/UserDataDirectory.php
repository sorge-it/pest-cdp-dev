<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * The user data directories of the browsers: their names, their lock, and their removal.
 * `watchdog.php` loads this file and `Quietly.php` without the autoloader, so this class uses no
 * other class of the package.
 *
 * @internal
 */
final class UserDataDirectory
{
    public const string PREFIX = 'cdp-browser-';

    /**
     * The file in each user data directory that its PHP process holds locked while it runs.
     */
    public const string LOCK = 'cdp-lock';

    /**
     * Removes each user data directory whose lock is free: PHP, its watchdog and the browser all died
     * (Playwright #43618, #36682). In a shared `/tmp`, only a real directory and file of this user:
     * a link would point the removal elsewhere, a FIFO would block the open.
     */
    public static function removeLeft(string $directory): void
    {
        foreach (glob($directory.'/'.self::PREFIX.'*/'.self::LOCK) ?: [] as $file) {
            $profile = dirname($file);

            if (is_link($profile) || ! is_dir($profile) || fileowner($profile) !== posix_geteuid() || is_link($file) || ! is_file($file)) {
                continue;
            }

            $lock = self::open($file, 'r');

            if (is_resource($lock)) {
                if (flock($lock, LOCK_EX | LOCK_NB)) {
                    self::remove($profile);
                }

                fclose($lock);
            }
        }
    }

    /**
     * Opens a lock file past a stream wrapper on `file`, so that flock() locks as asked. The wrapper
     * of Pest Mutate makes each flock() a blocking LOCK_SH: a mutant waited for the lock of a running
     * browser, or took it as free.
     *
     * @return resource|false
     */
    public static function open(string $file, string $mode): mixed
    {
        $probe = Quietly::run(static fn (): mixed => fopen(__FILE__, 'r'));
        $wrapper = null;

        if (is_resource($probe)) {
            // Only a stream of a wrapper of PHP code has the object of the wrapper. Closed before
            // the lock opens, so the lock can take the last free descriptor.
            $wrapper = stream_get_meta_data($probe)['wrapper_data'] ?? null;
            fclose($probe);
        }

        if (! is_object($wrapper)) {
            return Quietly::run(static fn (): mixed => fopen($file, $mode));
        }

        stream_wrapper_restore('file');

        try {
            return Quietly::run(static fn (): mixed => fopen($file, $mode));
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', $wrapper::class);
        }
    }

    public static function remove(string $directory): void
    {
        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            /** @var SplFileInfo $entry */
            foreach ($entries as $entry) {
                Quietly::run(static fn (): bool => $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()));
            }
        } catch (UnexpectedValueException) {
            // A directory that is gone has nothing to remove. A process out of descriptors cannot
            // open the directory; the error that led here counts.
        }

        Quietly::run(static fn (): bool => rmdir($directory));
    }
}
