<?php

declare(strict_types=1);

// Runs the tests of one stack, `original` or `cdp`, and prints the test result, wall time, CPU time
// and memory. The memory is the peak of the sum of the PSS of Pest and each process below it: PHP,
// Node and the browser. PSS counts a page that processes share once, split between them.

const SHOP = '127.0.0.1:8123';
const SAMPLE = 20_000; // microseconds between two samples

$stack = $argv[1] ?? '';
$processes = 1;

foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--processes=([1-9]\d*)$/', $argument, $match) === 1) {
        $processes = (int) $match[1];
    }
}

if (! in_array($stack, ['original', 'cdp'], true)) {
    fwrite(STDERR, "Usage: php run.php original|cdp [--processes=N]\n");
    exit(2);
}

/**
 * The parent of each process.
 *
 * @return array<int, int>
 */
function parents(): array
{
    $parents = [];

    foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
        $stat = @file_get_contents($file);

        // The name in brackets can hold spaces: the parent is the second field after it.
        if (is_string($stat) && preg_match('/^(\d+) \(.*\) \S+ (\d+)/s', $stat, $match) === 1) {
            $parents[(int) $match[1]] = (int) $match[2];
        }
    }

    return $parents;
}

/**
 * The process and each process below it.
 *
 * @return list<int>
 */
function tree(int $root): array
{
    $parents = parents();
    $tree = [$root];

    for ($i = 0; $i < count($tree); $i++) {
        foreach ($parents as $pid => $parent) {
            if ($parent === $tree[$i]) {
                $tree[] = $pid;
            }
        }
    }

    return $tree;
}

/**
 * The program of a process: PHP, Node, Chrome, or the name of its executable; empty when it has
 * ended. The executable before comm: Node 24 names its main thread, and so comm, MainThread. With
 * $executableOnly, empty also when the executable cannot be read, as for a zombie.
 */
function program(int $pid, bool $executableOnly = false): string
{
    // A zombie has no executable left, and a replaced one ends in " (deleted)": then comm.
    $exe = @readlink('/proc/'.$pid.'/exe');

    if ($exe === false && $executableOnly) {
        return '';
    }

    $name = $exe === false
        ? trim((string) @file_get_contents('/proc/'.$pid.'/comm'))
        : basename(preg_replace('/ \(deleted\)$/', '', $exe));

    return match (true) {
        str_starts_with($name, 'php') => 'PHP',
        $name === 'node' => 'Node',
        str_contains($name, 'chrome'), str_contains($name, 'headless') => 'Chrome',
        default => $name,
    };
}

/**
 * The PSS of a process in bytes, 0 when it has ended.
 */
function pss(int $pid): int
{
    $rollup = (string) @file_get_contents('/proc/'.$pid.'/smaps_rollup');

    return preg_match('/^Pss:\s+(\d+) kB/m', $rollup, $match) === 1 ? (int) $match[1] * 1024 : 0;
}

/**
 * The CPU time of a process in clock ticks, user and system, 0 when it has ended. Linux counts
 * 100 ticks per second for /proc.
 */
function ticks(int $pid): int
{
    $stat = (string) @file_get_contents('/proc/'.$pid.'/stat');
    $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));

    return (int) ($fields[11] ?? 0) + (int) ($fields[12] ?? 0);
}

function megabytes(int $bytes): string
{
    return sprintf('%d MB', round($bytes / 1_000_000));
}

$shop = proc_open([PHP_BINARY, '-S', SHOP, 'site/router.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $unused, __DIR__);
$shopPid = proc_get_status($shop)['pid'];

while (! is_resource(@fsockopen('tcp://'.SHOP))) {
    usleep(10_000);
}

// The reel shows one line for the tests; the whole output of Pest goes to output/, which git
// ignores, as each run writes it again.
$log = __DIR__.'/../output/pest-'.$stack.'.log';
echo '  ⏳ Pest runs the browser tests', $processes > 1 ? ' in '.$processes.' processes' : '', " …\n";
$started = hrtime(true);
$parallel = $processes > 1 ? ['--parallel', '--processes='.$processes] : [];
$pest = proc_open([PHP_BINARY, 'vendor/bin/pest', '--compact', '--colors=never', ...$parallel], [STDIN, ['file', $log, 'w'], ['file', $log, 'a']], $unused, __DIR__.'/'.$stack);
$root = proc_get_status($pest)['pid'];
$peak = 0;
$atPeak = [];
$seen = [];
// The CPU time last read for each process, and its program. The CPU time of a process after its
// last sample is lost, and a process that starts and ends between two samples is not counted.
$cpu = [];
$names = [];

while (proc_get_status($pest)['running']) {
    $sum = 0;
    $programs = [];

    foreach (tree($root) as $pid) {
        $seen[$pid] = true;
        $cpu[$pid] = max($cpu[$pid] ?? 0, ticks($pid));
        // The executable names a process, the last one read: until its exec, a child runs the
        // program of its parent. Without it, as for a zombie, comm names only a process that has
        // no name yet: comm of Node 24 is MainThread.
        $name = program($pid, true);
        $names[$pid] = $name !== '' ? $name : (($names[$pid] ?? '') !== '' ? $names[$pid] : program($pid));
        $bytes = pss($pid);
        $sum += $bytes;
        $programs[$names[$pid]] = ($programs[$names[$pid]] ?? 0) + $bytes;
    }

    if ($sum > $peak) {
        $peak = $sum;
        $atPeak = $programs;
    }

    usleep(SAMPLE);
}

$seconds = (hrtime(true) - $started) / 1e9;
$exit = proc_close($pest);
$shopTicks = ticks($shopPid);
proc_terminate($shop);
proc_close($shop);

// A process of the run that lives on after Pest, such as a server that was not stopped.
usleep(500_000);
unset($seen[$root]);
$left = [];

foreach (array_keys($seen) as $pid) {
    if (file_exists('/proc/'.$pid)) {
        $cpu[$pid] = max($cpu[$pid] ?? 0, ticks($pid));
        // The executable now, as the process may have run exec after its last sample.
        $names[$pid] = program($pid, true) ?: (($names[$pid] ?? '') !== '' ? $names[$pid] : program($pid));
        $left[] = $names[$pid];
        posix_kill($pid, 9);
    }
}

$time = sprintf('%.1f', $seconds);
$cpuTime = sprintf('%.1f', array_sum($cpu) / 100);
$cpuOf = [];

foreach ($cpu as $pid => $ticks) {
    $cpuOf[$names[$pid] ?? ''] = ($cpuOf[$names[$pid] ?? ''] ?? 0) + $ticks;
}

arsort($cpuOf);
$cpuParts = [];

foreach ($cpuOf as $program => $ticks) {
    if ($ticks >= 10 && $program !== '') {
        $cpuParts[] = sprintf('%s %.1f s', $program, $ticks / 100);
    }
}

arsort($atPeak);
$parts = [];

foreach ($atPeak as $program => $bytes) {
    // A process that ended while it was read has no name left.
    if ($bytes >= 1_000_000 && $program !== '') {
        $parts[] = $program.' '.megabytes($bytes);
    }
}

// Green for this package, red for the original, as the reel of the README shows them.
$color = $stack === 'cdp' ? '32' : '31';
preg_match('/Tests:\s+(.+)/', (string) file_get_contents($log), $tests);
echo '  ', $exit === 0 ? '✅' : '❌', ' Tests: ', trim($tests[1] ?? 'no result, see '.basename($log)), "\n";

// The same four lines for each stack, each short enough not to wrap in the reel.
printf(
    "  ⚡ Time \033[1;%sm%s s\033[0m\n  🔥 CPU sampled \033[1;%sm%s s\033[0m (%s)\n  🧠 Memory \033[1;%sm%s\033[0m (%s)\n  %s Left after the run: %s\n",
    $color,
    $time,
    $color,
    $cpuTime,
    implode(', ', $cpuParts),
    $color,
    megabytes($peak),
    implode(', ', $parts),
    $left === [] ? '✅' : '❌',
    $left === [] ? 'nothing' : implode(', ', $left),
);
echo "\n";

// For measure.php, which reads the CPU time of the container: the part that is not of the tests,
// the CPU time of this script and of the shop.
$self = getrusage();
file_put_contents(__DIR__.'/../output/run-'.$stack.'.json', json_encode([
    'overhead' => $self['ru_utime.tv_sec'] + $self['ru_stime.tv_sec'] + ($self['ru_utime.tv_usec'] + $self['ru_stime.tv_usec']) / 1e6 + $shopTicks / 100,
], JSON_PRETTY_PRINT)."\n");

exit($exit === -1 ? 1 : $exit);
