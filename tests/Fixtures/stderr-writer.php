<?php

declare(strict_types=1);

// Run in the background by a fake browser of tests/Browser/ProfileTest.php, with the error output
// of the browser. Writes a line to it every 200 ms until a write fails, then `closed` to the file
// of the argument; after 20 s without a failed write, `held`.
$file = $argv[1] ?? '';
$deadline = microtime(true) + 20;

while (microtime(true) < $deadline) {
    if (@fwrite(STDERR, "late\n") === false) {
        file_put_contents($file, 'closed');

        exit(0);
    }

    usleep(200_000);
}

file_put_contents($file, 'held');
