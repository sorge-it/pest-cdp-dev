<?php

declare(strict_types=1);

// Sends the start of a document at once, and its end after two seconds.
header('Content-Type: text/html');
echo '<!doctype html><title>Stream</title><p>Start</p>', str_repeat(' ', 4_096);
flush();
sleep(2);
echo '<p>End</p>';
