<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

// Run by tests/DropIn/DebugTest.php with `--debug`, or with `debug()` in tests/Pest.php for
// CDP_DEBUG=1: only the failed test with an open page waits for a key, the others go on at once.
it('fails on a page', function (): void {
    expect(Playwright::isHeadless())->toBeFalse();
    // A short timeout: the assertion fails at once, without retries.
    Playwright::setTimeout(1_000);

    visit(site().'/index.html')->assertSee('Not on the page');
});

it('fails without a page', function (): void {
    expect('the value')->toBe('another value');
});

it('fails after its page closed itself', function (): void {
    // A script may close a page only while its history has one entry. It closes the page after
    // the click; the wait of slowMo reads the browser, which reports the page closed.
    $page = Worker::newContext([])->newPage();
    $page->evaluate("document.body.innerHTML = '<button id=\"close\" onclick=\"setTimeout(() => window.close(), 200)\">Close</button>'");
    Playwright::setSlowMo(1_000);

    try {
        $page->locator('#close')->click();
    } finally {
        Playwright::setSlowMo(0);
    }

    expect($page->isOpen())->toBeTrue();
});

it('fails after its browser ended', function (): void {
    visit(site().'/index.html')->assertSee('Hello');
    workerChrome()->close();

    expect(workerChrome()->isRunning())->toBeTrue();
});

it('passes on a page', function (): void {
    visit(site().'/index.html')->assertSee('Hello');
});
