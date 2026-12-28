<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Session;
use HeadlessChromium\Page as CdpPage;
use Pest\Support\Container;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Element;
use SorgeIt\PestPluginBrowserCdp\Playwright\FrameManager;
use SorgeIt\PestPluginBrowserCdp\Playwright\HarTracer;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;
use SorgeIt\PestPluginBrowserCdp\Plugin;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;
use SorgeIt\PestPluginBrowserCdp\Support\Step;
use SorgeIt\PestPluginBrowserCdp\Support\Trace;
use SorgeIt\PestPluginBrowserCdp\Support\TraceReporter;
use SorgeIt\PestPluginBrowserCdp\Support\Zip;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * The keys of each type of event that this package writes, as `traceV10.ts` and `har.ts` of
 * Playwright 1.65.1 type them: `s` a string, `n` a number, `b` a boolean, `o` an object, `a` a
 * list, `*` any value; `?` marks a key that may be missing.
 */
const TRACE_EVENT_KEYS = [
    'context-options' => ['version' => 'n', 'type' => 's', 'origin' => 's', 'browserName' => 's', 'channel' => '?s', 'platform' => 's', 'playwrightVersion' => '?s', 'wallTime' => 'n', 'monotonicTime' => 'n', 'title' => '?s', 'options' => 'o', 'sdkLanguage' => '?s', 'testIdAttributeName' => '?s', 'testTimeout' => '?n', 'annotations' => '?a'],
    'screencast-frame' => ['type' => 's', 'pageId' => 's', 'file' => 's', 'width' => 'n', 'height' => 'n', 'timestamp' => 'n', 'frameSwapWallTime' => '?n'],
    'before' => ['type' => 's', 'callId' => 's', 'startTime' => 'n', 'title' => '?s', 'subtitle' => '?s', 'class' => 's', 'method' => 's', 'params' => 'o', 'stack' => '?a', 'parentId' => '?s', 'group' => '?s'],
    'after' => ['type' => 's', 'callId' => 's', 'endTime' => 'n', 'error' => '?o', 'attachments' => '?a', 'annotations' => '?a', 'result' => '?*', 'point' => '?o'],
    'log' => ['type' => 's', 'callId' => 's', 'time' => 'n', 'message' => 's'],
    'event' => ['type' => 's', 'time' => 'n', 'class' => 's', 'method' => 's', 'params' => '*', 'pageId' => '?s'],
    'console' => ['type' => 's', 'time' => 'n', 'pageId' => '?s', 'messageType' => 's', 'text' => 's', 'args' => '?a', 'location' => 'o'],
    'input' => ['type' => 's', 'callId' => 's', 'point' => '?o', 'box' => '?o'],
    'frame-snapshot' => ['type' => 's', 'snapshot' => 'o'],
    'resource-snapshot' => ['type' => 's', 'snapshot' => 'o'],
];

/**
 * The keys of the objects inside an event, in the same notation.
 */
const TRACE_OBJECT_KEYS = [
    'options' => ['baseURL' => '?s', 'viewport' => '?o', 'deviceScaleFactor' => '?n', 'isMobile' => '?*', 'userAgent' => '?s'],
    'error' => ['message' => 's', 'name' => 's', 'stack' => '?s'],
    'location' => ['url' => 's', 'lineNumber' => 'n', 'columnNumber' => 'n'],
    'arg' => ['preview' => 's', 'value' => '*'],
    'frame' => ['file' => 's', 'line' => 'n', 'column' => 'n', 'function' => '?s'],
    'point' => ['x' => 'n', 'y' => 'n'],
    'snapshot' => ['phase' => '?s', 'callId' => 's', 'pageId' => 's', 'frameId' => 's', 'frameUrl' => 's', 'timestamp' => 'n', 'wallTime' => '?n', 'collectionTime' => 'n', 'doctype' => '?s', 'html' => 'a', 'resourceOverrides' => 'a', 'viewport' => 'o', 'isMainFrame' => 'b'],
    'viewport' => ['width' => 'n', 'height' => 'n'],
    'override' => ['url' => 's', 'file' => '?s', 'ref' => '?n'],
    'entry' => ['pageref' => '?s', 'startedDateTime' => 's', 'time' => 'n', 'request' => 'o', 'response' => 'o', 'cache' => 'o', 'timings' => 'o', 'serverIPAddress' => '?s', '_frameref' => '?s', '_monotonicTime' => '?n', '_serverPort' => '?n', '_securityDetails' => '?o', '_serviceWorkerRef' => '?s', '_resourceType' => '?s'],
    'request' => ['method' => 's', 'url' => 's', 'httpVersion' => 's', 'cookies' => 'a', 'headers' => 'a', 'queryString' => 'a', 'postData' => '?o', 'headersSize' => 'n', 'bodySize' => 'n'],
    'response' => ['status' => 'n', 'statusText' => 's', 'httpVersion' => 's', 'cookies' => 'a', 'headers' => 'a', 'content' => 'o', 'redirectURL' => 's', 'headersSize' => 'n', 'bodySize' => 'n', '_transferSize' => '?n', '_failureText' => '?s'],
    'content' => ['size' => 'n', 'compression' => '?n', 'mimeType' => 's', '_file' => '?s'],
    'postData' => ['mimeType' => 's', 'params' => 'a', 'text' => 's', '_file' => '?s'],
    'timings' => ['dns' => '?n', 'connect' => '?n', 'send' => 'n', 'wait' => 'n', 'receive' => 'n', 'ssl' => '?n'],
    'security' => ['protocol' => '?s', 'subjectName' => '?s', 'issuer' => '?s', 'validFrom' => '?n', 'validTo' => '?n'],
    'header' => ['name' => 's', 'value' => 's'],
    'cookie' => ['name' => 's', 'value' => 's', 'path' => '?s', 'domain' => '?s', 'expires' => '?s', 'httpOnly' => '?b', 'secure' => '?b', 'sameSite' => '?s'],
];

/**
 * The methods of the protocol that a trace of this package names, each one with a title in the
 * `protocolMetainfo.ts` of Playwright 1.65.1, from which the trace viewer titles the action.
 */
const TRACE_METHODS = [
    'ElementHandle.boundingBox', 'ElementHandle.contentFrame', 'ElementHandle.innerText', 'ElementHandle.ownerFrame',
    'ElementHandle.screenshot', 'ElementHandle.scrollIntoViewIfNeeded', 'ElementHandle.selectText', 'ElementHandle.tap',
    'ElementHandle.textContent', 'ElementHandle.waitForElementState', 'Frame.addStyleTag', 'Frame.check', 'Frame.click',
    'Frame.content', 'Frame.dragAndDrop', 'Frame.evalOnSelectorAll', 'Frame.evaluateExpression',
    'Frame.evaluateExpressionHandle', 'Frame.fill', 'Frame.getAttribute', 'Frame.goto', 'Frame.hover', 'Frame.innerHTML',
    'Frame.inputValue', 'Frame.isChecked', 'Frame.isDisabled', 'Frame.isEnabled', 'Frame.isVisible', 'Frame.press',
    'Frame.queryCount', 'Frame.querySelector', 'Frame.querySelectorAll', 'Frame.selectOption', 'Frame.setInputFiles',
    'Frame.textContent', 'Frame.title', 'Frame.type', 'Frame.uncheck', 'Frame.waitForFunction', 'Frame.waitForSelector',
    'JSHandle.evaluateExpression', 'JSHandle.jsonValue', 'Page.expectScreenshot', 'Page.goBack', 'Page.goForward',
    'Page.keyboardDown', 'Page.keyboardInsertText', 'Page.keyboardPress', 'Page.keyboardType', 'Page.keyboardUp',
    'BrowserContext.newCDPSession', 'BrowserContext.setOffline', 'Page.emulateMedia', 'Page.pageErrors',
    'Page.mouseClick', 'Page.mouseDown', 'Page.mouseMove', 'Page.mouseUp', 'Page.reload', 'Page.screenshot',
    'Page.setViewportSize', 'Tracing.tracingGroup', 'Frame.ariaSnapshot', 'Frame.ariaSnapshotJSON', 'Frame.drop',
    'Frame.expect', 'Frame.tap', 'Frame.webmcpTools', 'Frame.frameElement', 'ElementHandle.click', 'ElementHandle.setInputFiles',
    'ElementHandle.selectOption', 'ElementHandle.getProperty', 'ElementHandle.jsonValue', 'JSHandle.getPropertyList',
];

/**
 * Each event of the trace as an object of JSON.
 *
 * @return list<stdClass>
 */
function traceEvents(string $trace): array
{
    return array_map(static function (string $line): stdClass {
        $event = json_decode($line, false, 512, JSON_THROW_ON_ERROR);
        assert($event instanceof stdClass);

        return $event;
    }, array_values(array_filter(explode("\n", $trace))));
}

/**
 * What differs from the type: each key that is missing, unknown or of another type.
 *
 * @param  array<string, string>  $keys
 * @return list<string>
 */
function traceTypeErrors(string $where, mixed $value, array $keys): array
{
    if (! $value instanceof stdClass) {
        return [$where.' is not an object'];
    }

    $values = get_object_vars($value);
    $errors = array_map(static fn (string $key): string => $where.' has the unknown key '.$key, array_keys(array_diff_key($values, $keys)));

    foreach ($keys as $key => $type) {
        if (! array_key_exists($key, $values)) {
            if (! str_starts_with($type, '?')) {
                $errors[] = $where.' has no '.$key;
            }

            continue;
        }

        $ok = match (ltrim($type, '?')) {
            's' => is_string($values[$key]),
            'n' => is_int($values[$key]) || is_float($values[$key]),
            'b' => is_bool($values[$key]),
            'o' => $values[$key] instanceof stdClass,
            'a' => is_array($values[$key]),
            default => true,
        };

        if (! $ok) {
            $errors[] = $where.'.'.$key.' is not of the type '.$type;
        }
    }

    return $errors;
}

/**
 * The text of a value of an event, or an empty text.
 */
function traceText(mixed $value): string
{
    return is_string($value) || is_int($value) ? (string) $value : '';
}

/**
 * Changes the page until the trace has a frame of its screencast, and tells whether it got one.
 */
function filmed(PendingAwaitablePage $page, Tracing $tracing): bool
{
    $directory = traceText(new ReflectionProperty(Tracing::class, 'directory')->getValue($tracing));

    // Each change of the page is a frame for Chrome; the answer of the call brings those before it.
    return within(5, static function () use ($page, $directory): bool {
        $page->script("document.body.append('.')");

        return glob($directory.'/*.jpeg') !== [];
    });
}

/**
 * What in the events differs from the format 10 of Playwright 1.65.1.
 *
 * @param  list<stdClass>  $events
 * @return list<string>
 */
function traceFormatErrors(array $events): array
{
    $errors = [];
    $started = [];
    $each = static fn (string $where, mixed $values, string $keys): array => array_merge([], ...array_map(
        static fn (mixed $value): array => traceTypeErrors($where, $value, TRACE_OBJECT_KEYS[$keys]),
        is_array($values) ? $values : [],
    ));

    foreach ($events as $index => $event) {
        $type = traceText($event->type ?? null);
        $where = $index.' '.$type;
        $id = traceText($event->callId ?? null);
        $method = traceText($event->class ?? null).'.'.traceText($event->method ?? null);

        if (! isset(TRACE_EVENT_KEYS[$type])) {
            $errors[] = $where.' is not a type of event';

            continue;
        }

        $errors = [...$errors, ...traceTypeErrors($where, $event, TRACE_EVENT_KEYS[$type]), ...match ($type) {
            'context-options' => [...traceTypeErrors($where.'.options', $event->options ?? null, TRACE_OBJECT_KEYS['options']), ...($index === 0 && ($event->version ?? null) === 10 ? [] : [$where.' is not the first event of the version 10'])],
            'before' => [...$each($where.' frame', $event->stack ?? null, 'frame'), ...(in_array($method, TRACE_METHODS, true) ? [] : [$where.' names the method '.$method])],
            'after' => isset($event->error) ? traceTypeErrors($where.'.error', $event->error, TRACE_OBJECT_KEYS['error']) : [],
            'console' => [...traceTypeErrors($where.'.location', $event->location ?? null, TRACE_OBJECT_KEYS['location']), ...$each($where.' arg', $event->args ?? null, 'arg')],
            'input' => isset($event->point) ? traceTypeErrors($where.'.point', $event->point, TRACE_OBJECT_KEYS['point']) : [],
            'frame-snapshot' => [
                ...traceTypeErrors($where.'.snapshot', $event->snapshot ?? null, TRACE_OBJECT_KEYS['snapshot']),
                ...traceTypeErrors($where.'.viewport', data_get($event, 'snapshot.viewport'), TRACE_OBJECT_KEYS['viewport']),
                ...$each($where.' override', data_get($event, 'snapshot.resourceOverrides'), 'override'),
                ...(isset($started[traceText(data_get($event, 'snapshot.callId'))]) ? [] : [$where.' names a call that did not begin']),
            ],
            'resource-snapshot' => traceEntryErrors($where, $event->snapshot ?? null),
            default => [],
        }];

        // Each call ends after it began, once; a log and an input belong to a call that runs.
        if ($type === 'before') {
            $started[$id] = isset($started[$id]) ? 'twice' : 'running';
        } elseif (in_array($type, ['after', 'log', 'input'], true) && ($started[$id] ?? null) !== 'running') {
            $errors[] = $where.' names the call '.$id.', which does not run';
        } elseif ($type === 'after') {
            $started[$id] = 'ended';
        }
    }

    foreach ($started as $id => $state) {
        if ($state !== 'ended') {
            $errors[] = 'The call '.$id.' is '.$state;
        }
    }

    return $errors;
}

/**
 * What in the entry of HAR differs from `har.ts` of Playwright 1.65.1.
 *
 * @return list<string>
 */
function traceEntryErrors(string $where, mixed $entry): array
{
    $request = data_get($entry, 'request');
    $response = data_get($entry, 'response');
    $each = static fn (string $name, mixed $values, string $keys): array => array_merge([], ...array_map(
        static fn (mixed $value): array => traceTypeErrors($where.' '.$name, $value, TRACE_OBJECT_KEYS[$keys]),
        is_array($values) ? $values : [],
    ));

    return [
        ...traceTypeErrors($where.'.snapshot', $entry, TRACE_OBJECT_KEYS['entry']),
        ...traceTypeErrors($where.'.request', $request, TRACE_OBJECT_KEYS['request']),
        ...traceTypeErrors($where.'.response', $response, TRACE_OBJECT_KEYS['response']),
        ...traceTypeErrors($where.'.content', data_get($response, 'content'), TRACE_OBJECT_KEYS['content']),
        ...traceTypeErrors($where.'.timings', data_get($entry, 'timings'), TRACE_OBJECT_KEYS['timings']),
        ...(data_get($entry, '_securityDetails') !== null ? traceTypeErrors($where.'._securityDetails', data_get($entry, '_securityDetails'), TRACE_OBJECT_KEYS['security']) : []),
        ...(data_get($request, 'postData') !== null ? [...traceTypeErrors($where.'.postData', data_get($request, 'postData'), TRACE_OBJECT_KEYS['postData']), ...$each('param', data_get($request, 'postData.params'), 'header')] : []),
        ...$each('request header', data_get($request, 'headers'), 'header'),
        ...$each('query', data_get($request, 'queryString'), 'header'),
        ...$each('request cookie', data_get($request, 'cookies'), 'cookie'),
        ...$each('response header', data_get($response, 'headers'), 'header'),
        ...$each('response cookie', data_get($response, 'cookies'), 'cookie'),
    ];
}

/**
 * The events of the type, each as an array of its keys, and the first one whose key has the
 * value.
 *
 * @param  list<stdClass>  $events
 * @return list<array<string, mixed>>
 */
function eventsOf(array $events, string $type, ?string $key = null, mixed $value = null): array
{
    /** @var list<array<string, mixed>> $found */
    $found = json_decode((string) json_encode(array_values(array_filter($events, static fn (stdClass $event): bool => $event->type === $type))), true);

    return $key === null ? $found : array_values(array_filter($found, static fn (array $event): bool => ($event[$key] ?? null) === $value));
}

/**
 * The entry of each request of `trace.network`, by its URL.
 *
 * @param  list<stdClass>  $network
 * @return array<string, mixed>
 */
function traceEntriesByUrl(array $network): array
{
    $byUrl = [];

    foreach (eventsOf($network, 'resource-snapshot') as $event) {
        $byUrl[traceText(data_get($event, 'snapshot.request.url'))] = $event['snapshot'] ?? null;
    }

    return $byUrl;
}

/**
 * The DOM snapshots of the events, each with the keys that the tests read.
 *
 * @param  list<stdClass>  $events
 * @return list<array{callId: string, phase: string, pageId: string, frameId: string, frameUrl: string, isMainFrame: bool, html: mixed, resourceOverrides: mixed}>
 */
function snapshotsOf(array $events): array
{
    return array_map(static fn (array $event): array => [
        'callId' => traceText(data_get($event, 'snapshot.callId')),
        'phase' => traceText(data_get($event, 'snapshot.phase')),
        'pageId' => traceText(data_get($event, 'snapshot.pageId')),
        'frameId' => traceText(data_get($event, 'snapshot.frameId')),
        'frameUrl' => traceText(data_get($event, 'snapshot.frameUrl')),
        'isMainFrame' => data_get($event, 'snapshot.isMainFrame') === true,
        'html' => data_get($event, 'snapshot.html'),
        'resourceOverrides' => data_get($event, 'snapshot.resourceOverrides'),
    ], eventsOf($events, 'frame-snapshot'));
}

/**
 * The id of each element of the HTML of a snapshot that carries the mark of the target, which
 * the trace viewer highlights.
 *
 * @return list<string>
 */
function snapshotTargets(mixed $node): array
{
    if (! is_array($node)) {
        return [];
    }

    $attributes = is_string($node[0] ?? null) && is_array($node[1] ?? null) ? $node[1] : [];
    $own = array_key_exists('__playwright_target__', $attributes) ? [traceText($attributes['id'] ?? null)] : [];

    return array_merge($own, ...array_map(snapshotTargets(...), array_values($node)));
}

/**
 * The value of the environment variables, which the closure may change.
 *
 * @param  list<string>  $names
 */
function withEnvironment(array $names, Closure $call): mixed
{
    $before = [];

    foreach ($names as $name) {
        $before[$name] = getenv($name);
    }

    try {
        return $call();
    } finally {
        foreach ($before as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
    }
}

/**
 * The message of the exception of the class that the call throws. A call that throws none fails
 * the test.
 *
 * @param  class-string<Throwable>  $class
 */
function thrownMessage(Closure $call, string $class = BrowserException::class): string
{
    try {
        $call();
    } catch (Throwable $throwable) {
        if ($throwable instanceof $class) {
            return $throwable->getMessage();
        }

        throw $throwable;
    }

    throw new LogicException('The call threw nothing.');
}

/**
 * The directory of the files of the trace of the page while it records.
 */
function traceDirectory(mixed $page): string
{
    assert($page instanceof AwaitableWebpage);
    $directory = new ReflectionProperty(Tracing::class, 'directory')->getValue($page->page()->context()->tracing());
    assert(is_string($directory) && is_dir($directory));

    return $directory;
}

/**
 * What `HarTracer` writes for the events on two sessions that Chrome does not know: the names of
 * the entries before the end, then each entry by name. `$answer` answers the calls on the first;
 * the second has gone.
 *
 * @return array{list<string>, array<string, array<string, mixed>>}
 */
function harRecord(Closure $events, Closure $answer): array
{
    $page = opened(site().'/frames.html')->page();
    $connection = workerChrome()->connection();
    /** @var ArrayObject<int, array<string, mixed>> $written */
    $written = new ArrayObject;
    $tracer = new HarTracer(static fn (string $name, string $bytes): string => 'resources/'.$name, static function (array $entry) use ($written): void {
        $written[] = $entry;
    }, static fn (): float => 1_000.0, static fn (string $name, array $line): string => 'resources/'.$name);
    [$session, $gone] = [$connection->createSession('t1', 'cdp-har-1'), $connection->createSession('t2', 'cdp-har-2')];
    $gone->destroy();
    $tracer->listen($session, $page);
    $tracer->listen($gone, $page);

    $main = $page->frames()->main()->id();
    $request = static fn (string $id, array $request = [], array $more = []): array => ['requestId' => $id, 'timestamp' => 10.0, 'wallTime' => 1_800_000_000.0, 'type' => 'Fetch', 'frameId' => $main, ...$more, 'request' => ['url' => 'http://probe.test/'.$id, 'method' => 'GET', 'headers' => [], ...$request]];
    $emit = static function (Session $session, string $method, array $params): void {
        $session->emit('method:Network.'.$method, [$params]);
    };
    /** @var ArrayObject<int, array{string, string}> $asks */
    $asks = new ArrayObject;
    $restore = interceptSocket($connection, static function (string $data) use ($asks): void {
        $call = json_decode($data, true);

        if (is_array($call) && is_int($call['id'] ?? null) && ($call['sessionId'] ?? null) === 'cdp-har-1') {
            $asks[$call['id']] = [traceText($call['method'] ?? null), traceText(data_get($call, 'params.requestId'))];
        }
    }, static fn (array $received): array => array_map(static function (string $message) use ($asks, $answer): string {
        $id = data_get(json_decode($message, true), 'id');
        $result = is_int($id) && isset($asks[$id]) ? $answer(...$asks[$id]) : null;

        return $result === null ? $message : (string) json_encode(['id' => $id, 'result' => $result]);
    }, $received));
    $waiting = new ReflectionProperty(HarTracer::class, 'waiting');
    $name = static fn (array $entry): string => basename((string) parse_url(traceText(data_get($entry, 'request.url')), PHP_URL_PATH));

    try {
        $events($emit, $request, $session, $gone);
        // The answers on their way come in before the end of the record.
        within(5, static function () use ($connection, $waiting, $tracer): bool {
            $connection->readData();

            return $waiting->getValue($tracer) === [];
        });
        $early = array_values(array_map($name, $written->getArrayCopy()));
        $tracer->stop(true);
    } finally {
        $restore();
    }

    $byName = [];

    foreach ($written as $entry) {
        $byName[$name($entry)][] = $entry;
    }

    return [$early, array_map(static fn (array $entries): array => count($entries) === 1 ? $entries[0] : ['entries' => $entries], $byName)];
}

afterEach(function (): void {
    new ReflectionProperty(Playwright::class, 'shouldTrace')->setValue(null, false);
    new ReflectionProperty(Playwright::class, 'shouldOpenTraces')->setValue(null, true);
});

it('records a trace of each test with --trace, and keeps that of a failed test in the format of Playwright 1.65.1', function (): void {
    $run = traceRun(['--trace'], ['GITHUB_ACTIONS' => 'true']);
    $entries = zipEntries(Trace::dir().'/it_fails_with_a_trace.zip');
    $events = traceEvents($entries['trace.trace']);
    $groups = eventsOf($events, 'before', 'method', 'tracingGroup');
    $fill = eventsOf($events, 'before', 'method', 'fill')[0];
    $click = eventsOf($events, 'before', 'method', 'click')[0];
    $goto = eventsOf($events, 'before', 'method', 'goto')[0];
    // The fixture runs its own server.
    $url = traceText(data_get($goto, 'params.url'));
    $frames = eventsOf($events, 'screencast-frame');
    $fixture = (string) realpath(__DIR__.'/../Fixtures/trace/TracedTest.php');
    $source = 'resources/src@'.sha1($fixture).'.txt';
    $stacks = json_decode($entries['trace.stacks'], true, 512, JSON_THROW_ON_ERROR);

    // In this process, `trace()` of the configuration and `Playwright::setShouldTrace()` record as
    // `--trace` does.
    $traced = [];

    foreach ([static fn (): mixed => pest()->browser()->trace(false), Playwright::setShouldTrace(...)] as $start) {
        new ReflectionProperty(Playwright::class, 'shouldTrace')->setValue(null, false);
        $start();
        visit(site().'/index.html')->assertSee('Hello');
        $paths = Tracing::stopAll(true);
        $traced[] = [array_map(Trace::relative(...), $paths), count(eventsOf(traceEvents(zipEntries($paths[0])['trace.trace']), 'before', 'method', 'goto'))];
    }

    expect($traced)->toBe(array_fill(0, 2, [['tests/Browser/Traces/'.Screenshot::name().'.zip'], 1]))
        ->and($run['exit'])->toBe(1, $run['output'])
        ->and($run['output'])->toContain('Tests:    1 failed, 1 passed')
        // A passed test keeps no trace.
        ->and($run['traces'])->toBe(['tests/Browser/Traces/it_fails_with_a_trace.zip'])
        ->and(array_keys($entries))->toContain('trace.trace', 'trace.network', 'trace.stacks', $source)
        ->and($entries[$source])->toBe(file_get_contents($fixture))
        ->and(traceFormatErrors($events))->toBe([])
        ->and(eventsOf($events, 'context-options')[0])->toMatchArray(['origin' => 'library', 'browserName' => 'chromium', 'title' => 'it_fails_with_a_trace', 'sdkLanguage' => 'javascript'])
        ->and(eventsOf($events, 'event')[0])->toMatchArray(['class' => 'BrowserContext', 'method' => 'page'])
        // Each step of the test is a group at its line, with the calls it sent inside.
        ->and(array_column($groups, 'title'))->toBe(["fill('#name', 'Ada')", "script('console.log('traced', 42, {a: 1}, undefined); setTimeout((…)", "click('#missing')"])
        ->and(array_map(static fn (array $group): mixed => data_get($group, 'stack.0'), $groups))->toBe([
            ['file' => $fixture, 'line' => 13, 'column' => 0],
            ['file' => $fixture, 'line' => 14, 'column' => 0],
            ['file' => $fixture, 'line' => 15, 'column' => 0],
        ])
        ->and($goto)->toMatchArray(['class' => 'Frame', 'params' => ['url' => $url, 'waitUntil' => 'load', 'timeout' => 2_000]])
        ->and($url)->toStartWith('http://127.0.0.1:')->toEndWith('/form.html')
        ->and($fill)->toMatchArray(['class' => 'Frame', 'parentId' => $groups[0]['callId'], 'params' => ['selector' => '#name', 'strict' => true, 'value' => 'Ada', 'timeout' => 2_000]])
        ->and($click['parentId'])->toBe($groups[2]['callId'])
        ->and(data_get(eventsOf($events, 'after', 'callId', $click['callId']), '0.error.name'))->toBe('TimeoutError')
        ->and(array_column(eventsOf($events, 'log', 'callId', $click['callId']), 'message'))->toContain('waiting for locator(#missing)', '  - no element matches')
        ->and(eventsOf($events, 'console', 'messageType', 'log')[0])->toMatchArray(['text' => 'traced 42 {a: 1} undefined', 'args' => [['preview' => 'traced', 'value' => 'traced'], ['preview' => '42', 'value' => 42], ['preview' => '{a: 1}', 'value' => null], ['preview' => 'undefined', 'value' => null]]])
        ->and(data_get(eventsOf($events, 'event', 'method', 'pageError'), '0.params.error.error'))->toMatchArray(['message' => 'Thrown in the page', 'name' => 'Error'])
        ->and($frames)->not->toBeEmpty()
        ->and(substr($entries[traceText($frames[0]['file'] ?? null)] ?? '', 0, 3))->toBe("\xFF\xD8\xFF")
        // The PHP stack of each call, with the line of the test, as `.stacks` of Playwright.
        ->and(data_get($stacks, 'files'))->toContain($fixture)
        ->and(array_column((array) data_get($stacks, 'stacks'), 0))->toContain($fill['callId'], $groups[0]['callId']);
});

it('records each call of a page as the call of the protocol that 5.3.0 sends, and names the trace in the failure', function (): void {
    Playwright::setTimeout(1_500);
    pest()->browser()->trace(false);
    $page = visit(site().'/form.html');
    $page->typeSlowly('#name', 'Ada', 10)->keys('#name', ['a', 'Enter'])->hover('#target')->select('#pick', 'One')->check('#tick')->uncheck('#tick')
        ->resize(640, 480)->refresh()->back()->forward();
    $page->value('#name');
    $page->text('#status');
    $page->attribute('#name', 'id');
    $page->assertNotChecked('#tick')->assertEnabled('#name')->assertVisible('#status')->assertTitle('Form');
    $page->content();
    $page->screenshot(filename: 'trace-probe');
    $page->script("for (const value of ['boom', true, null, undefined]) setTimeout(() => { throw value; })");

    $message = failure(fn (): mixed => $page->click('#missing'));
    // A second page of the test has a trace of its own.
    visit(site().'/index.html')->assertSee('Hello');
    $paths = Tracing::stopAll(true);
    $events = traceEvents(zipEntries($paths[0])['trace.trace']);
    $methods = array_unique(array_map(static fn (array $event): string => traceText($event['class'] ?? null).'.'.traceText($event['method'] ?? null), eventsOf($events, 'before')));
    unlink(Screenshot::path('trace-probe'));
    $trace = 'tests/Browser/Traces/'.Screenshot::name();

    expect($message)->toContain(' A trace of the test has been saved to ['.$trace.'.zip], view it on https://trace.playwright.dev')
        ->and(Playwright::shouldTrace())->toBeTrue()
        ->and(Playwright::shouldOpenTraces())->toBeFalse()
        ->and(array_map(Trace::relative(...), $paths))->toBe([$trace.'.zip', $trace.'-2.zip'])
        ->and(traceFormatErrors($events))->toBe([])
        // A thrown value that is not an error is its message, as `String()` writes it.
        ->and(array_map(static fn (array $event): mixed => data_get($event, 'params.error.error'), eventsOf($events, 'event', 'method', 'pageError')))->toBe([
            ['message' => 'boom', 'name' => '', 'stack' => ''],
            ['message' => 'true', 'name' => '', 'stack' => ''],
            ['message' => 'null', 'name' => '', 'stack' => ''],
            ['message' => 'undefined', 'name' => '', 'stack' => ''],
        ])
        ->and(array_values(array_diff(['Frame.goto', 'Frame.type', 'Frame.press', 'Frame.hover', 'Frame.selectOption', 'Frame.check', 'Frame.uncheck', 'Page.setViewportSize', 'Page.reload', 'Page.goBack', 'Page.goForward', 'Frame.inputValue', 'Frame.textContent', 'Frame.getAttribute', 'Frame.isChecked', 'Frame.isEnabled', 'Frame.isVisible', 'Frame.title', 'Frame.content', 'Page.screenshot', 'Frame.click'], $methods)))->toBe([]);
});

it('titles each step as pest-plugin-browser does, with each argument as it reads in PHP', function (): void {
    $file = fopen('php://memory', 'r');

    expect(Step::title('assertSee', ['Welcome']))->toBe("assertSee('Welcome')")
        ->and(Step::title('check', ['#tick', true, false, null, 3, 1.5, ['a' => 1]]))->toBe("check('#tick', true, false, null, 3, 1.5, {\"a\":1})")
        ->and(Step::title('withinFrame', [new ArrayObject, $file]))->toBe('withinFrame(ArrayObject, resource (stream))')
        ->and(Step::title('assertSee', [str_repeat('x', 61)]))->toBe("assertSee('".str_repeat('x', 58).'…)')
        ->and(Step::title('refresh', []))->toBe('refresh()');
});

it('saves the stacks of PHP with their sources, and fails with the path when the directory cannot be made', function (): void {
    $here = (string) realpath(__FILE__);
    $path = Trace::path('probe/of a trace');
    $trace = new SplTempFileObject;
    $trace->fwrite("{}\n");
    Trace::save($path, ['trace.trace' => $trace, 'trace.network' => new SplTempFileObject], ['call@1' => [['file' => $here, 'line' => 3, 'function' => 'probe'], ['file' => '/nowhere.php', 'line' => 1, 'function' => '']]]);
    $entries = zipEntries($path);
    $blocked = Trace::dir().'/blocked';
    file_put_contents($blocked, '');

    try {
        $refused = failure(static function () use ($blocked): never {
            try {
                Trace::save($blocked.'/x.zip', [], []);
            } catch (BrowserException $browserException) {
                throw new ExpectationFailedException($browserException->getMessage());
            }

            throw new LogicException('The trace was saved.');
        });
    } finally {
        unlink($blocked);
    }

    // A write that stops leaves neither the archive nor its part.
    $missing = Trace::path('missing');
    $stopped = thrownMessage(static function () use ($missing): void {
        Trace::save($missing, ['trace.trace' => new SplFileInfo('/nowhere/trace.trace')], []);
    });

    expect(Trace::relative($path))->toBe('tests/Browser/Traces/probe_of_a_trace.zip')
        ->and(Trace::relative(Trace::path('probe', 2)))->toBe('tests/Browser/Traces/probe-3.zip')
        ->and(array_keys($entries))->toBe(['trace.trace', 'trace.network', 'trace.stacks', 'resources/src@'.sha1($here).'.txt'])
        ->and(array_slice($entries, 0, 2))->toBe(['trace.trace' => "{}\n", 'trace.network' => ''])
        ->and($entries['resources/src@'.sha1($here).'.txt'])->toBe(file_get_contents($here))
        ->and(json_decode($entries['trace.stacks'], true))->toBe(['files' => [$here, '/nowhere.php'], 'stacks' => [['call@1', [[0, 3, 0, 'probe'], [1, 1, 0, '']]]]])
        ->and($refused)->toBe('The directory of '.$blocked.'/x.zip could not be created.')
        ->and($stopped)->toStartWith('The trace '.$missing.' could not be written: SplFileInfo::openFile(/nowhere/trace.trace): Failed to open stream')
        ->and(glob(Trace::dir().'/missing*'))->toBe([])
        ->and(glob(Trace::dir().'/.trace-*.part'))->toBe([]);

    // The parts that a stopped run left go with the traces, and so does their directory.
    file_put_contents(Trace::dir().'/.trace-0123456789ab.part', 'PK');
    file_put_contents(Trace::dir().'/stopped.part', 'PK');
    Trace::cleanup();

    expect(is_dir(Trace::dir()))->toBeFalse();
});

it('writes ZIP64 past 65 535 entries or 4 GB, and fails when the archive cannot be written or an entry read', function (): void {
    $file = sys_get_temp_dir().'/cdp-zip-'.bin2hex(random_bytes(6));
    $empty = new SplTempFileObject;
    $text = random_bytes(100);
    $limit = new ReflectionProperty(Zip::class, 'limit');
    touch($file.'-read-only');

    try {
        // 65 536 entries take the count of ZIP64.
        Zip::write(new SplFileObject($file, 'wb'), array_fill_keys(array_map(static fn (int $index): string => 'e'.$index, range(0, 65_535)), $empty));
        // With a limit of 64 bytes, each size and offset from 64 on takes a field of ZIP64, as a size
        // or an offset from 4 GB on does.
        $limit->setValue(null, 64);
        $wide = new SplTempFileObject;
        $wide->fwrite($text);
        $byte = new SplTempFileObject;
        $byte->fwrite('x');
        // One byte may grow past 64 bytes, so its local header and its central record take ZIP64.
        Zip::write(new SplFileObject($file.'-wide', 'wb'), ['first' => $wide, 'second' => $wide, 'third' => $byte]);
        $limit->setValue(null, 0xFFFFFFFF);
        $many = zipEntries($file);
        $large = zipEntries($file.'-wide');
        $central = substr_count((string) file_get_contents($file.'-wide'), pack('V', 0x02014B50).pack('vv', 45, 45));
        // The extension `zip` reads both too, where PHP has it.
        $archives = class_exists(ZipArchive::class) ? [new ZipArchive, new ZipArchive] : null;
        $read = $archives === null ? [65_536, $text] : [
            $archives[0]->open($file) === true ? $archives[0]->count() : 0,
            $archives[1]->open($file.'-wide') === true ? $archives[1]->getFromName('second') : false,
        ];
        $unwritable = thrownMessage(static function () use ($file, $wide): void {
            Zip::write(new SplFileObject($file.'-read-only', 'rb'), ['a' => $wide]);
        }, RuntimeException::class);
        $unreadable = thrownMessage(static function () use ($file): void {
            Zip::write(new SplFileObject($file.'-out', 'wb'), ['a' => new SplFileObject($file.'-read-only', 'wb')]);
        }, RuntimeException::class);
    } finally {
        $limit->setValue(null, 0xFFFFFFFF);
        array_map(unlink(...), glob($file.'*') ?: []);
    }

    expect(count($many))->toBe(65_536)
        ->and($many['e65535'])->toBe('')
        ->and($large)->toBe(['first' => $text, 'second' => $text, 'third' => 'x'])
        ->and($central)->toBe(3)
        ->and($read)->toBe([65_536, $text])
        ->and($unwritable)->toMatch('/^\d+ bytes could not be written to '.preg_quote($file, '/').'-read-only\.$/')
        ->and($unreadable)->toBe($file.'-read-only could not be read.');
});

it('records a call of Client::execute() to a context or a page, but not one to a session or with a wrong parameter, as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $context->tracing()->start('client');
    execute($context, 'setOffline', ['offline' => false]);
    $session = data_get(execute($context, 'newCDPSession', ['page' => ['guid' => $page->guid()]]), 'session.guid');
    execute(traceText($session), 'send', ['method' => 'Page.enable']);
    failure(static fn (): mixed => execute($page, 'mouseMove', ['x' => 1]));
    execute($page, 'pageErrors');
    execute($page, 'emulateMedia', ['media' => 'print']);
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $actions = array_map(static fn (array $event): string => traceText($event['class'] ?? null).'.'.traceText($event['method'] ?? null), eventsOf($events, 'before'));

    expect($actions)->toBe(['BrowserContext.setOffline', 'BrowserContext.newCDPSession', 'Page.pageErrors', 'Page.emulateMedia'])
        ->and(traceFormatErrors($events))->toBe([]);
});

it('records a call of Client::execute() to a frame with its input and its snapshots, and a file without its bytes, as Playwright does', function (): void {
    $page = opened(site().'/matchers.html', ['hasTouch' => true])->page();
    $frame = $page->frameGuid();
    $file = ['name' => 'a.txt', 'buffer' => base64_encode('secret')];
    $page->context()->tracing()->start('frame calls');
    execute($frame, 'setInputFiles', ['selector' => '#one', 'payloads' => [$file]]);
    execute($frame, 'drop', ['selector' => '#zone', 'payloads' => [$file]]);
    execute($frame, 'tap', ['selector' => '#zone']);
    execute($frame, 'selectOption', ['selector' => '#many', 'options' => [['value' => 'c']]]);
    execute($frame, 'ariaSnapshot', ['selector' => '#zone']);
    execute($frame, 'ariaSnapshotJSON', ['selector' => '#zone']);
    execute($frame, 'expect', ['selector' => '#zone', 'expression' => 'to.be.visible', 'isNot' => false]);
    failure(static fn (): mixed => execute($frame, 'webmcpTools'));
    execute($frame, 'highlight', ['selector' => '#zone']);
    failure(static fn (): mixed => execute($frame, 'fill', ['selector' => '#name']));
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $methods = [];
    $params = [];

    foreach (eventsOf($events, 'before') as $before) {
        $method = traceText($before['class'] ?? null).'.'.traceText($before['method'] ?? null);
        $methods[traceText($before['callId'] ?? null)] = $method;
        $params[$method] = json_decode((string) json_encode($before['params'] ?? null), true);
    }

    $phases = array_fill_keys(array_values($methods), []);

    foreach (snapshotsOf($events) as $snapshot) {
        $phases[$methods[$snapshot['callId']]][] = $snapshot['phase'];
    }

    $redacted = [['name' => 'a.txt', 'buffer' => '<Buffer>']];
    $action = ['before', 'action', 'after'];

    expect(traceFormatErrors($events))->toBe([])
        ->and($phases)->toBe(['Frame.setInputFiles' => $action, 'Frame.drop' => $action, 'Frame.tap' => $action, 'Frame.selectOption' => $action, 'Frame.ariaSnapshot' => [], 'Frame.ariaSnapshotJSON' => [], 'Frame.expect' => ['before', 'after'], 'Frame.webmcpTools' => []])
        ->and(count($methods))->toBe(8)
        ->and(data_get($params, ['Frame.setInputFiles', 'payloads']))->toBe($redacted)
        ->and(data_get($params, ['Frame.drop', 'payloads']))->toBe($redacted);
});

it('records a call of Client::execute() to a handle with its input and its snapshots, but not its end, as Playwright does', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = $page->frameGuid();
    [$zone, $file, $many] = array_map(static fn (string $selector): string => elementIn($frame, $selector), ['#zone', '#one', '#many']);
    $object = handleOf($frame, '({ one: 1 })');
    $page->context()->tracing()->start('handle calls');
    execute($zone, 'click');
    execute($file, 'setInputFiles', ['localPaths' => [__FILE__]]);
    execute($many, 'selectOption', ['options' => [['value' => 'c']]]);
    execute($zone, 'getProperty', ['name' => 'id']);
    execute($zone, 'jsonValue');
    execute($object, 'getPropertyList');
    evaluated($object, '(object) => object.one');
    failure(static fn (): mixed => execute($frame, 'frameElement'));
    execute($object, 'dispose');
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $phases = [];

    foreach (eventsOf($events, 'before') as $before) {
        $phases[traceText($before['class'] ?? null).'.'.traceText($before['method'] ?? null)] = array_values(array_map(static fn (array $snapshot): string => $snapshot['phase'], array_filter(snapshotsOf($events), static fn (array $snapshot): bool => $snapshot['callId'] === $before['callId'])));
    }

    $action = ['before', 'action', 'after'];

    expect(traceFormatErrors($events))->toBe([])
        ->and($phases)->toBe([
            'ElementHandle.click' => $action, 'ElementHandle.setInputFiles' => $action, 'ElementHandle.selectOption' => $action,
            'ElementHandle.getProperty' => [], 'ElementHandle.jsonValue' => [], 'JSHandle.getPropertyList' => [],
            'JSHandle.evaluateExpression' => ['before', 'after'], 'Frame.frameElement' => [],
        ]);
});

it('names the trace in the failure, lists it on the summary of GitHub Actions, and opens the trace viewer without Node', function (): void {
    $trace = 'tests/Browser/Traces/it_fails_with_a_trace.zip';
    $sentence = ' A trace of the test has been saved to ['.$trace.'], view it on https://trace.playwright.dev';
    $ci = traceRun(['--trace'], ['GITHUB_ACTIONS' => 'true']);
    $opened = traceRun(['--trace']);
    $configured = traceRun([], ['CDP_TRACE' => 'open']);
    $closed = traceRun([], ['CDP_TRACE' => 'closed']);

    foreach ([$ci, $opened, $configured, $closed] as $run) {
        expect($run['output'])->toContain($sentence)
            ->and($run['traces'])->toBe([$trace]);
    }

    expect($ci['summary'])->toBe("### Browser test traces\n\nThe following failed browser tests recorded a trace. Upload the `tests/Browser/Traces` directory as an artifact, then drop a trace on [trace.playwright.dev](https://trace.playwright.dev).\n\n- `".$trace."`\n")
        ->and($ci['opened'])->toBe([])
        ->and($opened['opened'])->toBe(['https://trace.playwright.dev'])
        ->and($opened['output'])->toContain('INFO  Opening https://trace.playwright.dev for the trace of the failed test. Drop the file onto the page.', '➜ '.$trace)
        ->and($opened['summary'])->toBe('')
        ->and($configured['opened'])->toBe(['https://trace.playwright.dev'])
        ->and($closed['opened'])->toBe([])
        ->and($closed['output'])->not->toContain('Opening https://trace.playwright.dev');

    // In this process: two traces, and a run on CI without a summary.
    Trace::cleanup();
    $bin = sys_get_temp_dir().'/cdp-viewer-'.bin2hex(random_bytes(6));
    mkdir($bin);
    file_put_contents($bin.'/xdg-open', "#!/bin/sh\nprintf '%s\\n' \"\$1\" >> '".$bin."/opened'\n");
    copy($bin.'/xdg-open', $bin.'/open');
    chmod($bin.'/xdg-open', 0o755);
    chmod($bin.'/open', 0o755);
    $output = new BufferedOutput;
    $original = Container::getInstance()->get(OutputInterface::class);
    assert($original instanceof OutputInterface);
    /** @var list<string> $variables */
    $variables = new ReflectionClassConstant(TraceReporter::class, 'CI')->getValue();

    $reported = withEnvironment([...$variables, 'PATH', 'GITHUB_STEP_SUMMARY'], function () use ($variables, $bin, $output): array {
        array_map(putenv(...), $variables);
        putenv('PATH='.$bin.':'.getenv('PATH'));
        Container::getInstance()->add(OutputInterface::class, $output);
        TraceReporter::report(true);
        $none = $output->fetch();
        mkdir(Trace::dir(), 0o755, true);
        touch(Trace::dir().'/first.zip', time() - 10);
        touch(Trace::dir().'/second.zip');
        TraceReporter::report(true);
        $local = $output->fetch();
        TraceReporter::report(false);
        $unopened = $output->fetch();
        putenv('CI=true');
        putenv('GITHUB_STEP_SUMMARY');
        TraceReporter::report(true);

        return [$none, $local, $unopened, $output->fetch()];
    });
    Container::getInstance()->add(OutputInterface::class, $original);
    $calls = file($bin.'/opened', FILE_IGNORE_NEW_LINES);
    removeTree($bin);

    expect($reported)->toBe([
        '',
        "   INFO  Opening https://trace.playwright.dev for the 2 traces of the failed tests. Drop a file onto the page.\n\n  ➜ tests/Browser/Traces/first.zip\n  ➜ tests/Browser/Traces/second.zip\n\n",
        '',
        '',
    ])
        ->and($calls)->toBe(['https://trace.playwright.dev']);

    pest()->browser()->trace();
    $open = [Playwright::shouldTrace(), Playwright::shouldOpenTraces()];
    pest()->browser()->trace(false);

    // Pest 4.4 ends the plugins twice, at the end of the run and in its shutdown function.
    $summary = sys_get_temp_dir().'/cdp-summary-'.bin2hex(random_bytes(6));
    $plugin = new Plugin;
    $ran = new ReflectionProperty(UsesBrowserTestCaseMethodFilter::class, 'cleaned');
    $before = $ran->getValue();
    $ran->setValue(null, true);
    // A trace that no `afterEach()` stopped leaves no temporary files.
    $tracing = new Tracing([]);
    $tracing->start('leftover');

    $leftover = new ReflectionProperty(Tracing::class, 'directory')->getValue($tracing);
    withEnvironment(['CI', 'GITHUB_STEP_SUMMARY'], static function () use ($summary, $plugin): void {
        putenv('CI=true');
        putenv('GITHUB_STEP_SUMMARY='.$summary);
        $plugin->terminate();
        $plugin->terminate();
    });
    $ran->setValue(null, $before);
    $summarized = (string) file_get_contents($summary);
    unlink($summary);

    expect([$open, [Playwright::shouldTrace(), Playwright::shouldOpenTraces()]])->toBe([[true, true], [true, false]])
        ->and(substr_count($summarized, '### Browser test traces'))->toBe(1)
        ->and(is_string($leftover) && ! is_dir($leftover))->toBeTrue();
});

it('reports the saved traces when a trace fails to stop at the end of the run, and fails with its error', function (): void {
    $summary = sys_get_temp_dir().'/cdp-summary-'.bin2hex(random_bytes(6));
    $ran = new ReflectionProperty(UsesBrowserTestCaseMethodFilter::class, 'cleaned');
    $shouldTrace = new ReflectionProperty(Playwright::class, 'shouldTrace');
    $before = [$ran->getValue(), $shouldTrace->getValue()];
    $ran->setValue(null, true);
    Playwright::setShouldTrace(false);
    Trace::cleanup();
    mkdir(Trace::dir(), 0o755, true);
    touch(Trace::dir().'/saved.zip');
    // A trace that a test left recording, and whose stop fails at the end of the run.
    new Tracing([], onStop: static function (): never {
        throw new RuntimeException('The trace could not stop.');
    })->start('broken');

    try {
        $error = withEnvironment(['CI', 'GITHUB_STEP_SUMMARY'], static function () use ($summary): string {
            putenv('CI=true');
            putenv('GITHUB_STEP_SUMMARY='.$summary);

            return thrownMessage(static function (): void {
                (new Plugin)->terminate();
            }, RuntimeException::class);
        });
        $summarized = (string) file_get_contents($summary);
    } finally {
        $ran->setValue(null, $before[0]);
        $shouldTrace->setValue(null, $before[1]);
        Trace::cleanup();

        if (is_file($summary)) {
            unlink($summary);
        }
    }

    expect($error)->toBe('The trace could not stop.')
        ->and($summarized)->toContain("\n- `tests/Browser/Traces/saved.zip`\n");
});

it('tells with isRecording() whether the trace of a page records', function (): void {
    Playwright::setShouldTrace(false);
    $before = Tracing::isRecording();
    opened(site().'/index.html');
    $during = Tracing::isRecording();
    Tracing::stopAll(false);

    expect([$before, $during, Tracing::isRecording()])->toBe([false, true, false]);
});

it('records an open page with its frames and its workers from tracing()->start() on, as Playwright does', function (): void {
    $fetch = static fn (string $query): string => sprintf("fetch('/network.php?text&%s').then((response) => response.text())", $query);
    $page = framesPage();
    $page->script("new Promise((resolve) => { window.worker = new Worker('/dedicated.js'); window.worker.onmessage = () => resolve(true); window.worker.postMessage('/index.html'); })");
    $page->script("navigator.serviceWorker.register('/worker.js').then(() => navigator.serviceWorker.ready).then(() => true)");

    $tab = $page->page();
    $tracing = $tab->context()->tracing();
    $before = $tracing->path();
    $tracing->start('my trace');

    $during = $tracing->path();
    $page->script($fetch('page'));
    $page->withinFrame('#cross', static function (AwaitableWebpage $cross) use ($fetch): void {
        $cross->script($fetch('frame'));
    });
    $page->script("new Promise((resolve) => { window.worker.onmessage = () => resolve(true); window.worker.postMessage('/network.php?text&dedicated'); })");
    $page->script("navigator.serviceWorker.ready.then((registration) => new Promise((resolve) => { navigator.serviceWorker.addEventListener('message', () => resolve(true), { once: true }); registration.active.postMessage('/network.php?text&service'); }))");
    $page->script("console.log('recorded')");

    $filmed = filmed($page, $tracing);

    $saved = Tracing::stopAll(true);
    $entries = zipEntries($saved[0]);
    $events = traceEvents($entries['trace.trace']);
    $network = traceEvents($entries['trace.network']);
    $byUrl = traceEntriesByUrl($network);
    $site = site();
    $other = 'http://localhost:'.parse_url($site, PHP_URL_PORT);
    $main = 'frame@'.$tab->frames()->main()->id();
    $frameOf = array_column(snapshotsOf($events), 'frameId', 'frameUrl');

    expect([$before, $during, $saved, $tracing->path()])->toBe([null, Trace::path('my trace'), [Trace::path('my trace')], null])
        ->and([traceFormatErrors($events), traceFormatErrors($network)])->toBe([[], []])
        ->and(eventsOf($events, 'context-options')[0]['title'] ?? null)->toBe('my trace')
        ->and(array_column(eventsOf($events, 'event', 'method', 'page'), 'params'))->toBe([['pageId' => $tab->guid()]])
        ->and(array_column(eventsOf($events, 'console'), 'text'))->toBe(['recorded'])
        ->and($filmed)->toBeTrue()
        ->and(eventsOf($events, 'screencast-frame'))->not->toBeEmpty()
        // Only the requests after the start, each in its frame or its worker.
        ->and($byUrl)->toHaveCount(4)
        ->and(data_get($byUrl[$site.'/network.php?text&page'] ?? null, '_frameref'))->toBe($main)
        ->and(data_get($byUrl[$site.'/network.php?text&dedicated'] ?? null, '_frameref'))->toBe($main)
        ->and(data_get($byUrl[$other.'/network.php?text&frame'] ?? null, '_frameref'))->toBe($frameOf[$other.'/frame.html?name=cross&inner=1'] ?? null)
        ->and(data_get($byUrl[$site.'/network.php?text&service'] ?? null, '_serviceWorkerRef'))->toStartWith('worker@');
});

it('fails tracing()->start() while the trace records, and starts another one after its end', function (): void {
    // With extra headers the domain `Network` is on before the start.
    $page = opened(site().'/index.html', ['extraHTTPHeaders' => [['name' => 'X-Probe', 'value' => '1']]]);
    $tracing = $page->page()->context()->tracing();
    $tracing->start('first');

    $error = thrownMessage(static function () use ($tracing): void {
        $tracing->start('second');
    });
    $page->assertSee('Hello');
    Tracing::stopAll(false);
    $tracing->start('third');
    $page->script("fetch('/network.php?text').then((response) => response.text())");
    $page->script("console.log('once')");

    $filmed = filmed($page, $tracing);
    $entries = zipEntries(Tracing::stopAll(true)[0]);
    $events = traceEvents($entries['trace.trace']);

    expect($error)->toBe('Tracing has been already started')
        ->and(eventsOf($events, 'context-options')[0]['title'] ?? null)->toBe('third')
        // Each message once, though the page was in the trace before.
        ->and(array_column(eventsOf($events, 'console'), 'text'))->toBe(['once'])
        ->and($filmed)->toBeTrue()
        // The first snapshot holds its text itself, not a reference into the trace before.
        ->and(json_encode(snapshotsOf($events)[0]['html'] ?? null))->toContain('Hello')
        ->and(array_keys(traceEntriesByUrl(traceEvents($entries['trace.network']))))->toBe([site().'/network.php?text']);
});

it('takes back a binding and a trace that a busy page did not answer in time, so the next attempt works', function (): void {
    $tab = opened(site().'/index.html')->page();
    $context = $tab->context();
    $tracing = $context->tracing();
    // The page answers no call until its loop ends.
    $tab->notify('Runtime.evaluate', ['expression' => 'const end = Date.now() + 3000; while (Date.now() < end);']);
    Playwright::setTimeout(500);
    thrownMessage(static fn (): Context => $context->exposeBinding('answer'), TimeoutException::class);
    thrownMessage(static function () use ($tracing): void {
        $tracing->start('busy');
    }, TimeoutException::class);
    $failed = [$tracing->path(), Tracing::isRecording()];
    Playwright::setTimeout(5_000);
    $context->exposeBinding('answer');
    $tracing->start('answered');

    $started = [$tracing->path(), Tracing::isRecording()];
    Tracing::stopAll(false);

    expect($failed)->toBe([null, false])
        ->and($started)->toBe([Trace::path('answered'), true])
        ->and($tab->evaluate('typeof window.answer'))->toBe('function');
});

it('groups the calls of a callback with tracing()->group() under the name, the file and the line, and only runs it without a trace', function (): void {
    $page = opened(site().'/index.html');
    $tracing = $page->page()->context()->tracing();
    $untraced = $tracing->group('Before the trace', '/app/Test.php', 7, static fn (): string => 'ran');
    $tracing->start('groups');

    $traced = $tracing->group('With a line', '/app/Test.php', 7, static fn (): mixed => $page->page()->title());
    $tracing->group('Without a line', '/app/Test.php', null, static fn (): null => null);
    $tracing->group('Without a file', null, 7, static fn (): null => null);

    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $groups = eventsOf($events, 'before', 'method', 'tracingGroup');
    $location = static fn (int $line): array => [['file' => '/app/Test.php', 'line' => $line, 'column' => 0]];

    expect([$untraced, $traced])->toBe(['ran', 'Fixture'])
        ->and(array_map(static fn (array $group): array => [$group['title'] ?? null, $group['stack'] ?? null], $groups))->toBe([['With a line', $location(7)], ['Without a line', $location(0)], ['Without a file', null]])
        ->and(eventsOf($events, 'before', 'method', 'title')[0]['parentId'] ?? null)->toBe($groups[0]['callId'] ?? '');
});

it('fails the visit with a trace whose temporary directory cannot be written, and names that directory', function (): void {
    Playwright::setShouldTrace(false);
    $temporary = new ReflectionProperty(Tracing::class, 'temporary');
    $file = sys_get_temp_dir().'/cdp-not-a-directory-'.bin2hex(random_bytes(6));
    touch($file);
    $temporary->setValue(null, $file);

    try {
        // The page fails the test with the reason, as for each error of the browser.
        $message = thrownMessage(static fn (): mixed => visit(site().'/index.html')->assertSee('Hello'), ExpectationFailedException::class);
    } finally {
        $temporary->setValue(null, '');
        unlink($file);
    }

    expect($message)->toMatch('/^The trace of the test could not be started: its temporary directory '.preg_quote($file, '/').'\/cdp-trace-[0-9a-f]{16} could not be written\.$/');
});

it('saves the other traces of a test when one cannot be saved, and then fails with its error', function (): void {
    Playwright::setShouldTrace(false);
    $pages = [visit(site().'/index.html')->assertSee('Hello'), visit(site().'/index.html')->assertSee('Hello')];
    $directories = array_map(traceDirectory(...), $pages);
    $blocked = Trace::path(Screenshot::name());
    mkdir($blocked, 0o755, true);

    try {
        $error = failure(static function (): never {
            try {
                Tracing::stopAll(true);
            } catch (BrowserException $browserException) {
                throw new ExpectationFailedException($browserException->getMessage());
            }

            throw new LogicException('Each trace was saved.');
        });
    } finally {
        rmdir($blocked);
    }

    expect($error)->toBe('The trace '.$blocked.' could not be written: Is a directory.')
        ->and(zipEntries(Trace::path(Screenshot::name(), 1)))->toHaveKey('trace.trace')
        // The files of a trace go once it stops, saved or not.
        ->and(array_filter($directories, is_dir(...)))->toBe([]);
});

it('keeps the screencast of a long test on disk, not in memory, and removes it when a test passes', function (): void {
    Playwright::setShouldTrace(false);
    $page = visit(site().'/index.html')->assertSee('Hello');
    $tracing = $page->page()->context()->tracing();
    $directory = traceDirectory($page);
    $frame = new ReflectionMethod(Tracing::class, 'screencastFrame');
    $data = base64_encode(random_bytes(1 << 20));
    $before = memory_get_usage();

    for ($index = 0; $index < 50; $index++) {
        $frame->invoke($tracing, $page->page(), ['data' => $data, 'metadata' => []], (float) $index);
        // Each frame gets a millisecond of its own, as each frame of Chrome does.
        usleep(1_000);
    }

    $grown = memory_get_usage() - $before;
    $files = count(glob($directory.'/*.jpeg') ?: []);
    $saved = Tracing::stopAll(false);

    // 50 MB of frames held in memory would grow it by 50 MB.
    expect($grown)->toBeLessThan(2 << 20)
        ->and($files)->toBeGreaterThan(40)
        ->and($saved)->toBe([])
        ->and(is_dir($directory))->toBeFalse();
});

it('keeps a DOM snapshot before, at and after each action, in each frame, as Playwright does', function (): void {
    Playwright::setShouldTrace(false);
    $page = framesPage();
    $page->withinFrame('#cross', static function (AwaitableWebpage $cross): void {
        $cross->click('#button')->type('#field', 'Ada');
    });
    $page->assertVisible('#plain')->assertTitle('Frames');
    Playwright::setTimeout(1_500);
    $message = failure(fn (): mixed => $page->click('#missing'));
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $snapshots = snapshotsOf($events);
    $calls = array_map(traceText(...), array_column(eventsOf($events, 'before'), 'method', 'callId'));
    // The phases of each call, each with the URL of each frame that it holds, in the order of the URLs.
    $phases = [];
    $byUrl = $snapshots;
    usort($byUrl, static fn (array $one, array $other): int => strcmp($one['frameUrl'], $other['frameUrl']));

    foreach ($byUrl as $snapshot) {
        $phases[$calls[$snapshot['callId']] ?? ''][$snapshot['callId']][$snapshot['phase']][] = $snapshot['frameUrl'];
    }

    $site = site();
    $port = (string) parse_url($site, PHP_URL_PORT);
    $frames = [
        $site.'/frames.html',
        $site.'/frame.html?name=same&inner=1',
        'http://localhost:'.$port.'/frame.html?name=cross&inner=1',
        $site.'/frame.html?name=inner',
        'http://localhost:'.$port.'/frame.html?name=inner',
    ];
    sort($frames);
    $cross = array_values(array_filter($snapshots, static fn (array $snapshot): bool => $snapshot['frameUrl'] === 'http://localhost:'.$port.'/frame.html?name=cross&inner=1'));
    $filled = array_values(array_filter($cross, static fn (array $snapshot): bool => ($calls[$snapshot['callId']] ?? '') === 'fill' && $snapshot['phase'] === 'after'));
    $main = array_values(array_filter($snapshots, static fn (array $snapshot): bool => $snapshot['isMainFrame']));
    $inputs = eventsOf($events, 'input');

    expect(traceFormatErrors($events))->toBe([])
        // An action that waits for its element: before, at its input and after, in each frame; a
        // call that timed out has no snapshot after it.
        ->and(array_values($phases['click'] ?? []))->toBe([['before' => $frames, 'action' => $frames, 'after' => $frames], ['before' => $frames]])
        ->and(array_values($phases['fill'] ?? []))->toBe([['before' => $frames, 'action' => $frames, 'after' => $frames]])
        // A read has no input; the title has no snapshot, as in `protocolMetainfo.ts`.
        ->and(array_values($phases['isVisible'] ?? []))->toBe([['before' => $frames, 'after' => $frames]])
        ->and($phases)->not->toHaveKey('title')
        // The point of the click is on the page, the fill has none.
        ->and(array_map(static fn (array $input): string => ($calls[traceText($input['callId'] ?? null)] ?? '').(isset($input['point']) ? ' at a point' : ''), $inputs))->toBe(['click at a point', 'fill'])
        // The frame of the other site keeps its value, and its `iframe` in the page links to it.
        ->and(json_encode($filled[0]['html'] ?? null))->toContain('"__playwright_value_":"Ada"')
        ->and(json_encode(array_column($main, 'html'), JSON_UNESCAPED_SLASHES))->toContain('"src":"/snapshot/'.$cross[0]['frameId'].'"')
        // A later snapshot of a frame refers to each node that has not changed, as `[[n, i]]`.
        ->and(json_encode($cross[0]['html']))->not->toMatch('/\[\[\d+,\d+\]\]/')
        ->and(json_encode(array_slice($cross, -1)[0]['html'] ?? null))->toMatch('/\[\[\d+,\d+\]\]/')
        ->and(array_unique(array_column($main, 'frameUrl')))->toBe(['about:blank', $site.'/frames.html'])
        ->and(array_unique(array_column($snapshots, 'pageId')))->toHaveCount(1)
        ->and($message)->toContain(' A trace of the test has been saved to [tests/Browser/Traces/'.Screenshot::name().'.zip]');
});

it('keeps each request of the page with its response in the trace, as Playwright does', function (): void {
    Chromium::addArguments('--site-per-process');
    visit(site().'/index.html')->assertSee('Hello');
    /** @var ArrayObject<int, array{mixed, mixed}> $sent */
    $sent = new ArrayObject;
    $restore = interceptSocket(workerChrome()->connection(), static function (string $data) use ($sent): void {
        $call = json_decode($data, true);
        $method = is_array($call) ? $call['method'] ?? null : null;

        if ($method === 'Network.disable' || ($method === 'Network.enable' && data_get($call, 'params.maxPostDataSize') === 1)) {
            $sent[] = [$method, $call['sessionId'] ?? null];
        }
    }, static fn (array $received): array => $received);
    // The sessions that got the call of the method, from the call with the index on.
    $sessions = static function (string $method, int $from) use ($sent): array {
        $found = array_unique(array_map(static fn (array $call): string => traceText($call[1]), array_filter(array_slice($sent->getArrayCopy(), $from), static fn (array $call): bool => $call[0] === $method)));
        sort($found);

        return $found;
    };

    try {
        // Without a trace the domain `Network` stays off.
        visit(site().'/index.html')->assertSee('Hello');
        $untraced = $sessions('Network.enable', 0);
        $start = count($sent);
        Playwright::setShouldTrace(false);
        $page = visit(site().'/network.html')->assertSeeIn('#text', 'Hello network')->assertSeeIn('#form', 'London')->assertSeeIn('#aborted', 'aborted');
        $traced = $sessions('Network.enable', $start);
        Playwright::setTimeout(1_500);
        $message = failure(fn (): mixed => $page->click('#missing'));
        $start = count($sent);
        $entries = zipEntries(Tracing::stopAll(true)[0]);
        // Once the trace has stopped, each session turns the domain off, and a new one keeps it off.
        $stopped = $sessions('Network.disable', $start);
        $start = count($sent);
        $page->navigate(site().'/frames.html')->withinFrame('#cross', static function (AwaitableWebpage $cross): void {
            $cross->assertVisible('#button');
        });
        $later = $sessions('Network.enable', $start);
    } finally {
        $restore();
    }

    $network = traceEvents($entries['trace.network']);
    $events = traceEvents($entries['trace.trace']);
    $byUrl = traceEntriesByUrl($network);
    $site = site();
    $cross = 'http://localhost:'.parse_url($site, PHP_URL_PORT).'/frame.html?name=cross';
    $frameOf = array_column(snapshotsOf($events), 'frameId', 'frameUrl');
    $entry = static fn (string $url, string $key): mixed => data_get($byUrl[$site.$url] ?? $byUrl[$url] ?? null, $key);
    $file = static fn (string $url, string $key): ?string => $entries[traceText($entry($url, $key.'._file'))] ?? null;

    // The page and its frame of another site at least; the number of sessions depends on the build of Chrome.
    expect([$untraced, $later])->toBe([[], []])
        ->and([count($traced) >= 2, count($stopped) >= 2, array_values(array_diff($stopped, $traced))])->toBe([true, true, []])
        ->and(traceFormatErrors($network))->toBe([])
        ->and(array_keys($byUrl))->toContain($site.'/network.html', $site.'/network.js', $site.'/network.php?redirect', $site.'/network.php?text', $site.'/network.php?form', $site.'/hang.php?ms=2000', $cross)
        // A URL of `data:` makes no request.
        ->and(array_filter(array_keys($byUrl), static fn (string $url): bool => str_starts_with($url, 'data:')))->toBe([])
        // The document with its body, in the frame and the page of its snapshots.
        ->and(array_map(static fn (string $key): mixed => $entry('/network.html', $key), ['request.method', 'response.status', '_resourceType', 'pageref']))->toBe(['GET', 200, 'document', data_get(eventsOf($events, 'event')[0] ?? null, 'params.pageId')])
        ->and($file('/network.html', 'response.content'))->toBe(file_get_contents(__DIR__.'/../Fixtures/site/network.html'))
        ->and($entry('/network.html', '_frameref'))->toBe($frameOf[$site.'/network.html'] ?? null)
        ->and($entry($cross, '_frameref'))->toBe($frameOf[$cross] ?? null)
        // A script keeps no body, as `omitScripts`.
        ->and(array_map(static fn (string $key): mixed => $entry('/network.js', $key), ['_resourceType', 'response.content.size', 'response.content._file']))->toBe(['script', -1, null])
        // The redirect, then its target with the body and the cookie.
        ->and([$entry('/network.php?redirect', 'response.status'), $entry('/network.php?redirect', 'response.redirectURL')])->toBe([302, $site.'/network.php?text'])
        ->and($file('/network.php?text', 'response.content'))->toBe('Hello network')
        ->and($entry('/network.php?text', 'response.cookies'))->toBe([['name' => 'probe', 'value' => '1', 'path' => '/', 'httpOnly' => true]])
        // The form with its body and its fields.
        ->and(array_map(static fn (string $key): mixed => $entry('/network.php?form', $key), ['request.method', 'request.bodySize', 'request.postData.mimeType', 'request.postData.params']))->toBe(['POST', 20, 'application/x-www-form-urlencoded', [['name' => 'name', 'value' => 'Ada'], ['name' => 'city', 'value' => 'London']]])
        ->and($file('/network.php?form', 'request.postData'))->toBe('name=Ada&city=London')
        ->and($file('/network.php?form', 'response.content'))->toBe('{"name":"Ada","city":"London"}')
        // The request that the page aborted has no response.
        ->and([$entry('/hang.php?ms=2000', 'response.status'), $entry('/hang.php?ms=2000', 'response._failureText')])->toBe([-1, 'net::ERR_ABORTED'])
        ->and($message)->toContain(' A trace of the test has been saved to [tests/Browser/Traces/'.Screenshot::name().'.zip]');
});

it('marks the target of each action in the snapshot at its input, so the trace viewer highlights it, as Playwright does', function (): void {
    Playwright::setShouldTrace(false);
    $page = visit(site().'/form.html');
    $page->click('#plain')->type('#name', 'Ada')->typeSlowly('#notes', 'Hi', 0)->keys('#name', 'Tab')->check('#tick')->select('#pick', 'One')->hover('#target');
    $page->page()->locator('#status')->dblclick();
    $page->page()->locator('#header')->tap();
    Playwright::setTimeout(1_500);
    failure(fn (): mixed => $page->click('#missing'));
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $calls = array_map(traceText(...), array_column(eventsOf($events, 'before'), 'method', 'callId'));
    $actions = ['click', 'fill', 'type', 'press', 'check', 'selectOption', 'hover', 'dblclick', 'tap'];
    $targets = [];
    // The lines of the wait for the element in the log of each call of a field or a key.
    $waits = [];

    foreach (eventsOf($events, 'log') as $log) {
        $method = $calls[traceText($log['callId'] ?? null)] ?? '';

        if (in_array($method, ['fill', 'type', 'press', 'selectOption'], true) && str_starts_with(traceText($log['message'] ?? null), 'waiting for locator(')) {
            $waits[$method] = ($waits[$method] ?? 0) + 1;
        }
    }

    foreach (snapshotsOf($events) as $snapshot) {
        $method = $calls[$snapshot['callId']] ?? '';

        if (in_array($method, $actions, true) && $snapshot['phase'] !== 'after') {
            $targets[$snapshot['callId']] ??= [$method];
            $targets[$snapshot['callId']][$snapshot['phase']] = snapshotTargets($snapshot['html']);
        }
    }

    // Before a call no element is marked; at the input of an action its element is. The snapshot
    // after it marks it too, but an element that has not changed there is a reference, `[[n, i]]`.
    expect(array_values($targets))->toBe([
        ['click', 'before' => [], 'action' => ['plain']],
        ['fill', 'before' => [], 'action' => ['name']],
        ['type', 'before' => [], 'action' => ['notes']],
        ['press', 'before' => [], 'action' => ['name']],
        ['check', 'before' => [], 'action' => ['tick']],
        ['selectOption', 'before' => [], 'action' => ['pick']],
        ['hover', 'before' => [], 'action' => ['target']],
        ['dblclick', 'before' => [], 'action' => ['status']],
        ['tap', 'before' => [], 'action' => ['header']],
        ['click', 'before' => []],
    ])
        // The wait for the element before the input logs once, as in Playwright.
        ->and($waits)->toBe(['fill' => 1, 'type' => 1, 'press' => 1, 'selectOption' => 1]);
});

it('names each call on a handle in the trace, with the snapshots that Playwright takes for it', function (): void {
    Playwright::setShouldTrace(false);
    $page = opened(site().'/pointer.html', ['hasTouch' => true])->page();
    $target = $page->waitForSelector('#target');
    assert($target instanceof Element);
    $target->tap();
    $target->ownerFrame();
    $target->innerText();

    $page->querySelectorAll('.pair');
    $page->waitForFunction('true');

    $handle = $page->evaluateHandle('1');
    $handle->evaluate('(value) => value');
    $handle->jsonValue();

    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $calls = array_map(static fn (array $call): string => traceText($call['class'] ?? null).'.'.traceText($call['method'] ?? null), eventsOf($events, 'before'));
    $phases = [];

    foreach (array_column(eventsOf($events, 'before'), 'callId') as $index => $callId) {
        $phases[] = [$calls[$index], array_values(array_unique(array_column(array_filter(snapshotsOf($events), static fn (array $snapshot): bool => $snapshot['callId'] === $callId), 'phase')))];
    }

    expect(traceFormatErrors($events))->toBe([])
        ->and(array_slice($phases, -10))->toBe([
            ['Frame.waitForSelector', ['before', 'after']],
            ['Frame.querySelector', ['before', 'after']],
            ['ElementHandle.tap', ['before', 'action', 'after']],
            ['ElementHandle.ownerFrame', []],
            ['ElementHandle.innerText', ['before', 'after']],
            ['Frame.querySelectorAll', ['before', 'after']],
            ['Frame.waitForFunction', ['before', 'after']],
            ['Frame.evaluateExpressionHandle', ['before', 'after']],
            ['JSHandle.evaluateExpression', ['before', 'after']],
            ['JSHandle.jsonValue', []],
        ]);
});

it('keeps each WebSocket of the page with its frames in the trace, as Playwright does', function (): void {
    fixtureServer('websocket.php', static function (string $address): void {
        Playwright::setShouldTrace(false);
        $page = visit(site().'/websocket.html?ws='.$address)->assertSeeIn('#log', 'echo Hello')->assertSeeIn('#log', '4 bytes')->assertSeeIn('#log', 'idle open');
        $page->click('#close')->assertSeeIn('#state', 'closed');
        Playwright::setTimeout(1_500);
        failure(fn (): mixed => $page->click('#missing'));
        $entries = zipEntries(Tracing::stopAll(true)[0]);
        $network = traceEvents($entries['trace.network']);
        $events = traceEvents($entries['trace.trace']);
        $byUrl = traceEntriesByUrl($network);
        $echo = $byUrl['ws://'.$address.'/echo?probe=1'] ?? null;
        $idle = $byUrl['ws://'.$address.'/idle'] ?? null;
        $of = static fn (mixed $entry, string ...$keys): array => array_map(static fn (string $key): mixed => data_get($entry, $key), $keys);
        /** @var list<array{type: string, time: float, opcode: int, data: string}> $frames */
        $frames = array_values(array_filter(array_map(static fn (string $line): mixed => json_decode($line, true), explode("\n", $entries[traceText(data_get($echo, 'response.content._file'))] ?? '')), static fn (mixed $frame): bool => is_array($frame) && in_array($frame['opcode'] ?? null, [1, 2], true)));
        $data = static fn (string $type): array => array_values(array_map(static fn (array $frame): array => [$frame['opcode'], $frame['data']], array_filter($frames, static fn (array $frame): bool => $frame['type'] === $type)));
        $times = array_column($frames, 'time') ?: [0.0];
        $headersSize = data_get($echo, 'response.headersSize');
        // As `_onWebSocket()`: the size of the response headers, then of each frame that came in.
        $received = array_sum(array_map(static fn (array $frame): int => 6 + ($frame['opcode'] === 1 ? strlen($frame['data']) : strlen((string) base64_decode($frame['data'], true))), array_filter($frames, static fn (array $frame): bool => $frame['type'] === 'receive')));
        $requestHeaders = array_map(static fn (mixed $header): string => strtolower(traceText(data_get($header, 'name'))), (array) data_get($echo, 'request.headers'));

        expect(traceFormatErrors($network))->toBe([])
            ->and($of($echo, '_resourceType', 'request.method', 'request.queryString', 'request.bodySize', 'response.status', 'response.statusText', 'response.content.mimeType', 'response.bodySize'))
            ->toBe(['websocket', 'GET', [['name' => 'probe', 'value' => '1']], -1, 101, 'Switching Protocols', 'x-unknown', -1])
            ->and($of($echo, 'pageref', '_frameref'))->toBe([data_get(eventsOf($events, 'event')[0] ?? null, 'params.pageId'), array_column(snapshotsOf($events), 'frameId', 'frameUrl')[site().'/websocket.html?ws='.$address] ?? null])
            ->and($requestHeaders)->toContain('sec-websocket-key', 'upgrade')
            ->and([data_get($echo, 'request.headersSize') > 0, data_get($echo, 'response.headersSize') > 0])->toBe([true, true])
            ->and(traceText(data_get($echo, 'startedDateTime')))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/')
            // Each frame with its direction, its opcode and its data; a binary frame in Base64.
            ->and($data('send'))->toBe([[1, 'Hello'], [2, base64_encode("\x01\x02\x03\x04")]])
            ->and($data('receive'))->toBe([[1, 'echo Hello'], [2, base64_encode("\x01\x02\x03\x04")]])
            // `eventsOf()` turns a whole number of milliseconds into an int.
            ->and(data_get($echo, 'time'))->toEqual(max($times) - min($times))
            ->and(data_get($echo, 'response._transferSize'))->toBe((is_int($headersSize) ? $headersSize : 0) + $received)
            // The WebSocket that stays open goes at the end of the trace, without frames.
            ->and($of($idle, 'response.status', 'time', 'response.content._file'))->toBe([101, -1, null]);
    });
});

it('saves the trace of a page that the test closed, with its open WebSocket and the call without a snapshot', function (): void {
    fixtureServer('websocket.php', static function (string $address): void {
        Playwright::setShouldTrace(false);
        $page = visit(site().'/websocket.html?ws='.$address)->assertSeeIn('#log', 'idle open');
        $page->page()->close();
        $entries = zipEntries(Tracing::stopAll(true)[0]);
        $events = traceEvents($entries['trace.trace']);
        $closes = eventsOf($events, 'before', 'method', 'close');
        $close = $closes[0]['callId'] ?? null;

        expect(array_column($closes, 'class'))->toBe(['Page'])
            ->and(array_filter(snapshotsOf($events), static fn (array $snapshot): bool => $snapshot['callId'] === $close))->toBe([])
            ->and(data_get(traceEntriesByUrl(traceEvents($entries['trace.network'])), ['ws://'.$address.'/idle', 'pageref']))->toBe(data_get(eventsOf($events, 'event')[0] ?? null, 'params.pageId'));
    });
});

it('records a WebSocket as harTracer.ts does, also the events that a page seldom gives', function (): void {
    $page = opened(site().'/frames.html')->page();
    $connection = workerChrome()->connection();
    $written = [];
    $lines = [];
    $tracer = new HarTracer(static fn (string $name, string $bytes): string => 'resources/'.$name, static function (array $entry) use (&$written): void {
        $written[] = $entry;
    }, static fn (): float => 1_000.0, static function (string $name, array $line) use (&$lines): string {
        $lines[$name][] = $line;

        return 'resources/'.$name;
    });
    [$session, $worker] = [$connection->createSession('t1', 'cdp-ws-1'), $connection->createSession('t2', 'cdp-ws-2')];
    $tracer->listen($session, $page);
    $tracer->listen($worker, null, serviceWorker: 'worker@t2');

    $emit = static function (Session $session, string $method, array $params): void {
        $session->emit('method:Network.'.$method, [$params]);
    };
    $frame = static fn (string $id, float $timestamp, int $opcode, string $data): array => ['requestId' => $id, 'timestamp' => $timestamp, 'response' => ['opcode' => $opcode, 'mask' => false, 'payloadData' => $data]];
    $large = base64_encode(str_repeat("\0", 65_536));

    // A service worker has no WebSocket; an id that no page created counts for nothing.
    $emit($worker, 'webSocketCreated', ['requestId' => 'w', 'url' => 'ws://probe.test/w']);
    $emit($worker, 'webSocketClosed', ['requestId' => 'w', 'timestamp' => 1.0]);
    $emit($session, 'webSocketWillSendHandshakeRequest', ['requestId' => 'none', 'timestamp' => 1.0, 'wallTime' => 1.0, 'request' => ['headers' => []]]);
    $emit($session, 'webSocketClosed', ['requestId' => 'none', 'timestamp' => 1.0]);

    // A handshake refused with 403, its frames, then its end.
    $emit($session, 'webSocketCreated', ['requestId' => 'a', 'url' => 'ws://probe.test/a?x=1#part']);
    $emit($session, 'webSocketWillSendHandshakeRequest', ['requestId' => 'a', 'timestamp' => 10.0, 'wallTime' => 1_800_000_000.0, 'request' => ['headers' => ['Cookie' => 'k=v; m=n']]]);
    $emit($session, 'webSocketHandshakeResponseReceived', ['requestId' => 'a', 'timestamp' => 10.1, 'response' => ['status' => 403, 'statusText' => 'Forbidden', 'headers' => ['Content-Type' => 'text/plain', 'Set-Cookie' => "s=1; Path=/\nt=2"]]]);
    $emit($session, 'webSocketFrameSent', $frame('a', 10.5, 1, 'hi'));
    $emit($session, 'webSocketFrameReceived', $frame('a', 11.0, 2, 'AQI='));
    $emit($session, 'webSocketFrameReceived', $frame('a', 11.5, 1, str_repeat('x', 126)));
    $emit($session, 'webSocketFrameReceived', $frame('a', 12.0, 2, $large));
    $emit($session, 'webSocketFrameReceived', $frame('a', 13.0, 1, ''));
    $emit($session, 'webSocketFrameReceived', $frame('none', 13.0, 1, 'lost'));
    $emit($session, 'webSocketClosed', ['requestId' => 'a', 'timestamp' => 14.0]);
    $emit($session, 'webSocketFrameReceived', $frame('a', 15.0, 1, 'late'));

    // A WebSocket that fails before its request, as one whose connection was refused: its response
    // counts for nothing, its error gives it the entry, as `webSocketError()` of `frames.ts` does.
    $emit($session, 'webSocketCreated', ['requestId' => 'b', 'url' => 'ws://probe.test/b']);
    $emit($session, 'webSocketHandshakeResponseReceived', ['requestId' => 'b', 'timestamp' => 1.0, 'response' => ['status' => 101, 'statusText' => 'Switching Protocols', 'headers' => []]]);
    $emit($session, 'webSocketFrameError', ['requestId' => 'b', 'timestamp' => 1.0, 'errorMessage' => 'net::ERR_CONNECTION_REFUSED']);
    $emit($session, 'webSocketClosed', ['requestId' => 'b', 'timestamp' => 1.0]);

    // A request and WebSockets that stay open until the end of the record, which writes them in the
    // order of their start. One WebSocket fails.
    $main = $page->frames()->main()->id();
    $open = static fn (string $id): array => ['requestId' => $id, 'timestamp' => 1.0, 'wallTime' => 1.0, 'type' => 'Fetch', 'frameId' => $main, 'request' => ['url' => 'http://probe.test/'.$id, 'method' => 'GET', 'headers' => []]];
    $emit($session, 'requestWillBeSent', $open('r0'));
    $emit($session, 'webSocketCreated', ['requestId' => 'c', 'url' => 'ws://probe.test/c']);
    $emit($session, 'webSocketWillSendHandshakeRequest', ['requestId' => 'c', 'timestamp' => 1.0, 'wallTime' => 0.0, 'request' => ['headers' => []]]);
    $emit($session, 'webSocketFrameError', ['requestId' => 'c', 'timestamp' => 2.0, 'errorMessage' => 'broken']);
    $emit($session, 'requestWillBeSent', $open('r1'));
    $emit($session, 'webSocketCreated', ['requestId' => 'f', 'url' => 'ws://probe.test/f']);
    $emit($session, 'webSocketWillSendHandshakeRequest', ['requestId' => 'f', 'timestamp' => 1.0, 'wallTime' => 1.0, 'request' => ['headers' => []]]);
    // A WebSocket that the page never asked for has no entry at the end either.
    $emit($session, 'webSocketCreated', ['requestId' => 'e', 'url' => 'ws://probe.test/e']);

    // A new document of a frame inside the page leaves the WebSockets of the page alone; one of
    // its main frame leaves them, so their later events count for nothing.
    $navigate = static function (string $frame) use ($page): void {
        $listeners = new ReflectionProperty(FrameManager::class, 'listeners')->getValue($page->frames());

        foreach (is_array($listeners) && is_array($listeners['Page.frameNavigated'] ?? null) ? $listeners['Page.frameNavigated'] : [] as $listener) {
            assert($listener instanceof Closure);
            $listener(['frame' => ['id' => $frame, 'url' => 'http://probe.test/', 'loaderId' => 'loader']]);
        }
    };
    $emit($session, 'webSocketCreated', ['requestId' => 'g', 'url' => 'ws://probe.test/g']);
    $emit($session, 'webSocketWillSendHandshakeRequest', ['requestId' => 'g', 'timestamp' => 1.0, 'wallTime' => 1.0, 'request' => ['headers' => []]]);
    $navigate('cdp-child');
    $emit($session, 'webSocketFrameSent', $frame('g', 2.0, 1, 'kept'));
    $navigate($main);
    $emit($session, 'webSocketFrameSent', $frame('g', 3.0, 1, 'dropped'));
    $emit($session, 'webSocketClosed', ['requestId' => 'g', 'timestamp' => 4.0]);
    $emit($session, 'webSocketWillSendHandshakeRequest', ['requestId' => 'e', 'timestamp' => 1.0, 'wallTime' => 1.0, 'request' => ['headers' => []]]);
    $emit($session, 'webSocketClosed', ['requestId' => 'e', 'timestamp' => 4.0]);
    // A WebSocket that the page has not asked for by the end of the record has no entry.
    $emit($session, 'webSocketCreated', ['requestId' => 'h', 'url' => 'ws://probe.test/h']);
    $early = count($written);
    $tracer->stop(true);
    $emit($session, 'webSocketCreated', ['requestId' => 'd', 'url' => 'ws://probe.test/d']);
    $emit($session, 'webSocketClosed', ['requestId' => 'd', 'timestamp' => 1.0]);

    $byName = [];

    foreach ($written as $entry) {
        $byName[basename((string) parse_url(traceText(data_get($entry, 'request.url')), PHP_URL_PATH))] = $entry;
    }

    $of = static fn (string $name, string ...$keys): array => array_map(static fn (string $key): mixed => data_get($byName[$name] ?? null, $key), $keys);
    /** @var list<stdClass> $encoded */
    $encoded = json_decode((string) json_encode(array_map(static fn (array $entry): array => ['type' => 'resource-snapshot', 'snapshot' => $entry], $written)), false);
    $file = traceText(data_get($byName['a'] ?? null, 'response.content._file'));
    $baseline = 1_800_000_000_000.0 - 10_000.0;

    $gFile = traceText(data_get($byName['g'] ?? null, 'response.content._file'));

    expect(array_keys($byName))->toBe(['a', 'b', 'r0', 'c', 'r1', 'f', 'g'])
        ->and($early)->toBe(2)
        ->and(array_column($lines[basename($gFile)] ?? [], 'data'))->toBe(['kept'])
        ->and(traceFormatErrors($encoded))->toBe([])
        ->and($of('a', 'request.url', 'request.queryString', 'request.cookies', 'request.headersSize', 'startedDateTime', 'pageref', '_frameref', '_monotonicTime'))
        ->toBe(['ws://probe.test/a?x=1', [['name' => 'x', 'value' => '1']], [['name' => 'k', 'value' => 'v'], ['name' => 'm', 'value' => 'n']], 4 + 3 + 2 + 8 + 18, '2027-01-15T08:00:00.000Z', $page->guid(), 'frame@'.$page->frames()->main()->id(), 1_000.0])
        // The status of 400 or more is the error; the size is that of the headers and of each frame that came in.
        ->and($of('a', 'response.status', 'response.content.mimeType', 'response.cookies', 'response._failureText', 'response.headersSize', 'response._transferSize', 'time'))
        ->toBe([403, 'text/plain', [['name' => 's', 'value' => '1', 'path' => '/'], ['name' => 't', 'value' => '2']], 'Forbidden: 403', 94, 94 + (6 + 2) + (8 + 126) + (14 + 65_536), 1_500.0])
        ->and($file)->toStartWith('resources/')->toEndWith('.jsonl')
        ->and(array_map(static fn (array $line): array => [$line['type'], $line['time'], $line['opcode']], $lines[basename($file)] ?? []))->toBe([
            ['send', $baseline + 10_500.0, 1], ['receive', $baseline + 11_000.0, 2], ['receive', $baseline + 11_500.0, 1], ['receive', $baseline + 12_000.0, 2],
        ])
        ->and($of('b', 'request.headersSize', 'response.status', 'response._transferSize', 'response._failureText', 'time'))->toBe([-1, -1, -1, 'net::ERR_CONNECTION_REFUSED', -1])
        ->and(traceText(data_get($byName['b'] ?? null, 'startedDateTime')))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/')
        ->and($of('c', 'request.headersSize', 'response.status', 'response._failureText', 'response.content._file'))->toBe([4 + 3 + 2 + 8, -1, 'broken', null]);
});

it('keeps no frame of a WebSocket with PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES, but its time and its size, as tracing.ts does', function (): void {
    $page = opened(site().'/frames.html')->page();
    $connection = workerChrome()->connection();
    $written = [];
    $lines = [];
    $append = static function (string $name, array $line) use (&$lines): string {
        $lines[] = $line;

        return 'resources/'.$name;
    };
    // A file of frames that cannot be written leaves the entry without one.
    $lost = static fn (string $name, array $line): ?string => null;
    $record = static function (string $id, Closure $append, bool $omit) use ($page, $connection, &$written): void {
        $tracer = withEnvironment(['PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES'], static function () use ($omit, $append, &$written): HarTracer {
            putenv($omit ? 'PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES=1' : 'PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES=');

            return new HarTracer(static fn (string $name, string $bytes): string => 'resources/'.$name, static function (array $entry) use (&$written): void {
                $written[] = $entry;
            }, static fn (): float => 1_000.0, $append);
        });
        assert($tracer instanceof HarTracer);
        $session = $connection->createSession('t-'.$id, 'cdp-'.$id);
        $tracer->listen($session, $page);
        $frame = static fn (float $timestamp, int $opcode, string $data): array => [['requestId' => $id, 'timestamp' => $timestamp, 'response' => ['opcode' => $opcode, 'mask' => false, 'payloadData' => $data]]];
        $session->emit('method:Network.webSocketCreated', [['requestId' => $id, 'url' => 'ws://probe.test/'.$id]]);
        $session->emit('method:Network.webSocketWillSendHandshakeRequest', [['requestId' => $id, 'timestamp' => 1.0, 'wallTime' => 1.0, 'request' => ['headers' => []]]]);
        $session->emit('method:Network.webSocketFrameSent', $frame(2.0, 1, 'hi'));
        $session->emit('method:Network.webSocketFrameReceived', $frame(2.5, 2, 'AQI='));
        $session->emit('method:Network.webSocketClosed', [['requestId' => $id, 'timestamp' => 3.0]]);

        $tracer->stop(true);
    };
    $record('omitted', $append, true);
    $record('lost', $lost, false);
    $record('kept', $append, false);
    $of = static fn (int $index, string ...$keys): array => array_map(static fn (string $key): mixed => data_get($written[$index] ?? null, $key), $keys);
    $tracing = new Tracing([]);
    $tracing->start('unwritable');

    $resource = new ReflectionMethod(Tracing::class, 'appendResource')->invoke($tracing, 'missing/frames.jsonl', ['type' => 'send']);
    $body = new ReflectionMethod(Tracing::class, 'storedResource')->invoke($tracing, 'missing/body.html', '<p>');
    Tracing::stopAll(false);

    expect(array_column($lines, 'data'))->toBe(['hi', 'AQI='])
        ->and($of(0, 'request.url', 'time', 'response._transferSize', 'response.content._file'))->toBe(['ws://probe.test/omitted', 500.0, 6 + 2, null])
        ->and($of(1, 'request.url', 'time', 'response._transferSize', 'response.content._file'))->toBe(['ws://probe.test/lost', 500.0, 6 + 2, null])
        ->and($of(2, 'request.url', 'time', 'response._transferSize'))->toBe(['ws://probe.test/kept', 500.0, 6 + 2])
        ->and(traceText(data_get($written[2] ?? null, 'response.content._file')))->toMatch('/^resources\/[0-9a-f]{32}\.jsonl$/')
        // Tracing gives no name for a file that it could not write.
        ->and($resource)->toBeNull()
        ->and($body)->toBeNull();
});

it('records each kind of request as harTracer.ts does, also those that a page seldom makes, and never fails a call for a snapshot', function (): void {
    $page = opened(site().'/frames.html')->page();
    $connection = workerChrome()->connection();
    $written = [];
    $stored = [];
    $tracer = new HarTracer(static function (string $name, string $bytes) use (&$stored): string {
        $stored[$name] = $bytes;

        return 'resources/'.$name;
    }, static function (array $entry) use (&$written): void {
        $written[] = $entry;
    }, static fn (): float => 1_000.0, static fn (string $name, array $line): string => 'resources/'.$name);
    // Sessions that Chrome does not know: each call on them fails, and the last one is gone.
    [$session, $worker, $gone] = [$connection->createSession('t1', 'cdp-probe-1'), $connection->createSession('t2', 'cdp-probe-2'), $connection->createSession('t3', 'cdp-probe-3')];
    $gone->destroy();
    $tracer->listen($session, $page);
    $tracer->listen($worker, null, serviceWorker: 'worker@t2');
    $tracer->listen($gone, $page);

    $main = $page->frames()->main()->id();
    $request = static fn (string $id, array $more = [], array $request = []): array => ['requestId' => $id, 'timestamp' => 10.0, 'wallTime' => 1_800_000_000.0, 'type' => 'Fetch', 'frameId' => $main, ...$more, 'request' => ['url' => 'http://probe.test/'.$id.'?a=1&b', 'method' => 'GET', 'headers' => ['Cookie' => 'a=1; b=2'], ...$request]];
    $emit = static function (Session $session, string $method, array $params): void {
        $session->emit('method:Network.'.$method, [$params]);
    };
    // Chrome answers the call for the body of the requests `moved`, `late` and `empty` as if it knew the session.
    /** @var ArrayObject<int, array<string, mixed>> $asks */
    $asks = new ArrayObject;
    $restore = interceptSocket($connection, static function (string $data) use ($asks): void {
        $call = json_decode($data, true);

        if (is_array($call) && is_int($call['id'] ?? null) && ($call['method'] ?? null) === 'Network.getRequestPostData' && in_array(data_get($call, 'params.requestId'), ['moved', 'late'], true)) {
            $asks[$call['id']] = ['postData' => 'a=1&b=2', 'base64Encoded' => false];
        }

        if (is_array($call) && is_int($call['id'] ?? null) && ($call['method'] ?? null) === 'Network.getResponseBody' && data_get($call, 'params.requestId') === 'empty') {
            $asks[$call['id']] = ['body' => '', 'base64Encoded' => false];
        }
    }, static fn (array $received): array => array_map(static function (string $message) use ($asks): string {
        $id = data_get(json_decode($message, true), 'id');

        return is_int($id) && isset($asks[$id]) ? (string) json_encode(['id' => $id, 'result' => $asks[$id]]) : $message;
    }, $received));

    // A frame that the page does not hold has no request, and its headers on the wire go at its end.
    $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'unknown', 'headers' => ['Host' => 'probe.test']]);
    $emit($session, 'requestWillBeSent', $request('unknown', ['frameId' => 'nowhere']));
    $emit($session, 'loadingFinished', ['requestId' => 'unknown', 'timestamp' => 10.5, 'encodedDataLength' => 0]);
    $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'unknown', 'headers' => ['Host' => 'probe.test']]);
    $emit($session, 'loadingFailed', ['requestId' => 'unknown', 'timestamp' => 10.5, 'errorText' => 'gone']);
    // A cached answer of 304, its second end and its late response.
    $emit($session, 'requestWillBeSent', $request('cached'));
    $emit($session, 'requestServedFromCache', ['requestId' => 'cached']);
    $emit($session, 'responseReceived', ['requestId' => 'cached', 'hasExtraInfo' => true, 'response' => ['status' => 304, 'statusText' => 'Not Modified', 'headers' => ['Set-Cookie' => 'c=3; Domain=probe.test; Expires=Wed, 21 Oct 2026 07:28:00 GMT; Max-Age=60; SameSite=Lax; Secure; Other'], 'protocol' => 'h2', 'timing' => ['dnsStart' => 1.0, 'dnsEnd' => 2.0]]]);
    $emit($session, 'loadingFinished', ['requestId' => 'cached', 'timestamp' => 10.5, 'encodedDataLength' => 0]);
    $emit($session, 'loadingFailed', ['requestId' => 'cached', 'timestamp' => 11.0, 'errorText' => 'late']);
    $emit($session, 'responseReceived', ['requestId' => 'cached', 'response' => ['status' => 200]]);
    // A body of a request whose answer comes after the redirect that ends its step.
    $emit($session, 'requestWillBeSent', $request('moved', [], ['method' => 'POST', 'hasPostData' => true, 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']]));
    $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'moved', 'headers' => ['Content-Length' => '7']]);
    $emit($session, 'requestWillBeSent', $request('moved', ['redirectResponse' => ['status' => 307, 'statusText' => 'Temporary Redirect', 'headers' => ['Location' => '/next', 'Content-Length' => '5'], 'protocol' => 'quic']], ['url' => 'http://probe.test/next']));
    // A request without a response, which only the end of the trace writes, and one that a policy blocked.
    $emit($session, 'loadingFinished', ['requestId' => 'moved', 'timestamp' => 12.0, 'encodedDataLength' => 0]);
    // Its second end and a late failure change nothing.
    $emit($session, 'loadingFinished', ['requestId' => 'moved', 'timestamp' => 13.0, 'encodedDataLength' => 9]);
    $emit($session, 'loadingFailed', ['requestId' => 'moved', 'timestamp' => 13.0, 'errorText' => 'late']);
    $emit($session, 'requestWillBeSent', $request('blocked'));
    $emit($session, 'loadingFailed', ['requestId' => 'blocked', 'timestamp' => 10.1, 'errorText' => '', 'blockedReason' => 'csp']);
    // A request of a service worker, and a call on a session that is gone.
    $emit($worker, 'requestWillBeSent', [...$request('worker'), 'frameId' => null]);
    $emit($gone, 'requestWillBeSent', $request('gone', [], ['method' => 'POST', 'hasPostData' => true]));
    $emit($gone, 'requestWillBeSentExtraInfo', ['requestId' => 'gone', 'headers' => ['Content-Length' => '3']]);
    // A step whose headers on the wire come after the redirect that ended it waits for them.
    $emit($session, 'requestWillBeSent', $request('late', [], ['method' => 'POST', 'hasPostData' => true, 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']]));
    $emit($session, 'requestWillBeSent', $request('late', ['redirectResponse' => ['status' => 307, 'statusText' => 'Temporary Redirect', 'headers' => []]], ['url' => 'http://probe.test/later']));
    $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'late', 'headers' => ['Content-Length' => '7']]);
    $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'late', 'headers' => ['Host' => 'probe.test']]);
    // The same id again without a redirect starts a step of its own; the first goes at the end, as Playwright flushes it.
    $emit($session, 'requestWillBeSent', $request('repeat', [], ['method' => 'POST', 'hasPostData' => true]));
    $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'repeat', 'headers' => ['Content-Length' => '4']]);
    $emit($session, 'requestWillBeSent', $request('repeat'));
    // A body of a request without headers on the wire: the size of the event, or none.
    $emit($session, 'requestWillBeSent', $request('answered', [], ['method' => 'POST', 'hasPostData' => true, 'headers' => ['Content-Length' => '4']]));
    $emit($session, 'responseReceived', ['requestId' => 'answered', 'response' => ['status' => 200, 'headers' => []]]);
    $emit($session, 'dataReceived', ['requestId' => 'answered', 'dataLength' => 6_000_000]);
    $emit($session, 'loadingFinished', ['requestId' => 'answered', 'timestamp' => 10.5, 'encodedDataLength' => 100]);
    $emit($session, 'requestWillBeSent', $request('unsized', [], ['method' => 'POST', 'hasPostData' => true]));
    $emit($session, 'loadingFailed', ['requestId' => 'unsized', 'timestamp' => 10.5, 'errorText' => 'net::ERR_FAILED']);
    // A body of a response that is compressed, from the cache or too large by its headers stays out
    // at once; the last keeps the size that its headers name.
    $emit($session, 'requestWillBeSent', $request('zipped'));
    $emit($session, 'responseReceived', ['requestId' => 'zipped', 'response' => ['status' => 200, 'headers' => ['Content-Encoding' => 'gzip']]]);
    $emit($session, 'loadingFinished', ['requestId' => 'zipped', 'timestamp' => 10.5, 'encodedDataLength' => 10]);
    $emit($session, 'requestWillBeSent', $request('stored'));
    $emit($session, 'requestServedFromCache', ['requestId' => 'stored']);
    $emit($session, 'responseReceived', ['requestId' => 'stored', 'response' => ['status' => 200, 'headers' => []]]);
    $emit($session, 'loadingFinished', ['requestId' => 'stored', 'timestamp' => 10.5, 'encodedDataLength' => 0]);
    $emit($session, 'requestWillBeSent', $request('sized'));
    $emit($session, 'responseReceived', ['requestId' => 'sized', 'response' => ['status' => 200, 'headers' => ['Content-Length' => '9999999']]]);
    $emit($session, 'loadingFinished', ['requestId' => 'sized', 'timestamp' => 10.5, 'encodedDataLength' => 10]);
    // An empty body is known, also compressed: its size is 0.
    $emit($session, 'requestWillBeSent', $request('empty'));
    $emit($session, 'responseReceived', ['requestId' => 'empty', 'response' => ['status' => 200, 'headers' => ['Content-Encoding' => 'gzip', 'Content-Length' => '0']]]);
    $emit($session, 'loadingFinished', ['requestId' => 'empty', 'timestamp' => 10.5, 'encodedDataLength' => 0]);
    $early = array_map(static fn (array $entry): string => basename((string) parse_url(traceText(data_get($entry, 'request.url')), PHP_URL_PATH)), $written);
    $waiting = new ReflectionProperty(HarTracer::class, 'waiting');
    $pending = $waiting->getValue($tracer);
    $pending = is_array($pending) ? count($pending) : -1;

    $extra = new ReflectionProperty(HarTracer::class, 'extra')->getValue($tracer);
    $extra = array_map(static fn (string $key): string => explode(' ', $key)[1] ?? '', array_keys(is_array($extra) ? $extra : []));

    try {
        $tracer->stop(true);
    } finally {
        $restore();
    }

    $tracer->listen($session, $page);
    $emit($session, 'requestWillBeSent', $request('stopped'));
    // A record that is not saved drops the answers on their way and writes nothing.
    $dropped = new HarTracer(static fn (string $name, string $bytes): string => $name, static function (array $entry) use (&$written): void {
        $written[] = $entry;
    }, static fn (): float => 1_000.0, static fn (string $name, array $line): string => 'resources/'.$name);
    $dropped->listen($session, $page);
    $emit($session, 'requestWillBeSent', $request('dropped', [], ['method' => 'POST', 'hasPostData' => true]));
    $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'dropped', 'headers' => ['Content-Length' => '1']]);
    $asked = $waiting->getValue($dropped);
    $asked = is_array($asked) ? array_keys($asked) : [];

    $dropped->stop(false);
    $callbacks = new ReflectionProperty($connection, 'callbacks')->getValue($connection);
    $byId = [];

    foreach ($written as $entry) {
        $byId[basename((string) parse_url(traceText(data_get($entry, 'request.url')), PHP_URL_PATH))] = $entry;
    }

    /** @var list<stdClass> $encoded */
    $encoded = json_decode((string) json_encode(array_map(static fn (mixed $entry): array => ['type' => 'resource-snapshot', 'snapshot' => $entry], $written)), false);
    $of = static fn (string $id, string ...$keys): array => array_map(static fn (string $key): mixed => data_get($byId[$id] ?? null, $key), $keys);
    $started = data_get($byId['blocked'] ?? null, '_monotonicTime');
    $started = is_float($started) ? $started : 0.0;

    $version = new ReflectionMethod(HarTracer::class, 'version');

    expect(array_keys($byId))->toEqualCanonicalizing(['cached', 'moved', 'next', 'blocked', 'worker', 'gone', 'late', 'later', 'repeat', 'answered', 'unsized', 'zipped', 'stored', 'sized', 'empty'])
        ->and($early)->toBe(['cached', 'blocked', 'unsized', 'zipped', 'stored', 'sized'])
        ->and(array_filter($written, static fn (array $entry): bool => str_contains(traceText(data_get($entry, 'request.url')), '/repeat')))->toHaveCount(2)
        ->and($of('late', 'request.bodySize', 'request.postData.params'))->toBe([7, [['name' => 'a', 'value' => '1'], ['name' => 'b', 'value' => '2']]])
        ->and([...$of('answered', 'request.bodySize', 'response.content.size', 'response.content._file'), ...$of('unsized', 'request.bodySize')])->toBe([4, 6_000_000, null, 0])
        ->and([...$of('zipped', 'response.content.size'), ...$of('stored', 'response.content.size'), ...$of('sized', 'response.content.size'), ...$of('empty', 'response.content.size')])->toBe([-1, -1, 9_999_999, 0])
        ->and(traceFormatErrors($encoded))->toBe([])
        ->and([$pending, $waiting->getValue($tracer), $extra])->toBe([5, [], ['moved', 'gone', 'late', 'repeat#9']])
        ->and([count($asked), $waiting->getValue($dropped), array_intersect_key(is_array($callbacks) ? $callbacks : [], array_flip($asked))])->toBe([1, [], []])
        ->and($of('cached', 'response.cookies.0')[0])->toMatchArray(['name' => 'c', 'value' => '3', 'domain' => 'probe.test', 'sameSite' => 'Lax', 'secure' => true])
        ->and($of('cached', 'response.cookies.0.expires')[0])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/')
        ->and($of('cached', 'response.httpVersion', 'timings.dns', 'response.content.size', 'response.content.mimeType'))->toBe(['HTTP/2.0', -1, -1, 'x-unknown'])
        ->and($of('cached', 'request.cookies', 'request.queryString'))->toBe([[['name' => 'a', 'value' => '1'], ['name' => 'b', 'value' => '2']], [['name' => 'a', 'value' => '1'], ['name' => 'b', 'value' => '']]])
        ->and($of('moved', 'response.status', 'response.httpVersion', 'response.bodySize', 'response.redirectURL'))->toBe([307, 'quic', 5, 'http://probe.test/next'])
        // The step that the redirect ended keeps the body of its request, which came after it.
        ->and($of('moved', 'request.bodySize', 'request.postData.params', 'request.postData._file'))->toBe([7, [['name' => 'a', 'value' => '1'], ['name' => 'b', 'value' => '2']], 'resources/'.sha1('a=1&b=2').'.dat'])
        ->and($stored[sha1('a=1&b=2').'.dat'] ?? null)->toBe('a=1&b=2')
        ->and($of('gone', 'request.bodySize', 'request.postData'))->toBe([3, null])
        ->and($of('next', 'time', 'response.status', 'response._failureText'))->toBe([-1, -1, null])
        ->and($of('blocked', 'response._failureText', 'time'))->toBe(['csp', 1_000.0 - $started])
        ->and($of('worker', '_serviceWorkerRef', 'time', '_frameref', 'pageref'))->toBe(['worker@t2', -1, null, null])
        ->and($version->invoke($tracer, null))->toBe('HTTP/1.1')
        ->and($version->invoke($tracer, 42))->toBe('HTTP/1.1')
        ->and(new ReflectionMethod(HarTracer::class, 'cookie')->invoke(null, 'plain'))->toBe(['name' => '', 'value' => 'plain'])
        ->and(new ReflectionMethod(HarTracer::class, 'cookie')->invoke(null, 'a=1; Expires=never'))->toBe(['name' => 'a', 'value' => '1']);

    // A snapshot of a frame that Chrome does not know fails alone, and a closed page fails no call.
    Playwright::setShouldTrace(false);
    $traced = opened(site().'/frames.html');
    $tab = $traced->page();
    $tracing = $tab->context()->tracing();
    $parents = new ReflectionProperty(FrameManager::class, 'parents');
    $parents->setValue($tab->frames(), [...(array) $parents->getValue($tab->frames()), 'cdp-probe' => $tab->frames()->main()->id()]);

    $tracing->call($tab, 'Frame', 'evaluateExpression', [], static fn (): null => null);
    $tracing->call($tab, 'Frame', 'evaluateExpression', [], static fn (): null => null);

    $reset = new ReflectionProperty(Tracing::class, 'needsReset')->getValue($tracing);
    $snapshot = new ReflectionMethod(Tracing::class, 'frameSnapshot');
    $snapshot->invoke($tracing, $tab, $tab->frames()->main(), 'call@0', 'after', ['html' => '["HTML"]', 'resourceOverrides' => [['url' => 'http://probe.test/a.css', 'content' => 'a{}'], ['url' => 'http://probe.test/b.css', 'content' => 2], 'not an override']]);

    workerChrome()->send('Target.closeTarget', ['targetId' => substr($tab->guid(), 5)]);
    $result = $tracing->call($tab, 'Frame', 'evaluateExpression', [], static fn (): string => 'kept');
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $probe = array_values(array_filter(snapshotsOf($events), static fn (array $snapshot): bool => $snapshot['callId'] === 'call@0'));

    expect($reset)->toBe(['cdp-probe' => true])
        ->and($result)->toBe('kept')
        ->and($probe[0]['resourceOverrides'] ?? null)->toBe([['url' => 'http://probe.test/a.css', 'file' => 'resources/'.sha1('a{}').'.css'], ['url' => 'http://probe.test/b.css', 'ref' => 2], ['url' => '']])
        // Only the snapshot of the probe names a call that did not begin.
        ->and(traceFormatErrors($events))->toHaveCount(1)
        ->and(traceFormatErrors($events)[0] ?? '')->toEndWith('frame-snapshot names a call that did not begin');
});

it('writes a request that ends on a session that has gone once, with the size of its body and its response', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session, Session $gone): void {
        $emit($gone, 'requestWillBeSent', $request('ended', ['method' => 'POST', 'hasPostData' => true, 'headers' => ['Content-Length' => '3']]));
        $emit($gone, 'responseReceived', ['requestId' => 'ended', 'response' => ['status' => 201, 'statusText' => 'Created', 'headers' => ['Content-Length' => '2']]]);
        $emit($gone, 'loadingFinished', ['requestId' => 'ended', 'timestamp' => 10.5, 'encodedDataLength' => 45]);
    }, static fn (): null => null);

    expect($early)->toBe(['ended'])
        ->and(array_keys($entries))->toBe(['ended'])
        ->and(data_get($entries['ended'], 'request.bodySize'))->toBe(3)
        // 45 bytes on the wire, 43 of them for the head of the response.
        ->and([data_get($entries['ended'], 'response.status'), data_get($entries['ended'], 'response.bodySize')])->toBe([201, 2]);
});

it('writes the step before the redirect of a post without headers on the wire when the request ends, with its body', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        $emit($session, 'requestWillBeSent', $request('posted', ['method' => 'POST', 'hasPostData' => true, 'headers' => ['Content-Length' => '7', 'Content-Type' => 'application/x-www-form-urlencoded']]));
        $emit($session, 'requestWillBeSent', $request('posted', ['url' => 'http://probe.test/landed'], ['redirectResponse' => ['status' => 302, 'statusText' => 'Found', 'headers' => ['Location' => '/landed']]]));
        $emit($session, 'responseReceived', ['requestId' => 'posted', 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'loadingFinished', ['requestId' => 'posted', 'timestamp' => 11.0, 'encodedDataLength' => 4]);
    }, static fn (string $method): ?array => match ($method) {
        'Network.getRequestPostData' => ['postData' => 'a=1&b=2', 'base64Encoded' => false],
        'Network.getResponseBody' => ['body' => 'done', 'base64Encoded' => false],
        default => null,
    });

    expect($early)->toEqualCanonicalizing(['posted', 'landed'])
        ->and([data_get($entries['posted'], 'response.status'), data_get($entries['posted'], 'response.redirectURL')])->toBe([302, 'http://probe.test/landed'])
        ->and([data_get($entries['posted'], 'request.bodySize'), data_get($entries['posted'], 'request.postData.params')])->toBe([7, [['name' => 'a', 'value' => '1'], ['name' => 'b', 'value' => '2']]])
        ->and(data_get($entries['landed'], 'response.content.size'))->toBe(4);
});

it('waits for the headers on the wire of a post whose response or redirect has them, also after the end of its request, and writes its body', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        $emit($session, 'requestWillBeSent', $request('late', ['method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'responseReceived', ['requestId' => 'late', 'hasExtraInfo' => true, 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'loadingFinished', ['requestId' => 'late', 'timestamp' => 10.5, 'encodedDataLength' => 2]);
        $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'late', 'headers' => ['Content-Length' => '20']]);
        $emit($session, 'requestWillBeSent', $request('redirected', ['method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'requestWillBeSent', $request('redirected', ['url' => 'http://probe.test/arrived'], ['redirectHasExtraInfo' => true, 'redirectResponse' => ['status' => 302, 'statusText' => 'Found', 'headers' => ['Location' => '/arrived']]]));
        $emit($session, 'responseReceived', ['requestId' => 'redirected', 'hasExtraInfo' => true, 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'loadingFinished', ['requestId' => 'redirected', 'timestamp' => 10.5, 'encodedDataLength' => 2]);
        $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'redirected', 'headers' => ['Content-Length' => '20']]);
    }, static fn (string $method): ?array => match ($method) {
        'Network.getRequestPostData' => ['postData' => 'name=Ada&city=London', 'base64Encoded' => false],
        'Network.getResponseBody' => ['body' => 'ok', 'base64Encoded' => false],
        default => null,
    });

    $of = static fn (string $id): array => [data_get($entries[$id], 'request.bodySize'), data_get($entries[$id], 'request.postData._file')];

    expect($early)->toEqualCanonicalizing(['late', 'redirected', 'arrived'])
        ->and([$of('late'), $of('redirected')])->toBe([[20, 'resources/'.sha1('name=Ada&city=London').'.bin'], [20, 'resources/'.sha1('name=Ada&city=London').'.bin']]);
});

it('writes a post without headers on the wire at the end of its request, as Chrome sends none under Fetch or without a response', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        $emit($session, 'requestWillBeSent', $request('routed', ['method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'responseReceived', ['requestId' => 'routed', 'hasExtraInfo' => false, 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'loadingFinished', ['requestId' => 'routed', 'timestamp' => 10.5, 'encodedDataLength' => 2]);
        $emit($session, 'requestWillBeSent', $request('refused', ['method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'loadingFailed', ['requestId' => 'refused', 'timestamp' => 10.5, 'errorText' => 'net::ERR_CONNECTION_REFUSED']);
    }, static fn (string $method): ?array => $method === 'Network.getResponseBody' ? ['body' => 'ok', 'base64Encoded' => false] : null);

    expect($early)->toEqualCanonicalizing(['routed', 'refused'])
        ->and([data_get($entries['routed'], 'request.bodySize'), data_get($entries['refused'], 'response._failureText')])->toBe([0, 'net::ERR_CONNECTION_REFUSED']);
});

it('keeps a redirect after a step in a frame that the page does not hold as a redirect, so the end of the request ends each step of the chain', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        $emit($session, 'requestWillBeSent', $request('hops', ['url' => 'http://probe.test/start', 'method' => 'POST', 'hasPostData' => true, 'headers' => ['Content-Length' => '3']]));
        $emit($session, 'requestWillBeSent', $request('hops', ['url' => 'http://probe.test/elsewhere'], ['frameId' => 'unknown', 'redirectResponse' => ['status' => 302, 'statusText' => 'Found', 'headers' => []]]));
        $emit($session, 'requestWillBeSent', $request('hops', ['url' => 'http://probe.test/back'], ['redirectResponse' => ['status' => 302, 'statusText' => 'Found', 'headers' => []]]));
        $emit($session, 'responseReceived', ['requestId' => 'hops', 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'loadingFinished', ['requestId' => 'hops', 'timestamp' => 10.5, 'encodedDataLength' => 2]);
    }, static fn (string $method): ?array => match ($method) {
        'Network.getRequestPostData' => ['postData' => 'a=1', 'base64Encoded' => false],
        'Network.getResponseBody' => ['body' => 'ok', 'base64Encoded' => false],
        default => null,
    });

    expect($early)->toEqualCanonicalizing(['start', 'back'])
        ->and([data_get($entries['start'], 'request.bodySize'), data_get($entries['start'], 'request.postData._file')])->toBe([3, 'resources/'.sha1('a=1').'.bin']);
});

it('keeps each step of a redirect chain apart from a request again under the same id, so none gets the headers or the body of the other', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        $emit($session, 'requestWillBeSent', $request('chain', ['method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'requestWillBeSent', $request('chain', ['url' => 'http://probe.test/hop'], ['redirectResponse' => ['status' => 307, 'statusText' => 'Temporary Redirect', 'headers' => ['Location' => '/hop']]]));
        $emit($session, 'requestWillBeSent', $request('chain', ['url' => 'http://probe.test/fresh', 'method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'chain', 'headers' => ['Content-Length' => '5']]);
        $emit($session, 'responseReceived', ['requestId' => 'chain', 'hasExtraInfo' => true, 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'loadingFinished', ['requestId' => 'chain', 'timestamp' => 10.5, 'encodedDataLength' => 2]);
    }, static fn (string $method): ?array => match ($method) {
        'Network.getRequestPostData' => ['postData' => 'fresh', 'base64Encoded' => false],
        'Network.getResponseBody' => ['body' => 'ok', 'base64Encoded' => false],
        default => null,
    });

    // The chain before never ended, so its steps go at the end of the record with what they knew.
    expect($early)->toBe(['fresh'])
        ->and([data_get($entries['chain'], 'request.bodySize'), data_get($entries['chain'], 'request.postData')])->toBe([0, null])
        ->and([data_get($entries['fresh'], 'request.bodySize'), data_get($entries['fresh'], 'request.postData._file')])->toBe([5, 'resources/'.sha1('fresh').'.bin']);
});

it('keeps the step of a post apart when a request again under the same id ends, so it gets neither the body nor the headers of the other', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        $emit($session, 'requestWillBeSent', $request('again', ['method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'requestWillBeSent', $request('again', ['url' => 'http://probe.test/second', 'method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'again', 'headers' => ['Content-Length' => '6']]);
        $emit($session, 'responseReceived', ['requestId' => 'again', 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'loadingFinished', ['requestId' => 'again', 'timestamp' => 10.5, 'encodedDataLength' => 2]);
    }, static fn (string $method): ?array => match ($method) {
        'Network.getRequestPostData' => ['postData' => 'second', 'base64Encoded' => false],
        'Network.getResponseBody' => ['body' => 'ok', 'base64Encoded' => false],
        default => null,
    });

    // The first step never ended, so it goes at the end of the record with what it knew.
    expect($early)->toBe(['second'])
        ->and([data_get($entries['again'], 'request.bodySize'), data_get($entries['again'], 'request.postData')])->toBe([0, null])
        ->and([data_get($entries['second'], 'request.bodySize'), data_get($entries['second'], 'request.postData._file')])->toBe([6, 'resources/'.sha1('second').'.bin']);
});

it('gives a request again under the same id its own headers on the wire, and the step before keeps its own', function (): void {
    [$early, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        $emit($session, 'requestWillBeSent', $request('same', ['method' => 'POST', 'hasPostData' => true]));
        $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'same', 'headers' => ['Content-Length' => '4']]);
        $emit($session, 'requestWillBeSent', $request('same', ['url' => 'http://probe.test/fetched']));
        $emit($session, 'requestWillBeSentExtraInfo', ['requestId' => 'same', 'headers' => ['Accept' => 'text/plain']]);
        $emit($session, 'responseReceived', ['requestId' => 'same', 'hasExtraInfo' => true, 'response' => ['status' => 200, 'statusText' => 'OK', 'headers' => []]]);
        $emit($session, 'responseReceivedExtraInfo', ['requestId' => 'same', 'headers' => ['Content-Type' => 'text/plain']]);
        $emit($session, 'loadingFinished', ['requestId' => 'same', 'timestamp' => 10.5, 'encodedDataLength' => 2]);
    }, static fn (string $method): ?array => match ($method) {
        'Network.getRequestPostData' => ['postData' => 'abcd', 'base64Encoded' => false],
        'Network.getResponseBody' => ['body' => 'ok', 'base64Encoded' => false],
        default => null,
    });

    expect($early)->toBe(['fetched'])
        ->and([data_get($entries['fetched'], 'request.headers'), data_get($entries['fetched'], 'request.bodySize')])->toBe([[['name' => 'Accept', 'value' => 'text/plain']], 0])
        ->and([data_get($entries['same'], 'request.bodySize'), data_get($entries['same'], 'request.postData._file')])->toBe([4, 'resources/'.sha1('abcd').'.bin']);
});

it('reads the body of a HEAD, a 204 and a plain response from the cache, and gives a 304 none, whatever their Content-Length says', function (): void {
    [, $entries] = harRecord(static function (Closure $emit, Closure $request, Session $session): void {
        foreach (['head' => [200, 'HEAD'], 'none' => [204, 'GET'], 'unchanged' => [304, 'GET'], 'cached' => [200, 'GET']] as $id => [$status, $method]) {
            $emit($session, 'requestWillBeSent', $request($id, ['method' => $method]));

            if ($id === 'cached') {
                $emit($session, 'requestServedFromCache', ['requestId' => $id]);
            }

            $emit($session, 'responseReceived', ['requestId' => $id, 'response' => ['status' => $status, 'statusText' => '', 'headers' => ['Content-Length' => $id === 'cached' ? '3' : '9999999']]]);
            $emit($session, 'loadingFinished', ['requestId' => $id, 'timestamp' => 10.5, 'encodedDataLength' => 0]);
        }
    }, static fn (string $method, string $id): ?array => $method === 'Network.getResponseBody' ? ['body' => $id === 'cached' ? 'abc' : '', 'base64Encoded' => false] : null);

    $of = static fn (string $id): array => [data_get($entries[$id], 'response.content.size'), data_get($entries[$id], 'response.content._file') !== null];

    // As `internalBody()`: Playwright reads the body of each response but one of 3xx.
    expect([$of('head'), $of('none'), $of('unchanged'), $of('cached')])->toBe([[0, true], [0, true], [-1, false], [3, true]]);
});

it('fails a traced call on a page that does not answer within its timeout and the second of the snapshot before it', function (): void {
    Playwright::setShouldTrace(false);
    $page = visit(site().'/index.html')->assertSee('Hello');
    $page->script('setTimeout(() => { const end = Date.now() + 4000; while (Date.now() < end); }, 100)');
    usleep(300_000);
    Playwright::setTimeout(1_000);
    $started = hrtime(true);
    $message = failure(fn (): mixed => $page->click('#missing'));
    $elapsed = intdiv(hrtime(true) - $started, 1_000_000);
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $click = eventsOf($events, 'before', 'method', 'click')[0]['callId'] ?? null;

    // The timeout, one second for the snapshot before, and headroom for a slow host; no snapshot after.
    expect($elapsed)->toBeLessThan(1_000 + 1_000 + 1_000)
        ->and($message)->toContain('did not happen within 1000 ms')
        ->and(array_column(array_filter(snapshotsOf($events), static fn (array $snapshot): bool => $snapshot['callId'] === $click), 'phase'))->not->toContain('after');
});

it('gives the page no user activation with the snapshots of a trace, as Playwright evaluates them without a user gesture', function (): void {
    Playwright::setShouldTrace(false);
    $tab = opened(site().'/frames.html')->page();
    $tracing = $tab->context()->tracing();
    // A frame that only the snapshots reach: the calls of the visit already made the page active.
    $evaluate = static fn (string $expression): mixed => data_get($tab->send('Runtime.evaluate', ['expression' => $expression, 'awaitPromise' => true, 'returnByValue' => true]), 'result.value');
    $evaluate("new Promise((resolve) => document.body.append(Object.assign(document.createElement('iframe'), { id: 'fresh', srcdoc: '<p>Fresh</p>', onload: () => resolve(true) })))");
    $active = static fn (): mixed => $evaluate("document.getElementById('fresh').contentWindow.navigator.userActivation.hasBeenActive");
    $before = $active();
    $tracing->call($tab, 'Frame', 'isVisible', [], static fn (): null => null);
    $tracing->call($tab, 'Frame', 'textContent', [], static fn (): null => null);

    $after = $active();
    $events = traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.trace']);
    $calls = array_map(traceText(...), array_column(eventsOf($events, 'before'), 'method', 'callId'));
    $phases = array_map(static fn (array $snapshot): string => ($calls[$snapshot['callId']] ?? '').' '.$snapshot['phase'], array_filter(snapshotsOf($events), static fn (array $snapshot): bool => $snapshot['frameUrl'] === 'about:srcdoc'));

    expect([$before, $after])->toBe([false, false])
        ->and(array_values(array_unique($phases)))->toBe(['isVisible before', 'isVisible after', 'textContent before', 'textContent after']);
});

it('keeps no body above the limit in the trace, so a large upload or download takes no memory', function (): void {
    $limit = new ReflectionProperty(HarTracer::class, 'maxBodySize');
    $default = $limit->getValue();
    $limit->setValue(null, 15);

    try {
        Playwright::setShouldTrace(false);
        $page = visit(site().'/network.html')->assertSeeIn('#text', 'Hello network')->assertSeeIn('#form', 'London');
        Playwright::setTimeout(1_500);
        failure(fn (): mixed => $page->click('#missing'));
        $byUrl = traceEntriesByUrl(traceEvents(zipEntries(Tracing::stopAll(true)[0])['trace.network']));
    } finally {
        $limit->setValue(null, $default);
    }

    $site = site();
    $entry = static fn (string $url, string $key): mixed => data_get($byUrl[$site.$url] ?? null, $key);

    // A body of 13 bytes stays; the post of 20 bytes keeps its size, the rest goes.
    expect($entry('/network.php?text', 'response.content.size'))->toBe(13)
        ->and($entry('/network.php?text', 'response.content._file'))->toBeString()
        ->and([$entry('/network.php?form', 'request.bodySize'), $entry('/network.php?form', 'request.postData'), $entry('/network.php?form', 'response.content._file'), $entry('/network.php?form', 'response.content.size')])->toBe([20, null, null, 30])
        ->and($entry('/network.html', 'response.content._file'))->toBeNull();
});

it('turns the domain Network off again in each session at the end of the trace, also when one of them has gone', function (): void {
    Playwright::setShouldTrace(false);
    $tab = opened(site().'/index.html')->page();
    $connection = workerChrome()->connection();
    [$gone, $other] = [$connection->createSession('t1', 'cdp-gone'), $connection->createSession('t2', 'cdp-other')];
    $gone->destroy();
    // A frame of another site whose session has gone before the end of the trace, and one after it.
    $sessions = new ReflectionProperty(FrameManager::class, 'sessions');
    $sessions->setValue($tab->frames(), ['gone' => $gone, 'other' => $other]);

    $disabled = [];
    $restore = interceptSocket($connection, static function (string $data) use (&$disabled): void {
        $call = json_decode($data, true);

        if (is_array($call) && ($call['method'] ?? null) === 'Network.disable') {
            $disabled[] = $call['sessionId'] ?? null;
        }
    }, static fn (array $received): array => $received);

    try {
        Tracing::stopAll(true);
    } finally {
        $restore();
        $sessions->setValue($tab->frames(), []);
    }

    $page = new ReflectionProperty(Page::class, 'page')->getValue($tab);
    assert($page instanceof CdpPage);

    // The page and the frame after the one that has gone; the build of Chrome may add a session.
    expect($disabled[0] ?? null)->toBe($page->getSession()->getSessionId())
        ->and($disabled)->toContain('cdp-other');
});

it('fails the end of the trace with the error of its callback, after it saved the trace', function (): void {
    $tracing = new Tracing([], onStop: static function (): never {
        throw new RuntimeException('The network did not turn off.');
    });
    $tracing->start('callback');

    $path = traceText($tracing->path());
    $thrown = '';

    try {
        Tracing::stopAll(true);
    } catch (RuntimeException $runtimeException) {
        $thrown = $runtimeException->getMessage();
    }

    expect($thrown)->toBe('The network did not turn off.')
        ->and(zipEntries($path))->toHaveKey('trace.network');
});

it('saves the trace and removes its directory when the browser has ended before the end of the trace', function (): void {
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());

    try {
        $context = Context::create($chrome, []);
        $tracing = $context->tracing();
        $tracing->start('ended browser');
        $context->newPage()->goto(site().'/index.html');
        $directory = new ReflectionProperty(Tracing::class, 'directory')->getValue($tracing);
        new Process(['kill', '-9', (string) $chrome->pid()])->run();
        // The pipe to the browser closes with its process.
        $ended = within(5, static fn (): bool => ! $chrome->isRunning());
        $paths = Tracing::stopAll(true);

        expect($ended)->toBeTrue()
            ->and($paths)->toHaveCount(1)
            ->and(zipEntries($paths[0]))->toHaveKey('trace.network')
            ->and(is_string($directory) && is_dir($directory))->toBeFalse();
    } finally {
        $chrome->close();
    }
});
