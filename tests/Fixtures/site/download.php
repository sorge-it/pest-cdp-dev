<?php

declare(strict_types=1);

// A file that the browser downloads instead of showing it.
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="cv.txt"');

echo 'Ada Lovelace';
