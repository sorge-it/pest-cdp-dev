<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;

/**
 * Each answer of the page waits for a loop of 300 ms. A fixed time, as the time of a large DOM
 * depends on the machine: 150 000 rows blocked a loaded Linux host for more than the timeout.
 */
const SLOW_PAGE = 'setInterval(() => { const end = Date.now() + 300; while (Date.now() < end); }, 1)';

// These tests keep the default timeout of 5000 ms: a timeout of 1000 ms or less makes one call.

it('fails a repeated assertion on a slow page with its own message, not with the time of the last attempt', function (): void {
    $page = visit(site().'/elements.html');
    $page->script(SLOW_PAGE);

    expect(failure(fn (): mixed => $page->assertSee('Not on the page')))
        ->toStartWith('Expected to see text [Not on the page] on the page initially with the url ['.site().'/elements.html], but it was not found or not visible.');
});

it('passes a repeated assertion on a slow page whose text comes at the end of the timeout', function (): void {
    $page = visit(site().'/elements.html');
    $page->script(SLOW_PAGE);
    $page->script("setTimeout(() => document.body.prepend(Object.assign(document.createElement('p'), { textContent: 'Arrived at the end' })), 4900)");

    $page->assertSee('Arrived at the end');
});

it('gives a late attempt at least a second and more time than the attempts before it took, on a page that answers late (R2)', function (string ...$scripts): void {
    $page = visit(site().'/elements.html');

    foreach ($scripts as $script) {
        $page->script($script);
    }

    $page->assertSee('Arrived at the end');
})->with([
    // Longer than the floor of one second, so only the time of the slowest attempt can save the late one.
    'a page that answers later than a second' => [
        'setInterval(() => { const end = Date.now() + 1500; while (Date.now() < end); }, 1)',
        "setTimeout(() => document.body.prepend(Object.assign(document.createElement('p'), { textContent: 'Arrived at the end' })), 4900)",
    ],
    // The attempts before were fast: only the floor of one second outlasts the 600 ms.
    'a fast page that stops for 600 ms at the end' => [
        "setTimeout(() => { document.body.prepend(Object.assign(document.createElement('p'), { textContent: 'Arrived at the end' })); const end = Date.now() + 600; while (Date.now() < end); }, 4900)",
    ],
]);

it('fails an assertion with its own message when the page stops answering in the timeout', function (Closure $assertion, string $message): void {
    $page = visit(site().'/elements.html');
    // From 2 s to 8 s the page runs a loop and answers nothing; the failure ends at about 5 s, an
    // attempt that waits for the page ends after 8 s.
    $page->script('setTimeout(() => { const end = Date.now() + 6000; while (Date.now() < end); }, 2000)');

    $start = hrtime(true);

    expect(withoutPicture(failure(fn (): mixed => $assertion($page))))
        ->toBe(sprintf($message, site().'/elements.html'))
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(7_000);
})->with([
    'assertSee' => [
        fn (PendingAwaitablePage $page): mixed => $page->assertSee('Not on the page'),
        'Expected to see text [Not on the page] on the page initially with the url [%s], but it was not found or not visible.',
    ],
    'assertSeeIn' => [
        fn (PendingAwaitablePage $page): mixed => $page->assertSeeIn('#first', 'Not on the page'),
        "Expected to see text [Not on the page] within element [#first] on the page initially with the url [%s], but it was not found or not visible.\nFailed asserting that false is true.",
    ],
    'assertPresent' => [
        fn (PendingAwaitablePage $page): mixed => $page->assertPresent('#missing'),
        "Expected element [#missing] to be present in the DOM on the page initially with the url [%s], but it was not found.\nFailed asserting that 0 is greater than 0.",
    ],
]);

it('repeats a script that failed, but not one the browser did not answer, and names the time', function (): void {
    $page = visit(site().'/index.html');
    // The first run throws, the second one never ends.
    $script = "(() => { window.runs = (window.runs || 0) + 1; if (window.runs === 1) throw new Error('first'); return new Promise(() => {}); })()";

    expect(failure(fn (): mixed => $page->script($script)))->toStartWith('The browser did not respond to Runtime.evaluate within')
        ->and($page->script('window.runs'))->toBe(2);
});

it('names the timeout of a call that can change the page, not an expectation that failed before it, as only a read-only call does', function (bool $readOnly, string $exception, string $message): void {
    // A guard, not a measured case: today no call that can change the page fails with an
    // expectation, and a script that throws fails with a BrowserException. Here the first attempt
    // fails and the next one times out, so only the kind of call sets the message.
    $attempts = [new ExpectationFailedException('Not on the page.'), TimeoutException::unanswered('Runtime.evaluate', 1_000)];
    $call = static function () use (&$attempts): never {
        throw array_shift($attempts);
    };
    $webpage = new ReflectionClass(AwaitableWebpage::class)->newInstanceWithoutConstructor();

    expect(fn (): mixed => new ReflectionMethod(AwaitableWebpage::class, 'repeat')->invoke($webpage, $call, $readOnly))
        ->toThrow($exception, $message)
        ->and($attempts)->toBe([]);
})->with([
    'a call that can change the page' => [false, TimeoutException::class, 'The browser did not respond to Runtime.evaluate within 1000 ms.'],
    'a read-only call' => [true, ExpectationFailedException::class, 'Not on the page.'],
]);

it('makes one attempt under a timeout of 1000 ms, also of a script that fails', function (): void {
    $page = opened(site().'/index.html');
    Playwright::setTimeout(1_000);

    expect(failure(fn (): mixed => $page->script("window.runs = (window.runs || 0) + 1; throw new Error('once')")))->toContain('once')
        ->and($page->script('window.runs'))->toBe(1);
});

it('lists word for word the calls that pest-plugin-browser 5.3.0 makes once', function (): void {
    // The list of `AwaitableWebpage` in v5.3.0, word for word and in its order.
    expect(PestPluginBrowser::NON_AWAITABLE)->toBe([
        'assertScreenshotMatches', 'assertNoAccessibilityIssues', 'typeSlowly', 'click', 'rightClick', 'press', 'pressAndWaitFor',
        'keys', 'drag', 'append', 'withKeyDown', 'withinFrame', 'submit', 'navigate', 'refresh', 'back', 'forward',
    ]);
});

it('does not repeat click, press, keys, append, navigate or refresh after it failed, also when it reached the page (R1)', function (Closure $call, ?Closure $runs, int $within = 4_000): void {
    $page = visit(site().'/elements.html');
    $start = hrtime(true);

    failure(fn (): mixed => $call($page));
    $elapsed = (hrtime(true) - $start) / 1e6;
    $count = $runs instanceof Closure ? $runs($page) : null;

    // A repeat would fail again and again until the timeout of 5 s.
    expect($elapsed)->toBeLessThan($within);

    if ($count !== null) {
        expect($count)->toBe(1);
    }
})->with([
    // `.twice` matches two elements: a strict locator fails before the click, so only the time
    // shows that it ran once.
    'click' => [
        fn (PendingAwaitablePage $page): mixed => $page->click('.twice'),
        null,
    ],
    'press' => [
        fn (PendingAwaitablePage $page): mixed => $page->press('.twice'),
        null,
    ],
    // A second field of the selector for 2 s fails the append; a repeat would append once the
    // field is gone, so the value would grow from its 1 character.
    'append' => [
        function (PendingAwaitablePage $page): mixed {
            $page->script("Object.assign(document.querySelector('#first'), { className: 'field', value: 'x' }); const twin = document.body.appendChild(Object.assign(document.createElement('input'), { className: 'field' })); setTimeout(() => twin.remove(), 2000)");

            return $page->append('.field', 'ab');
        },
        function (PendingAwaitablePage $page): int {
            $value = $page->script("document.querySelector('#first').value");
            assert(is_string($value));

            return strlen($value);
        },
    ],
    // The first key adds a second field of the selector for 2 s, so the second key fails; a repeat
    // types the first key again once the field is gone.
    'keys' => [
        function (PendingAwaitablePage $page): mixed {
            $page->script("document.querySelector('#first').classList.add('field'); document.querySelector('#first').addEventListener('keydown', () => { const twin = document.body.appendChild(Object.assign(document.createElement('input'), { className: 'field' })); setTimeout(() => twin.remove(), 2000); })");

            return $page->keys('.field', ['a', 'b']);
        },
        function (PendingAwaitablePage $page): int {
            $value = $page->script("document.querySelector('#first').value");
            assert(is_string($value));

            return strlen($value);
        },
    ],
    // The browser aborts a navigation to a 204; the file counts each request.
    'navigate' => [
        function (PendingAwaitablePage $page): mixed {
            // A run that ended before it read the file left it behind.
            if (is_file(sys_get_temp_dir().'/'.countFile())) {
                unlink(sys_get_temp_dir().'/'.countFile());
            }

            return $page->navigate(site().'/count.php?file='.countFile());
        },
        function (): int {
            $file = sys_get_temp_dir().'/'.countFile();
            $runs = strlen((string) file_get_contents($file));
            unlink($file);

            return $runs;
        },
    ],
    // The page takes the URL of the counter without a load, so the reload asks the counter. The
    // browser drops the 204, so the reload fails at its own timeout; a repeat would ask again.
    'refresh' => [
        function (PendingAwaitablePage $page): mixed {
            if (is_file(sys_get_temp_dir().'/'.countFile())) {
                unlink(sys_get_temp_dir().'/'.countFile());
            }

            $page->script("history.replaceState(null, '', '/count.php?file=".countFile()."')");

            return $page->refresh();
        },
        function (): int {
            $file = sys_get_temp_dir().'/'.countFile();
            $runs = strlen((string) file_get_contents($file));
            unlink($file);

            return $runs;
        },
        7_000,
    ],
]);

it('counts one assertion for a check that passes after attempts that counted and failed', function (): void {
    $page = visit(site().'/elements.html');
    $page->script("setTimeout(() => document.body.prepend(Object.assign(document.createElement('p'), { id: 'late-count', textContent: 'Late' })), 3000)");

    $count = Assert::getCount();

    // Each attempt of `assertVisible()` counts its expectation, also one that fails.
    $page->assertVisible('#late-count');

    expect(Assert::getCount() - $count)->toBe(1);
});

it('gives an attempt that fails no deprecation when it resets the count of assertions (R3)', function (): void {
    $page = visit(site().'/elements.html');
    $page->script("setTimeout(() => document.body.prepend(Object.assign(document.createElement('p'), { id: 'late-r3', textContent: 'Late' })), 1500)");

    $deprecations = [];
    set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
        $deprecations[] = $message;

        return true;
    }, E_DEPRECATED | E_USER_DEPRECATED);

    try {
        // `assertVisible()` counts an assertion in each attempt that fails.
        $page->assertVisible('#late-r3');
    } finally {
        restore_error_handler();
    }

    expect($deprecations)->toBe([]);
});

it('counts a call that fails as one assertion, so Pest does not also call the test risky (R4)', function (int $timeout, Closure $call): void {
    Playwright::setTimeout($timeout);
    $page = visit(site().'/error.html');
    $count = Assert::getCount();

    failure(fn (): mixed => $call($page));

    expect(Assert::getCount() - $count)->toBe(1);
})->with([
    'assertSee, once' => [1_000, fn (PendingAwaitablePage $page): mixed => $page->assertSee('Not on the page')],
    'assertSee, repeated' => [1_500, fn (PendingAwaitablePage $page): mixed => $page->assertSee('Not on the page')],
    'assertNoJavaScriptErrors, which counts before it fails' => [1_000, fn (PendingAwaitablePage $page): mixed => $page->assertNoJavaScriptErrors()],
    'a click that fails' => [1_000, fn (PendingAwaitablePage $page): mixed => $page->click('#not-on-the-page')],
    // Port 9 is one that Chrome refuses, so the page does not open.
    'a call on a page that does not open' => [1_000, fn (): mixed => visit('http://127.0.0.1:9/')->assertSee('Not on the page')],
]);

it('names each rule of the calls in the README with its peer, its source and one test that carries its id', function (): void {
    expectRules('Calls and retries', 'R', [1]);
});

/**
 * The name of the file that `count.php` writes for the running test, in the system temp directory.
 */
function countFile(): string
{
    return 'cdp-count-'.md5(Screenshot::name());
}
