<?php

declare(strict_types=1);

// A page with an `iframe` and a late `load`: its image answers after `ms` milliseconds. The browser
// keeps neither, so a step in the history loads both again. The frame has its document, and the
// one its page sends it to, long before the page has its `load`.
$ms = $_GET['ms'] ?? 800;
$ms = is_numeric($ms) ? (int) $ms : 800;
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Framed</title>
</head>
<body>
    <iframe src="/second.html"></iframe>
    <script>document.querySelector('iframe').src = '/index.html';</script>
    <img src="/uncached.php?ms=<?= $ms ?>" alt="">
</body>
</html>
