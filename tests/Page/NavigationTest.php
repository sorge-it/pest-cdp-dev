<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use PHPUnit\Framework\EmptyStringException;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Api\Webpage;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\UrlGlob;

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

        public function rewrite(string $url): string
        {
            return $url;
        }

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

it('waits with waitForURL() until the page is at the URL and has loaded, also at a URL that it only passed', function (): void {
    $page = opened(site().'/navigation.html')->page();

    // At the URL already, it returns at once.
    expect($page->waitForURL(site().'/navigation.html'))->toBe($page);

    // The document answers after 400 ms, and its image after another 400 ms.
    $page->evaluate("setTimeout(() => { location.href = '/slow.php?ms=400' }, 100)");
    $page->waitForURL('/slow.php?ms=*');

    expect($page->evaluate('[location.pathname, document.readyState]'))->toBe(['/slow.php', 'complete']);

    $page->evaluate("setInterval(() => { history.pushState({}, '', '?step=1'); history.pushState({}, '', '?step=2') }, 100)");
    $page->waitForURL('?step=1');

    expect($page->url())->toBe(site().'/slow.php?step=2');
});

it('opens a row with a double click and waits for its URL, as the README shows it', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->setContent('<table><tr><td>Paid</td></tr><tr ondblclick="location.href = \'/second.html\'"><td>Open</td></tr><tr><td>Open</td></tr></table>');

    $page->getByRole('row')->filter(['hasText' => 'Open'])->first()->dblclick();
    $page->waitForURL('/second.*');

    expect($page->url())->toBe(site().'/second.html');
});

it('names the URL that waitForURL() did not reach, and starts a relative one at the option baseURL', function (): void {
    $page = opened(site().'/index.html')->page();
    $based = opened(site().'/index.html', ['baseURL' => 'http://example.test/'])->page();
    Playwright::setTimeout(500);
    $message = sprintf('The load of a URL that matches `%%s` did not happen within 500 ms on %s/index.html. %s', site(), TimeoutException::RAISE);

    expect(fn (): mixed => $page->waitForURL('/nowhere'))->toThrow(TimeoutException::class, sprintf($message, '/nowhere'))
        ->and(fn (): mixed => $based->waitForURL('/index.html'))->toThrow(TimeoutException::class, sprintf($message, '/index.html'));
});

it('ends waitForURL() with the error of a navigation that fails, or with the end of the page', function (): void {
    $page = opened(site().'/index.html')->page();
    $closed = 'http://'.closedAddress().'/';
    $message = 'The load of a URL that matches `/second.html` on '.site().'/index.html failed: ';
    $page->evaluate('(url) => { setTimeout(() => { location.href = url }, 100) }', $closed);

    expect(fn (): mixed => $page->waitForURL('/second.html'))->toThrow(BrowserException::class, $message.'net::ERR_CONNECTION_REFUSED at '.$closed);

    // A download is no document, so its navigation ends without a commit.
    $page->goto(site().'/index.html')->evaluate("setTimeout(() => { location.href = '/download.php' }, 100)");

    expect(fn (): mixed => $page->waitForURL('/second.html'))->toThrow(BrowserException::class, $message.'net::ERR_ABORTED at '.site().'/download.php');

    $closing = $page->context()->newPage();
    $closing->evaluate('setTimeout(() => window.close(), 100)');

    expect(fn (): mixed => $closing->waitForURL('/second.html'))->toThrow(GoneException::class, 'is closed');
});

it('turns the domain Network on for waitForURL(), and off again unless the context needs it', function (array $headers, array $expected): void {
    $page = opened(site().'/index.html', ['extraHTTPHeaders' => $headers])->page();
    /** @var ArrayObject<int, string> $sent */
    $sent = new ArrayObject;
    $restore = interceptSocket(workerChrome()->connection(), static function (string $data) use ($sent): void {
        $method = data_get(json_decode($data, true), 'method');

        if (is_string($method) && str_starts_with($method, 'Network.')) {
            $sent[] = $method;
        }
    }, static fn (array $received): array => $received);

    try {
        $page->waitForURL('/index.html');
    } finally {
        $restore();
    }

    expect($sent->getArrayCopy())->toBe($expected);
})->with([
    'without extra headers' => [[], ['Network.enable', 'Network.disable']],
    'with extra headers' => [[['name' => 'X-Extra', 'value' => 'one']], ['Network.enable']],
]);

it('opens a relative URL with goto() at the option baseURL, as Playwright does', function (): void {
    $page = opened(site().'/index.html', ['baseURL' => site().'/shop/'])->page();
    $other = opened(site().'/index.html')->page();

    expect($page->goto('/second.html')->url())->toBe(site().'/second.html')
        ->and($page->goto('../index.html?page=2')->url())->toBe(site().'/index.html?page=2')
        ->and($page->goto(site().'/second.html')->url())->toBe(site().'/second.html')
        ->and(fn (): mixed => $other->goto('/second.html'))->toThrow(BrowserException::class, 'invalid URL')
        ->and($other->goto(substr(site(), strlen('http://')).'/second.html')->url())->toBe(site().'/second.html');
});

it('starts a relative URL of goto() at a base URL', function (string $url, string $expected, string $base = 'http://app.test/shop/cart?page=1#top'): void {
    expect(UrlGlob::absolute($url, $base))->toBe($expected);
})->with([
    'a full URL' => ['https://b.test/a', 'https://b.test/a'],
    'about:blank' => ['about:blank', 'about:blank'],
    'data: in upper case' => ['DATA:text/html,a', 'DATA:text/html,a'],
    'a path' => ['/cart', 'http://app.test/cart'],
    'a path without a slash' => ['items', 'http://app.test/shop/items'],
    'a path without a slash at an origin' => ['items', 'http://app.test/items', 'http://app.test'],
    'a path with a URL in its query' => ['login?to=http://b.test/', 'http://app.test/shop/login?to=http://b.test/'],
    'a host without a scheme' => ['//b.test/a', 'http://b.test/a'],
    'a query' => ['?page=2', 'http://app.test/shop/cart?page=2'],
    'a fragment' => ['#end', 'http://app.test/shop/cart?page=1#end'],
    'the empty string' => ['', 'http://app.test/shop/cart?page=1'],
    'a base without an origin' => ['/cart', '/cart', 'about:blank'],
    'no base' => ['/cart', '/cart', ''],
    'localhost with a port' => ['localhost:8000/a', 'http://localhost:8000/a'],
    'localhost without a base' => ['localhost/a', 'http://localhost/a', ''],
    '127.0.0.1 on a base, where it is a path' => ['127.0.0.1:8000/a', 'http://app.test/shop/127.0.0.1:8000/a'],
    '127.0.0.1 without a base' => ['127.0.0.1:8000/a', 'http://127.0.0.1:8000/a', ''],
]);

it('matches a URL with the glob of waitForURL(), as Playwright does', function (string $glob, string $url, bool $matches, string $base = 'http://app.test/shop/cart?page=1#top'): void {
    expect(new UrlGlob($glob, $base)->matches($url))->toBe($matches);
})->with([
    'the empty string' => ['', 'http://app.test/', true],
    'the whole URL, not a part of it' => ['http://app.test/a', 'http://app.test/a/b', false],
    'an origin without a path' => ['http://app.test:8000', 'http://app.test:8000/', true],
    'an origin in upper case with the default port' => ['HTTP://App.Test:80/A', 'http://app.test/A', true],
    'the default port of https' => ['https://app.test:443/a', 'https://app.test/a', true],
    'the default port of https with http' => ['http://app.test:443/a', 'http://app.test/a', false],
    'a path' => ['/cart', 'http://app.test/cart', true],
    'a path without a slash' => ['items', 'http://app.test/shop/items', true],
    'a path without a slash at an origin' => ['items', 'http://app.test/items', true, 'http://app.test'],
    'a host without a scheme' => ['//b.test/a', 'http://b.test/a', true],
    'a query' => ['?page=2', 'http://app.test/shop/cart?page=2', true],
    'a fragment' => ['#end', 'http://app.test/shop/cart?page=1#end', true],
    'a path with a URL in its query' => ['login?to=http://b.test/', 'http://app.test/shop/login?to=http://b.test/', true],
    'a path above' => ['../login', 'http://app.test/login', true],
    '. and .. within a path' => ['/a/./b/../c', 'http://app.test/a/c', true],
    '.. at the end of a path' => ['/a/b/..', 'http://app.test/a/', true],
    '.. above the first segment' => ['/../a', 'http://app.test/a', true],
    'a path on about:blank' => ['/cart', 'http://app.test/cart', false, 'about:blank'],
    'about:blank' => ['about:blank', 'about:blank', true],
    'a letter outside ASCII' => ['/käse brot', 'http://app.test/k%C3%A4se%20brot', true],
    '* within a part of the path' => ['/shop/*.html', 'http://app.test/shop/a.html', true],
    '* across a slash' => ['/shop/*.html', 'http://app.test/shop/a/b.html', false],
    '** across slashes' => ['/**', 'http://app.test/shop/a/b.html', true],
    '**/ for no directory' => ['http://app.test/**/a', 'http://app.test/a', true],
    '**/ for two directories' => ['http://app.test/**/a', 'http://app.test/b/c/a', true],
    '**/ at the start' => ['**/a', 'http://app.test/b/a', true],
    '**/ at the start and the end of a name' => ['**/a', 'http://app.test/ba', false],
    'one of a group' => ['/{cart,items}', 'http://app.test/items', true],
    'none of a group' => ['/{cart,items}', 'http://app.test/cart,items', false],
    'a comma outside a group' => ['/a,b', 'http://app.test/a,b', true],
    '? as itself' => ['/a?b', 'http://app.test/acb', false],
    'an escaped *' => ['/a\*', 'http://app.test/ab', false],
    'a letter outside ASCII after a * at the start' => ['**/käse', 'http://app.test/k%C3%A4se', false],
]);

it('matches a URL with a glob as the tests of Playwright expect it', function (string $glob, string $url, bool $matches, string $base = 'about:blank'): void {
    expect(new UrlGlob($glob, $base)->matches($url))->toBe($matches);
})->with([
    // The rows of `tests/page/interception.spec.ts` of Playwright 1.65.1, without the international host.
    ['**/*.js', 'https://localhost:8080/foo.js', true],
    ['**/*.css', 'https://localhost:8080/foo.js', false],
    ['*.js', 'https://localhost:8080/foo.js', false],
    ['https://**/*.js', 'https://localhost:8080/foo.js', true],
    ['http://localhost:8080/simple/path.js', 'http://localhost:8080/simple/path.js', true],
    ['**/{a,b}.js', 'https://localhost:8080/a.js', true],
    ['**/{a,b}.js', 'https://localhost:8080/b.js', true],
    ['**/{a,b}.js', 'https://localhost:8080/c.js', false],
    ['**/*.{png,jpg,jpeg}', 'https://localhost:8080/c.jpg', true],
    ['**/*.{png,jpg,jpeg}', 'https://localhost:8080/c.jpeg', true],
    ['**/*.{png,jpg,jpeg}', 'https://localhost:8080/c.png', true],
    ['**/*.{png,jpg,jpeg}', 'https://localhost:8080/c.css', false],
    ['foo*', 'foo.js', true],
    ['foo*', 'foo/bar.js', false],
    ['http://localhost:3000/signin-oidc*', 'http://localhost:3000/signin-oidc/foo', false],
    ['http://localhost:3000/signin-oidc*', 'http://localhost:3000/signin-oidcnice', true],
    ['**/*.js', '/foo.js', true],
    ['asd/**.js', '/foo.js', false],
    ['**/*.js', 'bar_foo.js', false],
    ['**/api/v[0-9]', 'http://example.com/api/v[0-9]', true],
    ['**/api/v[0-9]', 'http://example.com/api/version', false],
    ['**/api\?param', 'http://example.com/api?param', true],
    ['**/api\?param', 'http://example.com/api-param', false],
    ['**/three-columns/settings.html\?**id=settings-**', 'http://mydomain:8080/blah/blah/three-columns/settings.html?id=settings-e3c58efe-02e9-44b0-97ac-dd138100cf7c&blah', true],
    ['\?', '?', true],
    ['\\', '\\', true],
    ['\\\\', '\\', true],
    ['\[', '[', true],
    ['[a-z]', '[a-z]', true],
    ['$^+.\*()|\?\{\}\[\]', '$^+.*()|?{}[]', true],
    ['http://playwright.dev', 'http://playwright.dev/', true],
    ['http://playwright.dev?a=b', 'http://playwright.dev/?a=b', true],
    ['h*://playwright.dev', 'http://playwright.dev/', true],
    ['http://*.playwright.dev?x=y', 'http://api.playwright.dev/?x=y', true],
    ['**/foo/**', 'http://playwright.dev/foo/bar', true],
    ['?x=y', 'http://playwright.dev/?x=y', true, 'http://playwright.dev'],
    ['./bar?x=y', 'http://playwright.dev/foo/bar?x=y', true, 'http://playwright.dev/foo/'],
    ['http://playwright.dev/foo$$bar', 'http://playwright.dev/foo$$bar', true],
    ['http://playwright.dev/a$&b', 'http://playwright.dev/a$&b', true],
    ['./p$$q', 'http://playwright.dev/p$$q', true, 'http://playwright.dev'],
    ['HtTpS://pLaYwRiGhT.dEv/fooBAR', 'https://playwright.dev/fooBAR', true],
    ['HtTpS://pLaYwRiGhT.dEv/fooBAR', 'https://playwright.dev/fooBAR', true, 'http://ignored'],
    ['https://playwright.dev/fooBAR', 'https://playwright.dev/foobar', false],
    ['https://playwright.dev/foobar?A=B', 'https://playwright.dev/foobar?a=b', false],
    ['http://example.com:80/path', 'http://example.com/path', true],
    ['https://example.com:443/path', 'https://example.com/path', true],
    ['http://example.com:8080/path', 'http://example.com:8080/path', true],
    ['http://localhost:80/**', 'http://localhost/', true],
    ['http://example.com/foo bar', 'http://example.com/foo%20bar', true],
    ['**/?a=b', 'https://localhost:3000/?a=b', true],
    ['**?a=b', 'https://localhost:3000/?a=b', true],
    ['**=b', 'https://localhost:3000/?a=b', true],
    ['my.custom.protocol://**', 'my.custom.protocol://foo', true],
    ['my.{p,y}://**', 'my.p://foo', false],
    ['my.{p,y}://**', 'my.p://foo/', true],
    ['f*e://**', 'file:///foo/', true],
    ['http://localhost:8080/?imple/path.js', 'http://localhost:8080/Simple/path.js', false],
    ['http://playwright.?ev', 'http://playwright.dev/', false],
    ['http://playwright.?ev', 'http://playwright./?ev', true],
    ['http://playwright.dev/f??', 'http://playwright.dev/foo', false],
    ['http://playwright.dev/f??', 'http://playwright.dev/f??', true],
    ['http://playwright.dev\?x=y', 'http://playwright.dev/?x=y', true],
    ['http://playwright.dev/\?x=y', 'http://playwright.dev/?x=y', true],
    ['?bar', 'http://playwright.dev/foo?bar', true, 'http://playwright.dev/foo'],
    ['\\\\?bar', 'http://playwright.dev/foo?bar', true, 'http://playwright.dev/foo'],
    ['**/foo', 'http://second.host/foo', true, 'http://first.host/'],
    ['*//localhost/', 'http://localhost/', true, 'http://playwright.dev/'],
    ['https://foo/**/bar.js', 'https://foo/bar.js', true],
    ['https://foo/**/**/bar.js', 'https://foo/bar.js', true],
    ['chrome:blank', 'chrome:blank', true, 'http://playwright.dev/'],
    ['http://playwright.dev/', 'chrome:blank', false, 'http://playwright.dev/'],
    ['file:*', 'file:blank', true],
    ['file:*', 'notfile:blank', false],
]);

it('names a glob of waitForURL() with a wrong group', function (string $glob, string $why): void {
    expect(fn (): UrlGlob => new UrlGlob($glob, 'about:blank'))->toThrow(BrowserException::class, sprintf('Invalid glob pattern "%s": %s', $glob, $why));
})->with([
    ['**/{a,{b}}', "nested '{' is not supported"],
    ['**/a}', "unmatched '}'"],
    ['**/{a', "unmatched '{'"],
]);

it('sends the whole URL of the option referer, also to another site, as Playwright does', function (string $referer): void {
    $page = opened(site().'/index.html')->page();
    $headers = $page->goto(site().'/headers.php', ['referer' => $referer])->evaluate('JSON.parse(document.body.textContent).referer');

    expect([$headers, $page->evaluate('document.referrer')])->toBe([$referer, $referer]);
})->with(['https://other.test/campaign?a=1', 'http://other.test/campaign?a=1']);

it('names a URL that starts a download, as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();

    expect(fn (): mixed => $page->goto(site().'/download.php'))->toThrow(BrowserException::class, 'Download is starting at '.site().'/download.php');
});
