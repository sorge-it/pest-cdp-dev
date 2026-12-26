<?php

declare(strict_types=1);

// Runs in the container: starts PostgreSQL and Redis, runs the browser tests of the project once and
// writes the log, the JUnit report and the measurement to /output. Each argument after the name of
// the stack goes to Pest.

$stack = $argv[1];
$arguments = array_slice($argv, 2);
$processes = (int) (getenv('PROCESSES') ?: 4);
$limit = (int) (getenv('LIMIT') ?: 3600);
$tests = explode(' ', (string) getenv('TESTS'));

/**
 * The process and each process below it.
 *
 * @return list<int>
 */
function tree(int $root): array
{
    $children = [];

    foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
        // The name in brackets can hold spaces: the parent is the second field after it.
        if (preg_match('/^(\d+) \(.*\) \S+ (\d+)/s', (string) @file_get_contents($file), $match) === 1) {
            $children[(int) $match[2]][] = (int) $match[1];
        }
    }

    for ($tree = [$root], $i = 0; $i < count($tree); $i++) {
        array_push($tree, ...$children[$tree[$i]] ?? []);
    }

    return $tree;
}

/**
 * The memory of the processes in bytes. PSS counts a page that processes share once, split between
 * them.
 *
 * @param  list<int>  $pids
 */
function memory(array $pids): int
{
    $kilobytes = 0;

    foreach ($pids as $pid) {
        preg_match('/^Pss:\s+(\d+) kB/m', (string) @file_get_contents('/proc/'.$pid.'/smaps_rollup'), $match);
        $kilobytes += (int) ($match[1] ?? 0);
    }

    return $kilobytes * 1024;
}

/**
 * The CPU seconds of the container without those of this script.
 */
function cpu(): float
{
    preg_match('/^usage_usec (\d+)$/m', (string) file_get_contents('/sys/fs/cgroup/cpu.stat'), $usage);
    $own = getrusage();

    return $usage[1] / 1e6 - $own['ru_utime.tv_sec'] - $own['ru_stime.tv_sec'] - ($own['ru_utime.tv_usec'] + $own['ru_stime.tv_usec']) / 1e6;
}

// No fsync: the data is thrown away with the container.
passthru('pg_ctl --wait --log=/tmp/postgres.log --options="-c fsync=off -c max_connections=200 -c unix_socket_directories=/tmp" start > /dev/null', $failed);
passthru('redis-server --daemonize yes --save "" > /dev/null', $redisFailed);

if ($failed !== 0 || $redisFailed !== 0) {
    exit(2);
}

if (is_string($database = getenv('DATABASE'))) {
    passthru('createdb --host=127.0.0.1 --username=postgres '.escapeshellarg($database));
}

$command = [PHP_BINARY, 'vendor/bin/pest', ...$tests, ...$arguments, '--colors=never', '--log-junit', '/output/'.$stack.'.xml'];

if ($processes > 1) {
    array_push($command, '--parallel', '--processes='.$processes);
}

$log = '/output/'.$stack.'.log';
$cpu = cpu();
$start = hrtime(true);
$pest = proc_open($command, [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'a']], $pipes, '/project');
$root = proc_get_status($pest)['pid'];
$seen = [];
$peak = 0;

while (($status = proc_get_status($pest))['running']) {
    $tree = tree($root);
    $seen += array_fill_keys($tree, true);
    $peak = max($peak, memory($tree));

    if (hrtime(true) - $start > $limit * 1e9) {
        array_map(fn (int $pid) => posix_kill($pid, SIGKILL), $tree);
        file_put_contents($log, "\nStopped after $limit s.\n", FILE_APPEND);
    }

    // A sample costs CPU time that the tests then do not get.
    usleep(250_000);
}

$seconds = (hrtime(true) - $start) / 1e9;
$cpu = cpu() - $cpu;
usleep(500_000);
$left = [];

foreach (array_keys($seen) as $pid) {
    if (is_string($program = @readlink('/proc/'.$pid.'/exe'))) {
        $left[] = basename($program);
    }
}

$result = ['stack' => $stack, 'processes' => $processes, 'exit' => $status['exitcode'], 'seconds' => round($seconds, 1), 'cpu' => round($cpu, 1), 'megabytes' => round($peak / 1e6), 'left' => $left];
file_put_contents('/output/'.$stack.'.json', json_encode($result, JSON_THROW_ON_ERROR)."\n");
printf("%s: %.1f s, CPU %.1f s, memory %d MB, left after the run: %s\n", $stack, $seconds, $cpu, $peak / 1e6, implode(', ', $left) ?: 'nothing');
