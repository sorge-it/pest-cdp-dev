<?php

declare(strict_types=1);

// Runs `install-pair.php` for the test process, which waits for this script, and exits with the
// exit code of `install-pair.php`. It stays in the process group of the test process, so Ctrl+C
// still ends it. Arguments: the test process, the autoloader, which it only passes on.
$parent = (int) ($argv[1] ?? 0);
$autoload = (string) ($argv[2] ?? '');

$null = [0 => ['null'], 1 => ['null'], 2 => ['null']];
$input = [];
$unused = [];
// Both outputs of `install-pair.php` go straight to the test process, which reads one pipe.
$pair = @proc_open([PHP_BINARY, __DIR__.'/install-pair.php', $autoload], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDOUT], $input);
// `install-pair.php` leads a process group of its own, which the watchdog ends once
// `install-pair.php` or this process has ended.
$watchdog = is_resource($pair) ? @proc_open([PHP_BINARY, __DIR__.'/watchdog.php', (string) posix_getpid(), (string) proc_get_status($pair)['pid'], ''], $null, $unused) : false;
$guard = is_resource($watchdog) ? proc_get_status($watchdog)['pid'] : 0;
$leader = is_resource($pair) ? proc_get_status($pair)['pid'] : 0;

// Until the watchdog leaves the group, a Ctrl+C would end it with this process; until
// `install-pair.php` leads its group, the watchdog would find no group to end. The loop waits
// until a deadline, not for a number of rounds: a round can take longer than its sleep.
$deadline = hrtime(true) + 5_000_000_000;

while (is_resource($watchdog) && (posix_getsid($guard) !== $guard || posix_getsid($leader) !== $leader) && proc_get_status($watchdog)['running'] && hrtime(true) < $deadline) {
    usleep(10_000);
}

$ready = is_resource($watchdog) && posix_getsid($guard) === $guard && posix_getsid($leader) === $leader;

if (is_resource($pair)) {
    // `install-pair.php` goes on only after it reads `start`; without that line, it exits.
    fwrite($input[0], $ready ? "start\n" : '');
    fclose($input[0]);
}

if (! $ready) {
    echo 'The installer of the browser did not start.';
    exit(1);
}

while (($status = proc_get_status($pair))['running']) {
    if (posix_getppid() !== $parent) {
        // The test process has ended, as after a SIGTERM to it alone; once this process exits,
        // the watchdog ends the group.
        exit(1);
    }

    usleep(10_000);
}

// The watchdog ends the rest of the group, as after a SIGKILL to `install-pair.php`, and then
// itself: no process of the installer outlives this one.
proc_close($watchdog);

// After a signal, as from the OOM killer, the exit code is -1, which `exit()` turns into 255.
echo $status['signaled'] ? sprintf('The installer of the browser ended by signal %d.', $status['termsig']) : '';

exit($status['exitcode']);
