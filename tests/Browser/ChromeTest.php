<?php

declare(strict_types=1);

use SorgeIt\CdpBrowserInstaller\Installer;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\UserDataDirectory;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Playwright\InitScript;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Profiles\Flag;
use SorgeIt\PestPluginBrowserCdp\Profiles\Minimal;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('holds no browser that it closed until the end of the run', function (): void {
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());
    $closed = WeakReference::create($chrome);
    $chrome->close();
    unset($chrome);
    gc_collect_cycles();

    expect($closed->get())->toBeNull();
});

it('installs and starts the browser and its watchdog under the stream wrapper of Pest Mutate, as in a mutant run, and locks its profile alone', function (): void {
    // Under the wrapper, the descriptor of `['file', …]` is closed before the child starts. With
    // it, each browser test of a mutant failed, and each mutant that a browser test reached
    // counted as caught.
    $directory = userDataDirectories();
    $chrome = underMutateWrapper(static fn (): Chrome => Chrome::start(Worker::binary(), 30_000, $directory));
    // A shared lock of the wrapper would let another process share it.
    $locks = glob($directory.'/'.UserDataDirectory::PREFIX.'*/'.UserDataDirectory::LOCK) ?: [];
    $shared = withoutMutateWrapper(static function () use ($locks): bool {
        $lock = fopen($locks[0], 'r');
        assert(is_resource($lock));

        return flock($lock, LOCK_SH | LOCK_NB);
    });

    expect(posix_kill($chrome->pid(), 0))->toBeTrue()
        ->and($locks)->toHaveCount(1)
        ->and($shared)->toBeFalse();
    $chrome->close();
});

it('starts a browser in a mutant while the browser of the parent runs, and leaves each running profile (B6)', function (): void {
    // The wrapper made each flock() a blocking LOCK_SH: the mutant waited for the lock of the
    // parent's browser until Pest Mutate stopped it, and its second browser removed its first.
    $directory = userDataDirectories();
    $parent = Chrome::start(Worker::binary(), 30_000, $directory);

    try {
        [$output] = php(sprintf(<<<'CODE'
            Pest\Mutate\Support\StreamWrapper::start(%1$s, %1$s);
            $first = SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start(SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary(), 30_000, %2$s);
            $second = SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start(SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary(), 30_000, %2$s);
            echo count(glob(%2$s.'/cdp-browser-*/cdp-lock') ?: []);
            $second->close();
            $first->close();
            CODE, var_export(__FILE__, true), var_export($directory, true)));

        expect($output)->toBe('3')
            ->and($parent->isRunning())->toBeTrue()
            ->and(entries($directory))->toHaveCount(1);
    } finally {
        $parent->close();
    }
});

it('locks a profile as asked under the stream wrapper of Pest Mutate, and leaves the wrapper in place', function (): void {
    $directory = userDataDirectories();
    $profile = $directory.'/'.UserDataDirectory::PREFIX.'held';
    mkdir($profile, 0o700);
    touch($profile.'/'.UserDataDirectory::LOCK);
    // A shared lock: the lock of the wrapper would take it at once, and remove the profile.
    $held = fopen($profile.'/'.UserDataDirectory::LOCK, 'r');
    assert(is_resource($held));
    flock($held, LOCK_SH);
    [$wrapped, $after] = underMutateWrapper(static function () use ($directory): array {
        UserDataDirectory::removeLeft($directory);

        return [UserDataDirectory::open(__FILE__, 'r'), fopen(__FILE__, 'r')];
    });
    assert(is_resource($wrapped) && is_resource($after));
    $kept = entries($directory);
    // Without a wrapper on `file`, a lock file opens as PHP opens it, and nothing is restored.
    $plain = withoutMutateWrapper(static fn (): mixed => UserDataDirectory::open(__FILE__, 'r'));
    assert(is_resource($plain));
    fclose($held);
    UserDataDirectory::remove($profile);

    expect($kept)->toBe([UserDataDirectory::PREFIX.'held'])
        ->and(stream_get_meta_data($wrapped)['wrapper_type'])->toBe('plainfile')
        ->and(stream_get_meta_data($after)['wrapper_type'])->toBe('user-space')
        ->and(stream_get_meta_data($plain)['wrapper_type'])->toBe('plainfile');
});

it('ends the browser and removes its profile on close, at once and with each descriptor it opened', function (): void {
    $directory = userDataDirectories();
    $descriptors = count(scandir('/dev/fd') ?: []);
    $chrome = Chrome::start(Worker::binary(), 30_000, $directory);

    expect($chrome->isRunning())->toBeTrue()
        ->and(entries($directory))->toHaveCount(1)
        ->and(fileperms($directory.'/'.entries($directory)[0]) & 0o777)->toBe(0o700);

    $start = hrtime(true);
    $chrome->close();
    // Browser.close ends the browser in a moment; one that is only killed takes the 5 s.
    $elapsed = (hrtime(true) - $start) / 1e6;
    $chrome->close();

    // The object still lives, so each descriptor that start() opened, the lock and the pipes, must
    // be closed by close() itself.
    expect($chrome->isRunning())->toBeFalse()
        ->and(entries($directory))->toBe([])
        ->and($elapsed)->toBeLessThan(4_000)
        ->and(count(scandir('/dev/fd') ?: []))->toBe($descriptors);
});

it('gives the browser and its watchdog no socket of the test process', function (): void {
    // A server of the test that listens while the browser starts, as the server of the app does.
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    assert(is_resource($listener));
    $address = (string) stream_socket_get_name($listener, false);
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());

    try {
        fclose($listener);
        set_error_handler(static fn (): bool => true);

        try {
            $late = stream_socket_client('tcp://'.$address, $code, $message, 1);
        } finally {
            restore_error_handler();
        }

        // Held open by a child, the port would still take the connection, and no one would answer.
        expect($late)->toBeFalse();
    } finally {
        $chrome->close();
    }
});

it('gives the browser and its watchdog no file of the test process, so a lock ends with its file', function (): void {
    $file = userDataDirectories().'/lock';
    $lock = fopen($file, 'c');
    assert(is_resource($lock));
    flock($lock, LOCK_EX);
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());

    try {
        fclose($lock);
        $again = fopen($file, 'c');
        assert(is_resource($again));

        // Held by a child, the lock would outlive its file, and a blocking flock() would hang.
        expect(flock($again, LOCK_EX | LOCK_NB))->toBeTrue();
        fclose($again);
    } finally {
        $chrome->close();
        unlink($file);
    }
});

it('gives a process that the test starts after the browser no lock of its profile', function (): void {
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());
    $child = new Process(['sleep', '30']);
    $child->start();

    try {
        // From outside: lsof closes the descriptors it inherits itself before it lists them.
        $lsof = new Process(['lsof', '-p', (string) $child->getPid()]);
        $lsof->run();

        expect($lsof->getOutput())->toContain('sleep')
            ->not->toContain(UserDataDirectory::LOCK);
    } finally {
        $child->stop(0);
        $chrome->close();
    }
})->skip(fn (): bool => (new ExecutableFinder)->find('lsof') === null, 'lsof is missing.');

it('asks a process it stops to end at once, as close() stops the watchdog', function (): void {
    $process = proc_open(['sleep', '30'], [0 => ['null'], 1 => ['null'], 2 => ['null']], $pipes);
    assert(is_resource($process));
    $pid = proc_get_status($process)['pid'];
    $start = hrtime(true);

    new ReflectionMethod(Chrome::class, 'stop')->invoke(null, $process, 5);

    // SIGTERM ends it at once; a process only killed after the seconds takes 5 s.
    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500)
        ->and(posix_kill($pid, 0))->toBeFalse();
});

it('takes a watchdog that ended with exit code 0 before its session was seen, as after a browser that ends at once, and refuses one that failed', function (int $code, bool $leads): void {
    $watchdog = proc_open([PHP_BINARY, '-r', sprintf('exit(%d);', $code)], [0 => ['null'], 1 => ['null'], 2 => ['null']], $pipes);
    assert(is_resource($watchdog));

    // The race on macOS: the status was read once the watchdog ended, so its pid is gone.
    while (proc_get_status($watchdog)['running']) {
        usleep(10_000);
    }

    expect(new ReflectionMethod(Chrome::class, 'leads')->invoke(null, $watchdog))->toBe($leads);
})->with([
    'ended as the browser did' => [0, true],
    'failed' => [255, false],
]);

it('starts with few descriptors left, also on each side of the edge where it passes only the sockets, and then keeps only the sockets from the browser', function (): void {
    // A process the macOS desktop starts may open 256 files; this one holds 150 of them. A
    // Chromium of the system, as on Alpine, needs about 140 free descriptors to start, against
    // about 60 for chrome-headless-shell, so it gets twice the limit and twice the files.
    [$limit, $held] = (string) getenv(Installer::OWN_CHROME) === '' ? [256, 150] : [512, 300];
    $directory = userDataDirectories();

    [$output] = php(sprintf(<<<'CODE'
        $binary = SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary();
        posix_setrlimit(POSIX_RLIMIT_NOFILE, %1$d, %1$d);
        // A server of the test that listens while the browser starts, as the server of the app does.
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($listener, false);
        $open = static fn (): int => count(array_filter(scandir('/dev/fd') ?: [], ctype_digit(...)));
        $files = [];

        while ($open() < intdiv(%1$d, 2) - 4) {
            $files[] = fopen('/dev/null', 'r');
        }

        // Each file above the pipes counts twice, once held and once passed. So from about half
        // the limit on, the start passes only the sockets. Each start near that edge needs the
        // headroom for the descriptors that PHP takes.
        foreach (range(1, 7) as $step) {
            try {
                SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start($binary, 30_000, %3$s)->close();
            } catch (SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException $exception) {
                echo $open(), ' open: ', $exception->getMessage(), "\n";
            }

            $files[] = fopen('/dev/null', 'r');
        }

        while (count($files) < %2$d) {
            $files[] = fopen('/dev/null', 'r');
        }

        $chrome = SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start($binary, 30_000, %3$s);
        echo "started\n";
        fclose($listener);
        // Held open by the browser, the port would still take the connection.
        echo @stream_socket_client('tcp://'.$address, $code, $message, 1) === false ? "refused\n" : "taken\n";
        $chrome->close();
        CODE, $limit, $held, var_export($directory, true)));

    expect(trim($output))->toBe("started\nrefused")
        ->and(entries($directory))->toBe([]);
});

it('names the binary when the lock of the profile takes the last descriptor, and the next start removes the profile it left', function (): void {
    $directory = userDataDirectories();

    [$output] = php(sprintf(<<<'CODE'
        $binary = SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary();
        // Each class of the start loads while descriptors are free.
        SorgeIt\PestPluginBrowserCdp\Chromium::arguments();
        class_exists(SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::class);
        class_exists(SorgeIt\PestPluginBrowserCdp\Cdp\Quietly::class);
        class_exists(SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException::class);
        posix_setrlimit(POSIX_RLIMIT_NOFILE, 64, 64);
        $files = [];

        while (is_resource($file = @fopen('/dev/null', 'r'))) {
            $files[] = $file;
        }

        fclose(array_pop($files));

        try {
            SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start($binary, 30_000, %s);
        } catch (SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException $exception) {
            array_map(fclose(...), $files);
            echo $exception->getMessage();
        }
        CODE, var_export($directory, true)));

    $left = entries($directory);
    // The process holds the lock no more, so the profile is free to go.
    $chrome = Chrome::start(Worker::binary(), 30_000, $directory);
    $next = entries($directory);
    $chrome->close();

    expect($output)->toBe(Worker::binary().' did not start.')
        ->and($left)->toHaveCount(1)
        ->and($next)->toHaveCount(1)->not->toContain($left[0])
        ->and(entries($directory))->toBe([]);
});

it('names a binary that the system cannot start, and leaves no profile', function (): void {
    $directory = userDataDirectories();

    expect(fn (): Chrome => Chrome::start($directory.'/missing', 30_000, $directory))
        ->toThrow(BrowserException::class, $directory.'/missing did not start.')
        ->and(entries($directory))->toBe([]);
});

it('names a user data directory that another process made first, and leaves no lock file', function (): void {
    $directory = userDataDirectories();
    $profile = $directory.'/cdp-browser-000000000000';
    mkdir($profile);

    // Random bytes of zeros give the name of the directory that is already there.
    [$output] = php(sprintf(<<<'CODE'
        eval('namespace SorgeIt\PestPluginBrowserCdp\Cdp; function random_bytes(int $length): string { return str_repeat("\0", $length); }');

        try {
            SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start(SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary(), 30_000, %s);
        } catch (SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException $exception) {
            echo $exception->getMessage();
        }
        CODE, var_export($directory, true)));

    $entries = entries($directory);
    rmdir($profile);

    expect($output)->toBe('The user data directory '.$profile.' could not be created.')
        ->and($entries)->toBe(['cdp-browser-000000000000']);
});

it('names a watchdog that does not start, and ends the browser and leaves no profile', function (): void {
    $directory = userDataDirectories();
    // The watchdog runs on PHP_BINARY: a copy of PHP that the process removes before the start.
    [$binary, $copies] = phpCopy();

    try {
        [$output] = php(sprintf(<<<'CODE'
            // The installer runs on PHP_BINARY as well.
            $browser = SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary();
            unlink(PHP_BINARY);

            try {
                SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start($browser, 30_000, %s);
            } catch (SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException $exception) {
                echo $exception->getMessage();
            }
            CODE, var_export($directory, true)), binary: $binary);
    } finally {
        removeTree($copies);
    }

    expect($output)->toBe('The watchdog of the browser could not be started.')
        ->and(entries($directory))->toBe([])
        ->and((string) shell_exec('ps -A -ww -o args='))->not->toContain($directory);
});

it('closes each browser that still runs when PHP ends', function (): void {
    $directory = userDataDirectories();

    [$output] = php(sprintf(<<<'CODE'
        $binary = SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary();
        $first = SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start($binary, 30_000, %1$s);
        $second = SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start($binary, 30_000, %1$s);
        echo $first->pid(), ' ', $second->pid();
        CODE, var_export($directory, true)));

    $pids = array_map(intval(...), explode(' ', trim($output)));

    expect($pids)->toHaveCount(2)
        ->and(array_filter($pids, static fn (int $pid): bool => $pid > 0 && posix_kill($pid, 0)))->toBe([])
        ->and(entries($directory))->toBe([]);
});

it('leaves the browser of its parent running, with its profile and its watchdog, when a call of a child of pcntl_fork() times out', function (): void {
    [$stop, $continue] = stopAndContinue();
    $directory = userDataDirectories();

    [$output] = php(sprintf(<<<'CODE'
        $chrome = SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start(SorgeIt\PestPluginBrowserCdp\Cdp\Worker::binary(), 30_000, %1$s);
        posix_kill($chrome->pid(), %2$d);
        $child = pcntl_fork();

        if ($child === 0) {
            try {
                SorgeIt\PestPluginBrowserCdp\Playwright\Playwright::usingTimeout(300, static fn (): array => $chrome->send('Browser.getVersion'));
            } catch (SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException) {
                echo 'timed out, ';
            }

            exit(0);
        }

        pcntl_waitpid($child, $status);
        posix_kill($chrome->pid(), %3$d);
        // The child leaves the profile and the watchdog of the parent alone, too.
        $watchdog = new ReflectionProperty($chrome, 'watchdog')->getValue($chrome);
        echo $chrome->isRunning() ? 'running' : 'ended',
            glob(%1$s.'/cdp-browser-*/cdp-lock') === [] ? '' : ', with its profile',
            proc_get_status($watchdog)['running'] ? ', and its watchdog' : '';
        $chrome->close();
        CODE, var_export($directory, true), $stop, $continue));

    expect($output)->toBe('timed out, running, with its profile, and its watchdog')
        ->and(entries($directory))->toBe([]);
})->skip(! function_exists('pcntl_fork'), 'needs ext-pcntl');

it('removes nothing for a profile that is already gone, and warns of nothing, also under a handler that throws for a warning', function (): void {
    $profile = userDataDirectories().'/cdp-browser-gone';
    set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level));

    try {
        UserDataDirectory::remove($profile);
    } finally {
        restore_error_handler();
    }

    expect(file_exists($profile))->toBeFalse();
});

it('removes a profile with a link to a directory inside, and keeps what the link points at', function (): void {
    $profile = userDataDirectories().'/cdp-browser-linked';
    $target = userDataDirectories();
    touch($target.'/kept');
    mkdir($profile);
    symlink($target, $profile.'/link');

    UserDataDirectory::remove($profile);
    $kept = entries($target);
    unlink($target.'/kept');

    expect(file_exists($profile))->toBeFalse()
        ->and($kept)->toBe(['kept']);
});

it('ends the browser and removes its profile without the autoloader, as Chrome starts the watchdog', function (bool $made): void {
    $profile = userDataDirectories().'/cdp-browser-watched';

    if ($made) {
        mkdir($profile);
        touch($profile.'/cdp-lock');
    }

    $browser = orphan('exec sleep 30');
    // A PHP process that is gone: a process that ended at once.
    $gone = orphan('exit 0');
    // No `php()`: it loads the autoloader, which would hide a class that the watchdog does not load.
    $watchdog = new Process([PHP_BINARY, __DIR__.'/../../src/Cdp/watchdog.php', (string) $gone, (string) $browser, $profile]);
    $watchdog->run();

    expect([$watchdog->getOutput().$watchdog->getErrorOutput(), $watchdog->getExitCode()])->toBe(['', 0])
        ->and(posix_kill($browser, 0))->toBeFalse()
        ->and(file_exists($profile))->toBeFalse();
})->with([
    'a profile' => [true],
    // The path of an error in `UserDataDirectory::remove()` runs in the watchdog as well.
    'a profile that is already gone' => [false],
]);

/**
 * Starts the script in the background of a shell that ends at once, and gives its process id. It
 * is not a child of this process, so it leaves no zombie that answers a signal 0.
 */
function orphan(string $script): int
{
    $shell = new Process(['sh', '-c', '( '.$script.' ) > /dev/null 2>&1 & echo $!']);
    $shell->run();

    return (int) trim($shell->getOutput());
}

/**
 * Runs `watchdog.php` with its arguments in a process of `php()`, whose parent is this process.
 *
 * @return array{string, int} what the watchdog printed, and its exit code
 */
function watchdog(int $parent, int $browser, string $profile): array
{
    return php(sprintf('$argv = [%s, %d, %d, %s]; require %s;', var_export('watchdog.php', true), $parent, $browser, var_export($profile, true), var_export(__DIR__.'/../../src/Cdp/watchdog.php', true)));
}

it('names a browser that does not respond on its pipe within the timeout, or closes the pipe it responds on', function (string $script, int $timeout, string $message): void {
    $directory = userDataDirectories();
    $binary = $directory.'/browser';
    file_put_contents($binary, "#!/bin/sh\n".$script."\n");
    chmod($binary, 0o755);
    $start = hrtime(true);

    try {
        // A start that misses the end of the browser waits for the pipe its child holds, 4 s.
        expect(fn (): Chrome => Chrome::start($binary, $timeout, $directory))
            ->toThrow(BrowserException::class, $binary.$message)
            ->and(entries($directory))->toBe(['browser'])
            ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500);
    } finally {
        unlink($binary);
    }
})->with([
    'no answer' => ['exec sleep 30', 500, ' did not respond on its DevTools pipe within 500 ms.'],
    // A child of the browser holds the pipe open after the browser ended.
    'the end, and a pipe still open' => ["sleep 4 &\nexit 4", 30_000, ' ended with exit code 4 before it responded on its DevTools pipe.'],
    // The browser still reads the call; only its answers have nowhere to go.
    'a closed pipe, then the end' => ["exec 4>&-\nsleep 0.5\nexit 3", 30_000, ' ended with exit code 3 before it responded on its DevTools pipe.'],
    'a closed pipe, and no end' => ["exec 4>&-\nexec sleep 30", 30_000, ' closed its DevTools pipe before it responded.'],
]);

it('ends its watchdog when the browser ends while PHP runs, and leaves the profile to PHP', function (): void {
    $profile = userDataDirectories().'/cdp-browser-watched';
    mkdir($profile);
    touch($profile.'/cdp-lock');
    $browser = orphan('exec sleep 0.5');

    [$output, $code] = watchdog(posix_getpid(), $browser, $profile);
    $entries = entries($profile);
    removeTree($profile);

    expect([$output, $code])->toBe(['', 0])
        ->and($entries)->toBe(['cdp-lock']);
});

it('ends the browser and removes its profile once the PHP process that started it is gone, and kills a browser that does not end', function (string $script, int $atLeast, int $below): void {
    $profile = userDataDirectories().'/cdp-browser-watched';
    mkdir($profile);
    touch($profile.'/cdp-lock');
    $browser = orphan($script);
    // A PHP process that is gone: a process that ended at once.
    $gone = orphan('exit 0');
    $start = hrtime(true);

    [$output, $code] = watchdog($gone, $browser, $profile);

    expect([$output, $code])->toBe(['', 0])
        ->and(posix_kill($browser, 0))->toBeFalse()
        ->and(file_exists($profile))->toBeFalse()
        ->and((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual($atLeast)->toBeLessThan($below);
})->with([
    // Without SIGTERM the browser would end only by the SIGKILL after 5 s.
    'a browser that ends on SIGTERM' => ['exec sleep 30', 0, 3_000],
    // A watchdog that waited for the browser, not for PHP, would wait its 30 s.
    'a browser that ignores SIGTERM' => ['trap "" TERM; exec sleep 30', 5_000, 15_000],
]);

it('ends the whole group of a process that leads a process group of its own, such as the installer, and kills a group that does not end', function (string $trap, int $atLeast, int $below): void {
    $record = userDataDirectories().'/child.pid';
    // A leader of a process group of its own with a child, like the installer and its curl: PHP
    // leaves the group and becomes a shell, which ignores SIGTERM as its child does after the trap.
    $shell = $trap.'sleep 30 & echo $! > '.escapeshellarg($record).'; wait';
    $leader = orphan('exec '.PHP_BINARY.' -r '.escapeshellarg(sprintf('posix_setsid(); pcntl_exec("/bin/sh", ["-c", %s]);', var_export($shell, true))));

    try {
        expect(within(5, static fn (): bool => is_file($record) && file_get_contents($record) !== ''))->toBeTrue();
        $child = (int) file_get_contents($record);
        $gone = orphan('exit 0');
        $start = hrtime(true);

        // No profile: the installer has none.
        [$output, $code] = watchdog($gone, $leader, '');

        expect([$output, $code])->toBe(['', 0])
            ->and(posix_kill($leader, 0))->toBeFalse()
            ->and(posix_kill($child, 0))->toBeFalse()
            ->and((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual($atLeast)->toBeLessThan($below);
    } finally {
        unlink($record);
        rmdir(dirname($record));
    }
})->with([
    'a group that ends on SIGTERM' => ['', 0, 3_000],
    // An ignored signal stays ignored after exec, for the leader and its child.
    'a group that ignores SIGTERM' => ['trap "" TERM; ', 5_000, 15_000],
]);

it('ends the rest of the group of the installer once the installer has ended alone, while its parent runs', function (): void {
    $record = userDataDirectories().'/child.pid';
    // The installer leaves the group with a child and ends, as after a SIGKILL of it.
    $leader = orphan('exec '.PHP_BINARY.' -r '.escapeshellarg(sprintf('posix_setsid(); pcntl_exec("/bin/sh", ["-c", %s]);', var_export('sleep 30 & echo $! > '.escapeshellarg($record).'; exit 0', true))));

    try {
        expect(within(5, static fn (): bool => is_file($record) && file_get_contents($record) !== '' && ! posix_kill($leader, 0)))->toBeTrue();
        $child = (int) file_get_contents($record);

        expect(posix_kill($child, 0))->toBeTrue()
            ->and(watchdog(posix_getpid(), $leader, ''))->toBe(['', 0])
            ->and(posix_kill($child, 0))->toBeFalse();
    } finally {
        unlink($record);
        rmdir(dirname($record));
    }
});

it('ends the browser and removes its profile in each way PHP ends (B1)', function (string $end, ?int $signal): void {
    $directory = userDataDirectories();
    $php = new Process([PHP_BINARY, __DIR__.'/../Fixtures/start-chrome.php', $directory, $end], timeout: 60);
    $php->start();
    $php->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));

    $pid = (int) trim($php->getOutput());

    expect(posix_kill($pid, 0) || $signal === null)->toBeTrue();

    if ($signal !== null) {
        expect(entries($directory))->toHaveCount(1);
    }

    $watchdogs = [];

    if ($end === 'group') {
        // As Ctrl-C in a terminal: the signal reaches PHP and the browser at once; the watchdog
        // left the group, so it outlives both and removes the profile.
        $watchdogs = array_values(array_diff(children((int) $php->getPid()), [$pid]));

        expect($watchdogs)->toHaveCount(1)
            ->and(posix_getsid($watchdogs[0]))->toBe($watchdogs[0])
            ->and(posix_getpgid($pid))->toBe($php->getPid())
            ->and(posix_kill(-(int) $php->getPid(), (int) $signal))->toBeTrue();
    } elseif ($signal !== null) {
        $php->signal($signal);
    }

    $alive = static fn (): array => array_values(array_filter([$pid, ...$watchdogs], static fn (int $process): bool => posix_kill($process, 0)));
    $deadline = microtime(true) + 10;

    while (($alive() !== [] || entries($directory) !== []) && microtime(true) < $deadline) {
        usleep(100_000);
    }

    expect($alive())->toBe([])
        ->and(entries($directory))->toBe([]);
    // The POSIX numbers: the constants exist only with ext-pcntl.
})->with([
    'the end of the script' => ['end', null],
    'an exception' => ['exception', null],
    'exit()' => ['exit', null],
    'a fatal error' => ['fatal', null],
    'SIGINT' => ['wait', 2],
    'SIGHUP' => ['wait', 1],
    'SIGTERM' => ['wait', 15],
    'SIGKILL' => ['wait', 9],
    'SIGINT to the process group of PHP' => ['group', 2],
    'SIGHUP to the process group of PHP' => ['group', 1],
]);

it('removes at its start a user data directory that PHP, its watchdog and the browser left, and none that one of them still holds, that another user owns or that a link puts there (B2)', function (string $holder): void {
    [$stop] = stopAndContinue();
    $directory = userDataDirectories();
    $php = new Process([PHP_BINARY, __DIR__.'/../Fixtures/start-chrome.php', $directory], timeout: 60);
    $php->start();
    $php->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));

    $browser = (int) trim($php->getOutput());
    $watchdogs = array_values(array_diff(children((int) $php->getPid()), [$browser]));

    expect($watchdogs)->toHaveCount(1);
    [$held, $other] = $holder === 'the browser' ? [$browser, $watchdogs[0]] : [$watchdogs[0], $browser];
    // As `kill -9` or the OOM killer: no shutdown function runs, and the one that is left stops.
    posix_kill($held, $stop);
    posix_kill($other, 9);

    if ($other === $browser) {
        // The helper processes of a killed browser hold its descriptors for a moment longer; the
        // browser stays a zombie of PHP, so its id tells nothing.
        sleep(1);
    }

    $php->signal(9);
    $php->wait();

    $left = entries($directory);
    // What another user can put into a shared `/tmp`: a link to a directory with a lock file, a
    // FIFO as the lock file, which would block the open, and a link as the lock file.
    $victim = userDataDirectories();
    $traps = ['cdp-browser-fifo', 'cdp-browser-link', 'cdp-browser-locklink'];
    $first = null;
    $second = null;

    try {
        touch($victim.'/cdp-lock');
        touch($victim.'/keep');
        symlink($victim, $directory.'/cdp-browser-link');
        mkdir($directory.'/cdp-browser-fifo');
        posix_mkfifo($directory.'/cdp-browser-fifo/cdp-lock', 0o600);
        mkdir($directory.'/cdp-browser-locklink');
        symlink($victim.'/cdp-lock', $directory.'/cdp-browser-locklink/cdp-lock');

        $first = Chrome::start(Worker::binary(), 30_000, $directory);
        $whileHeld = array_values(array_diff(entries($directory), $traps));
        posix_kill($held, 9);
        $deadline = microtime(true) + 10;

        while (posix_kill($held, 0) && microtime(true) < $deadline) {
            usleep(100_000);
        }

        // As another user sees the free profile: not its own, so it stays.
        php(sprintf(<<<'CODE'
            eval('namespace SorgeIt\PestPluginBrowserCdp\Cdp; function posix_geteuid(): int { return \posix_geteuid() + 1; }');
            SorgeIt\PestPluginBrowserCdp\Cdp\UserDataDirectory::removeLeft(%s);
            CODE, var_export($directory, true)));
        $foreign = entries($directory);
        $second = Chrome::start(Worker::binary(), 30_000, $directory);

        expect($left)->toHaveCount(1)
            ->and($whileHeld)->toHaveCount(2)->toContain($left[0])
            ->and($foreign)->toContain($left[0])
            ->and(array_diff(entries($directory), $traps))->toHaveCount(2)->not->toContain($left[0])
            ->and(array_values(array_intersect(entries($directory), $traps)))->toBe($traps)
            ->and(entries($victim))->toBe(['cdp-lock', 'keep']);
    } finally {
        // A stopped process ends only by SIGKILL; left stopped, it would hold its profile forever.
        posix_kill($held, 9);
        $second?->close();
        $first?->close();

        foreach ([$directory.'/cdp-browser-link', $directory.'/cdp-browser-fifo/cdp-lock', $directory.'/cdp-browser-locklink/cdp-lock', $victim.'/cdp-lock', $victim.'/keep'] as $file) {
            if (is_link($file) || file_exists($file)) {
                unlink($file);
            }
        }

        foreach (['cdp-browser-fifo', 'cdp-browser-locklink'] as $trap) {
            if (is_dir($directory.'/'.$trap)) {
                rmdir($directory.'/'.$trap);
            }
        }
    }
})->with(['the browser', 'the watchdog']);

it('leaves the browser of its parent to the parent when a child of pcntl_fork() ends (B3)', function (): void {
    $directory = userDataDirectories();
    $php = new Process([PHP_BINARY, __DIR__.'/../Fixtures/fork-chrome.php', $directory], timeout: 60);
    $php->run();

    expect(trim($php->getOutput()))->toBe('{"version":true,"watchdogs":1,"running":true,"profiles":1,"locked":true}'."\nalive", $php->getOutput().$php->getErrorOutput())
        ->and(entries($directory))->toBe([]);
})->skip(! function_exists('pcntl_fork'), 'needs ext-pcntl');

it('ends a browser that does not answer a call of its own at once, starts a new one at the next visit, and kills one that does not end after Browser.close (B4)', function (): void {
    [$stop] = stopAndContinue();
    Playwright::setTimeout(1_000);
    visit(site().'/index.html')->assertSee('Hello');
    [$hung] = browsers();
    $ended = WeakReference::create(workerChrome());
    posix_kill($hung, $stop);
    $start = hrtime(true);

    // The page of the next visit needs a new context, which the stopped browser does not make.
    expect(failure(fn (): mixed => visit(site().'/index.html')->assertSee('Hello')))->toContain('Target.createBrowserContext')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(3_000)
        ->and(posix_kill($hung, 0))->toBeFalse();

    visit(site().'/index.html')->assertSee('Hello');

    gc_collect_cycles();

    expect(browsers())->toHaveCount(1)->not->toContain($hung)
        ->and($ended->get())->toBeNull();

    // Browser.close gets no answer; the browser is killed after 5 s.
    $directory = userDataDirectories();
    $chrome = Chrome::start(Worker::binary(), 30_000, $directory);
    posix_kill($chrome->pid(), $stop);
    $start = hrtime(true);
    $chrome->close();

    expect((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(4_900)->toBeLessThan(8_000)
        ->and(posix_kill($chrome->pid(), 0))->toBeFalse()
        ->and(entries($directory))->toBe([]);
});

it('names each rule of the browser process in the README with its peer, its source and one test that carries its id', function (): void {
    expectRules('The browser process', 'B', [2, 3, 4]);
});

it('speaks CDP to the browser of the version that .chrome-version pins, or to the Chromium of the system (C1)', function (): void {
    $own = (string) getenv(Installer::OWN_CHROME);
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());

    try {
        $product = Call::string($chrome->send('Browser.getVersion'), 'product');
    } finally {
        $chrome->close();
    }

    if ($own !== '') {
        preg_match('/\d+(\.\d+){3}/', (string) shell_exec(escapeshellarg($own).' --version'), $version);

        expect($version)->not->toBe([])
            ->and($product)->toMatch('/^(Headless)?Chrome\/'.preg_quote($version[0] ?? '', '/').'$/');

        return;
    }

    $pin = json_decode((string) file_get_contents(__DIR__.'/../../.chrome-version'), true, flags: JSON_THROW_ON_ERROR);

    assert(is_array($pin) && is_string($pin['version']));

    expect($product)->toBe('HeadlessChrome/'.$pin['version']);
});

it('keeps one browser for the tests of a worker, with a new context for each, and puts no axe-core into a page (C7)', function (): void {
    visit(site().'/index.html')->assertSee('Hello');
    $first = browsers();
    $chrome = workerChrome();
    $contexts = static function () use ($chrome): array {
        $ids = $chrome->send('Target.getBrowserContexts')['browserContextIds'] ?? [];
        assert(is_array($ids));

        return $ids;
    };
    $before = $contexts();
    // As after a test: its contexts close, the browser stays.
    Worker::reset();
    $between = $contexts();
    // The page opens at its first call, which is not a setting.
    $axe = visit(site().'/second.html')->script('typeof axe');

    expect($first)->toHaveCount(1)
        ->and(browsers())->toBe($first)
        ->and($before)->toHaveCount(1)
        ->and($between)->toBe([])
        ->and($contexts())->toHaveCount(1)->not->toBe($before)
        ->and($axe)->toBe('undefined')
        ->and(InitScript::get())->not->toContain('axe');
});

it('names each rule of the connection to the browser in the README with its peer, its source and one test that carries its id', function (): void {
    expectRules('The connection to the browser', 'C', [2]);
});

it('names the binary and its exit code when it ends before DevTools opens, and leaves no profile (C8)', function (): void {
    $directory = userDataDirectories();

    // Alpine has it only in /bin, macOS only in /usr/bin.
    $false = (string) (new ExecutableFinder)->find('false');

    expect(fn (): Chrome => Chrome::start($false, 30_000, $directory))
        ->toThrow(BrowserException::class, $false.' ended with exit code 1 before it responded on its DevTools pipe. Start it by hand with --headless --no-sandbox --dump-dom about:blank to read its output.')
        ->and(entries($directory))->toBe([]);
});

it('names the exit code of a browser that closes its pipe before it ends', function (): void {
    // Written at run time: the kernel closes the pipe 500 ms before the process reports its end. The
    // marker comes after the close.
    $directory = userDataDirectories();
    $binary = $directory.'/closes-then-exits';
    $marker = $directory.'/closed';
    file_put_contents($binary, "#!/bin/sh\nexec 3<&- 4>&-\ntouch ".escapeshellarg($marker)."\nsleep 0.5\nexit 3\n");
    chmod($binary, 0o755);

    // The start waits for the marker before its call, so the pipe is closed when the call goes out.
    [$output] = php(sprintf(<<<'CODE'
        const MARKER = %s;
        eval('namespace SorgeIt\PestPluginBrowserCdp\Cdp; function getmypid(): int|false { $deadline = hrtime(true) + 5_000_000_000; while (! is_file(\MARKER) && hrtime(true) < $deadline) { usleep(10_000); } return \getmypid(); }');

        try {
            SorgeIt\PestPluginBrowserCdp\Cdp\Chrome::start(%s, 30_000, %s);
        } catch (SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException $exception) {
            echo $exception->getMessage();
        }
        CODE, var_export($marker, true), var_export($binary, true), var_export($directory, true)));
    unlink($binary);
    unlink($marker);

    expect($output)->toStartWith($binary.' ended with exit code 3 before it responded on its DevTools pipe.')
        ->and(entries($directory))->toBe([]);
});

it('starts within its own timeout when the call timeout is short, also the browser of a worker', function (): void {
    $chrome = Playwright::usingTimeout(1, static fn (): Chrome => Chrome::start(Worker::binary(), 30_000, userDataDirectories()));

    expect($chrome->isRunning())->toBeTrue();

    $chrome->close();
    // The browser of the worker gets at least 30 s to start, whatever the timeout of the calls.
    Worker::close();
    Playwright::setTimeout(1);
    $worker = new ReflectionMethod(Worker::class, 'chrome')->invoke(null);

    expect($worker)->toBeInstanceOf(Chrome::class)
        ->and($worker instanceof Chrome && $worker->isRunning())->toBeTrue();
});

it('starts the browser with the switches of the profile Minimal by default, and keeps them', function (): void {
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());

    try {
        $arguments = Call::send($chrome->connection(), 'Browser.getBrowserCommandLine')['arguments'] ?? [];
    } finally {
        $chrome->close();
    }

    $minimal = array_map(static fn (Flag $flag): string => $flag->argument, new Minimal()->flags());

    expect($arguments)->toContain(...$minimal)
        ->and($chrome->arguments())->toBe($minimal)
        ->and($minimal)->toContain('--force-color-profile=srgb', '--hide-scrollbars', '--disable-renderer-backgrounding')
        ->not->toContain('--enable-unsafe-swiftshader')
        ->and(in_array('--no-sandbox', $minimal, true))->toBe(PHP_OS_FAMILY === 'Linux');
});

it('opens no DevTools port, so no other process can drive the browser', function (): void {
    $directory = userDataDirectories();
    $chrome = Chrome::start(Worker::binary(), 30_000, $directory);
    $profile = $directory.'/'.entries($directory)[0];

    try {
        $arguments = Call::send($chrome->connection(), 'Browser.getBrowserCommandLine')['arguments'] ?? [];
        assert(is_array($arguments));
        $lsof = new Process(['lsof', '-a', '-p', (string) $chrome->pid(), '-iTCP', '-sTCP:LISTEN']);
        $lsof->run();

        expect($arguments)->toContain('--remote-debugging-pipe')
            ->and(preg_grep('/^--remote-debugging-port/', $arguments))->toBe([])
            ->and(file_exists($profile.'/DevToolsActivePort'))->toBeFalse()
            ->and(trim($lsof->getOutput()))->toBe('');
    } finally {
        $chrome->close();
    }
})->skip(fn (): bool => (new ExecutableFinder)->find('lsof') === null, 'lsof is missing.');
