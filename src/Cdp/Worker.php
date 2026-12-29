<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use Composer\Autoload\ClassLoader;
use ReflectionClass;
use SorgeIt\CdpBrowserInstaller\InstallerException;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The browser of this Pest worker: started at the first call after `visit()`, a new context for
 * each page, every context closed after the test, the browser closed when the run ends.
 *
 * @internal
 */
final class Worker
{
    private static ?Chrome $chrome = null;

    /** @var list<Context> */
    private static array $contexts = [];

    /** @param  array<string, mixed>  $options  the context options of Playwright */
    public static function newContext(array $options): Context
    {
        $context = Context::create(self::chrome(), $options);
        // Kept before its first call, so a context whose permissions fail still closes after the test.
        self::$contexts[] = $context;
        $context->initialize();

        return $context;
    }

    /**
     * Closes the contexts of the test that ended. The browser stays for the next test.
     *
     * @return bool whether the test had a page
     */
    public static function reset(): bool
    {
        $had = self::$contexts !== [];

        try {
            Each::run(self::$contexts, static fn (Context $context) => $context->close());
        } finally {
            self::$contexts = [];
        }

        return $had;
    }

    /** Whether the running test opened a page: its context stays until the test ends. */
    public static function hasContexts(): bool
    {
        return self::$contexts !== [];
    }

    /** @return list<Context> the contexts of the running test */
    public static function contexts(): array
    {
        return self::$contexts;
    }

    /** The page that the running test opened last and that is still open, if any. */
    public static function lastPage(): ?Page
    {
        if (! self::$chrome?->isRunning()) {
            return null;
        }

        $pages = array_filter(array_map(static fn (Context $context): ?Page => $context->lastPage(), self::$contexts));

        return $pages === [] ? null : $pages[array_key_last($pages)];
    }

    public static function close(): void
    {
        try {
            self::reset();
        } finally {
            self::$chrome?->close();
            self::$chrome = null;
        }
    }

    public static function binary(): string
    {
        // A tool of the installer, such as curl, could outlive PHP. So the tools run in a process
        // group of their own, which a watchdog ends once this process ends, even by a SIGTERM.
        $pipes = [];
        $autoload = dirname((string) new ReflectionClass(ClassLoader::class)->getFileName(), 2).'/autoload.php';
        // `install.php` writes each message to its output, so one pipe is enough: two pipes, read
        // one after the other, could block each other.
        $process = Chrome::spawn([PHP_BINARY, __DIR__.'/install.php', (string) posix_getpid(), $autoload], [
            0 => ['null'],
            1 => ['pipe', 'w'],
            2 => ['null'],
        ], $pipes);

        if (! is_resource($process)) {
            throw new InstallerException('The browser installer did not start.');
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        // `proc_close()` gives the number of a signal as an exit code; the status tells them apart.
        // A signal to this process cuts the sleep short and gives an array, as `true` gives none.
        while (($status = proc_get_status($process))['running'] && time_nanosleep(0, 1_000_000) !== false) {
        }

        proc_close($process);
        // The path is the last line, after a line break: a notice of PHP can come before it.
        $line = strrpos($output, "\n");

        return $status['exitcode'] === 0 && $line !== false ? substr($output, $line + 1) : throw new InstallerException(match (true) {
            trim($output) !== '' => trim($output),
            $status['signaled'] => sprintf('The browser installer ended by signal %d.', $status['termsig']),
            $status['exitcode'] === 0 => 'The browser installer ended without a path.',
            default => sprintf('The browser installer ended with exit code %d.', $status['exitcode']),
        });
    }

    /** The browser that runs, or a new one: the first, or after an end or a change of the flags. */
    public static function chrome(): Chrome
    {
        if (self::$chrome instanceof Chrome && (! self::$chrome->isRunning() || self::$chrome->arguments() !== Chromium::arguments())) {
            self::close();
        }

        return self::$chrome ??= Chrome::start(self::binary(), max(Playwright::timeout(), 30_000));
    }
}
