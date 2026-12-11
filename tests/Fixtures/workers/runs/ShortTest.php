<?php

declare(strict_types=1);

// Run by tests/Resilience/WorkersTest.php: the second of two runs in one checkout, which ends
// while the first one runs.
it('ends while another run uses its browser', function (): void {
    visit(site().'/index.html')->assertSee('Hello');
});
