<?php

declare(strict_types=1);

use Symfony\Component\Process\InputStream;

it('waits for a key while the app answers the page, also for wait() without seconds', function (): void {
    $coverage = childCoverage();
    $input = new InputStream;
    $run = pestRun(['tests/Fixtures/pause/KeyTest.php'], coverage: $coverage);
    $run->setInput($input);
    $run->start();

    $prompted = static fn (int $count): Closure => static fn (): bool => substr_count($run->getOutput(), 'Press any key to continue...') >= $count;

    // The fixture checks that its wait for the first key lasts until this key, a second later.
    $run->waitUntil($prompted(1));
    usleep(1_000_000);
    $input->write("x\n");
    $run->waitUntil($prompted(2));
    $input->write("y\n");
    // The third wait ends at the end of STDIN.
    $input->close();

    $run->wait();

    if ($coverage !== null) {
        appendChildCoverage($coverage, plainOutput($run));
    }

    expect(substr_count(plainOutput($run), '  Press any key to continue...'))->toBe(3, plainOutput($run))
        ->and(plainOutput($run))->toContain('Tests:    1 passed')
        ->and($run->getExitCode())->toBe(0, plainOutput($run));
});
