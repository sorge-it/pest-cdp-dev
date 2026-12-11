<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Pest on the fixtures under `tests/Fixtures/workers`, as its own run: not a worker of this run,
 * if this one is parallel.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 */
function pestRun(array $arguments, array $env = []): Process
{
    $inherited = array_filter(
        getenv(),
        static fn (string $name): bool => in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true) || str_starts_with($name, 'PEST_PARALLEL_GLOBAL_'),
        ARRAY_FILTER_USE_KEY,
    );

    return new Process(
        [PHP_BINARY, 'vendor/bin/pest', '--colors=never', ...$arguments],
        dirname(__DIR__, 2),
        [...array_map(static fn (): false => false, $inherited), 'CDP_WORKER_FIXTURES' => '1', ...$env],
        timeout: 120,
    );
}

/**
 * The output and the error output of a run without their colours: Pest 4.4 colours the summary
 * of `--parallel` also under `--colors=never`.
 */
function plainOutput(Process $run): string
{
    return (string) preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $run->getOutput().$run->getErrorOutput());
}

it('names each rule of the workers in the README with its peer, its source and one test that carries its id', function (): void {
    expectRules('Parallel workers', 'W', [1, 2, 3]);
});

it('hands --dark, and --light after it, to each worker of --parallel (W1)', function (string $scheme, bool $light): void {
    $options = $light ? ['--dark', '--light'] : ['--dark'];
    $run = pestRun(['--parallel', '--processes=2', ...$options, 'tests/Fixtures/workers/scheme'], ['CDP_SCHEME' => $scheme]);
    $run->run();

    expect(plainOutput($run))->toContain('Tests:    2 passed')
        ->and($run->getExitCode())->toBe(0, plainOutput($run));
})->with([
    'dark' => ['dark', false],
    // `--light` wins over `--dark`; a worker without it would take the dark of `--dark`.
    'light after dark' => ['light', true],
]);

it('serves the app of four workers of --parallel, each from its own server (W2)', function (): void {
    $run = pestRun(['--parallel', '--processes=4', 'tests/Fixtures/workers/app']);
    $run->run();

    expect(plainOutput($run))->toContain('Tests:    4 passed')
        ->and($run->getExitCode())->toBe(0, plainOutput($run));
});

it('keeps the browser of a run while a second run in the same checkout ends, as each has its own and no state file (W3)', function (): void {
    $signals = sys_get_temp_dir().'/cdp-signals-'.bin2hex(random_bytes(4));
    mkdir($signals);
    $long = pestRun(['tests/Fixtures/workers/runs/LongTest.php'], ['CDP_SIGNALS' => $signals]);
    $long->start();

    $deadline = microtime(true) + 60;

    while (! is_file($signals.'/started') && $long->isRunning() && microtime(true) < $deadline) {
        usleep(50_000);
    }

    $short = pestRun(['tests/Fixtures/workers/runs/ShortTest.php']);
    $short->run();
    touch($signals.'/ended');
    $long->wait();

    array_map(unlink(...), glob($signals.'/*') ?: []);
    rmdir($signals);

    expect(plainOutput($short))->toContain('Tests:    1 passed')
        ->and(plainOutput($long))->toContain('Tests:    1 passed')
        ->and($short->getExitCode())->toBe(0, plainOutput($short))
        ->and($long->getExitCode())->toBe(0, plainOutput($long));
});
