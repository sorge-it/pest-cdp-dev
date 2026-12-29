<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Session;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\WorkerThread;

/**
 * The messages, then those of the page until the event comes.
 *
 * @param  list<array<string, mixed>>  $messages
 * @return list<array<string, mixed>>
 */
function messagesUntil(Page $page, string $event, array $messages = []): array
{
    $deadline = microtime(true) + 10;

    while (told($messages, $event) === [] && microtime(true) < $deadline) {
        $messages = [...$messages, ...messagesFor($page, 50)];
    }

    expect(told($messages, $event))->not->toBeEmpty($event);

    return $messages;
}

/**
 * The guid of the object that the first event of the name gives.
 *
 * @param  list<array<string, mixed>>  $messages
 */
function toldGuid(array $messages, string $event, string $key): string
{
    return guidIn(told($messages, $event)[0] ?? null, $key);
}

/**
 * Starts a dedicated worker, `window.started`, and gives its guid.
 */
function startedWorker(Page $page): string
{
    return toldGuid(messagesUntil($page, 'worker', messagesOf($page, "window.started = new Worker('/dedicated.js'); 1")), 'worker', 'worker');
}

/**
 * Lets the worker look as after a crash: its script runs again later.
 */
function crashWorker(Page $page, string $guid): Session
{
    $worker = $page->context()->events()->object($guid);
    assert($worker instanceof WorkerThread);
    $session = (fn (): Session => $this->session)->call($worker);
    $session->emit('method:Inspector.targetCrashed', [[]]);

    return $session;
}

it('runs code in a worker of a page', function (): void {
    $page = opened(site().'/index.html')->page();
    $messages = messagesUntil($page, 'worker', messagesOf($page, "window.started = new Worker('/dedicated.js'); 1"));
    $worker = toldGuid($messages, 'worker', 'worker');
    $created = array_find(told($messages, '__create__'), static fn (mixed $params): bool => data_get($params, 'type') === 'Worker');

    expect($created)->toBe(['type' => 'Worker', 'initializer' => ['url' => site().'/dedicated.js'], 'guid' => $worker])
        ->and(evaluated($worker, 'async (x) => [x * 2, typeof onmessage, typeof document].join()', argument: ['n' => 3]))->toBe(['s' => '6,function,undefined'])
        ->and(called($worker, 'evaluateExpression', ['expression' => 'self.constructor.name', 'arg' => NO_ARGUMENT]))->toBe(['s' => 'DedicatedWorkerGlobalScope'])
        ->and(failure(static fn (): mixed => evaluated($worker, '() => { throw new Error("No"); }')))->toContain('No')
        ->and(failure(static fn (): mixed => execute($worker, 'disconnect', ['reason' => 'Bye'])))->toContain('Cannot disconnect from this worker')
        ->and(static fn (): mixed => execute($worker, 'disconnect', ['reason' => 1]))->toThrow(ExpectationFailedException::class, 'reason: expected string, got number')
        ->and(static fn (): mixed => execute($worker, 'close'))->toThrow(NotImplementedException::class, '`Worker.close` of `Playwright\Client::execute()`');
});

it('keeps a value in a worker for the next calls', function (): void {
    $page = opened(site().'/index.html')->page();
    $worker = startedWorker($page);
    $object = handleOf($worker, '({ a: 1, b: [1, 2], c: Promise.resolve(3), get d() { return 4; } })');
    $list = execute($object, 'getPropertyList');
    $number = guidIn(execute($object, 'getProperty', ['name' => 'a']), 'handle');
    $promise = guidIn(execute($object, 'getProperty', ['name' => 'c']), 'handle');
    $array = guidIn(execute($object, 'evaluateExpressionHandle', ['expression' => '(object) => object.b', 'isFunction' => true, 'arg' => NO_ARGUMENT]), 'handle');

    expect(array_column((array) data_get($list, 'properties'), 'name'))->toBe(['a', 'b', 'c'])
        ->and(data_get(called($object, 'jsonValue'), 'o'))->toBe([['k' => 'a', 'v' => ['n' => 1]], ['k' => 'b', 'v' => ['a' => [['n' => 1], ['n' => 2]], 'id' => 2]], ['k' => 'c', 'v' => ['o' => [], 'id' => 3]], ['k' => 'd', 'v' => ['n' => 4]]])
        ->and(called($number, 'jsonValue'))->toBe(['n' => 1])
        ->and(execute($number, 'getPropertyList'))->toBe(['properties' => []])
        ->and(evaluated($promise, '(value) => value'))->toBe(['n' => 3])
        ->and(evaluated($array, '(array, [other, one]) => array === other.b && one === 1', [$object, $number], ['a' => [['h' => 0], ['h' => 1]], 'id' => 1]))->toBe(['b' => true])
        ->and(evaluated($worker, '(object) => object.a', [$object], ['h' => 0]))->toBe(['n' => 1])
        ->and(evaluated(mainFrame($page), '(one) => one', [$number], ['h' => 0]))->toBe(['n' => 1])
        ->and(failure(static fn (): mixed => evaluated(mainFrame($page), '(object) => object', [$object], ['h' => 0])))->toContain('JSHandles can be evaluated only in the context they were created!')
        ->and(failure(static fn (): mixed => evaluated($worker, '(element) => element', [elementIn(mainFrame($page), 'body')], ['h' => 0])))->toContain('JSHandles can be evaluated only in the context they were created!')
        ->and(static fn (): mixed => execute($object, 'click'))->toThrow(NotImplementedException::class, '`JSHandle.click` of `Playwright\Client::execute()`');

    ran($object, 'dispose');
    ran($number, 'dispose');

    expect(failure(static fn (): mixed => execute($object, 'jsonValue')))->toBe('Target page, context or browser has been closed');
});

it('tells the console of a worker to its page, its context or the worker that asks for it', function (string $target): void {
    $page = opened(site().'/index.html')->page();
    $worker = startedWorker($page);
    $log = static fn (): array => messagesFor($page, 200);
    evaluated($worker, '() => console.log("Unread")');
    $before = $log();
    $listener = ['page' => $page, 'context' => $page->context(), 'worker' => $worker][$target] ?? $worker;
    expect(execute($listener, 'updateSubscription', ['event' => 'console', 'enabled' => true]))->toBe([]);
    $told = [...messages($worker, 'evaluateExpression', ['expression' => 'console.warn("Hello", { a: 1 })', 'arg' => NO_ARGUMENT]), ...$log()];
    execute($listener, 'updateSubscription', ['event' => 'console', 'enabled' => false]);
    evaluated($worker, '() => console.log("Unread")');

    expect(told($before, 'console'))->toBe([])
        ->and(told($told, 'console'))->toHaveCount(1)
        ->and(data_get(told($told, 'console'), '0.text'))->toBe('Hello {a: 1}')
        ->and(data_get(told($told, 'console'), '0.type'))->toBe('warning')
        ->and(data_get(told($told, 'console'), '0.worker.guid'))->toBe($worker)
        ->and(told($log(), 'console'))->toBe([])
        ->and(static fn (): mixed => execute($worker, 'updateSubscription', ['event' => 'close', 'enabled' => true]))->toThrow(ExpectationFailedException::class, 'event: expected one of (console)');
})->with(['page', 'context', 'worker']);

it('tells the end of a worker, by itself, by its page and with its page', function (): void {
    $page = opened(site().'/index.html')->page();
    $worker = startedWorker($page);
    $broken = failure(static fn (): mixed => evaluated($worker, '() => new Promise(() => setTimeout(() => close(), 100))'));
    $second = startedWorker($page);
    $ended = messagesUntil($page, 'close', messagesOf($page, 'window.started.terminate()'));
    $third = startedWorker($page);
    $closed = array_values(array_filter(messages($page, 'close'), static fn (array $message): bool => ($message['method'] ?? null) === 'close'));

    expect($broken)->toContain('Worker was closed')
        ->and(failure(static fn (): mixed => evaluated($worker, '() => 1')))->toBe('Target page, context or browser has been closed')
        ->and(array_column(array_filter($ended, static fn (array $message): bool => ($message['method'] ?? null) === 'close'), 'guid'))->toBe([$second])
        ->and($closed[0]['guid'] ?? null)->toBe($third)
        ->and(array_column($closed, 'guid'))->toHaveCount(2);
});

it('waits for the script of a worker before a call', function (): void {
    $page = opened(site().'/index.html')->page();
    $worker = startedWorker($page);
    expect(evaluated($worker, '() => 1'))->toBe(['n' => 1]);
    crashWorker($page, $worker);
    Playwright::setTimeout(200);
    $timedOut = failure(static fn (): mixed => evaluated($worker, '() => 1'));
    Playwright::setTimeout(5_000);
    $page->evaluate('setTimeout(() => window.started.terminate(), 300)');

    expect($timedOut)->toContain('The start of the worker')->toContain('/dedicated.js')
        ->and(failure(static fn (): mixed => evaluated($worker, '() => 1')))->toContain('Target page, context or browser has been closed');
});

it('runs code in a service worker of a context', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    subscribe($context, ['console']);
    $messages = messagesUntil($page, 'serviceWorker', messagesOf($page, "navigator.serviceWorker.register('/sw.js').then(() => navigator.serviceWorker.ready).then(() => 1)"));
    $worker = toldGuid($messages, 'serviceWorker', 'worker');
    $told = messagesUntil($page, 'console', messages($worker, 'evaluateExpression', ['expression' => '(() => { console.log("Hello"); return registration.scope; })()', 'arg' => NO_ARGUMENT]));
    $session = crashWorker($page, $worker);
    // Chrome gives a worker that starts again a world of its own.
    $session->emit('method:Runtime.executionContextCreated', [['context' => ['id' => 1]]]);
    $session->emit('method:Inspector.workerScriptLoaded', [[]]);

    expect(array_filter($messages, static fn (array $message): bool => ($message['method'] ?? null) === 'serviceWorker' && ($message['guid'] ?? null) === $context->guid()))->toHaveCount(1)
        ->and(array_find(told($messages, '__create__'), static fn (mixed $params): bool => data_get($params, 'guid') === $worker))->toBe(['type' => 'Worker', 'initializer' => ['url' => site().'/sw.js'], 'guid' => $worker])
        ->and(data_get(told($told, 'console'), '0.text'))->toBe('Hello')
        ->and(data_get(told($told, 'console'), '0.page'))->toBeNull()
        ->and(data_get(array_find($told, static fn (array $message): bool => isset($message['result'])), 'result.value'))->toBe(['s' => site().'/'])
        ->and(evaluated($worker, '() => self.constructor.name'))->toBe(['s' => 'ServiceWorkerGlobalScope'])
        ->and(array_column(array_filter(messages($context, 'close'), static fn (array $message): bool => ($message['method'] ?? null) === 'close'), 'guid'))->toContain($worker);
});
