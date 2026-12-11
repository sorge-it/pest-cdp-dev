<?php

declare(strict_types=1);

// The medians in 4 processes from output/measure.txt, as in the README. The last beat of the reel
// and the social preview show them, because a run under VHS shares the CPUs with the recording.

/**
 * The medians of one stack in 4 processes, and whether each of its runs passed.
 *
 * @return array{tests: string, passed: bool, time: float, cpu: float, memory: int, left: string, runs: int, cpus: int, chrome: string}
 */
function medians(string $stack): array
{
    $measured = (string) file_get_contents(__DIR__.'/../output/measure.txt');
    $config = preg_quote($stack.', 4 processes', '/');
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
