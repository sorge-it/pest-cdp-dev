<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

// Run by tests/DropIn/DebugTest.php, which writes a key to STDIN a second after the prompt. The
// test with `debug()` runs alone, so the other one does not run.
it('waits for a key at debug()', function (): void {
    $page = visit(site().'/index.html');
    $start = hrtime(true);
    $page->debug();

    expect((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(900)
        ->and(Playwright::isHeadless())->toBeFalse()
        ->and($page->script('document.title'))->toBe('Fixture');
});

it('runs beside a test with debug()', function (): void {
    visit(site().'/index.html')->assertSee('Not on the page');
});
