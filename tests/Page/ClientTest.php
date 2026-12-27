<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Session;
use Pest\Browser\Enums\ColorScheme;
use Pest\Browser\Playwright\Client;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;

/**
 * Runs the method on the page or the context as a test written for pest-plugin-browser does: with
 * the private `$guid` of the object.
 *
 * @param  Page|Context|string  $target  a string is the id itself, such as one of a result
 * @param  array<string, mixed>  $params
 * @return mixed the `result` of the answer
 */
function execute(Page|Context|string $target, string $method, array $params = []): mixed
{
    $guid = is_string($target) ? $target : (fn (): string => $this->guid)->call($target);

    return iterator_to_array(Client::instance()->execute($guid, $method, $params))[0]['result'];
}

/**
 * The id of a frame of the page for the protocol, of another site or of the site of the page.
 */
function frameGuid(Page $page, bool $otherSite): string
{
    $frame = array_find($page->frames()->all(), static fn (Frame $frame): bool => $frame !== $page->frame() && $page->frames()->ownsSession($frame->id()) === $otherSite);
    assert($frame instanceof Frame);

    return 'frame@'.$frame->id();
}

/**
 * The bytes of a text in base64url.
 */
function base64Url(mixed $text): string
{
    assert(is_string($text));

    return (string) base64_decode(strtr($text, '-_', '+/'), true);
}

/** `navigator.credentials.create()` with the JSON of the credential, or the name and the message of its error. */
const CREATE = <<<'JS_WRAP'
(publicKey) => navigator.credentials.create({ publicKey: {
    challenge: new Uint8Array([1, 2, 3]).buffer,
    rp: { name: 'Shop', id: 'localhost' },
    user: { id: new Uint8Array([7, 8]), name: 'ada', displayName: 'Ada' },
    pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
    authenticatorSelection: { residentKey: 'required' },
    ...publicKey,
} }).then(async (credential) => ({
    ...credential.toJSON(),
    extensions: credential.getClientExtensionResults(),
    classes: globalThis.PublicKeyCredential ? [credential instanceof PublicKeyCredential, credential.response instanceof AuthenticatorAttestationResponse, await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()] : [],
    key: [credential.response.getPublicKey().byteLength, credential.response.getAuthenticatorData().byteLength],
}), (error) => [error.name, error.message])
JS_WRAP;

/** `navigator.credentials.get()` in the same way; `ids` holds the allowed credentials in base64url. */
const GET = <<<'JS_WRAP'
({ ids, ...publicKey }) => navigator.credentials.get({ publicKey: {
    challenge: new Uint8Array([4, 5, 6]),
    allowCredentials: ids?.map((id) => ({ type: 'public-key', id: Uint8Array.from(atob(id.replaceAll('-', '+').replaceAll('_', '/')), (character) => character.charCodeAt(0)) })),
    ...publicKey,
} }).then((credential) => credential.toJSON(), (error) => [error.name, error.message])
JS_WRAP;

it('moves and presses the mouse of the page with Client::execute(), whose id a test reads from the private properties of 5.3.0', function (): void {
    $visit = opened(site().'/pointer.html');
    $awaitable = (fn (): mixed => $this->waitablePage)->call($visit);
    assert(is_object($awaitable));
    $page = (fn (): mixed => $this->page)->call($awaitable);
    [$x, $y] = centre($visit, 'handle');
    [$toX, $toY] = centre($visit, 'pad');

    execute($page, 'mouseMove', ['x' => $x, 'y' => $y]);
    execute($page, 'mouseDown', ['button' => 'left', 'clickCount' => 1]);
    execute($page, 'mouseMove', ['x' => $toX, 'y' => $toY, 'steps' => 5]);
    execute($page, 'mouseUp', ['button' => 'left', 'clickCount' => 1]);
    $drag = pointerEvents($visit, ['mousedown', 'mouseup']);

    execute($page, 'mouseDown', ['button' => 'middle']);
    execute($page, 'mouseUp', ['button' => 'middle']);
    execute($page, 'mouseDown');
    execute($page, 'mouseUp');

    expect($drag)->toBe(['mousedown handle 0 1', 'mouseup pad 0 1'])
        ->and(pointerEvents($visit, ['mousedown', 'mouseup']))->toBe(['mousedown pad 1 1', 'mouseup pad 1 1', 'mousedown pad 0 1', 'mouseup pad 0 1']);
});

it('clicks at a point with mouseClick, with the button, the number of clicks and the delay', function (): void {
    $visit = opened(site().'/pointer.html');
    [$x, $y] = centre($visit, 'pad');

    execute($visit->page(), 'mouseClick', ['x' => $x, 'y' => $y]);
    execute($visit->page(), 'mouseClick', ['x' => $x, 'y' => $y, 'button' => 'middle', 'clickCount' => 2, 'delay' => 1]);

    expect(pointerEvents($visit, ['mousedown', 'mouseup']))->toBe([
        'mousedown pad 0 1', 'mouseup pad 0 1',
        'mousedown pad 1 1', 'mouseup pad 1 1', 'mousedown pad 1 2', 'mouseup pad 1 2',
    ]);
});

it('emulates the media of a page, also in its frame of another site and in its next document, and keeps each that a call does not name', function (): void {
    $visit = framesPage();
    $page = $visit->page();
    $media = "['print', '(prefers-color-scheme: dark)', '(prefers-reduced-motion: reduce)', '(forced-colors: active)', '(prefers-contrast: more)'].map((query) => matchMedia(query).matches)";
    $inFrame = [];
    $read = function () use ($visit, $media, &$inFrame): void {
        $visit->withinFrame('#cross', function (AwaitableWebpage $frame) use ($media, &$inFrame): void {
            $inFrame[] = $frame->script($media);
        });
    };

    execute($page, 'emulateMedia', ['media' => 'print']);
    $printed = $visit->script($media);
    $read();
    execute($page, 'emulateMedia', ['colorScheme' => ColorScheme::DARK, 'reducedMotion' => 'reduce', 'forcedColors' => 'active', 'contrast' => 'more']);
    $page->reload();
    $all = $visit->script($media);
    $read();

    // The browser has set the media when the call fails, so the page gets its own back.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'Emulation.setEmulatedMedia'
        ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32000, 'message' => 'Refused']]
        : $message);

    try {
        $refused = failure(static fn (): mixed => execute($page, 'emulateMedia', ['media' => 'screen', 'colorScheme' => 'light']));
    } finally {
        $restore();
    }

    $restored = $visit->script($media);
    execute($page, 'emulateMedia', ['forcedColors' => 'none', 'contrast' => 'no-override']);
    $kept = $visit->script($media);
    execute($page, 'emulateMedia', ['media' => 'no-override']);

    expect($printed)->toBe([true, false, false, false, false])
        ->and($all)->toBe([true, true, true, true, true])
        ->and($inFrame)->toBe([[true, false, false, false, false], [true, true, true, true, true]])
        ->and($refused)->toContain('Emulation.setEmulatedMedia failed: -32000 - Refused')
        ->and($restored)->toBe($all)
        ->and($kept)->toBe([true, true, true, false, false])
        ->and($visit->script($media))->toBe([false, true, true, false, false])
        // Another page of the context has the media of the context.
        ->and($page->context()->newPage()->goto(site().'/index.html')->evaluate($media))->toBe([false, false, false, false, false]);
});

it('gives the messages of the console of a page as Playwright does, also those of a worker and of the browser', function (): void {
    $visit = opened(site().'/index.html');
    $page = $visit->page();
    $visit->script(<<<'JS'
        (() => {
            const script = document.createElement('script');
            script.textContent = "\n  console.warn('careful', [1, , 3], [1, , , 4], { a: 1, b: undefined }, NaN, null, undefined);";
            document.body.append(script);
            console.debug(1e21, -0, Infinity, 10n, true, document.body, Symbol('id'));
            const worker = new Worker(URL.createObjectURL(new Blob(["console.info('from the worker'); postMessage(1);"])));

            return Promise.all([fetch('/missing.php'), new Promise((resolve) => { worker.onmessage = resolve; })]).then(() => true);
        })()
        JS);
    $messages = [];
    within(5, static function () use ($page, &$messages): bool {
        $messages = data_get(execute($page, 'consoleMessages'), 'messages');

        return is_array($messages) && count($messages) === 4;
    });
    assert(is_array($messages));
    $byType = array_column($messages, null, 'type');
    $args = data_get($byType, 'warning.args.*.guid');

    expect(array_keys($byType))->toEqualCanonicalizing(['warning', 'debug', 'info', 'error'])
        ->and($byType['warning'])->toMatchArray([
            'text' => 'careful [1, empty, 3] [1, empty x 2, 4] {a: 1, b: undefined} NaN null undefined',
            'location' => ['url' => site().'/index.html', 'lineNumber' => 1, 'columnNumber' => 10],
        ])
        ->and($byType['debug'])->toMatchArray(['text' => '1e+21 0 Infinity undefined true JSHandle@node Symbol(id)'])
        ->and($args)->toHaveCount(7)->each->toStartWith('handle@')
        ->and(data_get($byType, 'warning.timestamp'))->toBeGreaterThan(1_700_000_000_000)
        ->and($byType['info'])->toMatchArray(['text' => 'from the worker'])
        ->and($byType['error'])->toMatchArray([
            'text' => 'Failed to load resource: the server responded with a status of 404 (Not Found)',
            'args' => [],
            'location' => ['url' => site().'/missing.php', 'lineNumber' => 0, 'columnNumber' => 0],
        ]);
});

it('gives the errors of a page as Playwright does, also that of a worker', function (): void {
    $visit = opened(site().'/index.html');
    $page = $visit->page();
    $visit->script(<<<'JS'
        (() => {
            const throwLater = (error) => new Promise((resolve) => { setTimeout(resolve, 0); setTimeout(() => { throw error; }, 0); });
            const worker = new Worker(URL.createObjectURL(new Blob(["setTimeout(() => { postMessage(1); throw new RangeError('In the worker'); }, 0);"])));
            const named = new Error('Out of stock');
            named.name = 'StockError';

            return throwLater(new TypeError('Wrong: type'))
                .then(() => throwLater(named))
                .then(() => throwLater('boom'))
                .then(() => new Promise((resolve) => { worker.onmessage = resolve; }))
                .then(() => true);
        })()
        JS);
    $errors = [];
    within(5, static function () use ($page, &$errors): bool {
        $errors = data_get(execute($page, 'pageErrors', ['filter' => 'all']), 'errors.*.error');

        return is_array($errors) && count($errors) === 4;
    });
    assert(is_array($errors));
    $named = array_map(static fn (mixed $error): array => [data_get($error, 'name'), data_get($error, 'message')], $errors);

    expect($named)->toEqualCanonicalizing([['TypeError', 'Wrong: type'], ['StockError', 'Out of stock'], ['', 'boom'], ['RangeError', 'In the worker']])
        ->and(data_get(array_column($errors, null, 'name'), 'TypeError.stack'))->toStartWith("TypeError: Wrong: type\n    at ")
        ->and(data_get(array_column($errors, null, 'message'), 'boom.stack'))->toBe('');
});

it('gives the messages and errors since the last navigation unless it asks for all, and keeps the last ones as Playwright does', function (): void {
    $visit = opened(site().'/index.html');
    $page = $visit->page();
    $log = static fn (string $prefix, int $count): mixed => $visit->script("(() => { for (let index = 1; index <= {$count}; index++) console.log('{$prefix}' + index); })()");
    $texts = static function (array $params = []) use ($page): array {
        /** @var array<string, mixed> $params */
        $texts = data_get(execute($page, 'consoleMessages', $params), 'messages.*.text');
        assert(is_array($texts));

        return $texts;
    };

    $log('before', 50);
    $visit->script("setTimeout(() => { throw new Error('Before'); }, 0)");
    $page->reload();
    $left = [$texts(), data_get(execute($page, 'pageErrors'), 'errors')];
    $errors = data_get(execute($page, 'pageErrors', ['filter' => 'all']), 'errors.*.error.message');
    // A navigation in the document is not a new one.
    $visit->script("location.hash = 'part'");
    $log('after', 150);
    $full = $texts(['filter' => 'all']);
    $log('last', 1);
    $all = $texts(['filter' => 'all']);

    expect($left)->toBe([[], []])
        ->and($errors)->toBe(['Before'])
        ->and($full)->toHaveCount(200)
        ->and($all)->toHaveCount(181)
        ->and($all[0])->toBe('before21')
        ->and($texts(['filter' => 'since-navigation']))->toHaveCount(151);
});

it('takes the context off the network and puts it back with setOffline', function (): void {
    $visit = opened(site().'/index.html');
    $context = $visit->page()->context();
    $state = "fetch('/index.html').then(() => 'online', () => 'offline').then((state) => [state, navigator.onLine])";

    execute($context, 'setOffline', ['offline' => true]);
    $offline = $visit->script($state);
    execute($context, 'setOffline', ['offline' => false]);
    $online = $visit->script($state);
    // The browser has set the state when the call fails, so the page goes back online.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'Network.emulateNetworkConditions'
        ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32000, 'message' => 'Refused']]
        : $message);

    try {
        $refused = failure(static fn (): mixed => execute($context, 'setOffline', ['offline' => true]));
    } finally {
        $restore();
    }

    expect($offline)->toBe(['offline', false])
        ->and($online)->toBe(['online', true])
        ->and($refused)->toContain('Refused')
        ->and($visit->script('navigator.onLine'))->toBeTrue();
});

it('grants permissions to one origin or to each, in addition to those granted before', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $other = $context->newPage()->goto(str_replace('127.0.0.1', 'localhost', site()).'/index.html');
    $states = "Promise.all(['geolocation', 'midi', 'camera'].map((name) => navigator.permissions.query({ name }).then((status) => status.state === 'granted')))";

    // A URL of the origin counts as the origin.
    execute($context, 'grantPermissions', ['permissions' => ['geolocation'], 'origin' => str_replace('http', 'HTTP', site()).'/index.html?a=1']);
    $one = [$page->evaluate($states), $other->evaluate($states)];
    execute($context, 'grantPermissions', ['permissions' => ['midi']]);
    execute($context, 'grantPermissions', ['permissions' => ['camera', 'midi'], 'origin' => '']);

    expect($one)->toBe([[true, false, false], [false, false, false]])
        ->and($other->evaluate($states))->toBe([false, true, true]);
});

it('moves each page of the context to the position of setGeolocation, or takes the position away', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $position = 'new Promise((resolve) => navigator.geolocation.getCurrentPosition(({ coords }) => resolve([coords.latitude, coords.longitude, coords.accuracy]), (error) => resolve(error.code)))';

    execute($context, 'grantPermissions', ['permissions' => ['geolocation']]);
    execute($context, 'setGeolocation', ['geolocation' => ['latitude' => 52.5, 'longitude' => 13.4, 'accuracy' => 5]]);
    $berlin = $page->evaluate($position);
    execute($context, 'setGeolocation', ['geolocation' => ['latitude' => 48.1, 'longitude' => 11.5]]);
    $munich = [$page->evaluate($position), $context->newPage()->goto(site().'/index.html')->evaluate($position)];
    execute($context, 'setGeolocation');

    expect($berlin)->toBe([52.5, 13.4, 5])
        ->and($munich)->toBe([[48.1, 11.5, 0], [48.1, 11.5, 0]])
        // POSITION_UNAVAILABLE
        ->and($page->evaluate($position))->toBe(2);
});

it('sends calls of CDP to a page through a session of its own, such as those of a virtual authenticator', function (): void {
    $visit = opened(str_replace('127.0.0.1', 'localhost', site()).'/index.html');
    $page = $visit->page();
    $context = $page->context();
    $open = static function () use ($context, $page): string {
        $guid = data_get(execute($context, 'newCDPSession', ['page' => (object) ['guid' => $page->guid()]]), 'session.guid');
        assert(is_string($guid));

        return $guid;
    };
    $session = $open();
    $second = $open();

    execute($session, 'send', ['method' => 'WebAuthn.enable', 'params' => []]);
    $authenticator = data_get(execute($session, 'send', ['method' => 'WebAuthn.addVirtualAuthenticator', 'params' => ['options' => [
        'protocol' => 'ctap2', 'transport' => 'internal', 'hasResidentKey' => true, 'hasUserVerification' => true, 'isUserVerified' => true,
    ]]]), 'result.authenticatorId');
    $created = $visit->script('('.CREATE.')({})');
    $credentials = data_get(execute($session, 'send', ['method' => 'WebAuthn.getCredentials', 'params' => ['authenticatorId' => $authenticator]]), 'result.credentials');
    $failed = failure(static fn (): mixed => execute($session, 'send', ['method' => 'WebAuthn.fly']));
    $invalid = failure(static fn (): mixed => execute($session, 'send', ['method' => 'Runtime.evaluate']));
    $detached = execute($session, 'detach');
    $gone = 'Target page, context or browser has been closed';

    expect($credentials)->toHaveCount(1)
        ->and(base64Url(data_get($created, 'id')))->toBe(base64Url(data_get($credentials, '0.credentialId')))
        ->and($failed)->toBe("Protocol error (WebAuthn.fly): 'WebAuthn.fly' wasn't found")
        ->and($invalid)->toBe('Protocol error (Runtime.evaluate): Invalid parameters')
        ->and($detached)->toBe([])
        ->and($second)->not->toBe($session)
        ->and(data_get(execute($second, 'send', ['method' => 'Runtime.evaluate', 'params' => ['expression' => '1 + 1']]), 'result.result.value'))->toBe(2)
        ->and(static fn (): mixed => execute($session, 'send', ['method' => 'Page.enable']))->toThrow(ExpectationFailedException::class, $gone);

    $page->close();

    expect(static fn (): mixed => execute($second, 'detach'))->toThrow(ExpectationFailedException::class, $gone);
});

it('fails a call of a CDP session at once when the session ends during the call', function (): void {
    $page = framesPage()->page();
    $context = $page->context();
    $guid = data_get(execute($context, 'newCDPSession', ['frame' => ['guid' => frameGuid($page, true)]]), 'session.guid');
    assert(is_string($guid));
    $session = $context->cdpSession($guid);
    // An error comes as the answer, right after the end of the session, as from a frame that goes away.
    /** @var ArrayObject<int, mixed> $ids */
    $ids = new ArrayObject;
    $restore = interceptSocket(workerChrome()->connection(), static function (string $data) use ($ids): void {
        $call = json_decode($data, true);

        if (data_get($call, 'params.expression') === '"gone"') {
            $ids[] = data_get($call, 'id');
        }
    }, static fn (array $received): array => array_merge(...array_map(static fn (string $raw): array => in_array(data_get(json_decode($raw, true), 'id'), $ids->getArrayCopy(), true)
        ? [
            (string) json_encode(['method' => 'Target.detachedFromTarget', 'params' => ['sessionId' => substr($guid, strlen('cdp-session@'))]]),
            (string) json_encode(['id' => $ids[0], 'error' => ['code' => -32001, 'message' => 'Session with given id not found.']]),
        ]
        : [$raw], $received)));

    try {
        $failed = failure(static fn (): mixed => execute($guid, 'send', ['method' => 'Runtime.evaluate', 'params' => ['expression' => '"gone"']]));
    } finally {
        $restore();
    }

    expect($failed)->toBe('Target page, context or browser has been closed')
        ->and($session?->isOpen())->toBeFalse();
});

it('keeps the browser when a call with a short timeout gets no answer', function (): void {
    $page = opened(site().'/index.html')->page();
    $target = ['page' => ['guid' => $page->guid()]];
    $session = data_get(execute($page->context(), 'newCDPSession', $target), 'session.guid');
    assert(is_string($session));
    $silent = ['Browser.grantPermissions', 'Target.attachToTarget', 'Target.detachFromTarget'];
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): ?array => in_array($call['method'] ?? null, $silent, true) ? null : $message);

    try {
        $failed = [
            failure(static fn (): mixed => execute($page->context(), 'grantPermissions', ['permissions' => ['midi'], 'timeout' => 50])),
            failure(static fn (): mixed => execute($page->context(), 'newCDPSession', [...$target, 'timeout' => 50])),
            failure(static fn (): mixed => execute($session, 'detach', ['timeout' => 50])),
        ];
    } finally {
        $restore();
    }

    expect($failed)->each->toContain('50 ms')
        ->and($page->evaluate('1 + 1'))->toBe(2);
});

it('records a call to a context or a page as an action of the trace, but not one to a session or with a wrong parameter, as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->context()->tracing()->start('client');
    execute($page->context(), 'setOffline', ['offline' => false]);
    $session = data_get(execute($page->context(), 'newCDPSession', ['page' => ['guid' => $page->guid()]]), 'session.guid');
    assert(is_string($session));
    execute($session, 'send', ['method' => 'Page.enable']);
    failure(static fn (): mixed => execute($page, 'mouseMove', ['x' => 1]));
    execute($page, 'pageErrors');
    execute($page, 'emulateMedia', ['media' => 'print']);
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $actions = array_map(static fn (array $event): string => traceText($event['class'] ?? null).'.'.traceText($event['method'] ?? null), eventsOf($events, 'before'));

    expect($actions)->toBe(['BrowserContext.setOffline', 'BrowserContext.newCDPSession', 'Page.pageErrors', 'Page.emulateMedia'])
        ->and(traceFormatErrors($events))->toBe([]);
});

it('opens a session of CDP for a frame of another site, and names a frame without one of its own', function (): void {
    $page = framesPage()->page();
    $session = data_get(execute($page->context(), 'newCDPSession', ['frame' => ['guid' => frameGuid($page, true)]]), 'session.guid');
    assert(is_string($session));

    expect(data_get(execute($session, 'send', ['method' => 'Runtime.evaluate', 'params' => ['expression' => 'location.hostname']]), 'result.result.value'))->toBe('localhost')
        ->and(static fn (): mixed => execute($page->context(), 'newCDPSession', ['frame' => ['guid' => frameGuid($page, false)]]))
        ->toThrow(ExpectationFailedException::class, "This frame does not have a separate CDP session, it is a part of the parent frame's session");
});

it('makes and signs the WebAuthn credentials of a page after credentialsInstall, and gives them to the test', function (): void {
    $origin = str_replace('127.0.0.1', 'localhost', site());
    $visit = opened($origin.'/index.html');
    $context = $visit->page()->context();

    execute($context, 'credentialsInstall');
    execute($context, 'credentialsInstall');
    $created = $visit->script('('.CREATE.')({})');
    $credentials = data_get(execute($context, 'credentialsGet'), 'credentials');
    // The next document too: the first one signed is the one that the page may use without a name.
    $visit->page()->reload();
    $signed = $visit->script('('.GET.')({})');
    $id = data_get($created, 'id');
    assert(is_array($credentials) && is_array($created) && is_string($id));
    $data = base64Url(data_get($created, 'response.authenticatorData'));
    $proof = base64Url(data_get($signed, 'response.authenticatorData'));
    $client = base64Url(data_get($signed, 'response.clientDataJSON'));
    $publicKey = base64Url(data_get($created, 'response.publicKey'));
    $verified = openssl_verify($proof.hash('sha256', $client, true), base64Url(data_get($signed, 'response.signature')), "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($publicKey), 64, "\n").'-----END PUBLIC KEY-----', OPENSSL_ALGO_SHA256);

    expect($created)->toMatchArray(['rawId' => $id, 'type' => 'public-key', 'authenticatorAttachment' => 'platform', 'extensions' => [], 'classes' => [true, true, true], 'key' => [strlen($publicKey), strlen($data)]])
        ->and(json_decode(base64Url(data_get($created, 'response.clientDataJSON')), true))->toBe(['type' => 'webauthn.create', 'challenge' => 'AQID', 'origin' => $origin, 'crossOrigin' => false])
        ->and(data_get($created, 'response.transports'))->toBe(['internal'])
        ->and(data_get($created, 'response.publicKeyAlgorithm'))->toBe(-7)
        // The id of the party, the flags with the data of the credential, no use, no AAGUID, then the id.
        ->and(substr($data, 0, 71))->toBe(hash('sha256', 'localhost', true)."\x45".str_repeat("\0", 20)."\0\x10".base64Url($id))
        ->and(substr($data, -67))->toBe(substr($publicKey, -64, 32)."\x22\x58\x20".substr($publicKey, -32))
        ->and(base64Url(data_get($created, 'response.attestationObject')))->toBe("\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58\x94".$data)
        ->and($credentials)->toHaveCount(1)
        ->and($credentials[0])->toMatchArray(['id' => $id, 'rpId' => 'localhost', 'userHandle' => 'Bwg', 'signCount' => 0, 'publicKey' => data_get($created, 'response.publicKey')])
        ->and(data_get($signed, 'id'))->toBe($id)
        ->and(data_get($signed, 'response.userHandle'))->toBe('Bwg')
        ->and(json_decode($client, true))->toBe(['type' => 'webauthn.get', 'challenge' => 'BAUG', 'origin' => $origin, 'crossOrigin' => false])
        ->and($proof)->toBe(hash('sha256', 'localhost', true)."\x05\0\0\0\x01")
        ->and($verified)->toBe(1)
        ->and(data_get(execute($context, 'credentialsGet', ['rpId' => 'localhost', 'id' => $id]), 'credentials.*.signCount'))->toBe([1])
        ->and(data_get(execute($context, 'credentialsGet', ['rpId' => 'example.test']), 'credentials'))->toBe([])
        ->and(data_get(execute($context, 'credentialsGet', ['id' => 'none']), 'credentials'))->toBe([]);
});

it('fails a call of navigator.credentials as Playwright does, and leaves one without a public key to the browser', function (): void {
    $visit = opened(str_replace('127.0.0.1', 'localhost', site()).'/index.html');
    $context = $visit->page()->context();
    execute($context, 'credentialsInstall');
    // A credential that is not resident is found by its id only.
    $id = data_get($visit->script('('.CREATE.')({ authenticatorSelection: {}, rp: { name: "Shop" } })'), 'id');
    assert(is_string($id));
    $nameless = data_get($visit->script('('.CREATE.')({ user: { id: new Uint8Array(0), name: "ada", displayName: "Ada" } })'), 'id');
    assert(is_string($nameless));
    $blank = $context->newPage();
    // Page code can call the binding too.
    $visit->script("['null', '[]', '{\"id\": 1}', '{\"id\": 999, \"request\": {\"type\": \"steal\"}}'].forEach((payload) => __pwWebAuthnBinding(payload))");

    expect($visit->script('('.GET.')({})'))->toBe(['NotAllowedError', 'No matching credential'])
        ->and($visit->script('('.GET.')({ rpId: "example.test", ids: ["'.$id.'"] })'))->toBe(['NotAllowedError', 'No matching credential'])
        ->and(data_get($visit->script('('.GET.')({ ids: ["bm9uZQ", "'.$id.'"] })'), 'id'))->toBe($id)
        ->and(data_get($visit->script('('.GET.')({ ids: ["'.$nameless.'"] })'), 'response'))->toBeArray()->not->toHaveKey('userHandle')
        ->and($visit->script('('.CREATE.')({ excludeCredentials: [{ type: "public-key", id: Uint8Array.from(atob("'.strtr($id, '-_', '+/').'"), (character) => character.charCodeAt(0)) }] })'))->toBe(['InvalidStateError', 'Credential excluded'])
        ->and($visit->script('navigator.credentials.get({ signal: AbortSignal.abort() }).then(() => null, (error) => error.name)'))->toBe('AbortError')
        ->and($visit->script('navigator.credentials.create({}).then(() => null, (error) => error.name)'))->toBe('NotSupportedError')
        // The empty page has no `navigator.credentials` of its own, and no host.
        ->and($blank->evaluate('('.CREATE.')({ rp: { name: "Shop" } })'))->toBe(['NotAllowedError', 'Invalid URL'])
        ->and(data_get($blank->evaluate('('.CREATE.')({})'), 'classes'))->toBe([]);
});

it('gives the credentials to an open frame of another site, and leaves out a page whose own code breaks the script', function (): void {
    $visit = framesPage();
    $context = $visit->page()->context();
    $broken = $context->newPage()->goto(site().'/index.html');
    $broken->evaluate("Object.defineProperty(navigator, 'credentials', { get() { throw new Error('No credentials here'); } })");

    $id = null;

    execute($context, 'credentialsInstall');
    $visit->withinFrame('#cross', function (AwaitableWebpage $frame) use (&$id): void {
        $id = data_get($frame->script('('.CREATE.')({})'), 'id');
    });

    expect($id)->toBeString()
        ->and(data_get(execute($context, 'credentialsGet'), 'credentials.*.id'))->toBe([$id]);
});

it('sets the clock of each page of the context with Client::execute(), also of the next documents, and the time goes on', function (): void {
    $time = 1_893_456_000_000;
    $visit = opened(site().'/index.html');
    $page = $visit->page();
    $context = $page->context();
    $past = static function (int $since) use ($visit): int {
        $now = $visit->script('Date.now()');
        assert(is_int($now));

        return $now - $since;
    };

    execute($context, 'clockInstall', ['timeNumber' => $time]);
    $open = $past($time);
    $page->reload();
    $reloaded = $past($time);
    // The timers and the frames run on the clock.
    $visit->script('new Promise((resolve) => setTimeout(() => requestAnimationFrame(resolve), 50))');
    $later = $past($time);

    expect($open)->toBeGreaterThanOrEqual(0)->toBeLessThan(60_000)
        ->and($reloaded)->toBeGreaterThanOrEqual($open)->toBeLessThan(60_000)
        ->and($later)->toBeGreaterThanOrEqual($reloaded + 50)->toBeLessThan(60_000)
        ->and($visit->script('[new Date().getUTCFullYear(), new Intl.DateTimeFormat("en", { year: "numeric", timeZone: "UTC" }).format()]'))->toBe([2030, '2030']);

    execute($context, 'clockSetSystemTime', ['timeNumber' => $time - 86_400_000]);
    $set = $past($time - 86_400_000);
    $page->reload();

    expect($set)->toBeGreaterThanOrEqual(0)->toBeLessThan(60_000)
        ->and($past($time - 86_400_000))->toBeGreaterThanOrEqual($set)->toBeLessThan(60_000);

    // Without a time, as in Playwright: the clock starts now, and the system time at the epoch.
    execute($context, 'clockInstall');
    $now = $past((int) (microtime(true) * 1_000));
    execute($context, 'clockSetSystemTime');

    expect(abs($now))->toBeLessThan(60_000)
        ->and($past(0))->toBeLessThan(60_000);
});

it('sets the clock of each open page of the context, and of a page that opens later', function (): void {
    $first = opened(site().'/index.html')->page();
    $context = $first->context();
    $second = $context->newPage()->goto(site().'/index.html');

    execute($context, 'clockInstall', ['timeNumber' => 1_893_456_000_000]);
    $third = $context->newPage()->goto(site().'/index.html');
    $year = static fn (Page $page): mixed => $page->evaluate('new Date().getUTCFullYear()');
    $installed = array_map($year, [$first, $second, $third]);
    execute($context, 'clockSetSystemTime', ['timeNumber' => 1_924_992_000_000]);

    expect($installed)->toBe([2030, 2030, 2030])
        ->and(array_map($year, [$first, $second, $third]))->toBe([2031, 2031, 2031])
        ->and(array_map($year, [$second->reload(), $context->newPage()->goto(site().'/index.html')]))->toBe([2031, 2031]);
});

it('sets the clock of a page that removes its frames meanwhile', function (): void {
    $visit = opened(site().'/frames.html');
    $visit->script(<<<'JS'
        (() => {
            Object.defineProperty(window, '__pwClock', {
                configurable: true,
                set(value) {
                    document.querySelectorAll('iframe').forEach((frame) => frame.remove());
                    Object.defineProperty(window, '__pwClock', { value });
                },
            });
        })()
        JS);

    execute($visit->page()->context(), 'clockInstall', ['timeNumber' => 1_893_456_000_000]);

    expect($visit->script('[document.querySelectorAll("iframe").length, new Date().getUTCFullYear()]'))->toBe([0, 2030]);
});

it('keeps the clock of a frame of another site in its next document', function (): void {
    $page = framesPage();
    $year = 'new Date().getUTCFullYear()';
    $seen = [];

    execute($page->page()->context(), 'clockInstall', ['timeNumber' => 1_893_456_000_000]);
    $page->withinFrame('#cross', function (AwaitableWebpage $frame) use ($year, &$seen): void {
        $seen[] = $frame->script($year);
        $frame->script("setTimeout(() => location.replace('/frame.html?name=next'), 0)");
        within(5, static fn (): bool => $frame->script("new URLSearchParams(location.search).get('name')") === 'next');
        $seen[] = $frame->script("[new URLSearchParams(location.search).get('name'), {$year}]");
    });
    execute($page->page()->context(), 'clockSetSystemTime', ['timeNumber' => 1_924_992_000_000]);
    $page->withinFrame('#cross', function (AwaitableWebpage $frame) use ($year, &$seen): void {
        $seen[] = $frame->script($year);
    });

    // The page, the frame of its site with one inside, and the frame of the other site, whose next
    // document has none.
    expect($page->page()->frames()->sessions())->toHaveCount(1)
        ->and($page->page()->frames()->all())->toHaveCount(4)
        ->and($seen)->toBe([2030, ['next', 2030], 2031]);
});

it('sets the clock while a frame goes to another document, as Playwright does', function (): void {
    $page = framesPage();
    $sessions = array_map(static fn (Session $session): string => $session->getSessionId(), $page->page()->frames()->sessions());
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'Runtime.evaluate' && in_array($call['sessionId'] ?? null, $sessions, true)
        ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32000, 'message' => 'Inspected target navigated or closed']]
        : $message);

    try {
        execute($page->page()->context(), 'clockInstall', ['timeNumber' => 1_893_456_000_000]);
    } finally {
        $restore();
    }

    expect($sessions)->not->toBeEmpty()
        ->and($page->script('new Date().getUTCFullYear()'))->toBe(2030);
});

it('fails on a page that has fake timers of its own, as Playwright does', function (): void {
    $visit = opened(site().'/index.html');
    $visit->script('(() => { Date.isFake = true; })()');

    expect(static fn (): mixed => execute($visit->page()->context(), 'clockInstall'))
        ->toThrow(ExpectationFailedException::class, "Can't install fake timers twice on the same global object.");
});

it('ends a call of Client at the timeout of its parameters or its metadata', function (array $params, array $meta): void {
    $visit = opened(site().'/pointer.html');
    $visit->script(<<<'JS'
        document.addEventListener('mousedown', () => {
            const end = performance.now() + 3000;
            while (performance.now() < end);
        })
        JS);
    $thrown = null;

    try {
        /** @var array<string, mixed> $params */
        /** @var array<string, mixed> $meta */
        iterator_to_array(Client::instance()->execute($visit->page()->guid(), 'mouseDown', $params, meta: $meta));
    } catch (ExpectationFailedException $expectationFailedException) {
        $thrown = $expectationFailedException;
    }

    expect($thrown?->getPrevious())->toBeInstanceOf(TimeoutException::class)
        ->and($thrown?->getMessage())->toContain('200 ms');
})->with([
    'its parameters' => [['timeout' => 200], []],
    'its metadata, which go first' => [['timeout' => 20_000], ['timeout' => 200]],
]);

it('runs a call of Client once the generator is read, and gives its answer', function (): void {
    $visit = opened(site().'/pointer.html');
    $answer = Client::instance()->execute($visit->page()->guid(), 'mouseDown');
    $before = pointerEvents($visit, ['mousedown']);

    expect(iterator_to_array($answer))->toHaveCount(1)
        ->and($before)->toBe([])
        ->and(pointerEvents($visit, ['mousedown']))->toHaveCount(1);
});

it('names a wrong parameter of Client::execute() as the validator of Playwright does, and an object that is gone as its server does', function (string $method, array $params, string $message): void {
    $page = opened(site().'/index.html')->page();

    /** @var array<string, mixed> $params */
    expect(static fn (): mixed => execute($page, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    'no x' => ['mouseMove', ['y' => 1], 'x: expected float, got undefined'],
    'a string as y' => ['mouseMove', ['x' => 1, 'y' => '1'], 'y: expected float, got string'],
    'a fraction of a step' => ['mouseMove', ['x' => 1, 'y' => 1, 'steps' => 1.5], 'steps: expected integer, got float 1.5'],
    'an unknown button' => ['mouseDown', ['button' => 'back'], 'button: expected one of (left|right|middle)'],
    'a medium that no page has' => ['emulateMedia', ['media' => 'paper'], 'media: expected one of (screen|print|no-override)'],
    'an unknown filter' => ['consoleMessages', ['filter' => 'last'], 'filter: expected one of (all|since-navigation)'],
    'an unknown filter of the errors' => ['pageErrors', ['filter' => 1], 'filter: expected one of (all|since-navigation)'],
    'no point of a click' => ['mouseClick', ['x' => 1], 'y: expected float, got undefined'],
    'a string as the delay of a click' => ['mouseClick', ['x' => 1, 'y' => 1, 'delay' => '5'], 'delay: expected float, got string'],
]);

it('names a wrong parameter of a call to a context as Playwright does', function (string $method, array $params, string $message): void {
    $context = opened(site().'/index.html')->page()->context();

    /** @var array<string, mixed> $params */
    expect(static fn (): mixed => execute($context, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    'no state of the network' => ['setOffline', [], 'offline: expected boolean, got undefined'],
    'no permissions' => ['grantPermissions', [], 'permissions: expected array, got undefined'],
    'an unknown permission' => ['grantPermissions', ['permissions' => ['teleport']], 'Unknown permission: teleport'],
    'an origin without a scheme' => ['grantPermissions', ['permissions' => ['geolocation'], 'origin' => 'example.test'], 'Invalid URL'],
    'a latitude out of range' => ['setGeolocation', ['geolocation' => ['latitude' => 91, 'longitude' => 0]], 'geolocation.latitude: precondition -90 <= LATITUDE <= 90 failed.'],
    'a permission that is no string' => ['grantPermissions', ['permissions' => [1]], 'permissions[0]: expected string, got number'],
    'no latitude' => ['setGeolocation', ['geolocation' => ['longitude' => 0]], 'geolocation.latitude: expected float, got undefined'],
    'a position that is no object' => ['setGeolocation', ['geolocation' => 'Berlin'], 'geolocation: expected object, got string'],
    'a number as the id of a party' => ['credentialsGet', ['rpId' => 1], 'rpId: expected string, got number'],
    'a session of nothing' => ['newCDPSession', [], 'CDP session must be initiated with either Page or Frame, not none or both'],
    'a page that is no object' => ['newCDPSession', ['page' => 'page@a'], 'page: expected guid for Page'],
    'a page that is not there' => ['newCDPSession', ['page' => ['guid' => 'page@a']], 'page: no object with guid page@a'],
    'a frame that is not there' => ['newCDPSession', ['frame' => ['guid' => 'frame@a']], 'frame: no object with guid frame@a'],
]);

it('names an object of another class, and a page together with a frame, for a new CDP session as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $frame = 'frame@'.$page->frame()->id();
    $session = data_get(execute($context, 'newCDPSession', ['frame' => ['guid' => $frame]]), 'session.guid');
    assert(is_string($session));

    expect(static fn (): mixed => execute($context, 'newCDPSession', ['page' => ['guid' => $frame]]))
        ->toThrow(ExpectationFailedException::class, "page: object with guid {$frame} has type Frame, expected Page")
        ->and(static fn (): mixed => execute($context, 'newCDPSession', ['page' => ['guid' => $context->guid()]]))
        ->toThrow(ExpectationFailedException::class, "page: object with guid {$context->guid()} has type BrowserContext, expected Page")
        ->and(static fn (): mixed => execute($context, 'newCDPSession', ['frame' => ['guid' => $session]]))
        ->toThrow(ExpectationFailedException::class, "frame: object with guid {$session} has type CDPSession, expected Frame")
        ->and(static fn (): mixed => execute($context, 'newCDPSession', ['page' => ['guid' => $page->guid()], 'frame' => ['guid' => $frame]]))
        ->toThrow(ExpectationFailedException::class, 'CDP session must be initiated with either Page or Frame, not none or both')
        ->and(static fn (): mixed => execute($session, 'send'))
        ->toThrow(ExpectationFailedException::class, 'method: expected string, got undefined');
});

it('refuses a time after the last date of JavaScript, as Playwright does', function (string $method): void {
    $context = opened(site().'/index.html')->page()->context();

    expect(static fn (): mixed => execute($context, $method, ['timeNumber' => 9_000_000_000_000_000]))
        ->toThrow(ExpectationFailedException::class, 'Invalid date: 9000000000000000');
})->with(['clockInstall', 'clockSetSystemTime']);

it('names the method and the section Scope for any other method of Client::execute()', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $session = data_get(execute($context, 'newCDPSession', ['page' => ['guid' => $page->guid()]]), 'session.guid');
    assert(is_string($session));
    $scope = ' of `Playwright\Client::execute()` is out of scope for pest-plugin-browser-cdp. Scope: https://';

    expect(static fn (): mixed => execute($page, 'keyboardDown'))->toThrow(NotImplementedException::class, '`Page.keyboardDown`'.$scope)
        ->and(static fn (): mixed => execute($context, 'clockPauseAt'))->toThrow(NotImplementedException::class, '`BrowserContext.clockPauseAt`'.$scope)
        ->and(static fn (): mixed => execute('frame@'.$page->frame()->id(), 'click'))->toThrow(NotImplementedException::class, '`Frame.click`'.$scope)
        ->and(static fn (): mixed => execute($session, 'mouseMove'))->toThrow(NotImplementedException::class, '`CDPSession.mouseMove`'.$scope);
});

it('names the section Scope for a time as a string, which only the Node server parses', function (): void {
    $context = opened(site().'/index.html')->page()->context();

    expect(static fn (): mixed => execute($context, 'clockInstall', ['timeString' => '2030-01-01']))
        ->toThrow(NotImplementedException::class, '`timeString` of `clockInstall` of `Playwright\Client::execute()` is out of scope');
});

it('fails a call of Client::execute() on a page or a context that is closed', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->close();
    $page->context()->close();

    expect(static fn (): mixed => execute($page->context(), 'credentialsGet'))->toThrow(ExpectationFailedException::class, 'Target page, context or browser has been closed');
    expect(static fn (): mixed => execute($page, 'mouseDown'))->toThrow(ExpectationFailedException::class, 'Target page, context or browser has been closed');
});
