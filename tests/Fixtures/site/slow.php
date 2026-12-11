<?php

declare(strict_types=1);

// The answer comes after `ms` milliseconds, and its image after another `ms`.
$ms = $_GET['ms'] ?? 800;
$ms = is_numeric($ms) ? (int) $ms : 800;
usleep(1000 * $ms);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Slow</title>
</head>
<body>
    <img src="/hang.php?ms=<?= $ms ?>" alt="">
</body>
</html>
