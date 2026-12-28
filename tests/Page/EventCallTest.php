<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Client;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\ProtocolObject;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;

/**
 * Asks for the events on the page or on the context, or does not any more.
 *
 * @param  list<string>  $events
 */
function subscribe(Page|Context $target, array $events, bool $enabled = true): void
{
    foreach ($events as $event) {
        expect(execute($target, 'updateSubscription', ['event' => $event, 'enabled' => $enabled]))->toBe([], $event);
    }
}

/**
 * The messages while the main frame of the page runs the expression; the last has its value.
 *
 * @param  (Closure(array<string, mixed>): void)|null  $on
 * @return list<array<string, mixed>>
 */
function messagesOf(Page $page, string $expression, ?Closure $on = null): array
{
    return messages(mainFrame($page), 'evaluateExpression', ['expression' => $expression, 'arg' => NO_ARGUMENT], $on);
}

/**
 * The value that `messagesOf()` ends with.
 *
 * @param  list<array<string, mixed>>  $messages
 */
function valueOf(array $messages): mixed
{
    return data_get($messages[count($messages) - 1], 'result.value');
}

/**
 * The messages while the page waits the milliseconds.
 *
 * @param  (Closure(array<string, mixed>): void)|null  $on
 * @return list<array<string, mixed>>
 */
function messagesFor(Page $page, int $milliseconds, ?Closure $on = null): array
{
    return messages(mainFrame($page), 'waitForTimeout', ['waitTimeout' => $milliseconds], $on);
}

/**
 * The guid at the key of the parameters of the event.
 */
function guidOf(mixed $event, string $key): string
{
    return guidIn(data_get($event, 'params'), $key);
}

it('gives each event of a call before its answer, as the protocol has it', function (): void {
    $opened = opened(site().'/index.html', ['viewport' => ['width' => 640, 'height' => 480]])->page();
    [$first, $context] = [$opened->guid(), $opened->context()];
    $closed = static fn (): array => array_column(array_filter(messages($context, 'close'), static fn (array $message): bool => ($message['method'] ?? null) === 'close'), 'guid');
    $messages = messages($context, 'newPage');
    $answer = $messages[count($messages) - 1];
    $page = guidIn($answer['result'] ?? null, 'page');
    $frame = 'frame@'.substr($page, strlen('page@'));

    expect(array_slice($messages, 0, 3))->toBe([
        ['guid' => $context->guid(), 'method' => '__create__', 'params' => ['type' => 'Frame', 'initializer' => ['url' => 'about:blank', 'name' => '', 'loadStates' => ['commit', 'domcontentloaded', 'load']], 'guid' => $frame]],
        ['guid' => $context->guid(), 'method' => '__create__', 'params' => ['type' => 'Page', 'initializer' => ['mainFrame' => ['guid' => $frame], 'viewportSize' => ['width' => 640, 'height' => 480], 'isClosed' => false], 'guid' => $page]],
        ['guid' => $context->guid(), 'method' => 'page', 'params' => ['page' => ['guid' => $page]]],
    ])->and($answer['id'] ?? null)->toBeString()
        ->and(told(messages($page, 'setViewportSize', ['viewportSize' => ['width' => 300, 'height' => 200]]), 'viewportSizeChanged'))->toBe([['viewportSize' => ['width' => 300, 'height' => 200]]])
        ->and(told(messages($page, 'close'), 'close'))->toBe([[]])
        // A Chromium with extensions also ends their workers.
        ->and(array_values(array_filter($closed(), static fn (mixed $guid): bool => ! str_starts_with(traceText($guid), 'worker@'))))->toBe([$first, $context->guid()]);
});

it('tells the frames of a page and their load states', function (): void {
    $page = opened(site().'/index.html')->page();
    $main = mainFrame($page);
    $opened = messages($main, 'goto', ['url' => site().'/frames.html']);
    $hash = messagesOf($page, "location.hash = 'end'");
    $left = messages($main, 'goto', ['url' => site().'/second.html']);
    $states = array_column(array_filter($opened, static fn (array $message): bool => ($message['guid'] ?? null) === $main && ($message['method'] ?? null) === 'loadstate'), 'params');
    $frames = array_filter(told($opened, '__create__'), static fn (mixed $params): bool => data_get($params, 'initializer.parentFrame.guid') === $main);

    expect($states)->toContain(['remove' => 'commit'], ['add' => 'commit'], ['add' => 'load'])
        ->and(told($opened, 'navigated'))->toContain(['url' => site().'/frames.html', 'name' => '', 'newDocument' => []])
        ->and($frames)->toHaveCount(2)
        ->and(array_column(array_column(told($opened, 'frameAttached'), 'frame'), 'guid'))->toContain(...array_column($frames, 'guid'))
        ->and(told($hash, 'navigated'))->toBe([['url' => site().'/frames.html#end', 'name' => '']])
        ->and(array_column(array_column(told($left, 'frameDetached'), 'frame'), 'guid'))->toContain(...array_column($frames, 'guid'));
});

it('lets a test answer the dialogs of a page while the call that opened them waits', function (): void {
    $page = opened(site().'/index.html')->page();
    subscribe($page, ['dialog', 'dialogClosed']);
    $dialog = '';
    $answer = static function (string $method, array $params = []) use (&$dialog): Closure {
        return static function (array $event) use ($method, $params, &$dialog): void {
            if ($event['method'] === 'dialog') {
                $dialog = guidOf($event, 'dialog');
                expect(execute($dialog, $method, $params))->toBe([]);
            }
        };
    };
    $opened = messages(mainFrame($page), 'goto', ['url' => site().'/dialog.html'], $answer('accept'));
    $created = array_find(told($opened, '__create__'), static fn (mixed $params): bool => data_get($params, 'type') === 'Dialog');

    expect(data_get($created, 'initializer'))->toBe(['page' => ['guid' => $page->guid()], 'type' => 'confirm', 'message' => 'Go on?', 'defaultValue' => ''])
        ->and(told($opened, 'dialog'))->toBe([['dialog' => ['guid' => $dialog]]])
        ->and(told($opened, 'dialogClosed'))->toBe([['dialog' => ['guid' => $dialog]]])
        ->and($page->evaluate('window.answer'))->toBeTrue()
        ->and(valueOf(messagesOf($page, "prompt('Name?', 'Ada')", $answer('accept', ['promptText' => 'Grace']))))->toBe(['s' => 'Grace'])
        ->and(valueOf(messagesOf($page, "prompt('Name?')", $answer('dismiss'))))->toBe(['v' => 'null'])
        ->and(failure(static fn (): mixed => execute($dialog, 'accept')))->toContain('Cannot accept dialog which is already handled!')
        ->and(static fn (): mixed => execute($dialog, 'page'))->toThrow(NotImplementedException::class);
});

it('keeps the last objects of a type for the calls of a test', function (): void {
    $events = opened(site().'/index.html')->page()->context()->events();

    foreach (range(0, 10_000) as $number) {
        $events->add(new readonly class((string) $number) implements ProtocolObject
        {
            public function __construct(private string $number) {}

            public function guid(): string
            {
                return 'test@'.$this->number;
            }

            public function type(): string
            {
                return 'Test';
            }

            public function call(string $method, array $params, Closure $reference): ?array
            {
                return null;
            }
        }, 'browser-context', []);
    }

    expect($events->object('test@999'))->toBeNull()
        ->and($events->object('test@1000'))->not->toBeNull()
        ->and($events->object('test@10000'))->not->toBeNull();
});

it('dismisses a dialog that no test asked for, and tells its end', function (): void {
    $page = opened(site().'/index.html')->page();
    subscribe($page, ['dialogClosed']);
    $messages = messagesOf($page, "confirm('Sure?')");

    expect(valueOf($messages))->toBe(['b' => false])
        ->and(told($messages, 'dialogClosed'))->toHaveCount(1)
        ->and(told($messages, 'dialog'))->toBe([]);

    subscribe($page, ['dialogClosed'], false);

    expect(told(messagesOf($page, "confirm('Sure?')"), 'dialogClosed'))->toBe([]);
});

it('tells the messages and the errors of a page', function (): void {
    $page = opened(site().'/index.html')->page();
    $script = "console.warn('Hi', document.body); setTimeout(() => { throw new TypeError('Broken'); });";
    $quiet = messagesOf($page, $script);
    subscribe($page->context(), ['console']);
    $told = [...messagesOf($page, $script), ...messagesFor($page, 300)];

    expect(told($quiet, 'console'))->toBe([])
        ->and(data_get(told($told, 'console'), '0.type'))->toBe('warning')
        ->and(data_get(told($told, 'console'), '0.page.guid'))->toBe($page->guid())
        ->and(data_get(told($told, 'console'), '0.args.*.guid'))->toBe(array_column(told($told, '__create__'), 'guid'))
        ->and(array_column(told($told, '__create__'), 'type'))->toBe(['JSHandle', 'ElementHandle'])
        ->and(data_get(told($told, '__create__'), '0.initializer'))->toBe(['preview' => 'Hi'])
        ->and(data_get(told($told, 'pageError'), '*.error.error.message'))->toContain('Broken')
        ->and(data_get(told($told, 'pageError'), '0.error.error.name'))->toBe('TypeError');
});

it('gives a file chooser to the test, also of a frame of another site', function (): void {
    $page = framesPage()->page();
    $page->evaluate("document.body.insertAdjacentHTML('afterbegin', '<input type=file multiple>')");
    subscribe($page, ['fileChooser']);
    $cross = pageInFrame($page, frameGuid($page, true));
    $cross->evaluate("document.body.insertAdjacentHTML('afterbegin', '<input type=file id=one>')");
    // This one has no element, so Playwright does not tell it.
    $page->evaluate("document.body.insertAdjacentHTML('afterbegin', '<button onclick=\"showOpenFilePicker().catch(() => null)\">Open</button>')");

    $chooser = told(messages(mainFrame($page), 'click', ['selector' => 'input[type=file]']), 'fileChooser')[0] ?? null;
    $inFrame = told([...messages(frameGuid($page, true), 'click', ['selector' => '#one']), ...messagesFor($page, 300)], 'fileChooser')[0] ?? null;

    expect(data_get($chooser, 'isMultiple'))->toBeTrue()
        ->and(called(guidIn($chooser, 'element'), 'evaluateExpression', ['expression' => '(element) => element.type', 'arg' => NO_ARGUMENT]))->toBe(['s' => 'file'])
        ->and(data_get($inFrame, 'isMultiple'))->toBeFalse()
        ->and(called(guidIn($inFrame, 'element'), 'evaluateExpression', ['expression' => '(element) => element.id', 'arg' => NO_ARGUMENT]))->toBe(['s' => 'one'])
        ->and(told([...messages(mainFrame($page), 'click', ['selector' => 'button']), ...messagesFor($page, 300)], 'fileChooser'))->toBe([]);

    subscribe($page, ['fileChooser'], false);

    expect(told(messages(mainFrame($page), 'click', ['selector' => 'input[type=file]']), 'fileChooser'))->toBe([]);
});

it('exposes a function of the test to a page and to a context', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $names = [];
    $answer = static function (array $event) use (&$names): void {
        if ($event['method'] === '__create__') {
            $names[] = data_get($event, 'params.initializer');
        } elseif ($event['method'] === 'bindingCall') {
            $call = guidOf($event, 'binding');
            [$method, $params] = match (data_get($names[count($names) - 1], 'name')) {
                'fail' => ['reject', ['error' => ['error' => ['message' => 'No', 'name' => 'RangeError']]]],
                'text' => ['reject', ['error' => ['value' => ['s' => 'text']]]],
                default => ['resolve', ['result' => ['value' => ['n' => 42], 'handles' => []]]],
            };
            expect(execute($call, $method, $params))->toBe([]);
        }
    };
    $sum = guidIn(execute($page, 'exposeBinding', ['name' => 'sum']), 'disposable');
    $fail = execute($context, 'exposeBinding', ['name' => 'fail']);
    execute($context, 'exposeBinding', ['name' => 'text']);
    execute($context, 'exposeBinding', ['name' => 'quiet', 'noGlobal' => true]);

    expect($sum)->toStartWith('disposable@')
        ->and($fail)->not->toBe($sum)
        ->and(valueOf(messagesOf($page, 'sum(1, { a: [2] })', $answer)))->toBe(['n' => 42])
        ->and($names)->toBe([['frame' => ['guid' => mainFrame($page)], 'name' => 'sum', 'args' => [['n' => 1], ['o' => [['k' => 'a', 'v' => ['a' => [['n' => 2]], 'id' => 2]]], 'id' => 1]]]])
        ->and(valueOf(messagesOf($page, 'fail().catch((error) => `${error.name}: ${error.message}`)', $answer)))->toBe(['s' => 'RangeError: No'])
        ->and(valueOf(messagesOf($page, 'text().catch((error) => error)', $answer)))->toBe(['s' => 'text'])
        ->and(valueOf(messagesOf($page, 'typeof quiet')))->toBe(['s' => 'undefined'])
        ->and(valueOf(messages(mainFrame($page), 'evaluateExpression', ['expression' => '(quiet) => quiet()', 'arg' => ['value' => ['fn' => 'quiet'], 'handles' => []]], $answer)))->toBe(['n' => 42]);

    $page->goto(site().'/second.html');

    expect(valueOf(messagesOf($page, 'sum()', $answer)))->toBe(['n' => 42])
        ->and(execute($sum, 'dispose'))->toBe([])
        ->and(execute($sum, 'dispose'))->toBe([])
        ->and(static fn (): mixed => execute($sum, 'page'))->toThrow(NotImplementedException::class)
        ->and(valueOf(messagesOf($page, 'typeof sum')))->toBe(['s' => 'undefined']);
});

it('ends a call that the test leaves at once, also in a trace and while its action shows itself', function (): void {
    $page = opened(site().'/index.html')->page();
    ran($page, 'screencastShowActions', ['duration' => 0]);
    $page->context()->tracing()->start('left');

    foreach (Client::instance()->execute(mainFrame($page), 'goto', ['url' => site().'/second.html']) as $message) {
        expect($message)->toHaveKey('method');

        break;
    }

    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $calls = array_column(eventsOf($events, 'before', 'method', 'goto'), 'callId');

    expect($calls)->toHaveCount(1)
        ->and(eventsOf($events, 'after', 'callId', $calls[0]))->toHaveCount(1);
});

it('ends a call that the test leaves at a dialog without a picture for the trace', function (): void {
    $page = opened(site().'/index.html')->page();
    subscribe($page, ['dialog']);
    $page->context()->tracing()->start('left');
    $dialog = '';
    $start = hrtime(true);

    foreach (Client::instance()->execute(mainFrame($page), 'evaluateExpression', ['expression' => 'alert(1)', 'arg' => NO_ARGUMENT]) as $message) {
        if (($message['method'] ?? null) === 'dialog') {
            $dialog = guidOf($message, 'dialog');

            break;
        }
    }

    unset($message);
    $seconds = (hrtime(true) - $start) / 1e9;
    execute($dialog, 'accept');
    Tracing::stopAll(false);

    expect($seconds)->toBeLessThan(2.0);
});

it('refuses a function that a page or its context has already', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    execute($context, 'exposeBinding', ['name' => 'ofContext']);
    execute($page, 'exposeBinding', ['name' => 'ofPage']);

    expect(failure(static fn (): mixed => execute($page, 'exposeBinding', ['name' => 'ofPage'])))->toBe('Function "ofPage" has been already registered')
        ->and(failure(static fn (): mixed => execute($page, 'exposeBinding', ['name' => 'ofContext'])))->toBe('Function "ofContext" has been already registered in the browser context')
        ->and(failure(static fn (): mixed => execute($context, 'exposeBinding', ['name' => 'ofPage'])))->toBe('Function "ofPage" has been already registered in one of the pages');

    $page->close();

    expect(execute($context, 'exposeBinding', ['name' => 'ofPage']))->toHaveKey('disposable');
});

it('answers a call of a function that is gone, and drops what is no call of one', function (): void {
    $page = opened(site().'/index.html')->page();
    execute($page, 'exposeBinding', ['name' => 'sum']);
    $gone = '';
    $messages = messagesOf($page, <<<'JS_WRAP'
    (async () => {
        __playwright__binding__('no JSON');
        const controller = __playwright__binding__controller__;
        controller.addBinding('other', true);
    
        return controller.callBinding('other').catch((error) => error.message);
    })()
    JS_WRAP);
    $page->evaluate("document.body.insertAdjacentHTML('beforeend', '<iframe srcdoc=\"<script>sum()</script>\"></iframe>')");
    $leave = static function (array $event) use ($page, &$gone): void {
        if ($event['method'] === 'bindingCall' && $gone === '') {
            $gone = guidOf($event, 'binding');
            expect(static fn (): mixed => execute($gone, 'frame'))->toThrow(NotImplementedException::class);
            $page->evaluate("document.querySelector('iframe').remove()");
            expect(execute($gone, 'resolve', ['result' => ['value' => ['n' => 1], 'handles' => []]]))->toBe([]);
        }
    };
    messagesOf($page, "document.querySelector('iframe').contentWindow.location.reload()", $leave);
    messagesFor($page, 300, $leave);

    expect(valueOf($messages))->toBe(['s' => 'Function "other" is not exposed'])
        ->and($gone)->toStartWith('binding-call@')
        ->and(failure(static fn (): mixed => execute($gone, 'resolve', ['result' => ['value' => ['n' => 1], 'handles' => []]])))->toContain(GONE);
});

it('lets a test take an element out of the way of an action', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->setContent("<button id=a onclick=\"document.title += 'a'\">A</button><input id=i><div id=banner style=\"position: fixed; inset: 0; background: #eee\"><button id=close onclick=\"banner.remove()\">x</button></div>");

    $main = mainFrame($page);
    $handler = execute($page, 'registerLocatorHandler', ['selector' => '#banner']);
    $close = static function (array $event) use ($page, $main): void {
        if ($event['method'] === 'locatorHandlerTriggered') {
            execute($main, 'click', ['selector' => '#close']);
            expect(execute($page, 'resolveLocatorHandlerNoReply', ['uid' => data_get($event, 'params.uid'), 'remove' => true]))->toBe([]);
        }
    };
    $first = told(messages($main, 'click', ['selector' => '#a'], $close), 'locatorHandlerTriggered');
    $again = told(messages($main, 'click', ['selector' => '#a'], $close), 'locatorHandlerTriggered');

    expect($handler)->toBe(['uid' => 1])
        ->and($first)->toBe([['uid' => 1]])
        ->and($again)->toBe([])
        ->and($page->title())->toBe('aa');

    // Without a wait for the end of the element, and only until it goes.
    $other = execute($page, 'registerLocatorHandler', ['selector' => '#a', 'noWaitAfter' => true]);
    $done = static function (array $event) use ($page): void {
        if ($event['method'] === 'locatorHandlerTriggered') {
            execute($page, 'resolveLocatorHandlerNoReply', ['uid' => data_get($event, 'params.uid')]);
        }
    };
    $filled = messages($main, 'fill', ['selector' => '#i', 'value' => 'text'], $done);
    $forced = messages($main, 'fill', ['selector' => '#i', 'value' => 'forced', 'force' => true], $done);
    $picture = messages($page, 'expectScreenshot', ['isNot' => false], $done);
    ran($page, 'unregisterLocatorHandler', ['uid' => 2]);

    expect($other)->toBe(['uid' => 2])
        ->and(told($filled, 'locatorHandlerTriggered'))->not->toBeEmpty()
        ->and(told($forced, 'locatorHandlerTriggered'))->toBe([])
        ->and(told($picture, 'locatorHandlerTriggered'))->toContain(['uid' => 2])
        ->and($page->locator('#i')->inputValue())->toBe('forced')
        ->and(told(messages($main, 'click', ['selector' => '#a'], $done), 'locatorHandlerTriggered'))->toBe([]);
});

it('lets a test take an element out of the way of an action on a handle', function (string $method, array $params): void {
    $page = opened(site().'/index.html')->page();
    $page->setContent('<button>A</button><div id=banner style="position: fixed; inset: 0; background: #eee">x</div>');

    $button = elementIn(mainFrame($page), 'button');
    execute($page, 'registerLocatorHandler', ['selector' => '#banner']);
    $hide = static function (array $event) use ($page): void {
        if ($event['method'] === 'locatorHandlerTriggered') {
            $page->evaluate("void (document.querySelector('#banner').style.display = 'none')");
            execute($page, 'resolveLocatorHandlerNoReply', ['uid' => data_get($event, 'params.uid')]);
        }
    };

    expect(told(messages($button, 'focus', [], $hide), 'locatorHandlerTriggered'))->toBe([])
        ->and(told(messages($button, $method, $params, $hide), 'locatorHandlerTriggered'))->toBe([['uid' => 1]]);
})->with([
    'click' => ['click', []],
    'scrollIntoViewIfNeeded' => ['scrollIntoViewIfNeeded', []],
    'selectText' => ['selectText', []],
    'waitForElementState' => ['waitForElementState', ['state' => 'visible']],
]);

it('runs no locator handler before a box that has the state, and none whose element is not there', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->setContent('<input type=checkbox checked><div id=banner>x</div>');

    $box = elementIn(mainFrame($page), 'input');
    execute($page, 'registerLocatorHandler', ['selector' => '#missing']);
    $clicked = messages($box, 'click', []);
    $again = messages($box, 'click', []);
    execute($page, 'registerLocatorHandler', ['selector' => '#banner', 'noWaitAfter' => true]);

    expect(told([...$clicked, ...$again, ...messages($box, 'check', [])], 'locatorHandlerTriggered'))->toBe([]);
});

it('names a wrong parameter of a call that asks for events as the validator of Playwright does', function (string $method, array $params, string $message): void {
    $page = opened(site().'/index.html')->page();

    expect(static fn (): mixed => execute($page, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    'an unknown event' => ['updateSubscription', ['event' => 'worker', 'enabled' => true], 'event: expected one of (console|dialog|dialogClosed|fileChooser|request|response|requestFinished|requestFailed)'],
    'no enabled' => ['updateSubscription', ['event' => 'dialog'], 'enabled: expected boolean, got undefined'],
    'no patterns' => ['setNetworkInterceptionPatterns', [], 'patterns: expected array, got undefined'],
    'a glob that is a number' => ['setWebSocketInterceptionPatterns', ['patterns' => [['glob' => 1]]], 'patterns[0].glob: expected string, got number'],
    'a broken regular expression' => ['setNetworkInterceptionPatterns', ['patterns' => [['regexSource' => '(', 'regexFlags' => 'i']]], 'Invalid regular expression: /(/i'],
    'no name of a function' => ['exposeBinding', [], 'name: expected string, got undefined'],
    'no selector' => ['registerLocatorHandler', [], 'selector: expected string, got undefined'],
    'no number of a handler' => ['resolveLocatorHandlerNoReply', [], 'uid: expected integer, got undefined'],
    'a size without a height' => ['screencastStart', ['size' => ['width' => 1]], 'size.height: expected integer, got undefined'],
    'a rate of zero' => ['screencastStart', ['fps' => 0], '"fps" must be a positive number, got 0'],
    'no number of a picture' => ['screencastFrameAck', [], 'frameId: expected integer, got undefined'],
    'no HTML' => ['screencastShowOverlay', [], 'html: expected string, got undefined'],
    'no id of an overlay' => ['screencastRemoveOverlay', [], 'id: expected string, got undefined'],
    'no title' => ['screencastChapter', ['title' => null], 'title: expected string, got object'],
    'no visible' => ['screencastSetOverlayVisible', [], 'visible: expected boolean, got undefined'],
    'an unknown position' => ['screencastShowActions', ['position' => 'left'], 'position: expected one of (top-left|top|top-right|bottom-left|bottom|bottom-right)'],
]);

it('leaves the methods of a page out of a context', function (string $method): void {
    $context = opened(site().'/index.html')->page()->context();

    expect(static fn (): mixed => execute($context, $method))->toThrow(NotImplementedException::class);
})->with(['requests', 'registerLocatorHandler', 'screencastStart', 'screencastShowOverlay']);

it('tells a worker, a WebSocket and a download of a page with their objects', function (): void {
    $page = opened(site().'/index.html')->page();
    $guid = 'page@'.$page->frames()->main()->id();
    $socket = str_replace('http://', 'ws://', site()).'/missing.php';
    $messages = messagesOf($page, "window.started = new Worker('/dedicated.js'); 1");
    $messages = messagesUntil($page, 'worker', $messages);
    $messages = messagesUntil($page, 'webSocket', [...$messages, ...messagesOf($page, sprintf("new WebSocket('%s'); 1", $socket))]);
    $messages = [...$messages, ...downloaded($page)];

    $object = static fn (string $type): mixed => array_find(told($messages, '__create__'), static fn (mixed $params): bool => data_get($params, 'type') === $type);
    $event = static fn (string $name): mixed => array_find($messages, static fn (array $message): bool => ($message['method'] ?? null) === $name);
    [$worker, $webSocket, $artifact] = [toldGuid($messages, 'worker', 'worker'), toldGuid($messages, 'webSocket', 'webSocket'), toldGuid($messages, 'download', 'artifact')];

    expect($object('Worker'))->toBe(['type' => 'Worker', 'initializer' => ['url' => site().'/dedicated.js'], 'guid' => $worker])
        ->and($event('worker'))->toBe(['guid' => $guid, 'method' => 'worker', 'params' => ['worker' => ['guid' => $worker]]])
        ->and($object('WebSocket'))->toBe(['type' => 'WebSocket', 'initializer' => ['url' => $socket], 'guid' => $webSocket])
        ->and($event('webSocket'))->toBe(['guid' => $guid, 'method' => 'webSocket', 'params' => ['webSocket' => ['guid' => $webSocket]]])
        ->and($object('Artifact'))->toMatchArray(['type' => 'Artifact', 'guid' => $artifact])
        ->and(data_get($object('Artifact'), 'initializer.absolutePath'))->toBe(called($artifact, 'pathAfterFinished'))
        ->and($event('download'))->toBe(['guid' => $guid, 'method' => 'download', 'params' => ['url' => site().'/download.php', 'suggestedFilename' => 'cv.txt', 'artifact' => ['guid' => $artifact]]]);
});

it('names a wrong parameter of a video, a URLPattern, a worker and a download as the validator of Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    $worker = startedWorker($page);
    $value = handleOf($worker, '({ a: 1 })');
    $artifact = artifactOf($page);
    $stream = guidIn(execute($artifact, 'stream'), 'stream');

    foreach ([
        [$page, 'screencastStart', ['record' => 'yes'], 'record: expected boolean, got string'],
        [$page, 'screencastStart', ['record' => true, 'size' => ['width' => 1]], 'size.height: expected integer, got undefined'],
        [$page, 'setNetworkInterceptionPatterns', ['patterns' => [['urlPattern' => [...ANY_URL, 'search' => 1]]]], 'patterns[0].urlPattern.search: expected string, got number'],
        [$worker, 'evaluateExpression', ['arg' => NO_ARGUMENT], 'expression: expected string, got undefined'],
        [$worker, 'updateSubscription', ['event' => 'console'], 'enabled: expected boolean, got undefined'],
        [$value, 'getProperty', ['name' => 1], 'name: expected string, got number'],
        [$artifact, 'saveAs', [], 'path: expected string, got undefined'],
        [$stream, 'read', ['size' => 'all'], 'size: expected integer, got string'],
    ] as [$target, $method, $params, $message]) {
        expect(failure(static fn (): mixed => execute($target, $method, $params)))->toBe($message);
    }
});
