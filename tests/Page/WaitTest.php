<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * Milliseconds since the start, of `hrtime(true)`.
 */
function since(int $start): float
{
    return (hrtime(true) - $start) / 1e6;
}

it('returns at once for a state the page has reached', function (string $state): void {
    // The first call opens the page; the wait comes after it.
    $page = visit(site().'/index.html');
    $page->url();

    $start = hrtime(true);

    $page->waitForEvent($state);

    expect(since($start))->toBeLessThan(2_500);
})->with(['domcontentloaded', 'load', 'commit']);

it('waits for networkidle until a request after the load has ended (C4)', function (string $state): void {
    $page = visit(site().'/late-fetch.html');

    expect($page->script('window.fetched'))->toBeFalse()
        ->and($page->waitForEvent($state)->script('window.fetched'))->toBeTrue();
})->with(['networkidle', 'networkidle0']);

it('fails at the timeout for networkidle on a page that never stops requesting, and names the page', function (): void {
    $page = opened(site().'/polling.html');
    Playwright::setTimeout(1_000);

    expect(failure(fn (): mixed => $page->waitForEvent('networkidle')))
        ->toStartWith('The event `networkidle` did not happen within 1000 ms on '.site().'/polling.html. '.TimeoutException::RAISE);
});

it('fails for a state or a waitUntil it does not know, and names those it knows', function (): void {
    Playwright::setTimeout(1_000);

    expect(fn (): mixed => visit(site().'/index.html')->waitForEvent('idle'))
        ->toThrow(ExpectationFailedException::class, 'state: expected one of (load|domcontentloaded|networkidle|commit), got idle.')
        ->and(fn (): mixed => visit(site().'/index.html', ['waitUntil' => 'idle'])->url())
        ->toThrow(ExpectationFailedException::class, 'waitUntil: expected one of (load|domcontentloaded|networkidle|commit)');
});

it('fails within the timeout when a page hangs, and names the page', function (): void {
    Playwright::setTimeout(500);
    $start = hrtime(true);

    try {
        visit(site().'/hanging.html')->content();
        $this->fail('The page did not time out.');
    } catch (ExpectationFailedException $expectationFailedException) {
        expect($expectationFailedException->getMessage())->toBe('The event `load` did not happen within 500 ms on '.site().'/hanging.html. '.TimeoutException::RAISE)
            ->and($expectationFailedException->getPrevious())->toBeInstanceOf(TimeoutException::class)
            // Below the 3000 ms of the image, with room for the new page.
            ->and(since($start))->toBeLessThan(2_500);
    }
});

it('takes one timeout for the answer and the load together', function (): void {
    Playwright::setTimeout(1_000);

    // 800 ms to the answer, 800 more to the image: within each part, not within both.
    expect(fn (): mixed => visit(site().'/slow.php?ms=800')->url())
        ->toThrow(ExpectationFailedException::class, 'The event `load` did not happen within 1000 ms on '.site().'/slow.php?ms=800. '.TimeoutException::RAISE);
});

it('takes the timeout 0 as no timeout, as Playwright does', function (): void {
    Playwright::setTimeout(500);

    expect(visit(site().'/slow.php?ms=700', ['timeout' => 0])->script('document.readyState'))->toBe('complete');
});

it('takes a timeout with a fraction of a millisecond, runs out at once below 0, and names a timeout that is not a finite number', function (): void {
    $page = visit(site().'/index.html')->page();
    Playwright::setTimeout(500);

    // Each waits 700 ms for the answer, longer than the default of 500 ms.
    // The page and its picture take 700 ms each; the fraction leaves room for a loaded host.
    $page->goto(site().'/slow.php?ms=700', ['timeout' => 10_000.5]);
    $page->goto(site().'/slow.php?ms=700&zero', ['timeout' => 0.0]);

    // pest-plugin-browser fails on NaN and an infinity too: it cannot send them as JSON.
    expect($page->url())->toBe(site().'/slow.php?ms=700&zero')
        ->and(fn (): mixed => $page->goto(site().'/second.html', ['timeout' => -0.5]))->toThrow(TimeoutException::class, 'within -1 ms')
        ->and(fn (): mixed => $page->goto(site().'/second.html', ['timeout' => NAN]))->toThrow(BrowserException::class, 'timeout: expected a number of milliseconds, got NAN.')
        ->and(fn (): mixed => $page->goto(site().'/second.html', ['timeout' => INF]))->toThrow(BrowserException::class, 'got INF.')
        ->and(fn (): mixed => $page->goto(site().'/second.html', ['timeout' => -INF]))->toThrow(BrowserException::class, 'got -INF.')
        ->and($page->url())->toBe(site().'/slow.php?ms=700&zero')
        ->and(fn (): mixed => $page->goto(site().'/index.html', ['timeout' => '1000']))->toThrow(BrowserException::class, 'timeout: expected a number of milliseconds, got string.');
});

it('takes the state of the document the page ends on, not a late event of the one before it', function (array $events, string|false $loader, bool $reached): void {
    // A guard, not a measured case: the events carry the loader that was current when sent, so a
    // late one needs a reordering, as at the switch of the renderer process.
    $method = new ReflectionMethod(Frame::class, 'reached');

    expect($method->invoke(null, $events, $loader, 'load'))->toBe($reached);
})->with([
    // The page went on to `second` after `first` started; the load of `first` comes late.
    'the late load of the document before' => [[['init', 'first'], ['init', 'second'], ['load', 'first']], 'first', false],
    'the load of the document after' => [[['init', 'first'], ['init', 'second'], ['load', 'second']], 'first', true],
    'the load of its own document' => [[['init', 'first'], ['load', 'first']], 'first', true],
    // A reload names no loader: the next new document is its own, not the one it reloads.
    'the late load of the document a reload replaces' => [[['load', 'first'], ['init', 'second']], false, false],
    'the load of the document of a reload' => [[['load', 'first'], ['init', 'second'], ['load', 'second']], false, true],
]);

it('navigates to an anchor of the same page at once, as no new document comes', function (): void {
    $page = visit(site().'/index.html');
    $page->url();

    $start = hrtime(true);

    expect($page->navigate(site().'/index.html#part')->script('location.hash'))->toBe('#part')
        ->and(since($start))->toBeLessThan(2_500);
});

it('waits at an anchor of the same page for a state that the page has not reached', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->goto(site().'/hanging.html', ['waitUntil' => 'commit']);

    // The image can wait behind the requests that the tests before have left in the workers of the server.
    expect($page->goto(site().'/hanging.html#part', ['timeout' => 15_000])->evaluate('[document.readyState, location.hash]'))->toBe(['complete', '#part']);
});

it('runs out at once with a timeout below 0, as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    $start = hrtime(true);

    expect(static function () use ($page): void {
        Playwright::usingTimeout(-1, static fn () => $page->locator('#missing')->click());
    })->toThrow(TimeoutException::class)
        ->and(since($start))->toBeLessThan(2_500);
});

it('waits for its own navigation, not for the end of one the page made before (C3)', function (): void {
    $page = visit(site().'/index.html');
    // The page leaves on its own; the events of that document may still be on their way.
    $page->script("setTimeout(() => { location.href = '/index.html?b' }, 0)");
    usleep(300_000);

    expect($page->navigate(site().'/slow.php?ms=400')->script('document.readyState'))->toBe('complete');
});

it('names the page when the answer itself does not come in time (C6)', function (): void {
    Playwright::setTimeout(500);

    expect(fn (): mixed => visit(site().'/slow.php?ms=1500')->url())
        ->toThrow(ExpectationFailedException::class, 'The navigation did not happen within 500 ms on '.site().'/slow.php?ms=1500. '.TimeoutException::RAISE);
});

it('waits for the load of the document the page ends on, after a redirect by script', function (): void {
    expect(visit(site().'/redirect.html')->url())->toBe(site().'/index.html');
});

it('waits for the state of the option waitUntil', function (): void {
    // The picture of the page holds `load` back for 3 s.
    Playwright::setTimeout(2_000);
    $start = hrtime(true);

    $page = visit(site().'/hanging.html', ['waitUntil' => 'domcontentloaded']);

    expect($page->script('document.readyState'))->toBe('interactive')
        ->and(since($start))->toBeLessThan(2_500)
        ->and($page->navigate(site().'/hanging.html?again', ['waitUntil' => 'commit'])->url())->toBe(site().'/hanging.html?again');
});

it('changes only the timeout of each call inside usingTimeout(), as pest-plugin-browser does', function (): void {
    $start = hrtime(true);

    $inside = Playwright::usingTimeout(500, static function (): int {
        expect(fn (): mixed => visit(site().'/hanging.html')->url())
            ->toThrow(ExpectationFailedException::class, 'within 500 ms');

        return Playwright::timeout();
    });

    expect($inside)->toBe(5_000)
        ->and(Playwright::timeout())->toBe(5_000)
        ->and(since($start))->toBeLessThan(2_500);
});

it('names the error of a page that does not load', function (): void {
    $url = 'http://'.closedAddress().'/';

    expect(fn (): mixed => visit($url)->content())
        ->toThrow(ExpectationFailedException::class, 'net::ERR_CONNECTION_REFUSED at '.$url);
});

it('opens another URL in the same page', function (): void {
    $page = visit(site().'/index.html');
    $page->script("sessionStorage.setItem('probe', '1')");

    expect($page->navigate(site().'/echo.php')->script("[document.title, sessionStorage.getItem('probe')]"))->toBe(['Echo', '1']);
});
