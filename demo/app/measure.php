<?php

declare(strict_types=1);

// The numbers of the README: the versions, the runs of each stack in 1 and in 4 processes with
// median and range, and how long the Node server lives on after Pest. `make -C demo measure`
// writes output/measure.txt. RUNS in the environment sets the number of runs, 5 by default.

const PROGRAMS = ['Chrome', 'Node', 'PHP'];

/**
 * The version of a package that Composer installed for the stack.
 */
function package(string $stack, string $name): string
{
    /** @var array{packages: list<array{name: string, version: string}>} $installed */
    $installed = json_decode((string) file_get_contents(__DIR__.'/'.$stack.'/vendor/composer/installed.json'), true);

    foreach ($installed['packages'] as $package) {
        if ($package['name'] === $name) {
            return $package['version'];
        }
    }

    return 'not installed';
}

/**
 * The CPU time of the container in seconds, from its cgroup: each process counts, including one
 * that lives for less than one sampling interval of run.php.
 */
function container(): float
{
    if (preg_match('/^usage_usec (\d+)$/m', (string) @file_get_contents('/sys/fs/cgroup/cpu.stat'), $usage) !== 1) {
        fwrite(STDERR, "No /sys/fs/cgroup/cpu.stat: the CPU time of the container needs cgroup v2.\n");
        exit(1);
    }

    return (int) $usage[1] / 1e6;
}

function command(string $command, string $directory = __DIR__): string
{
    return trim((string) shell_exec('cd '.escapeshellarg($directory).' && '.$command.' 2>&1'));
}

/**
 * @param  list<float>  $values
 */
function median(array $values): float
{
    sort($values);
    $middle = intdiv(count($values), 2);

    // An even number of runs has two middle values: the median is their mean.
    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

/**
 * @param  list<float>  $values
 */
function summary(array $values, string $unit, string $format): string
{
    return sprintf($format.' %s (%s to %s %s)', median($values), $unit, sprintf($format, min($values)), sprintf($format, max($values)), $unit);
}

/**
 * The PIDs of the Playwright servers that run.
 *
 * @return list<int>
 */
function playwrightServers(): array
{
    $pids = [];

    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        if (str_contains(str_replace("\0", ' ', (string) @file_get_contents($file)), 'playwright run-server')) {
            $pids[] = (int) basename(dirname($file));
        }
    }

    return $pids;
}

$repeats = filter_var(getenv('RUNS') === false ? '5' : getenv('RUNS'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if ($repeats === false) {
    fwrite(STDERR, "RUNS must be a whole number of 1 or more.\n");
    exit(2);
}

$playwrightChrome = glob(__DIR__.'/.cache/ms-playwright/chromium_headless_shell-*/*/{headless_shell,chrome-headless-shell}', GLOB_BRACE)[0] ?? '';
$cdpChrome = command('vendor/bin/cdp-browser path chrome-headless-shell', __DIR__.'/cdp');
$cpus = trim((string) @file_get_contents('/sys/fs/cgroup/cpu.max'));

$playwrightVersion = command(escapeshellarg($playwrightChrome).' --version');
$cdpVersion = command(escapeshellarg($cdpChrome).' --version');

// The README compares both stacks on the same Chrome: a new Playwright brings a new one, and
// cdp/.chrome-version has to follow it.
if ($playwrightVersion !== $cdpVersion) {
    fwrite(STDERR, "The stacks run different Chromes: {$playwrightVersion} with Playwright, {$cdpVersion} with this package. Set cdp/.chrome-version to the Chrome of Playwright and run make install.\n");
    exit(2);
}

echo '# Measured on ', gmdate('Y-m-d H:i'), " UTC\n\n";
echo 'System:      ', command('. /etc/os-release && echo "$PRETTY_NAME"'), ', ', php_uname('m'), ', /bin/sh is ', command('readlink -f /bin/sh'), ', cpu.max ', $cpus, "\n";
echo 'PHP:         ', PHP_VERSION, "\n";
echo 'original:    pestphp/pest ', package('original', 'pestphp/pest'), ', pestphp/pest-plugin-browser ', package('original', 'pestphp/pest-plugin-browser');
echo ', playwright ', command('node -p "require(\'./node_modules/playwright/package.json\').version"', __DIR__.'/original'), ', Node ', command('node --version'), "\n";
echo '             ', $playwrightVersion, "\n";
// The last commit that changed the files of the package that the demo installs: it survives a
// squash merge of a change to the demo or the docs alone. Changes to these files that are not
// committed add "with changes".
$git = 'git -c safe.directory=* -C '.escapeshellarg(dirname(__DIR__, 2));
$installed = ' -- src composer.json';
$commit = command($git.' log -1 --format=%H'.$installed).(command($git.' status --porcelain'.$installed) === '' ? '' : ' with changes');
echo 'cdp:         pestphp/pest ', package('cdp', 'pestphp/pest'), ', sorge-it/pest-plugin-browser-cdp at ', $commit, "\n";
echo '             ', $cdpVersion, "\n\n";

// Each stack in 1 Pest process and in 4; the reel runs 4.
$configs = ['original, 1 process' => 'original', 'cdp, 1 process' => 'cdp', 'original, 4 processes' => 'original --processes=4', 'cdp, 4 processes' => 'cdp --processes=4'];
$results = array_fill_keys(array_keys($configs), []);

for ($run = 1; $run <= $repeats; $run++) {
    foreach ($configs as $config => $arguments) {
        // The load of the machine that runs Docker over 1, 5 and 15 minutes, read before the run, so
        // it includes the run before it.
        $load = implode(' ', array_slice(explode(' ', (string) file_get_contents('/proc/loadavg')), 0, 3));
        $before = container();
        exec('php run.php '.$arguments.' 2>&1', $output);
        // The CPU time of the run: that of the container, without run.php and the shop.
        /** @var array{overhead: float} $overhead */
        $overhead = json_decode((string) file_get_contents(__DIR__.'/../output/run-'.strtok($arguments, ' ').'.json'), true);
        $total = container() - $before - $overhead['overhead'];
        // The last five lines of run.php: the tests, the time, the CPU, the memory, what is left.
        $lines = array_slice(array_filter($output, static fn (string $line): bool => trim($line) !== ''), -5);
        $line = (string) preg_replace(['/\033\[[0-9;]*m/', '/\s+/'], ['', ' '], trim(implode(' · ', array_map(trim(...), $lines))));
        $output = [];
        echo sprintf('Run %d %-21s load %s · ', $run, $config, $load), $line, sprintf(' · CPU of the container %.1f s', $total), "\n";

        preg_match('/Time ([\d.]+) s/', $line, $time);
        preg_match('/Memory (\d+) MB/', $line, $memory);
        $result = ['time' => (float) ($time[1] ?? 0), 'memory' => (float) ($memory[1] ?? 0), 'cpu' => $total];

        foreach (PROGRAMS as $program) {
            $result[$program] = preg_match('/'.$program.' (\d+) MB/', $line, $part) === 1 ? (float) $part[1] : 0.0;
            $result[$program.' CPU'] = preg_match('/'.$program.' ([\d.]+) s/', $line, $part) === 1 ? (float) $part[1] : 0.0;
        }

        $results[$config][] = $result;
    }
}

echo "\nMedian (range) of ", $repeats, " runs:\n";

foreach ($results as $config => $runs) {
    echo sprintf('%-21s ', $config), 'time ', summary(array_column($runs, 'time'), 's', '%.1f'), ', CPU of the container ', summary(array_column($runs, 'cpu'), 's', '%.1f'), ', memory ', summary(array_column($runs, 'memory'), 'MB', '%.0f');

    foreach (PROGRAMS as $program) {
        if (max(array_column($runs, $program)) > 0) {
            echo ', ', $program, ' sampled ', summary(array_column($runs, $program.' CPU'), 's', '%.1f'), ' and ', summary(array_column($runs, $program), 'MB', '%.0f');
        }
    }

    echo "\n";
}

// One more run of the original, without run.php, which ends what is left: the Node server is
// checked after Pest has ended, then ended here.
$shop = proc_open([PHP_BINARY, '-S', '127.0.0.1:8123', 'site/router.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $unused, __DIR__);
usleep(500_000);
command('php vendor/bin/pest', __DIR__.'/original');
$ended = microtime(true);
echo "\nThe Node server after Pest has ended:\n";

foreach ([1, 5, 30] as $after) {
    usleep((int) (($ended + $after - microtime(true)) * 1_000_000));
    echo sprintf('  after %2d s: %s', $after, playwrightServers() === [] ? 'ended' : 'runs'), "\n";
}

foreach (playwrightServers() as $pid) {
    posix_kill($pid, 9);
}

proc_terminate($shop);
proc_close($shop);
