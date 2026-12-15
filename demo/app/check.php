<?php

declare(strict_types=1);

// The gate of the workflow speed: it fails when the median wall time or the median CPU time of the
// container of this package is not below that of the original, in 1 or in 4 processes. It reads
// output/measure.txt, which `make -C demo measure` writes.

require __DIR__.'/medians.php';

$failures = [];

foreach ([1, 4] as $processes) {
    $original = medians('original', $processes);
    $cdp = medians('cdp', $processes);
    $label = $processes === 1 ? '1 process' : $processes.' processes';
    $parts = [];

    foreach ([$original, $cdp] as $stack) {
        if (! $stack['passed'] || $stack['time'] <= 0 || $stack['cpu'] <= 0) {
            $failures[] = sprintf('%s: a run failed its tests, or output/measure.txt has no median for it', $label);

            continue 2;
        }
    }

    foreach (['time' => 'time', 'cpu' => 'CPU of the container'] as $key => $name) {
        $change = ($cdp[$key] - $original[$key]) / $original[$key] * 100;
        $parts[] = sprintf('%s %.1f s with the original, %.1f s with this package (%+.0f %%)', $name, $original[$key], $cdp[$key], $change);

        if ($cdp[$key] >= $original[$key]) {
            $failures[] = sprintf('%s: the median %s of this package is not below that of the original', $label, $name);
        }
    }

    echo sprintf('%-11s %s', $label.':', implode('; ', $parts)), "\n";
}

echo sprintf('Medians of %d runs of each stack, from output/measure.txt.', medians('cdp')['runs']), "\n";

if ($failures !== []) {
    echo "\nThis package is not faster than the original:\n  ", implode("\n  ", $failures), "\n";
    exit(1);
}

echo "\nThis package is faster than the original in wall time and in CPU time, in 1 and in 4 processes.\n";
