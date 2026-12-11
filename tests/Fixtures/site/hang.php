<?php

declare(strict_types=1);

// Answers after the given number of milliseconds.
$ms = $_GET['ms'] ?? 3000;
usleep(1000 * (is_numeric($ms) ? (int) $ms : 3000));
header('Content-Type: text/plain');
echo 'late';
