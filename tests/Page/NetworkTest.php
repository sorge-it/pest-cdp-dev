<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Limits;

/**
 * What a `fetch()` of the page gives: `loaded`, or the message of its failure.
 */
const FETCH = "fetch('/second.html').then(() => 'loaded', (error) => error.message)";

it('takes the page offline and online again, also with the option offline of visit(), and names a navigation that fails offline', function (): void {
    $page = visit(site().'/index.html');
    $page->script("window.events = []; addEventListener('offline', () => events.push('offline')); addEventListener('online', () => events.push('online'))");

    // A second call with the same state changes nothing, as in Playwright.
    $page->offline()->offline();
    $offline = $page->script('Promise.all([navigator.onLine, '.FETCH.'])');
    // A later page of the context starts without the network as well.
    $later = $page->page()->context()->newPage()->evaluate('navigator.onLine');
    $page->online();
    // A navigation that fails leaves the error page of Chrome, so it gets a page of its own.
    $cut = visit(site().'/index.html')->offline();
    $navigation = withoutPicture(failure(fn (): mixed => $cut->navigate(site().'/second.html')));

    expect($offline)->toBe([false, 'Failed to fetch'])
        ->and($later)->toBeFalse()
        ->and($navigation)->toStartWith('net::ERR_INTERNET_DISCONNECTED at '.site().'/second.html')
        ->and($page->script('Promise.all([navigator.onLine, '.FETCH.', events])'))->toBe([true, 'loaded', ['offline', 'online']])
        ->and(failure(fn (): mixed => visit(site().'/index.html', ['offline' => true])->url()))->toBe('net::ERR_INTERNET_DISCONNECTED at '.site().'/index.html')
        ->and(failure(fn (): mixed => visit(site().'/index.html', ['offline' => 'yes'])->url()))->toBe('offline: expected boolean, got string');

    $online = visit(site().'/index.html', ['offline' => false]);

    expect($online->script('Promise.all([navigator.onLine, '.FETCH.'])'))->toBe([true, 'loaded']);
});

it('sends the extra headers and the credentials of HTTP authentication, as Playwright does', function (): void {
    $other = str_replace('127.0.0.1', 'localhost', site());
    $ada = ['username' => 'ada', 'password' => 'secret'];
    $headers = static fn (string $url, array $credentials): mixed => visit($url, ['httpCredentials' => $credentials])->script('JSON.parse(document.body.textContent)');
    // As `mergeHeaders()`: one header for each name in any case, the last of the name wins.
    $page = visit(site().'/headers.php', ['extraHTTPHeaders' => [['name' => 'X-Extra', 'value' => 'one'], ['name' => 'x-extra', 'value' => 'two'], ['name' => 'X-Other', 'value' => 'three']]]);
    $messages = array_map(static fn (array $options): string => failure(fn (): mixed => visit(site().'/index.html', $options)->url()), [
        ['extraHTTPHeaders' => ['X-Extra' => 'one']],
        ['extraHTTPHeaders' => [['name' => 'X-Extra']]],
        ['httpCredentials' => $ada],
        ['httpCredentials' => [[...$ada, 'send' => 'first']]],
    ]);

    expect($page->script('JSON.parse(document.body.textContent)'))->toMatchArray(['x-extra' => 'two', 'x-other' => 'three'])
        ->and($page->script("fetch('/headers.php').then((response) => response.json()).then((headers) => headers['x-extra'])"))->toBe('two')
        ->and($headers(site().'/headers.php?auth', [$ada]))->toHaveKey('authorization', 'Basic '.base64_encode('ada:secret'))
        // The origin counts in any case; the credentials of another origin answer no request.
        ->and($headers($other.'/headers.php?auth', [[...$ada, 'origin' => strtoupper($other)]]))->toHaveKey('authorization')
        ->and($headers(site().'/headers.php?auth', [[...$ada, 'origin' => $other]]))->toBe(['denied' => true])
        // A second request for credentials cancels, so a wrong password ends at the answer 401.
        ->and($headers(site().'/headers.php?auth', [['username' => 'ada', 'password' => 'wrong']]))->toBe(['denied' => true])
        // As in Playwright, `send` acts only on the requests of `APIRequestContext`: a page sends
        // the credentials when the server asks for them.
        ->and($headers(site().'/headers.php', [[...$ada, 'send' => 'always']]))->not->toHaveKey('authorization')
        ->and($headers(site().'/headers.php?auth', [[...$ada, 'send' => 'always']]))->toHaveKey('authorization')
        ->and($messages)->toBe([
            'extraHTTPHeaders: expected array, got object',
            'extraHTTPHeaders[0].value: expected string, got undefined',
            'httpCredentials: expected array, got object',
            'httpCredentials[0].send: expected one of (always|unauthorized)',
        ]);

    // Each request waits for the package; one whose events are over the message limit goes on,
    // also when it is the first to ask for credentials.
    Limits::setMessage(1 << 20);

    try {
        $posted = visit(site().'/headers.php', ['httpCredentials' => [$ada]])
            ->script("fetch('/headers.php?auth', { method: 'POST', body: 'x'.repeat(2 << 20) }).then((response) => response.json()).then((headers) => [headers['content-length'], headers.authorization])");
    } finally {
        Limits::setMessage(16 << 20);
    }

    // A challenge whose source the package cannot read gets no credentials.
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message): array {
        if (($message['method'] ?? null) === 'Fetch.authRequired' && is_array($message['params'] ?? null)) {
            $message['params']['authChallenge'] = (object) [];
        }

        return $message;
    });

    try {
        $sourceless = $headers(site().'/headers.php?auth', [$ada]);
    } finally {
        $restore();
    }

    // Chrome asks for credentials only for a request that waits, so a request of the page reaches
    // the server only when the test reads the browser again (Rules for tests).
    $name = bin2hex(random_bytes(8));
    $hit = sys_get_temp_dir().'/cdp-hit-'.$name;
    $waiting = visit(site().'/index.html', ['httpCredentials' => [$ada]]);
    $waiting->script("setTimeout(() => { window.hit = fetch('/hit.php?name={$name}').then((response) => response.text()); }, 200); null");
    usleep(1_000_000);
    $before = is_file($hit);
    $answer = $waiting->script('window.hit');

    expect($posted)->toBe([(string) (2 << 20), 'Basic '.base64_encode('ada:secret')])
        ->and($sourceless)->toBe(['denied' => true])
        ->and([$before, $answer, is_file($hit)])->toBe([false, 'hit', true]);

    unlink($hit);
});

it('sends the requests of the page through the proxy of the option, and the loopback only as Playwright does', function (): void {
    $port = parse_url(site(), PHP_URL_PORT);

    fixtureServer('proxy.php', static function (string $proxy) use ($port): void {
        // The proxy answers each request itself, with the URL that it got.
        $proxied = static fn (string $url, array $options): ?string => visit($url, ['proxy' => ['server' => $proxy, ...$options]])->text('#target');

        expect($proxied(site().'/index.html', []))->toBe(site().'/index.html')
            ->and(visit('http://example.test/page', ['proxy' => ['server' => 'http://'.$proxy]])->text('#target'))->toBe('http://example.test/page')
            // A host of the loopback in `bypass` lets the loopback go past the proxy, as in Chrome.
            ->and(visit(site().'/index.html', ['proxy' => ['server' => $proxy, 'bypass' => '127.0.0.1']])->assertTitle('Fixture')->url())->toBe(site().'/index.html')
            ->and(visit("http://app.localhost:{$port}/index.html", ['proxy' => ['server' => $proxy, 'bypass' => ' other.test , app.localhost ']])->assertTitle('Fixture')->url())->toBe("http://app.localhost:{$port}/index.html")
            ->and($proxied(site().'/index.html', ['bypass' => 'app.localhost']))->toBe(site().'/index.html');
    });

    fixtureServer('proxy.php', static function (string $proxy): void {
        expect(visit(site().'/index.html', ['proxy' => ['server' => $proxy, 'username' => 'ada', 'password' => 'secret']])->text('#target'))->toBe(site().'/index.html')
            // A second request for credentials cancels, so a wrong password ends at the answer 407.
            ->and(visit(site().'/index.html', ['proxy' => ['server' => $proxy, 'username' => 'ada', 'password' => 'wrong']])->script('document.body.textContent'))->toBe('Denied');
    }, 'ada:secret');

    $messages = array_map(static fn (array $proxy): string => failure(fn (): mixed => visit(site().'/index.html', ['proxy' => $proxy])->url()), [
        ['bypass' => 'example.test'],
        ['server' => 'socks5://127.0.0.1:1080', 'username' => 'ada'],
        ['server' => 'socks4://127.0.0.1:1080', 'password' => 'secret'],
        ['server' => ':3128'],
    ]);

    expect($messages)->toBe([
        'proxy.server: expected string, got undefined',
        'Browser does not support socks5 proxy authentication',
        'Socks4 proxy protocol does not support authentication',
        'Invalid URL',
    ]);
});

it('gives an iframe of another site and a service worker the state of the context, as Playwright does', function (): void {
    // The frame of `cross.html` comes from another site, in its own process.
    Chromium::addArguments('--site-per-process');
    $options = [
        'extraHTTPHeaders' => [['name' => 'X-Extra', 'value' => 'one']],
        'httpCredentials' => [['username' => 'ada', 'password' => 'secret']],
        'geolocation' => ['latitude' => 52.52, 'longitude' => 13.405],
        'permissions' => ['geolocation'],
        'deviceScaleFactor' => 1,
    ];
    $read = "fetch('/headers.php?auth').then((response) => response.json()).then((headers) => [headers['x-extra'], headers.authorization], (error) => error.message)";
    $position = 'new Promise((resolve) => navigator.geolocation.getCurrentPosition((position) => resolve([position.coords.latitude, position.coords.longitude]), (error) => resolve(error.message)))';
    // The frame gets the credentials of WebAuthn from the authenticator of its page.
    $id = rtrim(strtr(base64_encode('credential-of-ada'), '+/', '-_'), '=');
    $credential = ['id' => $id, 'rpId' => 'localhost', 'userHandle' => '', 'privateKey' => '', 'publicKey' => '', 'signCount' => 0];
    $page = visit(site().'/cross.html', [...$options, 'storageState' => ['credentials' => [$credential]]]);
    $frame = [];
    $page->withinFrame('#cross', function (AwaitableWebpage $cross) use (&$frame, $read, $position): void {
        $frame[] = $cross->script($read);
        $frame[] = $cross->script($position);
        $frame[] = $cross->script("navigator.credentials.get({ publicKey: { challenge: new Uint8Array(16), rpId: 'localhost' } }).then((credential) => credential.id)");
    });
    $sessions = count($page->page()->frames()->sessions());
    // A dedicated worker, and a worker that it starts, fetch with the network of the page.
    $dedicated = static fn (mixed $message): string => sprintf("new Promise((resolve) => { const worker = new Worker('/dedicated.js'); worker.onmessage = (event) => resolve(JSON.parse(event.data)); worker.postMessage(%s); })", json_encode($message, JSON_THROW_ON_ERROR));
    $workers = [$page->script($dedicated('/headers.php?auth')), $page->script($dedicated(['nested' => '/headers.php?auth']))];
    $page->offline();
    $page->withinFrame('#cross', function (AwaitableWebpage $cross) use (&$frame, $read): void {
        $frame[] = $cross->script("Promise.all([navigator.onLine, {$read}])");
    });

    // The worker fetches the URL of the message itself, in its own session.
    $ask = "navigator.serviceWorker.ready.then((registration) => new Promise((resolve) => { navigator.serviceWorker.addEventListener('message', (event) => resolve(event.data), { once: true }); registration.active.postMessage('/headers.php?auth'); }))";
    $worker = visit(site().'/index.html', $options);
    // Chrome restarts a worker after a crash, and it waits again until it may run, as the first time.
    $session = null;
    $resumed = [];
    $restore = interceptSocket(workerChrome()->connection(), static function (string $data) use (&$resumed): void {
        $call = json_decode($data, true);

        if (is_array($call) && ($call['method'] ?? null) === 'Runtime.runIfWaitingForDebugger') {
            $resumed[] = $call['sessionId'] ?? null;
        }
    }, static function (array $received) use (&$session): array {
        $messages = [];

        foreach ($received as $raw) {
            $messages[] = $raw;
            $message = json_decode($raw, true);
            // The page attaches in a session of its own, and detaches at once.
            $params = is_array($message) && ! isset($message['sessionId']) && ($message['method'] ?? null) === 'Target.attachedToTarget' && is_array($message['params'] ?? null) ? $message['params'] : [];

            if (is_array($params['targetInfo'] ?? null) && ($params['targetInfo']['type'] ?? null) === 'service_worker') {
                $session = $params['sessionId'];
                $messages[] = json_encode(['method' => 'Inspector.targetReloadedAfterCrash', 'params' => (object) [], 'sessionId' => $session], JSON_THROW_ON_ERROR);
            }
        }

        return $messages;
    });

    try {
        $worker->script("navigator.serviceWorker.register('/worker.js').then(() => 'registered')");
        $online = $worker->script($ask.'.then((text) => JSON.parse(text))');
    } finally {
        $restore();
    }

    $worker->offline();

    expect($sessions)->toBe(1)
        ->and($workers[0])->toMatchArray(['x-extra' => 'one', 'authorization' => 'Basic '.base64_encode('ada:secret')])
        ->and($workers[1])->toMatchArray(['x-extra' => 'one', 'authorization' => 'Basic '.base64_encode('ada:secret')])
        ->and($frame)->toBe([['one', 'Basic '.base64_encode('ada:secret')], [52.52, 13.405], $id, [false, 'Failed to fetch']])
        ->and(array_values(array_filter($resumed, static fn (mixed $id): bool => $id === $session)))->toHaveCount(2)
        ->and($online)->toMatchArray(['x-extra' => 'one', 'authorization' => 'Basic '.base64_encode('ada:secret')])
        ->and($worker->script($ask))->toBe('Failed to fetch');
});

it('drops the workers of a frame of another site with its session when the frame comes back to the process of its page', function (): void {
    Chromium::addArguments('--site-per-process');
    // The frame goes to the site of its page and leaves its process; its worker goes with its
    // session, as Playwright disposes the workers of a frame session.
    $back = visit(site().'/cross.html');
    $start = "new Promise((resolve) => { window.worker = new Worker('/dedicated.js'); window.worker.onmessage = (event) => resolve(event.data.length > 0); window.worker.postMessage('/index.html'); })";
    $started = [];
    $back->withinFrame('#cross', static function (AwaitableWebpage $cross) use (&$started, $start): void {
        $started[] = $cross->script($start);
    });
    $frames = $back->page()->frames();
    $inside = $frames->workers();
    $back->script("new Promise((resolve) => { const frame = document.getElementById('cross'); frame.onload = () => resolve(true); frame.src = location.origin + '/index.html'; })");
    $started[] = $back->script($start);

    expect($started)->toBe([true, true])
        ->and(count($inside))->toBe(1)
        ->and($frames->sessions())->toBe([])
        // The tab holds only the worker of the page.
        ->and(count($frames->workers()))->toBe(1)
        ->and(in_array($inside[0] ?? null, $frames->workers(), true))->toBeFalse();
});
