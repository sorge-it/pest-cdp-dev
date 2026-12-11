<?php

declare(strict_types=1);

use SorgeIt\CdpBrowserInstaller\CommandLine;
use SorgeIt\CdpBrowserInstaller\Installer;
use SorgeIt\CdpBrowserInstaller\Libc;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use Symfony\Component\Process\Process;

/**
 * Writes a PHP script that records its process id and that of its parent in `$record` and then
 * waits; an executable one starts with a shebang line.
 */
function waiting(string $path, string $record, bool $executable = true): void
{
    file_put_contents($path, ($executable ? '#!'.PHP_BINARY."\n" : '').sprintf("<?php\nfile_put_contents(%s, getmypid().' '.posix_getppid());\nsleep(60);\n", var_export($record, true)));
    chmod($path, 0o755);
}

/**
 * The environment of the installer: with only the browser of the system set, it fails at once.
 *
 * @return array<string, string|false>
 */
function halfPair(bool $half): array
{
    return $half ? [Installer::OWN_CHROME => '/usr/bin/chromium', Installer::OWN_CHROMEDRIVER => false] : [];
}

function autoload(): string
{
    return dirname(__DIR__, 2).'/vendor/autoload.php';
}

function installScript(string $name): string
{
    return dirname(__DIR__, 2).'/src/Cdp/'.$name;
}

/**
 * Starts a test process that installs the pinned pair into an empty cache in the directory, with a
 * `curl` that records its id and that of its parent in `tool.pid` and then waits, as during a slow
 * download. To unpack, the cache holds the archive of the browser, and `zipinfo` or `unzip` waits
 * the same way; it answers only the check of its version. As a run that a terminal starts, the
 * test process leads its process group, which Ctrl+C reaches.
 *
 * @param  array<string, string>  $environment
 * @param  string  $before  PHP code that runs before the installer
 */
function downloading(string $directory, array $environment = [], string $before = '', string $tool = 'curl'): Process
{
    mkdir($directory.'/bin');
    mkdir($directory.'/cache');
    waiting($directory.'/bin/curl', $directory.'/tool.pid');

    if ($tool !== 'curl') {
        // The archive of the installed browser, at the same place in the empty cache.
        $browser = dirname(Worker::binary());
        $archive = dirname($browser).'/'.basename($browser).'.zip';
        $cached = $directory.'/cache/'.substr($archive, mb_strlen(dirname($browser, 3)) + 1);
        mkdir(dirname($cached), 0o755, true);
        copy($archive, $cached);
        // The check of the version: `unzip -v`, and `zipinfo` alone.
        $version = $tool === 'unzip' ? ['-v'] : [];
        $real = trim((string) shell_exec('command -v '.$tool));
        file_put_contents($directory.'/bin/'.$tool, sprintf("#!%s
<?php
if (array_slice(\$argv, 1) === %s) {
    passthru(%s, \$code);
    exit(\$code);
}
file_put_contents(%s, getmypid().' '.posix_getppid());
sleep(60);
", PHP_BINARY, var_export($version, true), var_export(implode(' ', array_map(escapeshellarg(...), [$real, ...$version])), true), var_export($directory.'/tool.pid', true)));
        chmod($directory.'/bin/'.$tool, 0o755);
    }

    $php = new Process([PHP_BINARY, '-r', sprintf('posix_setpgid(0, 0); require %s; '.$before.' try { echo %s::binary(); } catch (Throwable $throwable) { echo $throwable->getMessage(); }', var_export(autoload(), true), Worker::class)], dirname(__DIR__, 2), [
        'CDP_BROWSER_PATH' => $directory.'/cache',
        'PATH' => $directory.'/bin:'.getenv('PATH'),
        Installer::OWN_CHROME => false,
        Installer::OWN_CHROMEDRIVER => false,
        ...$environment,
    ], timeout: 60);
    $php->start();

    return $php;
}

/**
 * Stops the test process of `downloading()` and removes what it made in the directory.
 */
function stopDownloading(Process $php, string $directory): void
{
    $php->stop(0);
    removeTree($directory.'/bin');
    removeTree($directory.'/cache');

    if (is_file($directory.'/tool.pid')) {
        unlink($directory.'/tool.pid');
    }
}

it('ends each tool of the installer while it downloads or unpacks the pinned pair, once the test process or the installer ends, even by a signal to one of them alone', function (string $tool, string $target, int $signal, string $message): void {
    if (Libc::detect(new CommandLine)) {
        // On musl the installer refuses the pinned pair before any download.
        $this->markTestSkipped('The pinned pair has no build for musl.');
    }

    $directory = userDataDirectories();
    $php = downloading($directory, tool: $tool);

    try {
        expect(within(20, static fn (): bool => is_file($directory.'/tool.pid') && file_get_contents($directory.'/tool.pid') !== ''))->toBeTrue();
        [$curl, $installer] = array_map(intval(...), explode(' ', (string) file_get_contents($directory.'/tool.pid')));

        // The tool that waits is the one of the phase: an unpack downloads nothing.
        expect(posix_kill($curl, 0))->toBeTrue()
            ->and((string) shell_exec('ps -ww -o args= -p '.$curl))->toContain('/bin/'.$tool)
            ->and(posix_kill(match ($target) {
                'php' => (int) $php->getPid(),
                'group' => -(int) $php->getPid(),
                default => $installer,
            }, $signal))->toBeTrue()
            ->and(within(5, static fn (): bool => ! posix_kill($curl, 0)))->toBeTrue()
            ->and((string) shell_exec('ps -A -ww -o args='))->not->toContain($directory);

        if ($message !== '') {
            $php->wait();

            expect($php->getOutput())->toBe($message);
        }
    } finally {
        stopDownloading($php, $directory);
    }

    // The POSIX numbers: the constants exist only with ext-pcntl.
})->with([
    'curl, SIGTERM to PHP alone' => ['curl', 'php', 15, ''],
    'curl, SIGKILL to PHP alone' => ['curl', 'php', 9, ''],
    // As a time limit that ends a run.
    'curl, SIGKILL to the process group of PHP' => ['curl', 'group', 9, ''],
    // Ctrl+C: the installer leads a group of its own, which the SIGINT does not reach.
    'curl, SIGINT to the process group of PHP' => ['curl', 'group', 2, ''],
    // As with the OOM killer: the installer ends alone, and PHP goes on.
    'curl, SIGKILL to the installer alone' => ['curl', 'installer', 9, 'The installer of the browser ended by signal 9.'],
    'zipinfo, SIGTERM to PHP alone' => ['zipinfo', 'php', 15, ''],
    'zipinfo, SIGINT to the process group of PHP' => ['zipinfo', 'group', 2, ''],
    'unzip, SIGTERM to PHP alone' => ['unzip', 'php', 15, ''],
    'unzip, SIGINT to the process group of PHP' => ['unzip', 'group', 2, ''],
    'unzip, SIGKILL to the installer alone' => ['unzip', 'installer', 9, 'The installer of the browser ended by signal 9.'],
]);

it('sends no start to the installer before it and its watchdog lead their own sessions', function (string $late, string $target, int $signal): void {
    if (Libc::detect(new CommandLine)) {
        $this->markTestSkipped('The pinned pair has no build for musl.');
    }

    $directory = userDataDirectories();
    // A script that starts late: a signal before it leaves the group of the test process.
    file_put_contents($directory.'/late.php', sprintf("<?php\nif (str_ends_with(\$_SERVER['SCRIPT_FILENAME'] ?? '', %s)) {\n    usleep(1_000_000);\n}\n", var_export('/'.$late, true)));
    file_put_contents($directory.'/late.ini', 'auto_prepend_file='.$directory.'/late.php');
    $php = downloading($directory, ['PHP_INI_SCAN_DIR' => PATH_SEPARATOR.$directory]);

    try {
        usleep(400_000);

        expect(posix_kill($target === 'group' ? -(int) $php->getPid() : (int) $php->getPid(), $signal))->toBeTrue();

        // After the late start: a curl that runs then runs unwatched.
        usleep(2_100_000);

        expect(within(5, static fn (): bool => ! str_contains((string) shell_exec('ps -A -ww -o args='), $directory.'/bin/curl')))->toBeTrue();
    } finally {
        stopDownloading($php, $directory);
        unlink($directory.'/late.php');
        unlink($directory.'/late.ini');
    }
})->with([
    // Ctrl+C would end the watchdog with the test process.
    'a late watchdog and Ctrl+C' => ['watchdog.php', 'group', 2],
    // The watchdog would find no group of the installer yet, and end.
    'a late installer and a SIGTERM to PHP alone' => ['install-pair.php', 'php', 15],
]);

it('prints the path of the browser on a line of its own, or ends with exit code 1 and the message of the installer', function (bool $half, string $expected, int $code): void {
    // The path comes on a line of its own.
    $expected = $expected === 'path' ? "\n".Worker::binary() : $expected;

    // The script that the test process runs, with the test process as its parent.
    [$output, $exit] = php(sprintf('$argv = ["install.php", %d, %s]; require %s;', posix_getpid(), var_export(autoload(), true), var_export(installScript('install.php'), true)), halfPair($half));

    expect($exit)->toBe($code)
        ->and($code === 0 ? $output : mb_substr($output, 0, mb_strlen($expected)))->toBe($expected);
})->with([
    'the pair' => [false, 'path', 0],
    'a failure' => [true, 'CDP_BROWSER_CHROME is set, but CDP_BROWSER_CHROMEDRIVER is not.', 1],
]);

it('takes the last line as the path, and names an installer that ends by a signal, without a message or without a path', function (string $directive, string $script, string $expected): void {
    $directory = userDataDirectories();
    // A setting that only the processes of the installer read: the test process has read its settings before the putenv().
    file_put_contents($directory.'/script.php', $script);
    file_put_contents($directory.'/script.ini', $directive.'='.$directory.'/script.php');

    try {
        [$output] = php(sprintf('putenv(%s); try { echo %s::binary(); } catch (SorgeIt\CdpBrowserInstaller\InstallerException $exception) { echo $exception->getMessage(); }', var_export('PHP_INI_SCAN_DIR='.PATH_SEPARATOR.$directory, true), Worker::class));

        expect($output)->toBe($expected === 'path' ? Worker::binary() : $expected);
    } finally {
        unlink($directory.'/script.php');
        unlink($directory.'/script.ini');
    }
})->with([
    'a notice before the path' => ['auto_prepend_file', "<?php echo \"A notice of PHP\\n\";\n", 'path'],
    'an output after the path' => ['auto_append_file', "<?php echo '[appended]';\n", 'path'],
    'a shutdown function after the path' => ['auto_prepend_file', "<?php\nif (str_ends_with(\$_SERVER['SCRIPT_FILENAME'] ?? '', '/install-pair.php')) {\n    register_shutdown_function(static function (): void {\n        echo '[shutdown]';\n    });\n}\n", 'path'],
    'an end without a message' => ['auto_prepend_file', "<?php exit(3);\n", 'The installer of the browser ended with exit code 3.'],
    'an end without a path' => ['auto_prepend_file', "<?php exit;\n", 'The installer of the browser ended without a path.'],
    // A signal to `install.php` itself, as Ctrl+C under Pest, which goes on after it.
    'a signal' => ['auto_prepend_file', "<?php\nif (str_ends_with(\$_SERVER['SCRIPT_FILENAME'] ?? '', '/install.php')) {\n    posix_kill(posix_getpid(), 9);\n}\n", 'The installer of the browser ended by signal 9.'],
]);

it('returns the path only after the watchdog of the installer has ended', function (): void {
    $directory = userDataDirectories();
    // A watchdog that records its id and ends late: before the fix, it still ran beside the browser.
    file_put_contents($directory.'/late.php', sprintf("<?php\nif (str_ends_with(\$_SERVER['SCRIPT_FILENAME'] ?? '', '/watchdog.php')) {\n    file_put_contents(%s, getmypid());\n    register_shutdown_function(static fn () => usleep(500_000));\n}\n", var_export($directory.'/watchdog.pid', true)));
    file_put_contents($directory.'/late.ini', 'auto_prepend_file='.$directory.'/late.php');

    try {
        [$output] = php(sprintf('putenv(%s); %s::binary(); echo posix_kill((int) file_get_contents(%s), 0) ? "running" : "ended";', var_export('PHP_INI_SCAN_DIR='.PATH_SEPARATOR.$directory, true), Worker::class, var_export($directory.'/watchdog.pid', true)));

        expect($output)->toBe('ended');
    } finally {
        unlink($directory.'/late.php');
        unlink($directory.'/late.ini');
        unlink($directory.'/watchdog.pid');
    }
});

it('gives the installer and its tools no socket of the test process', function (): void {
    if (Libc::detect(new CommandLine)) {
        $this->markTestSkipped('The pinned pair has no build for musl.');
    }

    $directory = userDataDirectories();
    // A server of the test process that listens while the installer downloads, as the server of the app does.
    $php = downloading($directory, before: sprintf('$listener = stream_socket_server("tcp://127.0.0.1:0"); file_put_contents(%s, stream_socket_get_name($listener, false));', var_export($directory.'/address', true)));

    try {
        expect(within(20, static fn (): bool => is_file($directory.'/tool.pid') && file_get_contents($directory.'/tool.pid') !== ''))->toBeTrue();
        [$curl, $installer] = array_map(intval(...), explode(' ', (string) file_get_contents($directory.'/tool.pid')));
        $script = (int) trim((string) shell_exec('ps -o ppid= -p '.$installer));
        $port = ':'.explode(':', (string) file_get_contents($directory.'/address'))[1];
        $sockets = static fn (string $pids): string => (string) shell_exec('lsof -a -n -P -i TCP -p '.$pids.' 2>/dev/null');

        // The test process holds the listener, and no process of the installer does.
        expect($sockets((string) $php->getPid()))->toContain($port)
            ->and($sockets(implode(',', [$curl, $installer, $script, ...children($script)])))->not->toContain($port);
    } finally {
        stopDownloading($php, $directory);
        unlink($directory.'/address');
    }
});

it('leads a process group of its own and, once its watchdog runs, prints the path of the browser or the message of the installer', function (bool $half, ?string $input, string $expected, int $code): void {
    // The path comes on a line of its own.
    $expected = $expected === 'path' ? "\n".Worker::binary() : $expected;

    [$output, $exit] = php(sprintf('$argv = ["install-pair.php", %s]; require %s;', var_export(autoload(), true), var_export(installScript('install-pair.php'), true)), halfPair($half), input: $input);

    expect($exit)->toBe($code)
        ->and($code === 0 ? $output : mb_substr($output, 0, mb_strlen($expected)))->toBe($expected);
})->with([
    'the pair' => [false, "start\n", 'path', 0],
    'a failure' => [true, "start\n", 'CDP_BROWSER_CHROME is set, but CDP_BROWSER_CHROMEDRIVER is not.', 1],
    // `install.php` closes the input without the line when the watchdog does not start.
    'no watchdog' => [false, null, '', 1],
]);

it('ends at once when the test process is gone, and its watchdog ends the installer with its group', function (): void {
    $directory = userDataDirectories();
    // As the autoloader, a script that waits: the installer runs until the watchdog ends it.
    waiting($directory.'/autoload.php', $directory.'/pair.pid', executable: false);
    $start = hrtime(true);

    // A parent id that is not the parent of the script: the test process has ended.
    [$output, $code] = php(sprintf('$argv = ["install.php", 1, %s]; require %s;', var_export($directory.'/autoload.php', true), var_export(installScript('install.php'), true)));

    try {
        // The installer has the path of its autoloader as its argument; the watchdog may end it
        // before the script writes its id.
        expect([$output, $code])->toBe(['', 1])
            ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(5_000)
            ->and(within(5, static fn (): bool => ! str_contains((string) shell_exec('ps -A -ww -o args='), $directory)))->toBeTrue();
    } finally {
        unlink($directory.'/autoload.php');

        if (is_file($directory.'/pair.pid')) {
            unlink($directory.'/pair.pid');
        }
    }
});

it('names an installer that does not start', function (string $code, int $exit): void {
    // The installer runs on PHP_BINARY: a copy of PHP that the process removes before the start.
    [$binary, $copies] = phpCopy();

    try {
        expect(php('unlink(PHP_BINARY); '.$code, [Installer::OWN_CHROME => false, Installer::OWN_CHROMEDRIVER => false], binary: $binary))
            ->toBe(['The installer of the browser did not start.', $exit]);
    } finally {
        removeTree($copies);
    }
})->with([
    'from the test process' => ['try { '.Worker::class.'::binary(); } catch (SorgeIt\CdpBrowserInstaller\InstallerException $exception) { echo $exception->getMessage(); }', 0],
    'from its script' => [sprintf('$argv = ["install.php", posix_getppid(), %s]; require %s;', var_export(autoload(), true), var_export(installScript('install.php'), true)), 1],
]);
