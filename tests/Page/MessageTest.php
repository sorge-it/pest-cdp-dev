<?php

declare(strict_types=1);

use Pest\Browser\Support\Screenshot;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

it('saves a picture of the page for a failed assertion and names it, as pest-plugin-browser does', function (): void {
    // The picture has the timeout of the page; 2000 ms leave it room on a loaded host.
    Playwright::setTimeout(2_000);

    $message = failure(fn (): mixed => visit(site().'/elements.html')->assertSee('Not on the page'));
    $name = failureScreenshot();

    expect($name)->not->toBeNull()
        ->and($message)->toBe('Expected to see text [Not on the page] on the page initially with the url ['.site().'/elements.html], but it was not found or not visible. A screenshot of the page has been saved to [Tests/Browser/Screenshots/'.$name.'].');
});

it('adds the console logs and the JavaScript errors of the page to the message', function (): void {
    // The picture has the timeout of the page; 2000 ms leave it room on a loaded host.
    Playwright::setTimeout(2_000);
    $page = visit(site().'/error.html');
    $page->script("console.log('first', 2); console.log('second')");

    $message = failure(fn (): mixed => $page->assertSee('Not on the page'));

    expect(failureScreenshot())->not->toBeNull()
        ->and($message)->toEndWith("].\n\nThe following console logs were found:\n- first 2\n- second\n\nThe following JavaScript errors were found:\n- Uncaught Error: broken by the page");
});

it('adds the picture to a failure of the browser too, as pest-plugin-browser reports it as an assertion', function (): void {
    // The picture has the timeout of the page; 2000 ms leave it room on a loaded host.
    Playwright::setTimeout(2_000);

    $message = failure(fn (): mixed => visit(site().'/elements.html')->click('#missing'));
    $name = failureScreenshot();

    expect($name)->not->toBeNull()
        ->and($message)->toBe('The click on `#missing` did not happen within 2000 ms on '.site().'/elements.html: no element matches. '.TimeoutException::RAISE.' A screenshot of the page has been saved to [Tests/Browser/Screenshots/'.$name.'].');
});

it('fails a call to a page that hangs within the timeout and names the page, and adds nothing that would wait again', function (): void {
    Playwright::setTimeout(2_000);
    $page = visit(site().'/elements.html');
    $start = hrtime(true);

    $message = failure(fn (): mixed => $page->script('setTimeout(() => { const end = Date.now() + 5000; while (Date.now() < end); }); new Promise(() => {})'));

    // A failure that waits twice takes 4000 ms.
    expect($message)->toBe('The browser did not respond to Runtime.evaluate within 2000 ms on '.site().'/elements.html.')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(3_000)
        ->and(failureScreenshot())->toBeNull();
});

it('asks a page that stopped answering for no part after the picture, so the failure waits once', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(1_000);
    // The style that the picture adds blocks the page for 5 s, after the preparation answered.
    $page->script('new MutationObserver(() => setTimeout(() => { const end = Date.now() + 5000; while (Date.now() < end); }, 0)).observe(document.documentElement, { childList: true })');

    $start = hrtime(true);

    $message = failure(fn (): mixed => $page->assertSee('Not on the page'));

    // The picture and its cleanup wait 1000 ms each; the logs and the errors asked after them, 2000 ms more.
    expect($message)->toBe('Expected to see text [Not on the page] on the page initially with the url ['.site().'/elements.html], but it was not found or not visible.')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(3_000)
        ->and(failureScreenshot())->toBeNull();
});

it('adds nothing for a page whose browser has ended', function (): void {
    $page = visit(site().'/elements.html')->page();
    Worker::close();

    expect(BrowserExpectationFailedException::from($page, new ExpectationFailedException('Expected more.'))->getMessage())->toBe('Expected more.')
        ->and(failureScreenshot())->toBeNull();
});

it('gives the failure alone when the picture throws, as a warning does under the error handler of Laravel', function (): void {
    // Time for the picture, also under the load of a coverage run. The log of the page stays out
    // of the message: the handler stops the message at the picture.
    Playwright::setTimeout(2_000);
    $page = visit(site().'/elements.html');
    $page->script("console.log('a log')");
    // A directory in the place of the picture: its write warns, and the handler throws for it.
    $picture = Screenshot::path(Screenshot::name());
    mkdir($picture, 0o755, true);
    set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level), E_WARNING);

    try {
        $message = failure(fn (): mixed => $page->assertSee('Not on the page'));
    } finally {
        restore_error_handler();
        rmdir($picture);
    }

    expect($message)->toBe('Expected to see text [Not on the page] on the page initially with the url ['.site().'/elements.html], but it was not found or not visible.');
});
