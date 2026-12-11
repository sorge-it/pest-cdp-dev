<?php

declare(strict_types=1);

// Run by tests/Resilience/WorkersTest.php: the first of two runs in one checkout. It writes
// `started` after its first page and waits for `ended`, which the test writes when the second run
// has ended, then uses its browser again.
it('keeps its browser while another run ends', function (): void {
    $signals = (string) getenv('CDP_SIGNALS');
    $page = visit(site().'/index.html')->assertSee('Hello');
    file_put_contents($signals.'/started', '');

    $deadline = microtime(true) + 60;

    while (! is_file($signals.'/ended') && microtime(true) < $deadline) {
        usleep(50_000);
    }

    $page->navigate(site().'/second.html');
    visit(site().'/index.html')->assertSee('Hello');
});
