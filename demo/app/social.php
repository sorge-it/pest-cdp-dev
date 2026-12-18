<?php

declare(strict_types=1);

// The screen of the social preview, in the look of the reel: the hook as the longest and boldest
// line, then the median wall time and CPU time of each stack in 4 processes from
// output/measure.txt, the numbers of the README.

require __DIR__.'/medians.php';

/**
 * The wall time and the CPU time of one stack, bold in its color; with the change against the
 * original for this package.
 *
 * @param  array{tests: string, passed: bool, time: float, cpu: float, memory: int, left: string, runs: int, cpus: int, chrome: string}  $stack
 * @param  array{tests: string, passed: bool, time: float, cpu: float, memory: int, left: string, runs: int, cpus: int, chrome: string}|null  $original
 */
function numbers(array $stack, string $color, ?array $original = null): string
{
    $bold = static fn (string $text): string => "\033[1;".$color.'m'.$text."\033[0m";
    $change = static function (string $key) use ($stack, $original): string {
        $percent = $original === null ? null : percent($original[$key], $stack[$key]);

        return $percent === null ? '' : sprintf(' (%+.0f%%)', $percent);
    };

    return '⚡ Wall time '.$bold(sprintf('%.1f s', $stack['time']).$change('time'))
        .'   🔥 CPU time '.$bold(sprintf('%.1f s', $stack['cpu']).$change('cpu'));
}

$original = medians('original');
$cdp = medians('cdp');

// The preview shows the medians of runs that passed only, as check.php checks them.
if (! $original['passed'] || ! $cdp['passed'] || min($original['time'], $original['cpu'], $cdp['time'], $cdp['cpu']) <= 0) {
    fwrite(STDERR, "A run in output/measure.txt failed, or the file has no median for it: run make measure again.\n");

    exit(1);
}

// No cursor: the screenshot shows the output only. The first line of the screen stays empty: VHS
// hides it.
echo "\033[?25l\033[H\033[2J\n";
echo "  📦 \033[1;35mpest-plugin-browser-cdp\033[0m\033[1m: Pest browser tests without Node or Playwright\033[0m\n";
echo "  \033[2m# Replaces pest-plugin-browser 4.x and 5.x up to 5.3.x\033[0m\n\n";
echo "  pest-plugin-browser 5.3.0 + Playwright on Node, Chrome for Testing {$original['chrome']}\n";
echo '    '.numbers($original, '31')."\n\n";
echo "  pest-plugin-browser-cdp, no Node, Chrome for Testing {$cdp['chrome']}\n";
echo '    '.numbers($cdp, '32', $original)."\n\n";
echo "  \033[2m# The same ".(int) $cdp['tests']." tests in 4 processes, medians of {$cdp['runs']} runs\033[0m\n";
echo "  \033[2m# Docker with {$cdp['cpus']} CPUs, demo/output/measure.txt\033[0m\n";
