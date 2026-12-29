<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Events;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Route;
use SorgeIt\PestPluginBrowserCdp\Playwright\UrlMatch;

const NETWORK_EVENTS = ['request', 'response', 'requestFinished', 'requestFailed'];

/**
 * The initializers of the objects of the type that the messages tell, by their guid.
 *
 * @param  list<array<array-key, mixed>>  $messages
 * @return array<string, array<array-key, mixed>>
 */
function createdIn(array $messages, string $type): array
{
    $created = [];

    foreach (told($messages, '__create__') as $params) {
        [$guid, $initializer] = [data_get($params, 'guid'), data_get($params, 'initializer')];

        if (data_get($params, 'type') === $type && is_string($guid) && is_array($initializer)) {
            $created[$guid] = $initializer;
        }
    }

    return $created;
}

/**
 * Answers each route with the call that the closure gives for the request.
 *
 * @param  Closure(array<array-key, mixed>, string): array{string, array<array-key, mixed>}  $answer  gets the initializer of the request and the guid of the route
 * @return Closure(array<string, mixed>): void
 */
function answerRoutes(Closure $answer): Closure
{
    /** @var ArrayObject<string, array<array-key, mixed>> $requests */
    $requests = new ArrayObject;

    return static function (array $event) use ($requests, $answer): void {
        foreach (createdIn([$event], 'Request') as $guid => $request) {
            $requests[$guid] = $request;
        }

        foreach (createdIn([$event], 'Route') as $guid => $route) {
            $request = data_get($route, 'request.guid');
            assert(is_string($request));
            $requests[$guid] = $requests[$request] ?? [];
        }

        if ($event['method'] === 'route') {
            $route = guidOf($event, 'route');
            expect(execute($route, ...$answer($requests[$route] ?? [], $route)))->toBe([]);
        }
    };
}

/**
 * @param  list<array<string, mixed>>  $patterns
 */
function intercept(Page $page, array $patterns): void
{
    ran($page, 'setNetworkInterceptionPatterns', ['patterns' => $patterns]);
}

it('tells the requests of a page and of a frame of another site, with their responses', function (): void {
    $page = framesPage()->page();
    subscribe($page->context(), NETWORK_EVENTS);
    $messages = [...messages(mainFrame($page), 'goto', ['url' => site().'/network.html']), ...messagesFor($page, 2_500)];
    $requests = createdIn($messages, 'Request');
    $responses = createdIn($messages, 'Response');
    $find = static function (string $end) use ($requests): string {
        $guid = array_find_key($requests, static fn (array $request): bool => is_string($request['url'] ?? null) && str_ends_with($request['url'], $end));
        assert(is_string($guid));

        return $guid;
    };
    $document = $find('/network.html');
    $redirected = $find('?text');
    $statuses = array_column($responses, 'status', 'url');

    expect($requests[$document])->toMatchArray(['frame' => ['guid' => mainFrame($page)], 'resourceType' => 'document', 'method' => 'GET', 'isNavigationRequest' => true])
        ->and($requests[$redirected])->toMatchArray(['redirectedFrom' => ['guid' => $find('?redirect')], 'resourceType' => 'fetch', 'isNavigationRequest' => false])
        ->and($requests[$find('?form')])->toMatchArray(['method' => 'POST', 'postData' => base64_encode('name=Ada&city=London')])
        ->and($requests[$find('/frame.html?name=cross')]['frame'] ?? null)->toBe(['guid' => frameGuid($page, true)])
        ->and($statuses[site().'/network.php?redirect'] ?? null)->toBe(302)
        ->and($statuses[site().'/network.php?text'] ?? null)->toBe(200)
        ->and(told($messages, 'request'))->toContain(['request' => ['guid' => $document], 'page' => ['guid' => $page->guid()]])
        ->and(array_column(array_column(told($messages, 'requestFinished'), 'request'), 'guid'))->toContain($document, $redirected)
        ->and(told($messages, 'requestFailed'))->toBe([['request' => ['guid' => $find('hang.php?ms=2000')], 'failureText' => 'net::ERR_ABORTED', 'responseEndTiming' => -1.0, 'page' => ['guid' => $page->guid()]]])
        ->and(told($messages, 'navigated'))->toContain(['url' => site().'/network.html', 'name' => '', 'newDocument' => ['request' => ['guid' => $document]]])
        ->and(static fn (): mixed => execute($document, 'rawRequestHeaders'))->toThrow(NotImplementedException::class)
        ->and(static fn (): mixed => execute((string) array_key_first($responses), 'body'))->toThrow(NotImplementedException::class);
});

it('gives the last requests of a page from the first call on', function (): void {
    $page = opened(site().'/index.html')->page();
    $before = execute($page, 'requests');
    // One from the cache, one with the status 204, and the icon of the site.
    messages(mainFrame($page), 'goto', ['url' => site().'/network.html']);
    messages(mainFrame($page), 'goto', ['url' => site().'/network.html']);
    $messages = messagesOf($page, "Promise.all(Array.from({ length: 101 }, (_, index) => fetch('/network.js?' + index)).concat(fetch('/favicon.ico'))).then(() => 1)");
    $requests = data_get(execute($page, 'requests'), 'requests');

    expect($before)->toBe(['requests' => []])
        ->and(is_countable($requests) ? count($requests) : 0)->toBeGreaterThan(80)->toBeLessThanOrEqual(100)
        ->and(array_filter(array_column(createdIn($messages, 'Request'), 'url'), static fn (mixed $url): bool => is_string($url) && str_contains($url, 'favicon')))->toBe([]);

    subscribe($page, ['request'], false);

    expect(createdIn(messagesOf($page, "fetch('/network.js').then(() => 1)"), 'Request'))->toBe([]);
});

it('lets a test answer a request, change it or end it', function (): void {
    $page = opened(site().'/index.html')->page();
    intercept($page, [['glob' => '**/headers.php*'], ['regexSource' => '/MISSING\/', 'regexFlags' => 'i']]);
    $fetch = static fn (string $url, array $init, Closure $answer): mixed => valueOf(messagesOf($page, sprintf("fetch('%s', %s).then(async (response) => `\${response.status} \${response.headers.get('x-mine')} \${await response.text()}`, (error) => error.name)", $url, json_encode((object) $init)), answerRoutes($answer)));
    $seen = [];
    $fulfilled = $fetch('/missing/1', [], static function (array $request) use (&$seen): array {
        $seen = $request;

        return ['fulfill', ['status' => 201, 'headers' => [['name' => 'x-mine', 'value' => 'yes'], ['name' => 'set-cookie', 'value' => "a=1\nb=2"]], 'body' => 'Mine']];
    });
    $binary = $fetch('/missing/2', [], static fn (): array => ['fulfill', ['body' => base64_encode('Binary'), 'isBase64' => true]]);
    $changed = data_get($fetch('/missing/3', ['method' => 'POST', 'body' => 'a'], static fn (): array => ['continue', [
        'url' => site().'/headers.php?changed', 'method' => 'PUT', 'postData' => base64_encode('changed'), 'isFallback' => false,
        'headers' => [['name' => 'x-mine', 'value' => 'yes'], ['name' => 'origin', 'value' => 'https://example.com'], ['name' => 'X-HTTP-Method', 'value' => 'TRACE'], ['name' => 'sec-mine', 'value' => 'no']],
    ]]), 's');
    assert(is_string($changed));

    expect($fulfilled)->toBe(['s' => '201 yes Mine'])
        ->and($seen['url'] ?? null)->toBe(site().'/missing/1')
        ->and(array_column($page->context()->cookies(), 'value', 'name'))->toMatchArray(['a' => '1', 'b' => '2'])
        ->and($binary)->toBe(['s' => '200 null Binary'])
        ->and($changed)->toStartWith('200 null {')->toContain('"x-mine":"yes"', '"content-length":"7"')->not->toContain('example.com', 'x-http-method', 'sec-mine')
        ->and($fetch('/headers.php', [], static fn (): array => ['continue', ['isFallback' => false]]))->not->toBe(['s' => 'TypeError'])
        ->and($fetch('/headers.php', [], static fn (): array => ['abort', []]))->toBe(['s' => 'TypeError'])
        ->and($fetch('/headers.php', [], static fn (): array => ['abort', ['errorCode' => 'timedout']]))->toBe(['s' => 'TypeError'])
        // As Playwright: no route, and no way to the server.
        ->and($page->evaluate("fetch('/favicon.ico').catch((error) => error.name)"))->toBe('TypeError')
        ->and(execute($page, 'setNetworkInterceptionPatterns', ['patterns' => []]))->toBe([])
        ->and($page->evaluate("fetch('/headers.php').then((response) => response.status)"))->toBe(200);
});

it('refuses a wrong answer to a request', function (): void {
    $page = opened(site().'/index.html')->page();
    intercept($page, [[]]);
    $failures = [];
    $answer = answerRoutes(static function (array $request, string $route) use (&$failures): array {
        $failures = array_map(static fn (array $call): string => failure(static fn (): mixed => execute($route, ...$call)), [
            'code' => ['abort', ['errorCode' => 1]],
            'fallback' => ['continue', []],
        ]);

        expect(static fn (): mixed => execute($route, 'request'))->toThrow(NotImplementedException::class);

        // With a body, the uid of a response counts for nothing.
        execute($route, 'fulfill', ['status' => 200, 'body' => '', 'fetchResponseUid' => '1']);
        $failures['again'] = failure(static fn (): mixed => execute($route, 'abort'));

        return ['fulfill', []];
    });
    $wrong = static fn (string $method, array $params): string => failure(static fn (): array => messagesOf($page, "fetch('/headers.php?' + Math.random()).then(() => 1, () => 2)", answerRoutes(static fn (): array => [$method, $params])));

    expect(failure(static fn (): array => messagesOf($page, "fetch('/headers.php').then(() => 1)", $answer)))->toContain('Route is already handled!')
        ->and($failures['code'] ?? '')->toContain('errorCode: expected string, got number')
        ->and($failures['fallback'] ?? '')->toContain('isFallback: expected boolean, got undefined')
        ->and($failures['again'] ?? '')->toContain('Route is already handled!')
        ->and($wrong('fulfill', ['fetchResponseUid' => '1']))->toContain('Fetch response has been disposed')
        ->and($wrong('abort', ['errorCode' => 'tired']))->toContain('Unknown error code: tired')
        ->and($wrong('continue', ['url' => 'no url', 'isFallback' => false]))->toContain('Invalid URL')
        ->and($wrong('continue', ['url' => 'https://example.com', 'isFallback' => false]))->toContain('New URL must have same protocol as overridden URL')
        ->and($wrong('redirectNavigationRequest', ['url' => site().'/second.html']))->toContain('Assertion error');

    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $sent): array => ($sent['method'] ?? null) === 'Fetch.fulfillRequest'
        ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32602, 'message' => 'Invalid http status code or phrase']]
        : $message);

    try {
        expect($wrong('fulfill', []))->toContain('Invalid http status code or phrase');
    } finally {
        $restore();
    }
});

it('takes any answer to a request that its page gave up', function (): void {
    $page = opened(site().'/index.html')->page();
    intercept($page, [['glob' => '**/headers.php']]);
    $value = valueOf(messagesOf($page, <<<'JS'
        (() => {
            window.controller = new AbortController();

            return fetch('/headers.php', { signal: window.controller.signal }).catch((error) => error.name);
        })()
        JS, answerRoutes(static function () use ($page): array {
        $page->evaluate('window.controller.abort()');
        usleep(100_000);

        return ['fulfill', []];
    })));

    // The page itself goes.
    $context = $page->context();
    $second = guidIn(execute($context, 'newPage'), 'page');
    ran($second, 'setNetworkInterceptionPatterns', ['patterns' => [['glob' => '**/*']]]);
    $closed = failure(static fn (): array => messages('frame@'.substr($second, 5), 'goto', ['url' => site().'/index.html'], answerRoutes(static function () use ($context, $second): array {
        $context->page($second)?->close();

        return ['continue', ['isFallback' => false]];
    })));

    expect($value)->toBe(['s' => 'AbortError'])
        ->and($closed)->toContain('net::ERR_ABORTED');
});

it('gives a request to the page before its context, and leaves those of other pages alone', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $other = $context->page(guidIn(execute($context, 'newPage'), 'page'));
    assert($other instanceof Page);
    $owners = [];
    $answer = static function (array $event) use (&$owners): void {
        if ($event['method'] === 'route') {
            $owners[] = $event['guid'];
            execute(guidOf($event, 'route'), 'fulfill', ['status' => 201]);
        }
    };
    $fetch = static fn (Page $page): mixed => valueOf(messagesOf($page, "fetch('/headers.php').then((response) => response.status)", $answer));
    $other->goto(site().'/second.html');
    $calls = sentDuring(['Fetch.enable', 'Fetch.disable'], static fn () => intercept($page, [['glob' => '**/headers.php']]));
    $statuses = [$fetch($page), $fetch($other)];
    execute($context, 'setNetworkInterceptionPatterns', ['patterns' => [['glob' => '**/headers.php']]]);
    $statuses = [...$statuses, $fetch($page), $fetch($other)];
    $page->close();
    $later = $context->page(guidIn(execute($context, 'newPage'), 'page'));
    assert($later instanceof Page);
    $later->goto('about:blank');

    expect(array_column($calls, 0))->toBe(['Fetch.enable'])
        ->and($statuses)->toBe([['n' => 201], ['n' => 200], ['n' => 201], ['n' => 201]])
        ->and($owners)->toBe([$page->guid(), $page->guid(), $context->guid()])
        ->and($context->events()->isRouting($later))->toBeTrue();

    execute($context, 'setNetworkInterceptionPatterns', ['patterns' => []]);

    expect($context->events()->isRouting($other))->toBeFalse();
});

it('lets a request go on when the test takes its pattern away', function (): void {
    $page = opened(site().'/index.html')->page();
    execute($page->context(), 'setNetworkInterceptionPatterns', ['patterns' => [['glob' => '**/other']]]);
    intercept($page, [['glob' => '**/headers.php']]);
    $late = null;
    // Chrome ends a request only once the page has read its body.
    $messages = messagesOf($page, "fetch('/headers.php').then((response) => response.text().then(() => response.status))", static function (array $event) use ($page, &$late): void {
        if ($event['method'] === 'route') {
            intercept($page, []);
            $late = failure(static fn (): mixed => execute(guidOf($event, 'route'), 'continue', ['isFallback' => false]));
        }
    });

    subscribe($page, NETWORK_EVENTS);

    // Its end came while the test asked for no event, but knew the request.
    expect(valueOf($messages))->toBe(['n' => 200])
        ->and($late)->toBe('Route is already handled!')
        ->and(told($messages, 'response'))->toHaveCount(1)
        ->and(told(messages(mainFrame($page), 'goto', ['url' => site().'/second.html']), 'requestFailed'))->toBe([]);
});

it('ends the requests of a document that goes', function (): void {
    $page = opened(site().'/index.html')->page();
    subscribe($page, NETWORK_EVENTS);
    $started = messagesOf($page, "void fetch('/hang.php?ms=2000').catch(() => null)");
    $messages = [...messagesFor($page, 100), ...messages(mainFrame($page), 'goto', ['url' => site().'/second.html'])];
    $request = array_key_first(createdIn([...$started, ...$messages], 'Request'));

    expect(told($messages, 'requestFailed'))->toBe([['request' => ['guid' => $request], 'failureText' => 'net::ERR_ABORTED', 'responseEndTiming' => -1.0, 'page' => ['guid' => $page->guid()]]]);
});

it('ends the requests of a frame that goes with its document, and a document that still loads', function (): void {
    $page = framesPage()->page();
    subscribe($page, NETWORK_EVENTS);
    $inner = pageInFrame($page, frameGuid($page, true));
    $inner->evaluate("void fetch('/hang.php?ms=3000').catch(() => null)");

    // The events of the commit can come with the next call.
    $messages = [
        ...messages(mainFrame($page), 'goto', ['url' => site().'/stream.php', 'waitUntil' => 'commit']),
        ...messages(mainFrame($page), 'goto', ['url' => site().'/second.html']),
    ];
    $failed = told($messages, 'requestFailed');
    $document = data_get(told($messages, 'navigated'), '0.newDocument.request.guid');

    expect(array_column($failed, 'failureText'))->toBe(['net::ERR_ABORTED', 'net::ERR_ABORTED'])
        ->and($document)->toBeString()
        ->and(data_get($failed, '1.request.guid'))->toBe($document);
});

it('sends the changed headers of a request with its redirect, and follows it without a route', function (): void {
    $page = opened(site().'/index.html')->page();
    subscribe($page, NETWORK_EVENTS);
    intercept($page, [['regexSource' => 'redirect-to-headers|redirect$']]);
    $routes = 0;
    $messages = messagesOf($page, "fetch('/network.php?redirect').then((response) => response.text())", answerRoutes(static function () use (&$routes): array {
        $routes++;

        return ['continue', ['isFallback' => false, 'headers' => [['name' => 'x-mine', 'value' => 'yes']]]];
    }));
    $last = array_find(createdIn($messages, 'Request'), static fn (array $request): bool => ($request['url'] ?? null) === site().'/network.php?text');

    expect(valueOf($messages))->toBe(['s' => 'Hello network'])
        ->and($routes)->toBe(1)
        ->and($last['headers'] ?? null)->toContain(['name' => 'x-mine', 'value' => 'yes']);
});

it('sends a navigation to another URL', function (): void {
    $page = opened(site().'/index.html')->page();
    intercept($page, [['glob' => '**/network.html']]);
    messages(mainFrame($page), 'goto', ['url' => site().'/network.html'], answerRoutes(static fn (): array => ['redirectNavigationRequest', ['url' => site().'/second.html']]));

    expect($page->url())->toBe(site().'/second.html');

    messages(mainFrame($page), 'goto', ['url' => site().'/network.html', 'referer' => 'http://example.com/'], answerRoutes(static fn (): array => ['redirectNavigationRequest', ['url' => site().'/second.html?again']]));

    expect($page->evaluate('document.referrer'))->toBe('http://example.com/');
});

it('answers a request to another origin, also the question of the browser before it', function (): void {
    $page = opened(site().'/index.html')->page();
    $other = str_replace('127.0.0.1', 'localhost', site());
    intercept($page, [['glob' => '**/headers.php*']]);
    $fetch = static fn (array $init, array $answer): mixed => valueOf(messagesOf($page, sprintf("fetch('%s/headers.php', %s).then((response) => response.text(), (error) => error.name)", $other, json_encode($init)), answerRoutes(static fn (): array => ['fulfill', $answer])));

    expect($fetch(['method' => 'PUT', 'headers' => ['x-mine' => 'yes']], ['body' => 'Mine']))->toBe(['s' => 'Mine'])
        ->and($fetch(['method' => 'PUT'], ['body' => 'Mine']))->toBe(['s' => 'Mine'])
        ->and($fetch(['method' => 'GET'], ['body' => 'Mine', 'headers' => [['name' => 'access-control-allow-origin', 'value' => 'https://example.com']]]))->toBe(['s' => 'TypeError']);
});

it('takes the requests of a worker, of a service worker and of a frame that is gone', function (): void {
    $page = opened(site().'/index.html')->page();
    subscribe($page, NETWORK_EVENTS);
    intercept($page, [['glob' => '**/*']]);
    $go = answerRoutes(static fn (): array => ['continue', ['isFallback' => false]]);
    $worker = messagesOf($page, <<<'JS'
        new Promise((resolve) => {
            const source = `fetch('${location.origin}/network.js').then((response) => postMessage(response.status))`;
            new Worker(URL.createObjectURL(new Blob([source]))).onmessage = ({ data }) => resolve(data);
        })
        JS, $go);
    $cached = messagesOf($page, "import('/network.js').then(() => new Promise((resolve) => { const image = new Image(); image.onerror = () => resolve(1); image.src = 'data:image/png,no'; }))", $go);

    expect(valueOf($worker))->toBe(['n' => 200])
        ->and(array_column(createdIn($worker, 'Request'), 'url'))->toContain(site().'/network.js')
        ->and(valueOf($cached))->toBe(['n' => 1]);

    intercept($page, []);

    expect(createdIn(messagesOf($page, "fetch('/network.js?after').then(() => 1)"), 'Route'))->toBe([])
        ->and($page->evaluate("fetch('/network.js').then((response) => response.status)"))->toBe(200);
});

/**
 * The code for the text that the service worker of the page fetches.
 */
function fetchInWorker(string $url): string
{
    return sprintf("navigator.serviceWorker.ready.then((registration) => new Promise((resolve) => { navigator.serviceWorker.addEventListener('message', (event) => resolve(event.data), { once: true }); registration.active.postMessage('%s'); }))", $url);
}

it('tells the requests of a service worker to its context', function (bool $isFirst): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $register = static fn (): mixed => $page->evaluate("navigator.serviceWorker.register('/worker.js').then(() => navigator.serviceWorker.ready).then(() => true)");

    if ($isFirst) {
        $register();
    }

    subscribe($context, NETWORK_EVENTS);

    if (! $isFirst) {
        $register();
    }

    $answered = messagesOf($page, fetchInWorker('/network.php?text'));
    $messages = messagesUntil($page, 'requestFinished', $answered);
    $request = array_find(createdIn($messages, 'Request'), static fn (array $request): bool => $request['url'] === site().'/network.php?text');
    $worker = guidIn($request, 'serviceWorker');
    $failed = messagesUntil($page, 'requestFailed', messagesOf($page, fetchInWorker('http://127.0.0.1:1/')));
    $events = array_filter([...$messages, ...$failed], static fn (array $message): bool => in_array($message['method'] ?? null, NETWORK_EVENTS, true));

    expect(valueOf($answered))->toBe(['s' => 'Hello network'])
        ->and($request)->toMatchArray(['resourceType' => 'fetch', 'method' => 'GET'])->not->toHaveKey('frame')
        ->and(evaluated($worker, '() => self.constructor.name'))->toBe(['s' => 'ServiceWorkerGlobalScope'])
        ->and(array_column(createdIn($messages, 'Response'), 'status', 'url'))->toHaveKey(site().'/network.php?text', 200)
        ->and(told($failed, 'requestFailed'))->toHaveCount(1)
        ->and(array_column($events, 'guid'))->each->toBe($context->guid())
        ->and(array_filter(array_column($events, 'params'), static fn (mixed $params): bool => is_array($params) && isset($params['page'])))->toBe([]);
})->with([
    'that starts after the subscription' => [false],
    'that runs before it' => [true],
]);

it('lets a context answer the requests of a service worker, not a page', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context()->guid();
    $fetch = static fn (string $url, string $method, array $params = []): mixed => valueOf(messagesOf($page, fetchInWorker($url), answerRoutes(static fn (): array => [$method, $params])));
    ran($context, 'setNetworkInterceptionPatterns', ['patterns' => [['glob' => '**/network.php*']]]);
    // The worker starts with the patterns.
    $page->evaluate("navigator.serviceWorker.register('/worker.js').then(() => navigator.serviceWorker.ready).then(() => true)");
    $first = $fetch('/network.php?text', 'fulfill', ['body' => 'Mine']);
    $other = $fetch('/headers.php?auth', 'abort');
    ran($context, 'setHTTPCredentials', ['httpCredentials' => [['username' => 'ada', 'password' => 'secret']]]);
    $second = $fetch('/network.php?text', 'fulfill', ['body' => 'Again']);
    $redirect = failure(static fn (): mixed => $fetch('/network.php?text', 'redirectNavigationRequest', ['url' => site().'/second.html']));
    ran($context, 'setNetworkInterceptionPatterns', ['patterns' => []]);
    intercept($page, [['glob' => '**/*']]);

    expect($first)->toBe(['s' => 'Mine'])
        ->and($other)->not->toBe(['s' => 'Failed to fetch'])
        ->and($second)->toBe(['s' => 'Again'])
        ->and($redirect)->toContain('Assertion error')
        ->and($fetch('/network.php?text', 'abort'))->toBe(['s' => 'Hello network'])
        ->and(data_get($fetch('/headers.php?auth', 'abort'), 's'))->toContain(base64_encode('ada:secret'));

    // The worker gets the patterns while it runs.
    ran($context, 'setNetworkInterceptionPatterns', ['patterns' => [['glob' => '**/network.php*']]]);

    expect($fetch('/network.php?text', 'abort'))->toBe(['s' => 'Failed to fetch']);
});

it('lets a context answer the script of a service worker, with the scripts that it imports', function (): void {
    $page = opened(site().'/index.html')->page();
    ran($page->context()->guid(), 'setNetworkInterceptionPatterns', ['patterns' => [['glob' => '**/mine-*.js']]]);
    $answer = answerRoutes(static fn (array $request): array => ['fulfill', [
        'headers' => [['name' => 'content-type', 'value' => 'text/javascript']],
        'body' => $request['url'] === site().'/mine-worker.js'
            ? "importScripts('/mine-text.js'); addEventListener('message', (event) => event.source.postMessage(self.text))"
            : "self.text = 'Mine'",
    ]]);
    $messages = messagesOf($page, "navigator.serviceWorker.register('/mine-worker.js').then(() => navigator.serviceWorker.ready).then(() => 1)", $answer);
    $requests = createdIn($messages, 'Request');

    expect(array_column($requests, 'url'))->toBe([site().'/mine-worker.js', site().'/mine-text.js'])
        ->and(array_column($requests, 'serviceWorker'))->toHaveCount(2)
        ->and(valueOf(messagesOf($page, fetchInWorker('text'))))->toBe(['s' => 'Mine']);
});

it('takes what Chrome tells of a request in a rare order', function (): void {
    $page = opened(site().'/index.html')->page();
    subscribe($page, NETWORK_EVENTS);
    $main = $page->frames()->main()->id();
    $session = $page->frames()->session($main);
    assert($session instanceof Session);
    $tell = static function (string $method, string $id, array $params = []) use ($session): void {
        $session->emit('method:'.$method, [['requestId' => $id, 'timestamp' => 2, ...$params]]);
    };
    $start = static function (string $id, array $params = []) use ($main, $tell): void {
        $tell('Network.requestWillBeSent', $id, ['frameId' => $main, 'timestamp' => 1, 'wallTime' => 1, 'type' => 'Fetch', 'request' => ['url' => 'https://example.com/'.$id, 'method' => 'GET', 'headers' => []], ...$params]);
    };
    $pause = static fn (string $id) => $tell('Fetch.requestPaused', 'paused-'.$id, ['networkId' => $id, 'request' => ['url' => 'https://example.com/'.$id, 'method' => 'GET', 'headers' => []]]);
    $read = static fn (Closure $call): array => iterator_to_array(Events::read(static function () use ($call): array {
        $call();

        return [];
    }), false);
    $messages = $read(static function () use ($tell, $start): void {
        $start('cached');
        $tell('Network.requestServedFromCache', 'cached');
        $tell('Network.responseReceived', 'cached', ['response' => ['status' => 200, 'timing' => ['requestTime' => 1, 'dnsStart' => 5]]]);
        $start('empty');
        $tell('Network.responseReceived', 'empty', ['response' => ['status' => 204]]);
        $tell('Network.loadingFailed', 'empty', ['errorText' => 'net::ERR_ABORTED']);
        $tell('Network.loadingFailed', 'unknown', ['errorText' => 'net::ERR_ABORTED']);
        $start('data', ['request' => ['url' => 'data:text/plain,a']]);
        $start('gone', ['frameId' => 'gone']);
    });
    $responses = createdIn($messages, 'Response');

    expect(array_column(createdIn($messages, 'Request'), 'url'))->toBe(['https://example.com/cached', 'https://example.com/empty'])
        ->and(data_get(array_values($responses), '0.timing.domainLookupStart'))->toBe(-1.0)
        ->and(told($messages, 'requestFailed'))->toBe([])
        ->and(told($messages, 'requestFinished'))->toHaveCount(1);

    intercept($page, [['glob' => '**/*']]);
    $routed = [];
    $continued = sentDuring(['Fetch.continueRequest'], static function () use ($read, $tell, $start, $pause, &$routed): void {
        $routed = $read(static function () use ($tell, $start, $pause): void {
            $start('gone', ['frameId' => 'gone']);
            $pause('gone');
            $start('again');
            $pause('again');
            $pause('again');
            $start('worker');
            $tell('Network.responseReceived', 'worker', ['response' => ['status' => 200, 'fromServiceWorker' => true]]);
            $pause('early');
            $start('early');
        });
    });

    expect(array_column(createdIn($routed, 'Request'), 'url'))->toBe(['https://example.com/again', 'https://example.com/worker', 'https://example.com/early'])
        ->and(told($routed, 'route'))->toHaveCount(2)
        ->and(told($routed, 'response'))->toHaveCount(1)
        ->and(array_map(static fn (mixed $call): mixed => data_get($call, '1.requestId'), $continued))->toBe(['paused-gone', 'paused-again']);
});

it('matches a URL as Playwright does', function (array $pattern, string $url, bool $matches): void {
    expect(UrlMatch::from($pattern, 'patterns[0]', 'https://example.com/shop/', false)->matches($url))->toBe($matches);
})->with([
    'no pattern' => [[], 'https://example.com/', true],
    'a glob' => [['glob' => '**/*.js'], 'https://example.com/a/b.js', true],
    'a glob of another path' => [['glob' => '**/*.js'], 'https://example.com/a/b.css', false],
    'a path at the base URL' => [['glob' => './cart'], 'https://example.com/shop/cart', true],
    'a regular expression' => [['regexSource' => '~a[^]b\u0063\u{64}', 'regexFlags' => 'gis'], "https://example.com/~A\nBCD", true],
    'a sticky one' => [['regexSource' => 'example', 'regexFlags' => 'y'], 'https://example.com/', false],
]);

it('takes the base URL for a WebSocket', function (): void {
    expect(UrlMatch::from(['glob' => './chat'], 'patterns[0]', 'https://example.com/', true)->matches('wss://example.com/chat'))->toBeTrue();
});

it('names each status of HTTP', function (): void {
    expect(Route::statusText(418))->toBe("I'm a teapot")->and(Route::statusText(299))->toBe('Unknown');
});
