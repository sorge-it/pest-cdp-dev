<?php

declare(strict_types=1);

// Counts each request in the file `file` that names a file of the system temp directory, then
// answers 204: the browser aborts a navigation to it, so the navigation fails.
$name = $_GET['file'] ?? 'count';
$file = sys_get_temp_dir().DIRECTORY_SEPARATOR.basename(is_string($name) ? $name : 'count');
file_put_contents($file, 'x', FILE_APPEND | LOCK_EX);
http_response_code(204);
