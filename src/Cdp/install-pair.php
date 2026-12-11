<?php

declare(strict_types=1);

use SorgeIt\CdpBrowserInstaller\Binary;
use SorgeIt\CdpBrowserInstaller\Installer;
use SorgeIt\CdpBrowserInstaller\Pin;
use SorgeIt\CdpBrowserInstaller\Platform;

// Checks the pair, installs the pinned pair if it is missing, and prints the path of the browser
// as its last line. It leads its own process group, which also holds each tool of the installer;
// the watchdog ends that group. Argument: the autoloader.
posix_setsid();

// `install.php` sends `start` only once the watchdog of this group has left the process group of
// the test process.
if (fgets(STDIN) !== "start\n") {
    exit(1);
}

require $argv[1] ?? '';

try {
    /** @var array<string, string> $environment */
    $environment = getenv();

    // The pin file of the installer, in the directory where Composer and Pest run.
    $path = Installer::fromEnvironment($environment)
        ->binaries(Pin::FILE, Platform::current())
        ->path(Binary::ChromeHeadlessShell);
    echo "\n".$path;
    // Nothing may follow the path, such as the output of a shutdown function or of an
    // `auto_append_file`.
    fclose(STDOUT);
    fclose(STDERR);
} catch (Throwable $throwable) {
    fwrite(STDERR, $throwable->getMessage());
    exit(1);
}
