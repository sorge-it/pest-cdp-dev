<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;

// Starts a browser with its profile in the directory of the first argument, prints its process
// id, and ends as the second argument says: `wait` for the signal of the test, `group` to wait in
// a process group of its own, `end` of the script, `exception`, `exit` or `fatal`.
require __DIR__.'/../../vendor/autoload.php';

if (($argv[2] ?? null) === 'group') {
    // As a run that a terminal starts: the test signals the group, not its own.
    posix_setpgid(0, 0);
}

$chrome = Chrome::start(Worker::binary(), 30_000, $argv[1] ?? throw new InvalidArgumentException('The directory of the profiles is missing.'));
echo $chrome->pid(), "\n";

match ($argv[2] ?? 'wait') {
    'end' => null,
    'exception' => throw new RuntimeException('The end of PHP by an exception.'),
    'exit' => exit(3),
    'fatal' => (static function (): never {
        ini_set('memory_limit', '64M');
        $rows = [];

        while (true) {
            $rows[] = str_repeat('x', 1 << 20);
        }
    })(),
    default => sleep(60),
};
