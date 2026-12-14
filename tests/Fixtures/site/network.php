<?php

declare(strict_types=1);

// The requests of network.html: `?redirect` redirects to `?text`, which sets a cookie; `?form`
// answers each field of the posted form as JSON.
header('Cache-Control: no-store');

if (isset($_GET['redirect'])) {
    header('Location: network.php?text', true, 302);

    return;
}

if (isset($_GET['form'])) {
    header('Content-Type: application/json');
    echo json_encode($_POST, JSON_THROW_ON_ERROR);

    return;
}

header('Content-Type: text/plain; charset=utf-8');
header('Set-Cookie: probe=1; Path=/; HttpOnly');
echo 'Hello network';
