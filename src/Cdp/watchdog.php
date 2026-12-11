<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\UserDataDirectory;

// Ends the browser and removes its profile once the PHP process that started it is gone, also
// after a SIGTERM or SIGKILL, where no shutdown function runs. Arguments: parent, process (the
// browser, or `install-pair.php`), profile (empty for the installer). No autoloader is loaded.
require __DIR__.'/Quietly.php';
require __DIR__.'/UserDataDirectory.php';

$parent = (int) ($argv[1] ?? 0);
$browser = (int) ($argv[2] ?? 0);
$profile = (string) ($argv[3] ?? '');

// The POSIX numbers: `SIGTERM` and `SIGKILL` exist only with ext-pcntl.
const TERMINATE = 15;
const KILL = 9;

/**
 * Whether the process, or for a negative id the process group, is there; a signal 0 only asks.
 */
function alive(int $pid): bool
{
    return $pid !== 0 && posix_kill($pid, 0);
}

/**
 * A parent that ends hands its children to another process at once, also while it waits as a
 * zombie, to which a signal 0 still succeeds.
 */
function parentAlive(int $parent): bool
{
    return posix_getppid() === $parent;
}

// Out of the process group: a Ctrl+C to the run must not end the watchdog before the browser.
posix_setsid();

// The installer is short, and `install.php` waits for this watchdog to end.
while (alive($browser) && parentAlive($parent)) {
    usleep($profile === '' ? 10_000 : 200_000);
}

if ($profile !== '' && parentAlive($parent)) {
    // The parent closed the browser itself, and removes the profile.
    exit(0);
}

// The installer leads a process group of its own, which does not end with it: a tool can outlive
// it, as after a SIGKILL of it. The negative id names the group, also once its leader is gone.
$target = $profile === '' ? -$browser : $browser;
posix_kill($target, TERMINATE);
// The loop waits until a deadline, not for a number of rounds: a round can take longer than its
// sleep.
$deadline = hrtime(true) + 5_000_000_000;

while (alive($target) && hrtime(true) < $deadline) {
    usleep(100_000);
}

if (alive($target)) {
    posix_kill($target, KILL);
    usleep(200_000);
}

if ($profile !== '') {
    UserDataDirectory::remove($profile);
}
