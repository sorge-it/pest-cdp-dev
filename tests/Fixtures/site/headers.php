<?php

declare(strict_types=1);

// The headers of the request as JSON, each name in lower case, as plain text. With `?auth`, it asks
// for Basic authentication first and takes only `ada` with `secret`.
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

if (isset($_GET['auth']) && (($_SERVER['PHP_AUTH_USER'] ?? null) !== 'ada' || ($_SERVER['PHP_AUTH_PW'] ?? null) !== 'secret')) {
    header('WWW-Authenticate: Basic realm="fixture"');
    http_response_code(401);
    echo '{"denied":true}';

    return;
}

// An older PHPStan reads the result of `getallheaders()` as mixed.
/** @var array<string, string> $headers */
$headers = getallheaders();

echo json_encode(array_change_key_case($headers), JSON_THROW_ON_ERROR);
