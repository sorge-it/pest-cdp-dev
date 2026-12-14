<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Tests\App\TestCase;

// The shell of Pest needs the Laravel app of the test, as in 5.3.0.
uses(TestCase::class);

// Run by tests/DropIn/DebugTest.php with CDP_SHELL_METHOD=shell or tinker, which writes the code
// for the shell to STDIN.
it('opens the shell of Pest', function (): void {
    $page = visit(site().'/index.html');
    $page->assertSee('Hello');
    $page->{(string) getenv('CDP_SHELL_METHOD')}();

    $page->assertSee('Hello');
});
