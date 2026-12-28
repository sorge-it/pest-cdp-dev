<?php

declare(strict_types=1);

use Pest\Browser\Playwright\Playwright;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\CookieUrl;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;
use SorgeIt\PestPluginBrowserCdp\Playwright\WritableStream;

/**
 * The headers of a request that the page sends itself.
 */
function requestHeaders(Page $page, string $path = '/headers.php'): mixed
{
    return $page->evaluate(sprintf("fetch('%s').then((response) => response.json())", $path));
}

/**
 * The headers of a request of the service worker of the page.
 */
function workerHeaders(Page $page, string $path = '/headers.php'): mixed
{
    return $page->evaluate(sprintf("navigator.serviceWorker.ready.then((registration) => new Promise((resolve) => { navigator.serviceWorker.addEventListener('message', (event) => resolve(JSON.parse(event.data)), { once: true }); registration.active.postMessage('%s'); }))", $path));
}

/** Fills the storage of an origin with a value of each kind that a database holds. */
const FILL_STORAGE = <<<'JS_WRAP'
(async () => {
    localStorage.setItem('theme', 'dark');
    const root = await navigator.storage.getDirectory();
    const notes = await root.getDirectoryHandle('notes', { create: true });
    const file = await (await notes.getFileHandle('ada.txt', { create: true })).createWritable();
    await file.write('Ada Lovelace');
    await file.close();
    await new Promise((resolve, reject) => {
        const open = indexedDB.open('shop', 3);
        open.onerror = () => reject(open.error);
        open.onupgradeneeded = () => {
            const items = open.result.createObjectStore('items', { keyPath: ['a', 'b'] });
            items.createIndex('byTag', 'tags', { multiEntry: true });
            items.createIndex('byBoth', ['a', 'b'], { unique: true });
            items.put({ a: 1, b: 2, tags: ['x', 'y'], none: null, yes: true });
            const loose = open.result.createObjectStore('loose', { autoIncrement: true });
            const circle = { name: 'circle' };
            circle.self = circle;
            [
                'text', 1.5, NaN, undefined, 12n, new Date(0), /a+/gi, new Map([[{ k: 1 }, new Set([1, 'b'])]]), circle, {}, { 0: 'zero' }, [undefined, null],
                new Uint8Array([1, 2]).buffer, new Int16Array([-1, 300]), new RangeError('Far'),
            ].forEach((value) => loose.add(value));
            loose.put('dated', new Date(1));
            loose.put('listed', ['a', 2]);
        };
        open.onsuccess = () => { open.result.close(); resolve(); };
    });

    return true;
})()
JS_WRAP;

it('gives the cookies of a context, those of a URL, and clears those that match', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context()->guid();
    $expires = time() + 3_600;
    ran($context, 'addCookies', ['cookies' => [
        ['name' => 'plain', 'value' => '1', 'url' => site().'/shop/list'],
        ['name' => 'secure', 'value' => '2', 'domain' => 'example.test', 'path' => '/', 'expires' => $expires, 'httpOnly' => true, 'secure' => true, 'sameSite' => 'None'],
        ['name' => 'session', 'value' => '3', 'domain' => '.example.test', 'path' => '/shop'],
        ['name' => 'part', 'value' => '4', 'domain' => 'parts.test', 'path' => '/', 'secure' => true, 'partitionKey' => 'https://shop.test'],
    ]]);
    $cookies = static function (string ...$urls) use ($context): array {
        $found = data_get(execute($context, 'cookies', ['urls' => $urls]), 'cookies');
        assert(is_array($found));

        return array_column($found, null, 'name');
    };
    $names = static function (string ...$urls) use ($cookies): array {
        $found = array_keys($cookies(...$urls));
        sort($found);

        return $found;
    };
    $all = $cookies();

    expect($all)->toHaveCount(4)
        ->and($all['plain'])->toBe(['name' => 'plain', 'value' => '1', 'domain' => '127.0.0.1', 'path' => '/shop/', 'expires' => -1, 'httpOnly' => false, 'secure' => false, 'sameSite' => 'Lax'])
        ->and($all['secure'])->toBe(['name' => 'secure', 'value' => '2', 'domain' => 'example.test', 'path' => '/', 'expires' => $expires, 'httpOnly' => true, 'secure' => true, 'sameSite' => 'None'])
        ->and($all['part'])->toMatchArray(['partitionKey' => 'https://shop.test', '_crHasCrossSiteAncestor' => true])
        ->and($names('https://example.test/shop/list', site().'/shop/'))->toBe(['plain', 'secure', 'session'])
        ->and($names('http://example.test/shop'))->toBe(['session'])
        ->and($names('https://example.test/'))->toBe(['secure'])
        ->and(static fn (): array => $cookies('example.test'))->toThrow(ExpectationFailedException::class, 'Invalid URL');

    $left = [];

    foreach ([
        ['name' => 'nobody'],
        // Each filter counts.
        ['name' => 'plain', 'path' => '/'],
        ['nameRegexSource' => '^S', 'nameRegexFlags' => 'gi', 'domain' => '.example.test'],
        ['domainRegexSource' => '^parts', 'domainRegexFlags' => '', 'pathRegexSource' => '/', 'pathRegexFlags' => ''],
        [],
    ] as $filters) {
        ran($context, 'clearCookies', $filters);
        $left[] = $names();
    }

    expect($left)->toBe([['part', 'plain', 'secure', 'session'], ['part', 'plain', 'secure', 'session'], ['part', 'plain', 'secure'], ['plain', 'secure'], []])
        ->and(failure(static fn (): mixed => execute($context, 'clearCookies', ['pathRegexSource' => '(', 'pathRegexFlags' => ''])))->toContain('Invalid regular expression');
});

it('tells as Playwright whether a URL takes a cookie', function (string $url, array $cookie, bool $expected): void {
    /** @var array{domain?: string, path?: string, secure?: bool} $cookie */
    expect(new CookieUrl($url)->takes([...['domain' => 'example.test', 'path' => '/', 'secure' => false], ...$cookie]))->toBe($expected);
})->with([
    'the host' => ['http://EXAMPLE.test', [], true],
    'a host below a domain' => ['http://www.example.test', ['domain' => '.example.test'], true],
    'the host of a domain' => ['http://example.test', ['domain' => '.example.test'], true],
    'a host below a host' => ['http://www.example.test', [], false],
    'a host with the same end' => ['http://myexample.test', ['domain' => '.example.test'], false],
    'a path below' => ['http://example.test/shop/list', ['path' => '/shop'], true],
    'a path with the same start' => ['http://example.test/shopping', ['path' => '/shop'], false],
    'a URL without a host' => ['about:blank', ['path' => 'blank'], false],
    'a file' => ['file:///shop/list', [], false],
    'a secure cookie without TLS' => ['http://example.test', ['secure' => true], false],
    'a secure cookie with TLS' => ['https://example.test', ['secure' => true], true],
    'a secure cookie on localhost' => ['http://localhost', ['domain' => 'localhost', 'secure' => true], true],
    'a secure cookie below localhost' => ['http://shop.localhost', ['domain' => 'shop.localhost', 'secure' => true], true],
    'a secure cookie on the loopback of IPv6' => ['http://[::1]', ['domain' => '[::1]', 'secure' => true], true],
    'a secure cookie on the loopback of IPv4' => ['http://127.0.0.9', ['domain' => '127.0.0.9', 'secure' => true], true],
]);

it('runs a script in each document of a context, in a function of its own, until its end', function (): void {
    $page = framesPage()->page();
    $context = $page->context();
    $read = '[window.runs ?? 0, typeof own]';
    $script = guidIn(execute($context, 'addInitScript', ['source' => 'window.runs = (window.runs ?? 0) + 1; var own = 1;']), 'disposable');
    $page->reload();
    $cross = pageInFrame($page, frameGuid($page, true));
    $runs = [$page->evaluate($read), $cross->evaluate($read), $context->newPage()->goto(site().'/index.html')->evaluate($read)];
    ran($script, 'dispose');
    $page->reload();
    $after = [$page->evaluate($read), $context->newPage()->goto(site().'/index.html')->evaluate($read)];

    expect($runs)->toBe([[1, 'undefined'], [1, 'undefined'], [1, 'undefined']])
        ->and($after)->toBe([[0, 'undefined'], [0, 'undefined']])
        ->and(static fn (): mixed => execute($script, 'dispose'))->toThrow(ExpectationFailedException::class, GONE);
});

it('opens a page of a context, and closes the context', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $next = guidIn(execute($context, 'newPage'), 'page');
    ran($next, 'setViewportSize', ['viewportSize' => ['width' => 320, 'height' => 240]]);
    $closed = $page->isClosed();
    ran($context->guid(), 'close', ['reason' => 'Done']);

    expect($next)->not->toBe($page->guid())
        ->and($closed)->toBeFalse()
        ->and($page->isClosed())->toBeTrue()
        ->and(static fn (): mixed => execute($next, 'bringToFront'))->toThrow(ExpectationFailedException::class, GONE);
});

it('leaves no page open that it could not set up', function (): void {
    $page = opened(site().'/index.html')->page();
    $targets = static function () use ($page): int {
        $all = array_column((array) data_get(workerChrome()->send('Target.getTargets'), 'targetInfos'), null, 'targetId');
        $context = data_get($all, $page->frame()->id().'.browserContextId');

        return count(array_filter($all, static fn (mixed $target): bool => data_get($target, 'type') === 'page' && data_get($target, 'browserContextId') === $context));
    };
    $message = refused('Log.enable', static fn (): mixed => execute($page->context(), 'newPage'));

    expect($message)->toContain('Refused')
        ->and(within(5, static fn (): bool => $targets() === 1))->toBeTrue();
});

it('takes back the permissions of a context', function (): void {
    $page = opened(site().'/index.html', ['permissions' => ['geolocation']])->page();
    $granted = static fn (): mixed => $page->evaluate("navigator.permissions.query({ name: 'geolocation' }).then((status) => status.state === 'granted')");
    $before = $granted();
    ran($page->context()->guid(), 'clearPermissions');

    expect($before)->toBeTrue()
        ->and($granted())->toBeFalse();
});

it('sets the headers of each request of a context, before those of a page', function (): void {
    $page = framesPage()->page();
    $context = $page->context();
    $page->evaluate("navigator.serviceWorker.register('/worker.js').then(() => navigator.serviceWorker.ready).then(() => true)");
    ran($page, 'setExtraHTTPHeaders', ['headers' => [['name' => 'X-Page', 'value' => 'page'], ['name' => 'X-Both', 'value' => 'page']]]);
    $cross = pageInFrame($page, frameGuid($page, true));
    $own = static fn (mixed $headers): array => array_intersect_key((array) $headers, ['x-page' => true, 'x-both' => true, 'x-shop' => true, 'x-other' => true]);
    ran($context->guid(), 'setExtraHTTPHeaders', ['headers' => [['name' => 'X-Shop', 'value' => 'Tea'], ['name' => 'X-Both', 'value' => 'context']]]);

    expect($own(requestHeaders($page)))->toEqual(['x-shop' => 'Tea', 'x-both' => 'page', 'x-page' => 'page'])
        ->and($own(requestHeaders($cross)))->toEqual(['x-shop' => 'Tea', 'x-both' => 'page', 'x-page' => 'page'])
        ->and($own(requestHeaders($context->newPage()->goto(site().'/index.html'))))->toEqual(['x-shop' => 'Tea', 'x-both' => 'context'])
        ->and($own(workerHeaders($page)))->toEqual(['x-shop' => 'Tea', 'x-both' => 'context']);

    // The browser has set the headers when the call fails, so it gets those before again.
    $message = refused('Network.setExtraHTTPHeaders', static fn (): mixed => execute($context, 'setExtraHTTPHeaders', ['headers' => [['name' => 'X-Other', 'value' => 'other']]]));

    expect($message)->toContain('Refused')
        ->and($own(requestHeaders($page)))->toEqual(['x-shop' => 'Tea', 'x-both' => 'page', 'x-page' => 'page'])
        ->and($own(workerHeaders($page)))->toEqual(['x-shop' => 'Tea', 'x-both' => 'context']);

    ran($context->guid(), 'setExtraHTTPHeaders', ['headers' => []]);

    expect($own(requestHeaders($page)))->toEqual(['x-both' => 'page', 'x-page' => 'page']);
});

it('sets the credentials of HTTP authentication of a context', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context()->guid();
    $page->evaluate("navigator.serviceWorker.register('/worker.js').then(() => navigator.serviceWorker.ready).then(() => true)");
    // The methods that went out more than once: to the page and to its worker.
    $toBoth = static function (Closure $call): array {
        $counts = array_count_values(array_filter(array_column(sentDuring(['Fetch.enable', 'Fetch.disable'], $call), 0), is_string(...)));

        return array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));
    };
    $set = static fn (mixed ...$credentials): array => $toBoth(static fn () => ran($context, 'setHTTPCredentials', ['httpCredentials' => array_values($credentials)]));
    $ada = ['username' => 'ada', 'password' => 'secret'];
    // The browser pauses the requests already when the call fails, so it lets them go again.
    $back = $toBoth(static function () use ($context, $ada): void {
        expect(refused('Fetch.enable', static fn (): mixed => execute($context, 'setHTTPCredentials', ['httpCredentials' => [$ada]])))->toContain('Refused');
    });
    $wrong = $set([...$ada, 'password' => 'wrong']);
    $denied = requestHeaders($page, '/headers.php?auth');
    // The requests pause already.
    $right = $set($ada);

    expect($back)->toBe(['Fetch.disable'])
        ->and($wrong)->toBe(['Fetch.enable'])
        ->and($denied)->toBe(['denied' => true])
        ->and($right)->toBe([])
        ->and(requestHeaders($page, '/headers.php?auth'))->toHaveKey('authorization', 'Basic '.base64_encode('ada:secret'))
        ->and($set())->toBe(['Fetch.disable'])
        ->and(requestHeaders($page))->toHaveKey('host');
});

it('adds a selector engine to an open page, and names the attribute of a test id', function (): void {
    $page = opened(site().'/options.html')->page();
    $context = $page->context()->guid();
    $frame = mainFrame($page);
    $engine = ['name' => 'late', 'source' => '({ queryAll: (root, name) => [...root.querySelectorAll(name)] })'];
    $resolve = static fn (): mixed => execute($frame, 'resolveSelector', ['selector' => '[data-qa=two]']);
    $before = $resolve();
    ran($context, 'registerSelectorEngine', ['selectorEngine' => $engine]);
    ran($context, 'setTestIdAttributeName', ['testIdAttributeName' => 'data-qa']);

    expect(execute($frame, 'textContent', ['selector' => 'late=li >> nth=1']))->toBe(['value' => 'Two'])
        ->and($before)->not->toBe($resolve())
        ->and($resolve())->toBe(['resolvedSelector' => 'internal:testid=[data-qa="two"s]'])
        ->and(static fn (): mixed => execute($context, 'registerSelectorEngine', ['selectorEngine' => $engine]))->toThrow(ExpectationFailedException::class, '"late" selector engine has been already registered');
});

it('makes files for the test to write, which go with the context', function (): void {
    $context = opened(site().'/index.html')->page()->context();
    $messages = messages($context, 'createTempFiles', ['rootDirName' => '/home/ada/photos/', 'items' => [['name' => 'inner/./../a.txt', 'lastModifiedMs' => 1_000]]]);
    $result = $messages[count($messages) - 1]['result'] ?? null;
    [$root, $file] = [guidIn($result, 'rootDir'), guidIn($result, 'writableStreams.0')];
    $stream = $context->events()->object($file);
    assert($stream instanceof WritableStream);
    $path = $stream->path();
    $dotted = WritableStream::file(dirname($path).'//../photos/.', 'b.txt', null)->path();
    execute($file, 'write', ['binary' => base64_encode('A')]);
    $written = file_get_contents($path);
    removeTree(dirname($path));
    $gone = [failure(static fn (): mixed => execute($file, 'write', ['binary' => base64_encode('B')])), failure(static fn (): mixed => execute($file, 'close'))];
    $create = static fn (string $name): string => failure(static fn (): mixed => execute($context, 'createTempFiles', ['items' => [['name' => $name]]]));

    expect(array_keys(createdIn($messages, 'WritableStream')))->toBe([$root, $file])
        ->and($path)->toEndWith('/photos/a.txt')
        ->and($dotted)->toBe(dirname($path).'/b.txt')
        ->and($written)->toBe('A')
        ->and($gone)->toBe([sprintf('The file %s could not be written.', $path), sprintf('The time of the file %s could not be set.', $path)])
        ->and(failure(static fn (): mixed => execute($file, 'write', ['binary' => ''])))->toBe('write after end')
        ->and(failure(static fn (): mixed => execute($file, 'write')))->toBe('binary: expected base64-encoded buffer, got undefined')
        ->and(static fn (): mixed => execute($file, 'read'))->toThrow(NotImplementedException::class, '`WritableStream.read`')
        ->and(failure(static fn (): mixed => execute($root, 'write', ['binary' => ''])))->toBe('Cannot write to a directory')
        ->and(failure(static fn (): mixed => execute($root, 'close')))->toBe('Cannot close a directory')
        ->and($create('../a.txt'))->toBe("Path '../a.txt' escapes root directory")
        ->and($create('/a.txt'))->toBe("Path '/a.txt' escapes root directory")
        ->and($create('a/..'))->toStartWith('EISDIR: illegal operation on a directory');

    $uploads = dirname($path, 3);
    $isThere = is_dir($uploads);
    $context->close();

    expect($isThere)->toBeTrue()
        ->and(is_dir($uploads))->toBeFalse();
});

it('does not pause a test, as the server of Playwright without its debugger, and shows it in the trace', function (): void {
    $context = opened(site().'/index.html')->page()->context();
    $context->tracing()->start('pause');
    $result = execute($context, 'pause');
    execute($context, 'exposeConsoleApi');
    execute($context, 'createTempFiles', ['items' => []]);
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);

    expect($result)->toBe([])
        ->and(array_column(eventsOf($events, 'before', 'class', 'BrowserContext'), 'method'))->toBe(['pause']);
});

it('stops the clock of a context, moves it and lets it go on', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context()->guid();
    $start = 1_893_456_000_000;
    $read = static fn (): mixed => $page->evaluate('[Date.now(), window.ticks]');
    ran($context, 'clockInstall', ['timeString' => '2030-01-01T00:00:00Z']);
    // A text goes before a number.
    ran($context, 'clockPauseAt', ['timeNumber' => 1, 'timeString' => '2030-01-01T01:00:00Z']);
    $page->evaluate('(() => { window.ticks = 0; setInterval(() => window.ticks++, 1000); })()');
    $time = $start + 3_600_000;
    $states = [$read()];

    foreach ([
        ['clockRunFor', ['ticksNumber' => 3_000]],
        ['clockRunFor', ['ticksString' => '5']],
        ['clockRunFor', ['ticksNumber' => 9_000, 'ticksString' => '']],
        ['clockRunFor', []],
        // A timer that is due more than once fires once.
        ['clockFastForward', ['ticksString' => '01:00']],
        ['clockFastForward', ['ticksString' => '01:00:02']],
        ['clockPauseAt', ['timeNumber' => $time + 4_000_000]],
        ['clockSetFixedTime', ['timeNumber' => $start]],
        ['clockSetFixedTime', []],
        ['clockSetFixedTime', ['timeString' => '']],
    ] as [$method, $params]) {
        ran($context, $method, $params);
        $states[] = $read();
    }

    expect($states)->toBe([
        [$time, 0], [$time + 3_000, 3], [$time + 8_000, 8], [$time + 8_000, 8], [$time + 8_000, 8], [$time + 68_000, 9], [$time + 3_670_000, 10],
        [$time + 4_000_000, 11], [$start, 11], [0, 11], [0, 11],
    ]);

    ran($context, 'clockPauseAt', ['timeNumber' => $start]);
    $page->reload();
    $paused = $page->evaluate('Date.now()');
    ran($context, 'clockResume');

    expect($paused)->toBe($start)
        ->and(within(5, static fn (): bool => $page->evaluate('Date.now()') > $start + 100))->toBeTrue();
});

it('reads a time in the time zone of the machine, not of the page', function (): void {
    $page = opened(site().'/index.html', ['timezoneId' => 'Pacific/Apia'])->page();
    ran($page->context()->guid(), 'clockSetFixedTime', ['timeString' => '2030-01-01T00:00:00']);
    $time = "Date.parse('2030-01-01T00:00:00')";

    expect($page->evaluate('Date.now()'))->toBe(opened(site().'/index.html')->page()->evaluate($time))
        ->not->toBe($page->evaluate($time));
});

it('names a time or a number of ticks that no clock takes as Playwright does', function (string $method, array $params, string $message): void {
    $context = opened(site().'/index.html')->page()->context();
    ran($context->guid(), 'clockInstall', ['timeNumber' => 1_893_456_000_000]);

    expect(static fn (): mixed => execute($context, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    'a text that is no time' => ['clockSetSystemTime', ['timeString' => 'soon'], 'Invalid date: soon'],
    'a text that is no number of ticks' => ['clockRunFor', ['ticksString' => 'soon'], "Clock only understands numbers, 'mm:ss' and 'hh:mm:ss'"],
    'more than 59 seconds' => ['clockFastForward', ['ticksString' => '01:75'], 'Invalid time 01:75'],
    'a step back' => ['clockRunFor', ['ticksNumber' => -1], 'Negative ticks are not supported'],
    'a pause in the past' => ['clockPauseAt', ['timeNumber' => 1_000], 'Cannot fast-forward to the past'],
    'a time that is a text' => ['clockInstall', ['timeNumber' => '1'], 'timeNumber: expected float, got string'],
]);

it('makes a credential of WebAuthn, gives it to the page and deletes it', function (): void {
    $page = opened(str_replace('127.0.0.1', 'localhost', site()).'/index.html')->page();
    $context = $page->context()->guid();
    $credential = data_get(execute($context, 'credentialsCreate', ['rpId' => 'localhost', 'signCount' => 4]), 'credential');
    $message = refused('Runtime.addBinding', static fn (): mixed => execute($context, 'credentialsInstall'));
    // A call after a failed one does all of it.
    $sent = sentDuring(['Runtime.addBinding'], static fn () => ran($context, 'credentialsInstall'));
    $id = data_get($credential, 'id');
    assert(is_string($id));
    $kept = execute($context, 'credentialsGet', ['id' => $id]);
    $signed = $page->evaluate("navigator.credentials.get({ publicKey: { challenge: new Uint8Array(16), rpId: 'localhost' } }).then((credential) => credential.id)");
    ran($context, 'credentialsDelete', ['id' => $id]);

    expect($credential)->toHaveKeys(['id', 'rpId', 'userHandle', 'privateKey', 'publicKey', 'signCount'])
        ->and($credential)->toMatchArray(['rpId' => 'localhost', 'signCount' => 4])
        ->and($message)->toContain('Refused')
        ->and($sent)->toHaveCount(1)
        ->and($kept)->toBe(['credentials' => [$credential]])
        ->and($signed)->toBe($id)
        ->and(execute($context, 'credentialsGet'))->toBe(['credentials' => []]);
});

it('gives the storage state of a context, which another context takes', function (): void {
    $other = str_replace('127.0.0.1', 'localhost', site());
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $page->evaluate("localStorage.setItem('left', 'behind')");
    // An origin without a storage is not in the state.
    $page->goto(str_replace('127.0.0.1', 'empty.localhost', site()).'/index.html');
    $page->goto($other.'/index.html');
    $page->evaluate(FILL_STORAGE);

    $context->addCookies([['name' => 'session', 'value' => 'ada', 'url' => $other]]);
    execute($context, 'credentialsCreate', ['rpId' => 'localhost']);
    $all = ['indexedDB' => true, 'opfs' => true, 'credentials' => true];
    $state = execute($context, 'storageState', $all);
    assert(is_array($state));
    $plain = execute($context, 'storageState');
    $next = Worker::newContext(['storageState' => $state]);
    $byOrigin = static fn (mixed $state): array => array_column((array) data_get($state, 'origins'), null, 'origin');
    $origins = $byOrigin($state);
    $records = array_column((array) data_get($origins[$other], 'indexedDB.0.stores.1.records'), 'valueEncoded', 'key');
    $again = execute($next, 'storageState', $all);

    expect(array_keys($state))->toBe(['cookies', 'origins', 'credentials'])
        ->and(data_get($state, 'cookies.*.name'))->toBe(['session'])
        ->and(data_get($state, 'credentials'))->toHaveCount(1)
        ->and(array_keys($origins))->toEqualCanonicalizing([site(), $other])
        ->and($origins[site()])->toBe(['origin' => site(), 'localStorage' => [['name' => 'left', 'value' => 'behind']], 'indexedDB' => [], 'opfs' => []])
        ->and(data_get($origins[$other], 'indexedDB.0.stores.0.records'))->toBe([['value' => ['a' => 1, 'b' => 2, 'tags' => ['x', 'y'], 'none' => null, 'yes' => true]]])
        ->and(data_get($origins[$other], 'opfs'))->toBe([['path' => 'notes', 'type' => 'directory'], ['path' => 'notes/ada.txt', 'type' => 'file', 'base64' => base64_encode('Ada Lovelace')]])
        // A value that JSON cannot carry, one that contains itself, and one that PHP reads as an array.
        ->and($records)->toMatchArray([
            3 => ['v' => 'NaN'],
            5 => ['bi' => '12'],
            6 => ['d' => '1970-01-01T00:00:00.000Z'],
            9 => ['o' => [['k' => 'name', 'v' => 'circle'], ['k' => 'self', 'v' => ['ref' => 1]]], 'id' => 1],
            10 => ['o' => [], 'id' => 1],
        ])
        ->and(data_get($again, 'cookies'))->toBe(data_get($state, 'cookies'))
        ->and(data_get($again, 'credentials'))->toBe(data_get($state, 'credentials'))
        ->and($byOrigin($again))->toEqual($origins)
        ->and($plain)->not->toHaveKey('credentials')
        ->and($byOrigin($plain)[$other])->toBe(['origin' => $other, 'localStorage' => [['name' => 'theme', 'value' => 'dark']]]);
});

it('gives the storage of a frame of another site too', function (): void {
    // Chrome gives such a frame a storage for each site around it, unless this is off.
    Chromium::addArguments('--site-per-process', '--disable-features=ThirdPartyStoragePartitioning');
    $page = opened(site().'/frames.html')->page();
    pageInFrame($page, frameGuid($page, true))->evaluate("localStorage.setItem('theme', 'dark')");

    expect(within(5, static fn (): bool => data_get(execute($page->context(), 'storageState'), 'origins') === [
        ['origin' => str_replace('127.0.0.1', 'localhost', site()), 'localStorage' => [['name' => 'theme', 'value' => 'dark']]],
    ]))->toBeTrue();
});

it('names a storage that it cannot read as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->evaluate("new Promise((resolve) => { const open = indexedDB.open(''); open.onsuccess = () => { open.result.close(); resolve(true); }; })");

    expect(failure(static fn (): mixed => execute($page->context(), 'storageState', ['indexedDB' => true])))->toContain('Unable to serialize IndexedDB: Database name is empty')
        ->and(execute($page->context(), 'storageState'))->toBe(['cookies' => [], 'origins' => []]);
});

it('sets the storage state of a context in place of what it has', function (): void {
    $other = str_replace('127.0.0.1', 'localhost', site());
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $guid = $context->guid();
    $page->evaluate("localStorage.setItem('old', '1')");
    $context->addCookies([['name' => 'old', 'value' => '1', 'url' => site()]]);
    $credential = data_get(execute($context, 'credentialsCreate', ['rpId' => 'localhost']), 'credential');
    execute($context, 'credentialsCreate', ['rpId' => 'example.test']);
    ran($guid, 'credentialsInstall');
    $state = [
        'cookies' => [['name' => 'new', 'value' => '2', 'url' => $other]],
        'origins' => [['origin' => $other, 'localStorage' => [['name' => 'new', 'value' => '2']]]],
        'credentials' => [$credential],
    ];
    ran($guid, 'setStorageState', ['storageState' => $state]);

    // An open page learns of the change a moment later.
    expect(within(5, static fn (): bool => $page->evaluate('localStorage.length') === 0))->toBeTrue()
        ->and($context->newPage()->goto($other.'/index.html')->evaluate('({ ...localStorage })'))->toBe(['new' => '2'])
        ->and(data_get(execute($guid, 'cookies', ['urls' => []]), 'cookies.*.name'))->toBe(['new'])
        ->and(execute($guid, 'credentialsGet'))->toBe(['credentials' => [$credential]]);

    $message = refused('Network.clearBrowserCache', static fn (): mixed => execute($guid, 'setStorageState', ['storageState' => $state]));
    $installed = 'window.__pwWebAuthnInstalled !== undefined';
    $before = $page->evaluate($installed);
    // Without a state, the context has nothing after it.
    ran($guid, 'setStorageState');
    $page->reload();
    $after = $page->evaluate($installed);
    ran($guid, 'credentialsInstall');

    expect($message)->toContain("Error setting storage state:\n")->toContain('Refused')
        ->and([$before, $after, $page->evaluate($installed)])->toBe([true, false, true])
        ->and(execute($guid, 'storageState', ['credentials' => true]))->toBe(['cookies' => [], 'origins' => [], 'credentials' => []]);
});

it('keeps the cache off while the credentials of a context pause its requests', function (): void {
    $context = opened(site().'/index.html', ['httpCredentials' => [['username' => 'ada', 'password' => 'secret']]])->page()->context()->guid();
    $sent = sentDuring(['Network.setCacheDisabled'], static fn () => ran($context, 'setStorageState'));

    expect(array_unique(array_column($sent, 1), SORT_REGULAR))->toBe([['cacheDisabled' => true]]);
});

it('keeps the browser when a call to a context runs out of its own time', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $unanswered = static function (string $method, Closure $call): string {
        Playwright::setTimeout(300);
        $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $sent): ?array => ($sent['method'] ?? null) === $method ? null : $message);

        try {
            return failure($call);
        } finally {
            $restore();
            Playwright::setTimeout(5_000);
        }
    };
    $message = $unanswered('Storage.getCookies', static fn (): mixed => execute($context, 'cookies', ['urls' => []]));
    $title = $page->evaluate('document.title');
    $downloads = $context->downloads();
    assert(is_string($downloads));
    mkdir($downloads, 0o755, true);
    touch($downloads.'/report.pdf');
    $nested = static fn (): mixed => workerChrome()->stayDuring(static function () use ($context): array {
        workerChrome()->stayDuring(static fn (): bool => true);

        return $context->cookies();
    });

    expect($message)->toContain('Storage.getCookies')
        ->and($title)->not->toBe('')
        ->and(static fn (): string => $unanswered('Storage.getCookies', $nested))->toThrow(TimeoutException::class, 'Storage.getCookies')
        ->and(workerChrome()->isRunning())->toBeTrue()
        ->and($unanswered('Target.disposeBrowserContext', static fn (): mixed => execute($context, 'close')))->toContain('Target.disposeBrowserContext')
        ->and(workerChrome()->isRunning())->toBeTrue()
        ->and(is_dir($downloads))->toBeFalse();
});

it('names a wrong parameter of a call to a context as the validator of Playwright does', function (string $method, array $params, string $message): void {
    $context = opened(site().'/index.html')->page()->context();

    expect(static fn (): mixed => execute($context, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    'no cookies' => ['addCookies', [], 'cookies: expected array, got undefined'],
    'a cookie without a value' => ['addCookies', ['cookies' => [['name' => 'a']]], 'cookies[0].value: expected string, got undefined'],
    'no source' => ['addInitScript', [], 'source: expected string, got undefined'],
    'a pattern that is a number' => ['clearCookies', ['nameRegexSource' => 1], 'nameRegexSource: expected string, got number'],
    'ticks that are a text' => ['clockRunFor', ['ticksNumber' => '1'], 'ticksNumber: expected float, got string'],
    'a reason that is a number' => ['close', ['reason' => 1], 'reason: expected string, got number'],
    'no URLs' => ['cookies', [], 'urls: expected array, got undefined'],
    'no party' => ['credentialsCreate', [], 'rpId: expected string, got undefined'],
    'a count with a fraction' => ['credentialsCreate', ['rpId' => 'a', 'signCount' => 1.5], 'signCount: expected integer, got float 1.5'],
    'no id' => ['credentialsDelete', [], 'id: expected string, got undefined'],
    'no files' => ['createTempFiles', [], 'items: expected array, got undefined'],
    'a file without a name' => ['createTempFiles', ['items' => [[]]], 'items[0].name: expected string, got undefined'],
    'a time that is a text' => ['createTempFiles', ['items' => [['name' => 'a', 'lastModifiedMs' => '1']]], 'items[0].lastModifiedMs: expected float, got string'],
    'a directory that is a number' => ['createTempFiles', ['rootDirName' => 1, 'items' => []], 'rootDirName: expected string, got number'],
    'no engine' => ['registerSelectorEngine', [], 'selectorEngine: expected object, got undefined'],
    'an engine without a source' => ['registerSelectorEngine', ['selectorEngine' => ['name' => 'a']], 'selectorEngine.source: expected string, got undefined'],
    'an engine of Playwright' => ['registerSelectorEngine', ['selectorEngine' => ['name' => 'css', 'source' => '']], '"css" is a predefined selector engine'],
    'a header without a value' => ['setExtraHTTPHeaders', ['headers' => [['name' => 'a']]], 'headers[0].value: expected string, got undefined'],
    'credentials without a password' => ['setHTTPCredentials', ['httpCredentials' => [['username' => 'a']]], 'httpCredentials[0].password: expected string, got undefined'],
    'a state that is a file' => ['setStorageState', ['storageState' => 'state.json'], 'storageState: expected object, got string'],
    'no attribute' => ['setTestIdAttributeName', [], 'testIdAttributeName: expected string, got undefined'],
    'a flag that is a number' => ['storageState', ['indexedDB' => 1], 'indexedDB: expected boolean, got number'],
]);
