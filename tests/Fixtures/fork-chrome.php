<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;

// A child of fork closes the browser, as its shutdown function does. Then the parent asks the
// browser for its version, prints whether it got it, its watchdogs, whether the browser runs and
// its profiles, and asks it again.
require __DIR__.'/../../vendor/autoload.php';

$directory = $argv[1] ?? throw new InvalidArgumentException('The directory of the profiles is missing.');
$chrome = Chrome::start(Worker::binary(), 30_000, $directory);
$child = pcntl_fork();

if ($child === 0) {
    $chrome->close();

    exit(0);
}

pcntl_waitpid($child, $status);
// The child counts the ids of its messages on from the same number as the parent. So the answer to
// a message of the child is the answer to the next call of the parent. The browser answers in
// order, so this call shows a message of the child at once, without a wait.
$version = $chrome->send('Browser.getVersion');
$watchdogs = 0;

foreach (explode("\n", (string) shell_exec('ps -A -o ppid=,command=')) as $line) {
    [$parent, $command] = (preg_split('/\s+/', trim($line), 2) ?: []) + ['', ''];
    $watchdogs += (int) $parent === posix_getpid() && str_contains($command, 'watchdog.php') ? 1 : 0;
}

$profiles = count(array_diff(scandir($directory) ?: [], ['.', '..']));
$lock = fopen(glob($directory.'/cdp-browser-*/cdp-lock')[0] ?? '/dev/null', 'r');
$held = is_resource($lock) && ! flock($lock, LOCK_EX | LOCK_NB);
echo json_encode(['version' => isset($version['product']), 'watchdogs' => $watchdogs, 'running' => posix_kill($chrome->pid(), 0), 'profiles' => $profiles, 'locked' => $held], JSON_THROW_ON_ERROR), "\n";
$chrome->send('Browser.getVersion');
echo "alive\n";
$chrome->close();
