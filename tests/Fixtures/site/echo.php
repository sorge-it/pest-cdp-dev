<?php

declare(strict_types=1);

// The request headers that a test reads back from the page.
$headers = [
    'acceptLanguage' => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null,
    'userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
    'cookie' => $_SERVER['HTTP_COOKIE'] ?? null,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Echo</title>
    <script>window.headers = <?= json_encode($headers, JSON_THROW_ON_ERROR) ?>;</script>
</head>
<body></body>
</html>
