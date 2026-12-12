<?php

declare(strict_types=1);

// Answers after `ms` milliseconds, each time: the browser keeps no copy, so a step in the history
// asks again. Without the header, a step in the history takes the page from the cache at once.
$ms = $_GET['ms'] ?? 1000;
usleep(1000 * (is_numeric($ms) ? (int) $ms : 1000));
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Uncached</title>
</head>
<body>
    <p>The uncached page</p>
</body>
</html>
