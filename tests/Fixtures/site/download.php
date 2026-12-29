<?php

declare(strict_types=1);

// A file that the browser downloads instead of showing it. With `ms`, its end comes after that many
// milliseconds.
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="cv.txt"');

if (is_numeric($_GET['ms'] ?? null)) {
    echo str_repeat(' ', 65_536);
    flush();
    usleep(1000 * (int) $_GET['ms']);
}

echo 'Ada Lovelace';
