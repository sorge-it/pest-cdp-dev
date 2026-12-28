<?php

declare(strict_types=1);

// Run by tests/DropIn/DebugTest.php: dd() prints the page and ends the run.
it('dumps the page', function (): never {
    visit(site().'/index.html')->dd();
});
