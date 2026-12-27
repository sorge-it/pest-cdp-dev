<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * Whether the media query matches on the page.
 */
function mediaMatches(PendingAwaitablePage $page, string $query): bool
{
    return $page->script("matchMedia('{$query}').matches") === true;
}

it('drops an option that Playwright does not know, and names a wrong value as the validator of Playwright does', function (): void {
    // 5.3.0 keeps its cookies under this key; Playwright drops it as any key it does not know.
    $page = visit(site().'/index.html', ['__pestCookies' => [], 'unknown' => true, 'waitUntil' => 'domcontentloaded']);
    $messages = array_map(static fn (array $options): string => failure(fn (): mixed => visit(site().'/index.html', $options)->url()), [
        ['viewport' => ['width' => 'wide', 'height' => 1]],
        ['screen' => ['width' => 1.5, 'height' => 2]],
        ['colorScheme' => null],
        ['forcedColors' => 'on'],
        ['javaScriptEnabled' => 'no'],
        // The first wrong value in the order of the scheme, not of the array.
        ['contrast' => 'less', 'viewport' => null],
        ['selectorEngines' => [['name' => 'qa']]],
        ['selectorEngines' => [['name' => 'q a', 'source' => '']]],
        ['selectorEngines' => [['name' => "qa\n", 'source' => '']]],
        ['selectorEngines' => [['name' => 'css', 'source' => '']]],
        ['selectorEngines' => [['name' => 'qa', 'source' => ''], ['name' => 'qa', 'source' => '']]],
        ['noDefaultViewport' => true],
        ['waitUntil' => 'idle'],
        ['referer' => 1],
        // JSON has no such number, so it fails before it reaches the browser.
        ['deviceScaleFactor' => NAN],
    ]);

    expect($page->assertTitle('Fixture')->navigate(site().'/second.html', ['ignore' => true, 'colorScheme' => 'purple'])->url())->toBe(site().'/second.html')
        ->and($messages)->toBe([
            'viewport.width: expected integer, got string',
            'screen.width: expected integer, got float 1.5',
            'colorScheme: expected one of (dark|light|no-preference|no-override)',
            'forcedColors: expected one of (active|none|no-override)',
            'javaScriptEnabled: expected boolean, got string',
            'viewport: expected object, got null',
            'selectorEngines[0].source: expected string, got undefined',
            'Selector engine name may only contain [a-zA-Z0-9_] characters',
            'Selector engine name may only contain [a-zA-Z0-9_] characters',
            '"css" is a predefined selector engine',
            '"qa" selector engine has been already registered',
            // The device of `visit()` always sets a scale factor, as in 5.3.0.
            '"deviceScaleFactor" option is not supported with null "viewport"',
            'waitUntil: expected one of (load|domcontentloaded|networkidle|commit)',
            'referer: expected string, got number',
            'deviceScaleFactor: expected a finite number, got NAN',
        ])
        ->and(fn (): mixed => Worker::newContext(['noDefaultViewport' => true, 'isMobile' => true]))
        ->toThrow(BrowserException::class, '"isMobile" option is not supported with null "viewport"');
});

it('emulates the screen, forced colors, contrast and a page without JavaScript, as Playwright does', function (): void {
    $screen = visit(site().'/options.html', ['screen' => ['width' => 2560, 'height' => 1440]]);
    $sizes = '[screen.width, screen.height, innerWidth, innerHeight]';
    $default = visit(site().'/options.html');
    $emulated = visit(site().'/options.html', ['forcedColors' => 'active', 'contrast' => 'more']);
    $browser = visit(site().'/options.html', ['forcedColors' => 'no-override', 'contrast' => 'no-override']);
    $without = visit(site().'/options.html', ['javaScriptEnabled' => false]);
    // Without a viewport, the page follows the window of the browser. A toolbar of the build may
    // take some of its height, so the width shows it.
    $window = Worker::newContext(['noDefaultViewport' => true])->newPage()->goto(site().'/options.html');
    $window->send('Browser.setWindowBounds', ['windowId' => $window->send('Browser.getWindowForTarget')['windowId'], 'bounds' => ['width' => 900, 'height' => 700]]);

    expect($screen->script($sizes))->toBe([2560, 1440, 1728, 1117])
        // As `setViewportSize()` of Playwright, a resize sets the screen to the viewport.
        ->and($screen->resize(800, 600)->script($sizes))->toBe([800, 600, 800, 600])
        ->and(mediaMatches($default, '(forced-colors: none)') && mediaMatches($default, '(prefers-contrast: no-preference)'))->toBeTrue()
        ->and(mediaMatches($emulated, '(forced-colors: active)') && mediaMatches($emulated, '(prefers-contrast: more)'))->toBeTrue()
        ->and(mediaMatches($browser, '(forced-colors: none)') && mediaMatches($browser, '(prefers-contrast: no-preference)'))->toBeTrue()
        ->and($default->text('#script'))->toBe('script ran')
        ->and($without->text('#script'))->toBe('no script')
        ->and($without->script('document.title'))->toBe('Options')
        ->and($window->evaluate('[innerWidth, outerWidth, outerHeight]'))->toBe([900, 900, 700]);
});

it('bypasses the CSP, accepts an invalid certificate, blocks service workers and accepts or denies a download, as Playwright does', function (): void {
    // The frame of `csp.php` comes from another site, in its own process.
    Chromium::addArguments('--site-per-process');
    $bypassed = [];
    visit(site().'/csp.php', ['bypassCSP' => true, 'deviceScaleFactor' => 1])->withinFrame('#cross', function (AwaitableWebpage $frame) use (&$bypassed): void {
        $bypassed[] = $frame->text('#state');
    });
    $register = "navigator.serviceWorker.register('/sw.js').then((registration) => registration === undefined ? 'blocked' : 'registered')";
    $accepted = visit(site().'/options.html');
    $accepted->click('#download');

    $directory = $accepted->page()->context()->downloads();
    $files = [];
    within(5, static function () use ($directory, &$files): bool {
        // Chrome writes the file under a temporary name first and renames it when the download completes.
        $files = array_values(array_filter(glob($directory.'/*') ?: [], static fn (string $file): bool => ! str_ends_with($file, '.crdownload')));

        return count($files) === 1 && @file_get_contents($files[0]) === 'Ada Lovelace';
    });
    $canceled = [];
    workerChrome()->connection()->on('method:Browser.downloadProgress', static function (array $params) use (&$canceled): void {
        if ($params['state'] === 'canceled') {
            $canceled[] = $params['guid'];
        }
    });
    $denied = visit(site().'/options.html', ['acceptDownloads' => 'deny']);
    $denied->click('#download');
    untrustedSite(static function (string $url): void {
        // The frame over HTTPS comes from another site, in its own process.
        $framed = visit(site().'/options.html', ['ignoreHTTPSErrors' => true]);
        $framed->script(sprintf("document.body.append(Object.assign(document.createElement('iframe'), { id: 'secure', src: %s }))", json_encode($url, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));

        $secure = [];
        $framed->withinFrame('#secure', function (AwaitableWebpage $frame) use (&$secure): void {
            $secure[] = $frame->text('body > h1');
        });

        expect(failure(fn (): mixed => visit($url)->url()))->toStartWith('net::ERR_CERT_AUTHORITY_INVALID at '.$url)
            ->and(visit($url, ['ignoreHTTPSErrors' => true])->assertSee('Over HTTPS')->url())->toBe($url.'/')
            ->and($secure)->toBe(['Over HTTPS']);
    });

    expect(visit(site().'/csp.php')->text('#state'))->toBe('blocked')
        ->and($bypassed)->toBe(['ran'])
        ->and(visit(site().'/csp.php', ['bypassCSP' => true])->text('#state'))->toBe('ran')
        ->and(visit(site().'/options.html')->script($register))->toBe('registered')
        ->and(visit(site().'/options.html', ['serviceWorkers' => 'block'])->script($register))->toBe('blocked')
        ->and(array_map(file_get_contents(...), glob($directory.'/*') ?: []))->toBe(['Ada Lovelace'])
        ->and(within(5, static fn (): bool => $canceled !== []))->toBeTrue()
        ->and($denied->page()->context()->downloads())->toBeNull();

    $accepted->page()->context()->close();

    expect(is_dir((string) $directory))->toBeFalse();
});

it('registers the selector engines of the option, and takes strictSelectors, testIdAttributeName and baseURL as Playwright does', function (): void {
    $engines = ['selectorEngines' => [
        // Without `contentScript`, the engine runs where the page runs and sees its globals.
        ['name' => 'qa', 'source' => '({ queryAll: (root, value) => window.byQa(root, value) })'],
        // A bare object, and a `NodeList` that counts as its nodes, as in Playwright.
        ['name' => 'tag', 'source' => '{ queryAll(root, name) { return root.querySelectorAll(name); } }', 'contentScript' => true],
        ['name' => 'broken', 'source' => '({ queryAll: () => [{}] })', 'contentScript' => true],
    ]];
    $page = opened(site().'/options.html', $engines);
    $page->script("document.querySelectorAll('[data-qa]').forEach((item) => item.addEventListener('click', (event) => event.target.textContent = 'Clicked'))");

    $isolated = opened(site().'/options.html', ['selectorEngines' => [['name' => 'qa', 'source' => '({ queryAll: (root, value) => window.byQa(root, value) })', 'contentScript' => true]]]);
    $without = opened(site().'/options.html');
    $loose = opened(site().'/options.html', ['strictSelectors' => false]);
    // A selector of the engine before a frame, also where the page runs.
    $frames = visit(site().'/frames.html', ['selectorEngines' => [['name' => 'tag', 'source' => '({ queryAll: (root, name) => [...root.querySelectorAll(name)] })']]]);

    expect($page->assertSeeIn('qa=three', 'Three')->click('qa=two')->text('qa=two'))->toBe('Clicked')
        // As the builtins of Playwright, the engine keeps the timer of the page from its first call
        // in the document.
        ->and($page->script("(window.requestAnimationFrame = () => 0, 'stubbed')"))->toBe('stubbed')
        ->and($page->click('qa=three')->text('qa=three'))->toBe('Clicked')
        ->and($page->navigate(site().'/options.html')->text('qa=two'))->toBe('Two')
        ->and($page->assertCount('tag=li', 3)->text('tag=li >> nth=2'))->toBe('Three')
        ->and($frames->text('tag=#same >> internal:control=enter-frame >> #name'))->toBe('same')
        // The state of the engine, such as the frames that it entered, is not a global of the page.
        ->and($frames->script("Object.getOwnPropertyNames(window).filter((name) => name.includes('cdp'))"))->toBe([])
        ->and(visit(site().'/options.html', ['strictSelectors' => true])->assertCount('#items li', 3)->text('@first'))->toBe('One')
        // 5.3.0 names `data-testid` itself in the selectors of `@`, so another attribute changes none.
        ->and(visit(site().'/options.html', ['testIdAttributeName' => 'data-qa'])->text('@first'))->toBe('One')
        // 5.3.0 gives `goto()` a full URL, which `new URL()` keeps over any base.
        ->and(visit(site().'/options.html', ['baseURL' => 'http://example.test/base/'])->navigate(site().'/second.html')->url())->toBe(site().'/second.html')
        ->and(failure(fn (): mixed => visit(site().'/options.html', ['baseURL' => 1])->url()))->toBe('baseURL: expected string, got number');

    // Each of these reads repeats until the timeout, as in the original.
    Playwright::setTimeout(500);

    expect(failure(fn (): ?string => $page->text('broken=x')))->toContain('Expected a Node but got [object Object]')
        ->and(failure(fn (): ?string => $without->text('qa=two')))->toContain('Unknown engine "qa" while parsing selector qa=two')
        ->and(failure(fn (): ?string => $isolated->text('qa=two')))->toContain('window.byQa is not a function')
        // 5.3.0 sends the strictness of each locator, so the option changes none.
        ->and(failure(fn (): mixed => $loose->click('#items li')))->toContain('matches 3 elements');

    // An error of the browser where the page runs, other than a document that is gone, fails the read.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'Runtime.callFunctionOn'
        ? ['id' => $message['id'], 'error' => ['code' => -32000, 'message' => 'Execution was terminated']]
        : $message);

    try {
        expect(failure(fn (): ?string => $page->text('qa=two')))->toContain('Runtime.callFunctionOn failed: -32000 - Execution was terminated');
    } finally {
        $restore();
    }
});

it('evaluates each selector engine of the option once in each document and world, so it keeps its state, as Playwright does', function (): void {
    // Each engine counts its evaluations in the DOM, which both worlds share.
    $source = static fn (string $key): string => sprintf('(() => { document.body.dataset.%1$s = String(Number(document.body.dataset.%1$s ?? 0) + 1); return { queryAll: (root, selector) => [...root.querySelectorAll(selector)] }; })()', $key);
    $page = opened(site().'/options.html', ['selectorEngines' => [['name' => 'main', 'source' => $source('main')], ['name' => 'isolated', 'source' => $source('isolated'), 'contentScript' => true]]]);
    $read = static fn (): array => [
        $page->text('main=#items li >> nth=0'),
        $page->text('isolated=#items li >> nth=1'),
        $page->assertCount('main=#items li', 3)->text('main=#items li >> nth=2'),
        $page->assertCount('isolated=#items li', 3)->text('isolated=#items li >> nth=2'),
        $page->script('[document.body.dataset.main, document.body.dataset.isolated]'),
    ];
    $first = $read();
    // A new document evaluates each engine again.
    $page->navigate(site().'/options.html');

    expect($first)->toBe(['One', 'Two', 'Three', 'Three', ['1', '1']])
        ->and($read())->toBe(['One', 'Two', 'Three', 'Three', ['1', '1']]);
});

it('names clientCertificates and recordVideo as out of scope', function (): void {
    $certificates = [['origin' => 'https://example.test', 'cert' => 'Y2VydA==', 'key' => 'a2V5', 'passphrase' => 'secret', 'pfx' => 'cGZ4']];
    $video = ['dir' => '/videos', 'size' => ['width' => 800, 'height' => 600], 'fps' => 25, 'showActions' => [
        'duration' => 500, 'position' => 'top-left', 'fontSize' => 12, 'cursor' => 'pointer', 'style' => ['point' => 'red', 'highlight' => 'blue', 'title' => 'bold'],
    ]];
    $rows = array_filter(readmeTable('| Behavior | Scope |'), static fn (array $row): bool => str_contains($row[0], '`clientCertificates`') || str_contains($row[0], '`recordVideo`'));

    expect(fn (): mixed => visit(site().'/index.html', ['clientCertificates' => $certificates])->url())
        ->toThrow(NotImplementedException::class, 'The option `clientCertificates` of `visit()` is out of scope for pest-plugin-browser-cdp. Scope: '.NotImplementedException::SCOPE)
        ->and(fn (): mixed => visit(site().'/index.html', ['recordVideo' => $video])->url())
        ->toThrow(NotImplementedException::class, 'The option `recordVideo` of `visit()` is out of scope for pest-plugin-browser-cdp. Scope: '.NotImplementedException::SCOPE)
        // As in Playwright, an empty list sends nothing.
        ->and(visit(site().'/index.html', ['clientCertificates' => []])->url())->toBe(site().'/index.html')
        ->and(failure(fn (): mixed => visit(site().'/index.html', ['clientCertificates' => [['origin' => 'https://example.test', 'cert' => 1]]])->url()))->toBe('clientCertificates[0].cert: expected base64-encoded buffer, got number')
        ->and(failure(fn (): mixed => visit(site().'/index.html', ['recordVideo' => ['fps' => 0]])->url()))->toBe('"recordVideo.fps" must be a positive number, got 0')
        ->and(array_column($rows, 1))->toBe(['out', 'out']);
});

it('opens the page with the cookies, the storage and the credentials of storageState', function (): void {
    // WebAuthn takes no IP address as the id of its party.
    $origin = str_replace('127.0.0.1', 'localhost', site());
    $id = rtrim(strtr(base64_encode('credential-of-ada'), '+/', '-_'), '=');
    $database = ['name' => 'shop', 'version' => 2, 'stores' => [[
        'name' => 'items', 'autoIncrement' => false, 'keyPath' => 'id',
        'records' => [
            ['value' => ['id' => 1, 'name' => 'Tea', 'tags' => (object) []]],
            // A value that JSON cannot carry comes in the format of `serializeAsCallArgument()`.
            ['valueEncoded' => ['o' => [['k' => 'id', 'v' => 2], ['k' => 'name', 'v' => ['d' => '2026-01-02T03:04:05.000Z']]], 'id' => 1]],
        ],
        'indexes' => [['name' => 'byName', 'keyPath' => 'name', 'multiEntry' => false, 'unique' => false]],
    ]]];
    $page = visit($origin.'/echo.php', ['storageState' => [
        'cookies' => [['name' => 'session', 'value' => 'ada', 'url' => $origin]],
        'origins' => [[
            'origin' => $origin,
            'localStorage' => [['name' => 'theme', 'value' => 'dark']],
            'indexedDB' => [$database],
            'opfs' => [['path' => 'notes', 'type' => 'directory'], ['path' => 'notes/ada.txt', 'type' => 'file', 'base64' => base64_encode('Ada Lovelace')]],
        ]],
        // Without keys, the credential gets a new pair, as in Playwright.
        'credentials' => [['id' => $id, 'rpId' => 'localhost', 'userHandle' => '', 'privateKey' => '', 'publicKey' => '', 'signCount' => 7]],
    ]]);
    $read = <<<'JS'
        Promise.all([
            localStorage.getItem('theme'),
            new Promise((resolve) => {
                const open = indexedDB.open('shop');
                open.onsuccess = () => {
                    const store = open.result.transaction('items').objectStore('items');
                    const all = store.getAll();
                    all.onsuccess = () => resolve([open.result.version, [...store.indexNames], all.result.map((item) => item.name instanceof Date ? item.name.toISOString() : item.name), all.result[0].tags.constructor.name]);
                };
            }),
            navigator.storage.getDirectory().then((root) => root.getDirectoryHandle('notes')).then((notes) => notes.getFileHandle('ada.txt')).then((file) => file.getFile()).then((file) => file.text()),
            navigator.credentials.get({ publicKey: { challenge: new Uint8Array(16), rpId: 'localhost', userVerification: 'preferred' } }).then((credential) => credential.id),
        ])
        JS;
    $messages = array_map(static fn (mixed $state): string => failure(fn (): mixed => visit(site().'/index.html', ['storageState' => $state])->url()), [
        // 5.3.0 sends the option as it is: a path of a file is not a state.
        'state.json',
        ['origins' => [['origin' => site()]]],
        ['origins' => [['origin' => site(), 'localStorage' => [], 'opfs' => [['path' => 'a']]]]],
        ['cookies' => [['name' => 'session', 'value' => 'ada']]],
        ['credentials' => [['id' => '', 'rpId' => 'localhost', 'userHandle' => '', 'privateKey' => '', 'publicKey' => '', 'signCount' => -1]]],
    ]);
    // As in Playwright, a broken key fails once the page signs with it.
    $broken = visit($origin.'/index.html', ['storageState' => ['credentials' => [
        ['id' => 'YQ', 'rpId' => 'localhost', 'userHandle' => 'YQ', 'privateKey' => 'YnJva2Vu', 'publicKey' => 'YnJva2Vu'],
    ]]])->script('navigator.credentials.get({ publicKey: { challenge: new Uint8Array(16) } }).then((credential) => credential.id, (error) => [error.name, error.message])');

    // As in Playwright, a file of OPFS without `base64` fails.
    $fileless = failure(fn (): mixed => visit(site().'/index.html', ['storageState' => ['origins' => [['origin' => site(), 'localStorage' => [], 'opfs' => [['path' => 'notes.txt', 'type' => 'file']]]]]])->url());

    // A credential that the page creates is there for the page.
    $created = $page->script("navigator.credentials.create({ publicKey: { challenge: new Uint8Array(16), rp: { name: 'Shop', id: 'localhost' }, user: { id: new Uint8Array([1]), name: 'ada', displayName: 'Ada' }, pubKeyCredParams: [{ type: 'public-key', alg: -7 }] } }).then((credential) => credential.id)");
    assert(is_string($created));
    $get = static fn (string $credential): string => sprintf("navigator.credentials.get({ publicKey: { challenge: new Uint8Array(16), rpId: 'localhost', timeout: 1000, allowCredentials: [{ type: 'public-key', id: Uint8Array.from(atob('%s'), (c) => c.charCodeAt(0)) }] } }).then((credential) => credential.id, (error) => error.name)", base64_encode(base64_decode(strtr($credential, '-_', '+/'))));

    expect($page->script('window.headers.cookie'))->toBe('session=ada')
        ->and($page->script($read))->toBe(['dark', [2, ['byName'], ['Tea', '2026-01-02T03:04:05.000Z'], 'Object'], 'Ada Lovelace', $id])
        ->and($page->script($get($created)))->toBe($created);

    // The close of the page fails after the cause, not in its place.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'Target.closeTarget'
        ? ['id' => $message['id'], 'error' => ['code' => -32000, 'message' => 'No target with given id found']]
        : $message);

    try {
        // A record without a key, in a store without a key path, fails as in the browser.
        $keyless = failure(fn (): mixed => visit(site().'/index.html', ['storageState' => ['origins' => [['origin' => site(), 'localStorage' => [], 'indexedDB' => [[
            'name' => 'shop', 'version' => 1, 'stores' => [['name' => 'items', 'autoIncrement' => false, 'records' => [['value' => 'Tea']], 'indexes' => []]],
        ]]]]]])->url());
    } finally {
        $restore();
    }

    // Each error of the browser there gets the first line of Playwright, also a call it does not
    // answer. Last: a browser call without an answer ends the browser.
    Playwright::setTimeout(1_000);
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): ?array => ($call['method'] ?? null) === 'Target.closeTarget' ? null : $message);

    try {
        $unanswered = failure(fn (): mixed => visit(site().'/index.html', ['storageState' => ['origins' => [['origin' => site(), 'localStorage' => []]]]])->url());
    } finally {
        $restore();
        Playwright::setTimeout(5_000);
    }

    expect($messages)->toBe([
        'storageState: expected object, got string',
        'storageState.origins[0].localStorage: expected array, got undefined',
        'storageState.origins[0].opfs[0].type: expected one of (file|directory)',
        "Error setting storage state:\nCookie should have a url or a domain/path pair",
        "Error setting storage state:\nsignCount must be between 0 and 4294967295, got -1",
    ])
        ->and($keyless)->toStartWith("Error setting storage state:\nUnable to restore IndexedDB: ")
        ->and($unanswered)->toStartWith("Error setting storage state:\nThe browser did not respond to Target.closeTarget within 1000 ms")
        ->and($broken)->toBe(['NotAllowedError', 'The private key of the credential is not a key in PKCS #8.'])
        ->and($fileless)->toStartWith("Error setting storage state:\nUnable to restore OPFS: ");
});
