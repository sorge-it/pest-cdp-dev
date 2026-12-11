<?php

declare(strict_types=1);

// Run by tests/Resilience/WorkersTest.php under `--parallel` with `--dark`, and `--light` after it
// for CDP_SCHEME=light: each file goes to a worker.
it('sees the scheme of the run in another worker', function (): void {
    expect(visit(site().'/index.html')->script("matchMedia('(prefers-color-scheme: ".(getenv('CDP_SCHEME') ?: 'dark').")').matches"))->toBeTrue();
});
