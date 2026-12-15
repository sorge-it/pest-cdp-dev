<?php

declare(strict_types=1);

// The medians from output/measure.txt, as in the README. The last beat of the reel and the social
// preview show those in 4 processes, because a run under VHS shares the CPUs with the recording;
// check.php compares those in 1 and in 4.

/**
 * The configuration of a run, as output/measure.txt names it.
 */
function processes(int $processes): string
{
    return $processes.($processes === 1 ? ' process' : ' processes');
}

/**
 * The change from the original to this package in percent; null without a median of the original.
 */
function percent(float $original, float $cdp): ?float
{
    return $original <= 0 ? null : ($cdp - $original) / $original * 100;
}

/**
 * The medians of one stack in 1 or in 4 processes, and whether each of its runs passed.
 *
 * @return array{tests: string, passed: bool, time: float, cpu: float, memory: int, left: string, runs: int, cpus: int, chrome: string}
 */
function medians(string $stack, int $processes = 4): array
{
    $measured = (string) file_get_contents(__DIR__.'/../output/measure.txt');
    $config = preg_quote($stack.', '.processes($processes), '/');
    preg_match_all('/^Run \d+ '.$config.' .*$/m', $measured, $runs);
    preg_match('/^'.$config.' +time ([\d.]+) s .*?, CPU of the container ([\d.]+) s .*?, memory (\d+) MB .*$/m', $measured, $median);
    preg_match('/Tests: ([^·(]+)/u', $runs[0][0] ?? '', $tests);
    preg_match('/Left after the run: ([^·]+)/u', $runs[0][0] ?? '', $left);
    preg_match('/^Median \(range\) of (\d+) runs/m', $measured, $count);
    preg_match('/cpu\.max (\d+) (\d+)/', $measured, $cpus);
    // The version of Chrome of each stack, in the order of the header: the original first.
    preg_match_all('/Chrome for Testing (\d+)\./', $measured, $chrome);

    return [
        'tests' => trim($tests[1] ?? 'no result'),
        'passed' => $runs[0] !== [] && array_filter($runs[0], static fn (string $run): bool => ! str_contains($run, '✅ Tests:')) === [],
        'time' => (float) ($median[1] ?? 0),
        'cpu' => (float) ($median[2] ?? 0),
        'memory' => (int) ($median[3] ?? 0),
        'left' => trim($left[1] ?? '?'),
        'runs' => (int) ($count[1] ?? 0),
        'cpus' => isset($cpus[2]) ? intdiv((int) $cpus[1], (int) $cpus[2]) : 0,
        'chrome' => $chrome[1][$stack === 'original' ? 0 : 1] ?? '?',
    ];
}
