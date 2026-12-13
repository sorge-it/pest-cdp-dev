<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use HeadlessChromium\Browser;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\ResponseReader;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use Throwable;

/**
 * One browser process, driven over its DevTools pipe. Its output goes to `/dev/null`: a pipe that
 * only empties while PHP reads it blocks the browser once it is full.
 *
 * @internal
 */
final class Chrome
{
    /**
     * The browsers that still run, which the end of PHP closes. One that ended leaves the list,
     * so a run that starts many browsers holds none it closed.
     *
     * @var array<int, self>
     */
    private static array $running = [];

    private bool $closed = false;

    /**
     * @param  resource  $process  of `proc_open()`
     * @param  array<int, resource>  $pipes  descriptors 3 and 4 of the browser
     * @param  resource  $watchdog  of `proc_open()`
     * @param  resource  $lock  the locked file in the profile
     * @param  list<string>  $arguments  the flags of `Chromium` at the start
     * @param  int  $owner  the id of the process that started the browser
     */
    private function __construct(
        private readonly mixed $process,
        private readonly array $pipes,
        private readonly int $pid,
        private readonly mixed $watchdog,
        private readonly string $profile,
        private readonly mixed $lock,
        private readonly Connection $connection,
        private readonly Browser $browser,
        private readonly array $arguments,
        private readonly int $owner,
    ) {}

    /**
     * Starts the browser with the flags of `Chromium`.
     *
     * @param  int  $timeout  milliseconds for the start and for each call
     * @param  string|null  $directory  where the profile goes; the directory for temporary files if null
     */
    public static function start(string $binary, int $timeout, ?string $directory = null): self
    {
        $arguments = Chromium::arguments();
        $directory ??= sys_get_temp_dir();
        // Also loads `UserDataDirectory` before the lock can take the last free descriptor.
        UserDataDirectory::removeLeft($directory);
        $profile = $directory.'/'.UserDataDirectory::PREFIX.bin2hex(random_bytes(6));
        $lock = self::lock($profile);

        $pipes = [];
        // No port that another process could open: Chrome reads CDP from descriptor 3, writes to 4.
        // The browser and its watchdog hold the lock too, so it is free only when all three ended.
        $process = self::spawn([$binary, ...$arguments, '--remote-debugging-pipe', '--user-data-dir='.$profile, 'about:blank'], [
            // `['null']` opens /dev/null without a stream wrapper. Under the wrapper of Pest
            // Mutate, the descriptor of `['file', …]` is closed before the child starts.
            0 => ['null'],
            1 => ['null'],
            2 => ['null'],
            3 => ['pipe', 'r'],
            4 => ['pipe', 'w'],
            5 => $lock,
        ], $pipes);

        if (! is_resource($process)) {
            UserDataDirectory::remove($profile);
            fclose($lock);

            throw new BrowserException(sprintf('%s did not start.', $binary));
        }

        $pid = proc_get_status($process)['pid'];
        $watchdog = null;

        try {
            $unused = [];
            $watchdog = self::spawn([PHP_BINARY, __DIR__.'/watchdog.php', (string) getmypid(), (string) $pid, $profile], [
                0 => ['null'],
                1 => ['null'],
                2 => ['null'],
                3 => $lock,
            ], $unused);

            if (! is_resource($watchdog) || ! self::leads($watchdog)) {
                throw new BrowserException('The watchdog of the browser could not be started.');
            }

            $connection = new Connection(new Pipe($pipes[3], $pipes[4]), null, $timeout);
            self::await($process, $connection, $binary, $timeout);
            // The calls of chrome-php take the call timeout, which may be short; the start has its own.
            $browser = Playwright::usingTimeout($timeout, static fn (): Browser => new Browser($connection));
        } catch (Throwable $throwable) {
            self::end($process, $pipes, 0);

            if (is_resource($watchdog)) {
                self::stop($watchdog, 0);
            }

            UserDataDirectory::remove($profile);
            fclose($lock);

            throw $throwable instanceof BrowserException ? $throwable : new BrowserException(sprintf('%s did not start: %s', $binary, $throwable->getMessage()), previous: $throwable);
        }

        $chrome = new self($process, $pipes, $pid, $watchdog, $profile, $lock, $connection, $browser, $arguments, posix_getpid());
        static $registered = false;

        if (! $registered) {
            register_shutdown_function(static function (): void {
                foreach (self::$running as $running) {
                    $running->close();
                }
            });
            $registered = true;
        }

        self::$running[spl_object_id($chrome)] = $chrome;

        return $chrome;
    }

    /**
     * Starts a child that holds no descriptor of this process beyond the given ones. PHP sets no
     * close-on-exec on a socket or a file, so a child held the listener of the test server and the
     * locks of the test. Each other descriptor is one `/dev/null`, opened once for all.
     *
     * @param  list<string>  $command
     * @param  non-empty-array<int, list<string>|resource>  $descriptors
     * @param  array<int, resource>  $pipes
     * @return resource|false
     */
    public static function spawn(array $command, array $descriptors, array &$pipes): mixed
    {
        $null = Quietly::run(static fn (): mixed => fopen('/dev/null', 'r'));

        if (! is_resource($null)) {
            return false;
        }

        $last = max(array_keys($descriptors));
        $open = array_values(array_filter(Quietly::run(static fn (): array|false => scandir('/dev/fd')) ?: [], ctype_digit(...)));
        $above = array_filter(array_map(intval(...), $open), static fn (int $descriptor): bool => $descriptor > $last);
        // PHP takes one more descriptor for each it passes; short of them, only the sockets go,
        // which hold the listener of the test server.
        $limit = function_exists('posix_getrlimit') ? (posix_getrlimit()['soft openfiles'] ?? null) : null;

        if (is_numeric($limit) && count($open) + count($above) + 16 > (int) $limit) {
            $above = array_filter($above, self::isSocket(...));
        }

        $others = array_fill_keys($above, $null);

        try {
            return Quietly::run(static function () use ($command, $descriptors, $others, &$pipes): mixed {
                return proc_open($command, $descriptors + $others, $pipes);
            });
        } finally {
            fclose($null);
        }
    }

    public function browser(): Browser
    {
        return $this->browser;
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function isRunning(): bool
    {
        // A pipe closed after a write that did not finish leaves a browser no one can drive.
        return ! $this->closed && $this->connection->isConnected() && proc_get_status($this->process)['running'];
    }

    /**
     * The user data directory, which goes with the browser.
     */
    public function profile(): string
    {
        return $this->profile;
    }

    public function pid(): int
    {
        return $this->pid;
    }

    /**
     * @return list<string>
     */
    public function arguments(): array
    {
        return $this->arguments;
    }

    /**
     * A call of the browser itself. A browser that does not answer it in time no longer works: it
     * ends at once, and the next `visit()` starts a new one (Playwright #41900).
     *
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>
     */
    public function send(string $method, array $params = []): array
    {
        try {
            return Call::send($this->connection, $method, $params);
        } catch (TimeoutException $timeoutException) {
            $this->finish(0);

            throw $timeoutException;
        }
    }

    /**
     * Ends the browser, kills it after 5 s, and removes its profile. A second call does nothing.
     */
    public function close(): void
    {
        if ($this->closed || posix_getpid() !== $this->owner) {
            return;
        }

        try {
            $this->connection->abandon($this->connection->sendMessage(new Message('Browser.close'))->getMessage()->getId());
        } catch (Throwable) {
            // The process ends below in any case.
        }

        $this->finish(5);
    }

    /**
     * A new file, locked, then moved into the new profile: a profile has its lock file only while
     * it is locked.
     *
     * @return resource
     */
    private static function lock(string $profile): mixed
    {
        $file = $profile.'.lock';
        // Close on exec: a child that the test starts must not hold the lock past its run.
        $lock = UserDataDirectory::open($file, 'xe');

        if (! is_resource($lock) || ! flock($lock, LOCK_EX) || ! Quietly::run(static fn (): bool => mkdir($profile, 0o700))) {
            if (is_resource($lock)) {
                fclose($lock);
                Quietly::run(static fn (): bool => unlink($file));
            }

            throw new BrowserException(sprintf('The user data directory %s could not be created.', $profile));
        }

        rename($file, $profile.'/'.UserDataDirectory::LOCK);

        return $lock;
    }

    private static function isSocket(int $descriptor): bool
    {
        $stat = Quietly::run(static fn (): array|false => stat('/dev/fd/'.$descriptor));

        return $stat !== false && ($stat['mode'] & 0o170000) === 0o140000;
    }

    /**
     * Asks the process to end, kills it after the seconds, and reaps it.
     *
     * @param  resource  $process
     */
    private static function stop(mixed $process, int $seconds): void
    {
        proc_terminate($process);
        self::end($process, [], $seconds);
    }

    /**
     * Waits until the watchdog leads a session of its own. Before that, a Ctrl+C to the run stops
     * the watchdog together with PHP, and nothing removes the user data directory. The watchdog
     * starts PHP and loads two files first; the browser starts in that time.
     *
     * A browser that ends at once ends its watchdog with exit code 0, maybe before the loop sees
     * its session; once `proc_get_status()` reaped it, `posix_getsid()` fails. The start then
     * names the exit code of the browser.
     *
     * @param  resource  $watchdog
     * @return bool false when the watchdog failed, or did not lead a session within 5 s
     */
    private static function leads(mixed $watchdog): bool
    {
        $pid = proc_get_status($watchdog)['pid'];
        $deadline = hrtime(true) + 5_000_000_000;

        while (posix_getsid($pid) !== $pid && proc_get_status($watchdog)['running'] && hrtime(true) < $deadline) {
            usleep(10_000);
        }

        $status = proc_get_status($watchdog);

        return posix_getsid($pid) === $pid || (! $status['running'] && $status['exitcode'] === 0);
    }

    /**
     * Waits for the first answer on the pipe, and names the exit code of a browser that ends before.
     *
     * @param  resource  $process
     */
    private static function await(mixed $process, Connection $connection, string $binary, int $timeout): void
    {
        $deadline = hrtime(true) + $timeout * 1_000_000;

        try {
            $reader = $connection->sendMessage(new Message('Browser.getVersion'));
        } catch (Throwable) {
            $reader = null;
        }

        while (! $reader?->checkForResponse()) {
            $status = proc_get_status($process);

            if (! $status['running']) {
                throw self::ended($binary, $status['exitcode']);
            }

            if (! $reader instanceof ResponseReader) {
                throw self::closed($process, $binary);
            }

            if (hrtime(true) >= $deadline) {
                throw new BrowserException(sprintf('%s did not respond on its DevTools pipe within %d ms.', $binary, $timeout));
            }

            try {
                $connection->waitForData(0.01);
            } catch (GoneException) {
                throw self::closed($process, $binary);
            }
        }
    }

    /**
     * The kernel closes the pipes of a process before it reports the process ended, so the exit
     * code arrives up to 1 s after the pipe closed. One round with a sleep of 10 ms took 33 ms
     * on the GitHub Actions macOS runner, so the loop waits until a deadline, not for a number of
     * rounds.
     *
     * @param  resource  $process
     */
    private static function closed(mixed $process, string $binary): BrowserException
    {
        $deadline = hrtime(true) + 1_000_000_000;

        while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
            usleep(10_000);
        }

        $status = proc_get_status($process);

        return $status['running']
            ? new BrowserException(sprintf('%s closed its DevTools pipe before it responded.', $binary))
            : self::ended($binary, $status['exitcode']);
    }

    private static function ended(string $binary, int $code): BrowserException
    {
        return new BrowserException(sprintf('%s ended with exit code %d before it responded on its DevTools pipe. Start it by hand with --headless --no-sandbox --dump-dom about:blank to read its output.', $binary, $code));
    }

    /**
     * Gives the browser the seconds to end, kills it after them, and closes its pipes.
     *
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private static function end(mixed $process, array $pipes, int $seconds): void
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;

        while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
            usleep(10_000);
        }

        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        proc_close($process);
    }

    /**
     * A child of `pcntl_fork()` shares the pipe and runs the shutdown function of its parent: it
     * leaves the browser to the process that started it (pest-plugin-browser #297).
     */
    private function finish(int $seconds): void
    {
        if ($this->closed || posix_getpid() !== $this->owner) {
            return;
        }

        $this->closed = true;
        unset(self::$running[spl_object_id($this)]);
        self::end($this->process, $this->pipes, $seconds);
        self::stop($this->watchdog, 1);
        UserDataDirectory::remove($this->profile);
        fclose($this->lock);
    }
}
