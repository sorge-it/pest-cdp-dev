<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use PHPUnit\Framework\EmptyStringException;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Api\Webpage;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * What an empty value fails with in `assertPathBeginsWith()`, `assertPathEndsWith()` and
 * `assertFragmentBeginsWith()`, as in 5.3.0: the `assert()` of PHP when PHP runs assertions, else
 * the expectation of PHPUnit, which refuses an empty prefix or suffix.
 *
 * @return class-string<Throwable>
 */
function emptyValueError(): string
{
    return ini_get('zend.assertions') === '1' ? AssertionError::class : EmptyStringException::class;
}

it('asserts the URL without its query string, or the path for a value that starts with a slash', function (): void {
    $page = opened(site().'/navigation.html?page=2#part-two');
    $host = (string) parse_url(site(), PHP_URL_HOST);

    $page->assertUrlIs(site().'/navigation.html')
        ->assertUrlIs('http://'.$host.':*/navigation.html')
        ->assertUrlIs('*/navigation.*')
        ->assertUrlIs('/navigation.html')
        ->assertUrlIs('/nav*');

    // As in 5.3.0, the `/` at the end goes from the URL, not from the value.
    $root = opened(site().'/');
    $root->assertUrlIs(site())->assertUrlIs('/');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertUrlIs(site().'/second.html'))))
        ->toBe(failure(fn (): mixed => expect(site().'/navigation.html')->toMatch('/^'.preg_quote(site().'/second.html', '/').'$/u', sprintf('Actual URL [%s/navigation.html] does not equal expected URL [%s/second.html].', site(), site()))))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertUrlIs(site().'/navigation.html?page=2'))))
        ->toBe(failure(fn (): mixed => expect(site().'/navigation.html')->toMatch('/^'.preg_quote(site().'/navigation.html?page=2', '/').'$/u', sprintf('Actual URL [%s/navigation.html] does not equal expected URL [%s/navigation.html?page=2].', site(), site()))))
        ->and(withoutPicture(failure(fn (): mixed => $root->assertUrlIs(site().'/'))))
        ->toBe(failure(fn (): mixed => expect(site())->toMatch('/^'.preg_quote(site().'/', '/').'$/u', sprintf('Actual URL [%s] does not equal expected URL [%s/].', site(), site()))))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertUrlIs('/second*'))))
        ->toBe(failure(fn (): mixed => expect('/navigation.html')->toMatch('/^\/second.*$/u', 'Actual path [/navigation.html] does not equal expected path [/second*].')));
});

it('asserts the beginning, a part and the end of the path, and a path it is not', function (): void {
    $page = opened(site().'/navigation.html?page=2');

    $page->assertPathBeginsWith('/nav')
        ->assertPathBeginsWith('/navigation.html')
        ->assertPathContains('igation')
        ->assertPathEndsWith('.html')
        ->assertPathIsNot('/second.html')
        ->assertPathIsNot('/navigation');

    Playwright::setTimeout(500);
    $path = '/navigation.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertPathBeginsWith('/second'))))
        ->toBe(failure(fn (): mixed => expect($path)->toStartWith('/second', 'Actual path [/navigation.html] does not begin with expected path [/second].')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertPathContains('second'))))
        ->toBe("Actual path [/navigation.html] does not contain the expected string [second].\nFailed asserting that false is true.")
        ->and(withoutPicture(failure(fn (): mixed => $page->assertPathEndsWith('.php'))))
        ->toBe(failure(fn (): mixed => expect($path)->toEndWith('.php', 'Actual path [/navigation.html] does not end with expected path [.php].')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertPathIsNot($path))))
        ->toBe(failure(fn (): mixed => expect($path)->not->toBe($path, 'Path [/navigation.html] should not equal the actual value.')))
        ->and(fn (): mixed => $page->assertPathBeginsWith(''))->toThrow(emptyValueError())
        ->and(fn (): mixed => $page->assertPathEndsWith(''))->toThrow(emptyValueError());
});

it('asserts the scheme, the host and the port, and those they are not', function (): void {
    $page = opened(site().'/navigation.html');
    $host = (string) parse_url(site(), PHP_URL_HOST);
    $port = (string) parse_url(site(), PHP_URL_PORT);

    $page->assertSchemeIs('http')
        ->assertSchemeIs('ht*')
        ->assertSchemeIsNot('https')
        ->assertHostIs($host)
        ->assertHostIs('127.*')
        ->assertHostIsNot('localhost')
        ->assertPortIs($port)
        ->assertPortIs('*')
        ->assertPortIsNot('80');

    Playwright::setTimeout(500);

    // As in 5.3.0, the message of `assertSchemeIs()`, `assertHostIs()` and `assertPortIs()` names
    // the pattern, and that of `assertPortIs()` has no comparison.
    expect(withoutPicture(failure(fn (): mixed => $page->assertSchemeIs('https'))))
        ->toBe(failure(fn (): mixed => expect('http')->toMatch('/^https$/u', 'Actual scheme [http] does not equal expected scheme [https].')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertHostIs('example.com'))))
        ->toBe(failure(fn (): mixed => expect($host)->toMatch('/^example\.com$/u', sprintf('Actual host [%s] does not equal expected host [example\.com].', $host))))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertPortIs('8.0'))))
        ->toBe(sprintf('Actual port [%s] does not equal expected port [8\.0].', $port))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSchemeIsNot('http'))))
        ->toBe(failure(fn (): mixed => expect('http')->not->toBe('http', 'Scheme [http] should not equal the actual value.')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertHostIsNot($host))))
        ->toBe(failure(fn (): mixed => expect($host)->not->toBe($host, sprintf('Host [%s] should not equal the actual value.', $host))))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertPortIsNot($port))))
        ->toBe(failure(fn (): mixed => expect($port)->not->toBe($port, sprintf('Port [%s] should not equal the actual value.', $port))));

    // `about:blank`, the first entry of the history, has no host and no port: the port is `80`.
    Playwright::setTimeout(5_000);
    $page->back()
        ->assertSchemeIs('about')
        ->assertHostIs('')
        ->assertPortIs('80');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertPortIsNot('80'))))
        ->toBe(failure(fn (): mixed => expect('80')->not->toBe('80', 'Port [80] should not equal the actual value.')));
});

it('asserts the fragment, its beginning and a fragment it is not', function (): void {
    $page = opened(site().'/navigation.html');

    $page->assertFragmentIs('')
        ->assertFragmentIsNot('part-two')
        ->click('#anchor')
        ->assertFragmentIs('part-two')
        ->assertFragmentIs('part-*')
        ->assertFragmentBeginsWith('part')
        ->assertFragmentIsNot('part');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertFragmentIs('top'))))
        ->toBe(failure(fn (): mixed => expect('part-two')->toMatch('/^top$/u', 'Actual fragment [part-two] does not equal expected fragment [top].')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertFragmentBeginsWith('two'))))
        ->toBe(failure(fn (): mixed => expect('part-two')->toStartWith('two', 'Actual fragment [part-two] does not begin with expected fragment [two].')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertFragmentIsNot('part-two'))))
        ->toBe(failure(fn (): mixed => expect('part-two')->not->toBe('part-two', 'Fragment [part-two] should not equal the actual value.')))
        ->and(fn (): mixed => $page->assertFragmentBeginsWith(''))->toThrow(emptyValueError());
});

it('asserts a parameter of the query string, with or without its value, and one that is missing', function (): void {
    $page = opened(site().'/navigation.html?page=2&sort=&tags[]=a&tags[]=b&a.b=dot');
    $url = $page->url();

    // As in 5.3.0, `parse_str()` reads the names: `.` becomes `_`, and `tags[]` is an array.
    $page->assertQueryStringHas('page')
        ->assertQueryStringHas('page', '2')
        ->assertQueryStringHas('sort', '')
        ->assertQueryStringHas('tags')
        ->assertQueryStringHas('a_b', 'dot')
        ->assertQueryStringMissing('a.b')
        ->assertQueryStringMissing('limit');

    $plain = opened(site().'/navigation.html');
    $plain->assertQueryStringMissing('page');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertQueryStringHas('page', '3'))))
        ->toBe(failure(fn (): mixed => expect('2')->toBe('3', 'Query string parameter [page] had value [2], but expected [3].')))
        // A parameter of several values matches no value; the message joins them with `,`.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertQueryStringHas('tags', 'a'))))
        ->toBe(failure(fn (): mixed => expect(['a', 'b'])->toBe('a', 'Query string parameter [tags] had value [a,b], but expected [a].')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertQueryStringHas('limit'))))
        ->toBe(sprintf("Did not see expected query string parameter [limit] in [%s].\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertQueryStringMissing('page'))))
        ->toBe(sprintf("Found unexpected query string parameter [page] in [%s].\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $plain->assertQueryStringHas('page'))))
        ->toBe(sprintf("Did not see expected query string in [%s/navigation.html].\nFailed asserting that false is true.", site()));
});

it('asserts the title of the page and a part of it', function (): void {
    $page = opened(site().'/navigation.html');

    $page->assertTitle('Navigation | First')
        ->assertTitleContains('Navigation')
        ->assertTitleContains('| First');

    Playwright::setTimeout(500);
    $url = site().'/navigation.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertTitle('First'))))
        ->toBe(failure(fn (): mixed => expect('Navigation | First')->toBe('First', sprintf("Expected page title to be '[First]' but found '[Navigation | First]' on the page initially with the url [%s].", $url))))
        // Case-sensitively, as in 5.3.0.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertTitleContains('first'))))
        ->toBe(sprintf("Expected page title to contain '[first]' but found '[Navigation | First]' on the page initially with the url [%s].\nFailed asserting that false is true.", $url));
});

it('waits until the URL and the title hold, as each assertion of 5.3.0 is repeated', function (): void {
    $page = opened(site().'/navigation.html');

    // The button sets the title after 300 ms and opens the second page after 600 ms.
    $page->click('#later')
        ->assertTitle('Navigation | Later')
        ->assertUrlIs(site().'/second.html')
        ->assertQueryStringHas('later', '1')
        ->assertTitle('Second');

    $page->script("setTimeout(() => { location.hash = 'late' }, 300)");

    $page->assertFragmentIs('late')->assertFragmentBeginsWith('la');
});

it('goes back and forward in the history, to another document and within the document, and stays at the end', function (): void {
    // The first page answers after 300 ms at each step, as the browser keeps no copy of it.
    $page = opened(site().'/uncached.php?ms=300');
    $page->navigate(site().'/navigation.html')->click('#push')->click('#anchor')->assertFragmentIs('part-two');

    // Within the document: the fragment, then the entry of `pushState()`.
    expect($page->back()->url())->toBe(site().'/navigation.html?pushed=1')
        ->and($page->back()->url())->toBe(site().'/navigation.html');

    // To another document: it waits for its `load`.
    expect($page->back()->script('[location.href, document.readyState]'))->toBe([site().'/uncached.php?ms=300', 'complete'])
        // The first entry of the history is the `about:blank` the page opens with, as in
        // Playwright; at the start, `back()` stays.
        ->and($page->back()->url())->toBe('about:blank')
        ->and($page->back()->url())->toBe('about:blank')
        ->and($page->forward()->script('[location.href, document.readyState]'))->toBe([site().'/uncached.php?ms=300', 'complete'])
        ->and($page->forward()->forward()->forward()->url())->toBe(site().'/navigation.html?pushed=1#part-two')
        ->and($page->forward()->url())->toBe(site().'/navigation.html?pushed=1#part-two');

    // Within a document that has no `load` yet, it waits for the `load`, as Playwright does.
    $page->navigate(site().'/slow.php?ms=800', ['waitUntil' => 'domcontentloaded'])
        ->script("history.pushState({}, '', '?ms=800&pushed')");

    expect($page->back()->script('[location.search, document.readyState]'))->toBe(['?ms=800', 'complete']);

    // A `replaceState()` of the page before the step is not a step within the document: `back()`
    // waits for the slow document before.
    $page->navigate(site().'/uncached.php?ms=300')
        ->navigate(site().'/navigation.html')
        ->script("setInterval(() => history.replaceState(null, '', location.href), 50)");

    expect($page->back()->script('[location.pathname, document.readyState]'))->toBe(['/uncached.php', 'complete']);

    // The step of a frame inside the page ends when the frame has navigated.
    $page->navigate(site().'/navigation.html')
        ->script("new Promise(resolve => { document.body.insertAdjacentHTML('beforeend', '<iframe src=\"/second.html\"></iframe>'); document.querySelector('iframe').onload = resolve; })");
    $page->script("new Promise(resolve => { const frame = document.querySelector('iframe'); frame.onload = resolve; frame.src = '/index.html'; })");

    expect($page->back()->script("document.querySelector('iframe').contentWindow.location.pathname"))->toBe('/second.html')
        ->and($page->forward()->script("document.querySelector('iframe').contentWindow.location.pathname"))->toBe('/index.html');

    // A step within the document of that frame ends when the frame has navigated too.
    $page->script("document.querySelector('iframe').contentWindow.location.hash = 'inner'");

    expect($page->back()->script("document.querySelector('iframe').contentWindow.location.hash"))->toBe('')
        ->and($page->forward()->script("document.querySelector('iframe').contentWindow.location.hash"))->toBe('#inner');
});

it('ends the wait of back() at a document from the back-forward cache, which sends no lifecycle event', function (): void {
    $page = opened(site().'/index.html');
    $page->navigate(site().'/second.html');

    $documents = $page->page()->documents();
    // chrome-headless-shell never restores from the cache. So the browser here sends the event of
    // a restore and no lifecycle event, as Chrome does for a document from the cache.
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message): ?array {
        if (($message['method'] ?? null) === 'Page.lifecycleEvent') {
            return null;
        }

        if (($message['method'] ?? null) === 'Page.frameNavigated' && data_get($message, 'params.frame.parentId') === null) {
            Arr::set($message, 'params.type', 'BackForwardCacheRestore');
        }

        return $message;
    });

    try {
        $page->back();
    } finally {
        $restore();
    }

    expect($page->page()->documents())->toBe($documents + 1)
        ->and($page->script('location.pathname'))->toBe('/index.html');
});

it('names the wait when the page of back() or forward() does not load in time', function (): void {
    // The page answers after 1200 ms at each step, as the browser keeps no copy of it.
    $url = site().'/uncached.php?ms=1200';
    $page = opened(site().'/index.html');
    $page->navigate($url)->navigate(site().'/second.html');

    Playwright::setTimeout(500);

    expect(fn (): mixed => $page->back())
        ->toThrow(ExpectationFailedException::class, sprintf('The event `load` after back() did not happen within 500 ms on %s. %s', $url, TimeoutException::RAISE));

    Playwright::setTimeout(5_000);
    $page->assertTitle('Uncached')->back()->assertUrlIs(site().'/index.html');
    Playwright::setTimeout(500);

    expect(fn (): mixed => $page->forward())
        ->toThrow(ExpectationFailedException::class, sprintf('The event `load` after forward() did not happen within 500 ms on %s. %s', $url, TimeoutException::RAISE));
});

it('names the wait of back() and its URL when the browser does not answer the read of the history or the step', function (string $method, string $path): void {
    $page = opened(site().'/index.html');
    $page->navigate(site().'/second.html');
    Playwright::setTimeout(500);
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): ?array => ($call['method'] ?? null) === $method ? null : $message);

    try {
        expect(fn (): mixed => $page->back())
            ->toThrow(ExpectationFailedException::class, sprintf('The event `load` after back() did not happen within 500 ms on %s%s.', site(), $path));
    } finally {
        $restore();
    }
})->with([
    'the read of the history, on the page it is at' => ['Page.getNavigationHistory', '/second.html'],
    'the step, on the page of the entry' => ['Page.navigateToHistoryEntry', '/index.html'],
]);

it('waits in back() and forward() for the load of a document with an iframe, not for the document of the frame', function (): void {
    // The image of the page answers after 600 ms at each step; the frame has its document at once,
    // and the page sends it to another.
    $url = site().'/framed.php?ms=600';
    $page = opened($url);
    $page->navigate(site().'/second.html');

    expect($page->back()->script('[location.pathname, document.readyState]'))->toBe(['/framed.php', 'complete'])
        ->and($page->back()->forward()->script('[location.pathname, document.readyState]'))->toBe(['/framed.php', 'complete']);

    $page->navigate(site().'/second.html');
    Playwright::setTimeout(300);

    expect(fn (): mixed => $page->back())
        ->toThrow(ExpectationFailedException::class, sprintf('The event `load` after back() did not happen within 300 ms on %s. %s', $url, TimeoutException::RAISE));
});

it('waits in back() for the document of the entry while the document before changes its own URL', function (): void {
    // The page before sets its URL to the one of the entry until the new document comes.
    $url = site().'/uncached.php?ms=600';
    $page = opened($url);
    $page->navigate(site().'/navigation.html')
        ->script("setInterval(() => history.replaceState(null, '', '/uncached.php?ms=600'), 20)");

    expect($page->back()->script('[document.title, document.readyState]'))->toBe(['Uncached', 'complete']);

    $page->navigate(site().'/navigation.html')
        ->script("setInterval(() => history.replaceState(null, '', '/uncached.php?ms=600'), 20)");
    Playwright::setTimeout(300);

    expect(fn (): mixed => $page->back())
        ->toThrow(ExpectationFailedException::class, sprintf('The event `load` after back() did not happen within 300 ms on %s. %s', $url, TimeoutException::RAISE));
});

it('drops the error of the app after back() ran out of time only when the step was sent', function (string $method, string $path, int $flushes): void {
    $page = opened(site().'/index.html');
    $page->navigate(site().'/second.html');
    Playwright::setTimeout(500);
    // The server of the app counts the errors it drops.
    $server = new class implements HttpServer
    {
        public int $flushes = 0;

        public function start(): void {}

        public function stop(): void {}

        public function rewrite(string $url, ?string $host = null): string
        {
            return $url;
        }

        public function allowHost(string $host): void {}

        public function flush(): void
        {
            $this->flushes++;
        }

        public function bootstrap(): void {}

        public function lastThrowable(): ?Throwable
        {
            return null;
        }

        public function throwLastThrowableIfNeeded(): void {}
    };
    $step = new ReflectionMethod(AwaitableWebpage::class, 'step');
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): ?array => ($call['method'] ?? null) === $method ? null : $message);

    try {
        expect(fn (): mixed => $step->invoke(new AwaitableWebpage($page->page(), site().'/index.html'), 'back', new Webpage($page->page(), site().'/index.html'), $server))
            ->toThrow(TimeoutException::class, sprintf('The event `load` after back() did not happen within 500 ms on %s%s.', site(), $path));
    } finally {
        $restore();
    }

    expect($server->flushes)->toBe($flushes);
})->with([
    'the read of the history, before the step' => ['Page.getNavigationHistory', '/second.html', 0],
    'the step' => ['Page.navigateToHistoryEntry', '/index.html', 1],
]);

it('names the page of the last event after a step of back() that did not load in time', function (): void {
    // The page answers after 1200 ms at each step, as the browser keeps no copy of it.
    $url = site().'/uncached.php?ms=1200';
    $page = opened(site().'/index.html');
    $page->navigate($url)->navigate(site().'/second.html');
    Playwright::setTimeout(500);

    expect(fn (): mixed => $page->back())
        ->toThrow(ExpectationFailedException::class, sprintf('The event `load` after back() did not happen within 500 ms on %s. %s', $url, TimeoutException::RAISE))
        ->and($page->page()->frame()->url())->toBe(site().'/second.html');

    // A step that loads names the page of its entry.
    Playwright::setTimeout(5_000);
    $page->assertTitle('Uncached')->back();

    expect($page->page()->frame()->url())->toBe(site().'/index.html');
});

it('names the step of back() when the page closes during it, not the read of its frame', function (): void {
    $page = opened(site().'/index.html');
    $page->navigate(site().'/second.html');

    $target = $page->page()->frame()->id();
    // The browser closes the page in place of its answer to the step.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'Page.navigateToHistoryEntry'
        ? ['method' => 'Target.targetDestroyed', 'params' => ['targetId' => $target]]
        : $message);

    try {
        $message = failure(fn (): mixed => $page->back());
    } finally {
        $restore();
    }

    expect($message)->toStartWith('Page.navigateToHistoryEntry failed: the page is closed.');
});
