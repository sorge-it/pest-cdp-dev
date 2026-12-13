<?php

declare(strict_types=1);

// Leaves a file named after `?name` in the temporary directory, so a test sees that the request
// reached the server.
$name = $_GET['name'] ?? null;
touch(sys_get_temp_dir().'/cdp-hit-'.basename(is_string($name) ? $name : ''));
header('Content-Type: text/plain; charset=utf-8');
echo 'hit';
