<?php

declare(strict_types=1);

use Pest\Plugins\Only;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * A run of a fixture of `tests/Fixtures/debug` with the input of the closure, which gets the run
 * and the stream of its STDIN. The browser of a run with a window is the one of this test with
 * `--headless`: the containers of the CI have no X server. Its arguments go to `$starts`.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 * @param  Closure(Process, InputStream): void  $input
 * @return array{string, int, list<string>}
 */
function debugRun(array $arguments, array $env, Closure $input): array
{
    $bin = sys_get_temp_dir().'/cdp-debug-'.bin2hex(random_bytes(6));
    mkdir($bin);
    $starts = $bin.'/starts';
    $real = escapeshellarg(Worker::binary());
    file_put_contents($bin.'/chrome', "#!/bin/sh\nif [ \"\$1\" = --version ]; then exec ".$real." --version; fi\nprintf '%s\\n' \"\$*\" >> '".$starts."'\nexec ".$real." --headless \"\$@\"\n");
    file_put_contents($bin.'/chromedriver', "#!/bin/sh\necho 'ChromeDriver 1.0.0'\n");
    chmod($bin.'/chrome', 0o755);
    chmod($bin.'/chromedriver', 0o755);
    $coverage = childCoverage();
    $stream = new InputStream;

    try {
        $run = pestRun($arguments, ['CDP_BROWSER_CHROME' => $bin.'/chrome', 'CDP_BROWSER_CHROMEDRIVER' => $bin.'/chromedriver', ...$env], $coverage);
        $run->setInput($stream);
        $run->start();
        $input($run, $stream);
        $stream->close();
        $run->wait();

        if ($coverage !== null) {
            appendChildCoverage($coverage, plainOutput($run));
        }

        return [plainOutput($run), (int) $run->getExitCode(), file($starts, FILE_IGNORE_NEW_LINES) ?: []];
    } finally {
        // Pest 4 and 5.3 keep the group of `only()` in a file, which a run that a timeout ends
        // leaves; the runs after it would run only that group. Newer Pest keeps it in memory.
        $only = new ReflectionClass(Only::class);
        $folder = $only->hasConstant('TEMPORARY_FOLDER') ? $only->getConstant('TEMPORARY_FOLDER') : null;

        if (is_string($folder) && is_file($folder.'/only.lock')) {
            unlink($folder.'/only.lock');
        }

        removeTree($bin);
    }
}

/**
 * Waits until the run printed the text the number of times.
 */
function printed(Process $run, string $text, int $count = 1): void
{
    $run->waitUntil(static fn (): bool => substr_count($run->getOutput(), $text) >= $count);
}

it('stops after a failed browser test with --debug, names the failure and waits for a key, as 5.3.0', function (): void {
    $prompt = 'Press any key to continue...';
    // Whether the run still waited a second after the prompt, before the key.
    $waited = [];
    $keyed = static function (Process $run, InputStream $stream) use ($prompt, &$waited): void {
        printed($run, $prompt);
        usleep(1_000_000);
        $waited[] = $run->isRunning();
        $stream->write("x\n");
    };

    // With `--debug`, and with `debug()` in tests/Pest.php.
    $runs = [
        debugRun(['--debug', 'tests/Fixtures/debug/FailTest.php'], [], $keyed),
        debugRun(['tests/Fixtures/debug/FailTest.php'], ['CDP_DEBUG' => '1'], $keyed),
    ];

    foreach ($runs as [$output, $code, $starts]) {
        expect($output)->toMatch('~\n  Test \[it_fails_on_a_page\] failed with the message: Expected to see text \[Not on the page\] on the page initially with the url \[http://127\.0\.0\.1:\d+/index\.html\], but it was not found or not visible\.\n\n  Press any key to continue\.\.\.\n~')
            ->and(substr_count($output, $prompt))->toBe(1, $output)
            // A test whose page closed itself, or whose browser ended, names its failure and goes on.
            ->and(substr_count($output, 'failed with the message:'))->toBe(3, $output)
            ->and($output)->toContain('Test [it_fails_after_its_page_closed_itself] failed with the message: Failed asserting that false is true.', 'Test [it_fails_after_its_browser_ended] failed with the message: Failed asserting that false is true.')
            // The page stays open for a look, so the failure saves no picture of it.
            ->and($output)->not->toContain('A screenshot of the page has been saved')
            ->toContain('Tests:    4 failed, 1 passed')
            ->and($code)->toBe(1)
            // Each browser test has a window: the flags of Playwright without `--headless`.
            ->and($starts)->not->toBeEmpty()
            ->and(array_filter($starts, static fn (string $start): bool => ! str_contains($start, '--remote-debugging-pipe') || str_contains($start, '--hide-scrollbars') || str_contains($start, '--mute-audio')))->toBe([]);
    }

    expect($waited)->toBe([true, true]);
});

it('runs a test that calls debug() alone and waits for a key, dumps the page with dd(), and opens the shell of Pest with tinker() and shell()', function (): void {
    [$alone, $aloneCode, $starts] = debugRun(['tests/Fixtures/debug/AloneTest.php'], [], static function (Process $run, InputStream $stream): void {
        printed($run, 'Press any key to continue...');
        usleep(1_000_000);
        $stream->write("x\n");
    });
    [$dump, $dumpCode] = debugRun(['tests/Fixtures/debug/DumpTest.php'], [], static function (): void {});
    // The shell reads its code from STDIN to the end, as from a pipe, and writes the name of the
    // method to a file: the test holds what the shell prints until it ends.
    $shells = [];

    foreach (['shell', 'tinker'] as $method) {
        $written = sys_get_temp_dir().'/cdp-shell-'.bin2hex(random_bytes(6));
        [$output, $code] = debugRun(['tests/Fixtures/debug/ShellTest.php'], ['CDP_SHELL_FILE' => $written, 'CDP_SHELL_METHOD' => $method], static function (Process $run, InputStream $stream): void {
            $stream->write("file_put_contents(getenv('CDP_SHELL_FILE'), getenv('CDP_SHELL_METHOD'));\n");
        });
        $shells[] = [is_file($written) ? (string) file_get_contents($written) : '', str_contains($output, 'Tests:    1 passed'), $code];

        if (is_file($written)) {
            unlink($written);
        }
    }

    expect($alone)->toContain('Tests:    1 passed')
        ->not->toContain('Not on the page')
        ->and($aloneCode)->toBe(0, $alone)
        ->and($starts)->toHaveCount(1)
        ->and($starts[0])->not->toContain('--hide-scrollbars')
        // dd() of symfony/var-dumper prints the HTML of the page and ends the process.
        ->and($dump)->toContain('<title>Fixture</title>', '<h1>Hello</h1>')
        ->not->toContain('Tests:')
        ->and($dumpCode)->toBeGreaterThan(0)
        ->and($shells)->toBe([['shell', true, 0], ['tinker', true, 0]]);
});
