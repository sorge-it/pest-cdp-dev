<?php

declare(strict_types=1);

// The screen of the social preview, in the look of the reel: the hook, then the medians of each
// stack in 4 processes from output/measure.txt, the numbers of the README.

require __DIR__.'/medians.php';

/**
 * The lines of one stack: the tests, the time and the CPU, the memory, what is left.
 *
 * @param  array{tests: string, passed: bool, time: float, cpu: float, memory: int, left: string, runs: int, cpus: int, chrome: string}  $stack
 * @return list<string>
 */
function lines(array $stack, string $color): array
{
    $bold = static fn (string $text): string => "\033[1;".$color.'m'.$text."\033[0m";

    return [
        ($stack['passed'] ? '✅' : '❌').' Tests: '.$stack['tests'],
        '⚡ Time '.$bold(sprintf('%.1f s', $stack['time'])).' · 🔥 CPU '.$bold(sprintf('%.1f s', $stack['cpu'])),
        '🧠 Memory '.$bold($stack['memory'].' MB'),
        ($stack['left'] === 'nothing' ? '✅' : '❌').' Left after the run: '.$stack['left'],
    ];
}

$original = medians('original');
$cdp = medians('cdp');

// No cursor: the screenshot shows the output only. The first line of the screen stays empty: VHS
// hides it.
echo "\033[?25l\033[H\033[2J\n";
echo "  📦 \033[1;35msorge-it/pest-plugin-browser-cdp\033[0m: Pest browser tests without Node or Playwright 🚀\n";
echo "  \033[2m# Replaces pest-plugin-browser 4.x and 5.x below 5.4, on PHP 8.4 or later,\033[0m\n";
echo "  \033[2m# for the methods built so far\033[0m\n\n";
echo "  pest-plugin-browser 5.3.0 + Playwright on Node, Chrome {$original['chrome']}, 100 tests in 4 processes\n";
echo '    '.implode("\n    ", lines($original, '31'))."\n\n";
echo "  \033[1mpest-plugin-browser-cdp\033[0m, Chrome {$cdp['chrome']}, no Node, the same tests\n";
echo '    '.implode("\n    ", lines($cdp, '32'))."\n\n";
echo "  \033[2m# Medians of {$cdp['runs']} runs, Docker with {$cdp['cpus']} CPUs, Debian 13 (/bin/sh is dash), demo/output/measure.txt\033[0m\n";
