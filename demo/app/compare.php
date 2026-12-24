<?php

declare(strict_types=1);

// The last beat of the reel: both stacks side by side, with the medians of output/measure.txt. The
// two runs of the reel shared the CPUs with the recording.

require __DIR__.'/medians.php';

function change(float $original, float $cdp): string
{
    $percent = percent($original, $cdp);

    if ($percent === null) {
        return '';
    }

    $change = (int) round($percent);

    // Green when this package needs less, red when it needs more.
    return sprintf("\033[1;%sm%+d%%\033[0m", $change > 0 ? '31' : '32', $change);
}

/**
 * The text padded to the columns it takes in the terminal: mb_strwidth() counts an emoji as two.
 */
function pad(string $text, int $columns): string
{
    return $text.str_repeat(' ', max(0, $columns - mb_strwidth($text)));
}

/**
 * One row: the label, the original in red, this package in green, and the change. A row without
 * colors shows what is the same in both.
 */
function row(string $label, string $original, string $cdp, string $change = '', bool $colors = true): string
{
    [$red, $green, $reset] = $colors ? ["\033[31m", "\033[32m", "\033[0m"] : ['', '', ''];

    return '  '.pad($label, 22).$red.pad($original, 26).$reset.$green.pad($cdp, 24).$reset.$change."\n";
}

$original = medians('original');
$cdp = medians('cdp');

echo "  📦 \033[1;35mpest-plugin-browser-cdp\033[0m: the same 100 tests, 4 processes, no Node\n";
echo "  \033[2m# Medians of {$cdp['runs']} runs outside this recording, Docker with {$cdp['cpus']} CPUs,\033[0m\n";
echo "  \033[2m# Debian 13, where /bin/sh is dash, Chrome for Testing {$cdp['chrome']} in both\033[0m\n\n";
echo '  ', pad('', 22), "\033[1m", pad('pest-plugin-browser 5.3.0', 26), pad('pest-plugin-browser-cdp', 24), "\033[0m\n";
echo '  ', pad('', 22), "\033[2m", pad('Playwright on Node', 26), pad('no Node', 24), "\033[0m\n";
echo '  ', str_repeat('─', 76), "\n";
echo row($original['passed'] && $cdp['passed'] ? '✅ Tests' : '❌ Tests', $original['tests'], $cdp['tests'], colors: false);
echo row('⚡ Wall time', sprintf('%.1f s', $original['time']), sprintf('%.1f s', $cdp['time']), change($original['time'], $cdp['time']));
echo row('🔥 CPU time', sprintf('%.1f s', $original['cpu']), sprintf('%.1f s', $cdp['cpu']), change($original['cpu'], $cdp['cpu']));
echo row('🧠 Memory', $original['memory'].' MB', $cdp['memory'].' MB', change($original['memory'], $cdp['memory']));
echo row('🧹 Left after the run', $original['left'], $cdp['left'], colors: $original['left'] !== $cdp['left']);

echo '  ', str_repeat('─', 76), "\n";
// This package replaces the original in Composer, so a project that has the original removes it first.
echo "\n     \033[2m# First check your suite: see “Rules for tests” in the README\033[0m\n";
echo "  👉 \033[1mcomposer remove --dev pestphp/pest-plugin-browser\033[0m\n";
echo "     \033[1mcomposer require --dev sorge-it/pest-plugin-browser-cdp\033[0m\n";
echo "     \033[2m# Then follow steps 2 to 5 of “Installation” in the README\033[0m\n";
