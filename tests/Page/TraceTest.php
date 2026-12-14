<?php

declare(strict_types=1);

use Pest\Support\Container;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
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

/**
 * The keys of each type of event that this package writes, as `traceV10.ts` of Playwright 1.65.1
 * types them: `s` a string, `n` a number, `o` an object, `a` a list, `*` any value; `?` marks a
 * key that may be missing.
 */
const TRACE_EVENT_KEYS = [
    'context-options' => ['version' => 'n', 'type' => 's', 'origin' => 's', 'browserName' => 's', 'channel' => '?s', 'platform' => 's', 'playwrightVersion' => '?s', 'wallTime' => 'n', 'monotonicTime' => 'n', 'title' => '?s', 'options' => 'o', 'sdkLanguage' => '?s', 'testIdAttributeName' => '?s', 'testTimeout' => '?n', 'annotations' => '?a'],
    'screencast-frame' => ['type' => 's', 'pageId' => 's', 'file' => 's', 'width' => 'n', 'height' => 'n', 'timestamp' => 'n', 'frameSwapWallTime' => '?n'],
    'before' => ['type' => 's', 'callId' => 's', 'startTime' => 'n', 'title' => '?s', 'subtitle' => '?s', 'class' => 's', 'method' => 's', 'params' => 'o', 'stack' => '?a', 'parentId' => '?s', 'group' => '?s'],
    'after' => ['type' => 's', 'callId' => 's', 'endTime' => 'n', 'error' => '?o', 'attachments' => '?a', 'annotations' => '?a', 'result' => '?*', 'point' => '?o'],
    'log' => ['type' => 's', 'callId' => 's', 'time' => 'n', 'message' => 's'],
    'event' => ['type' => 's', 'time' => 'n', 'class' => 's', 'method' => 's', 'params' => '*', 'pageId' => '?s'],
    'console' => ['type' => 's', 'time' => 'n', 'pageId' => '?s', 'messageType' => 's', 'text' => 's', 'args' => '?a', 'location' => 'o'],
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
];

/**
 * The methods of the protocol that a trace of this package names, each one with a title in the
 * `protocolMetainfo.ts` of Playwright 1.65.1, from which the trace viewer titles the action.
 */
const TRACE_METHODS = [
    'ElementHandle.screenshot', 'Frame.addStyleTag', 'Frame.check', 'Frame.click', 'Frame.content', 'Frame.dragAndDrop',
    'Frame.evalOnSelectorAll', 'Frame.evaluateExpression', 'Frame.fill', 'Frame.getAttribute', 'Frame.goto', 'Frame.hover',
    'Frame.innerHTML', 'Frame.inputValue', 'Frame.isChecked', 'Frame.isDisabled', 'Frame.isEnabled', 'Frame.isVisible',
    'Frame.press', 'Frame.queryCount', 'Frame.selectOption', 'Frame.setInputFiles', 'Frame.textContent', 'Frame.title',
    'Frame.type', 'Frame.uncheck', 'Page.expectScreenshot', 'Page.goBack', 'Page.goForward', 'Page.keyboardDown',
    'Page.keyboardInsertText', 'Page.keyboardPress', 'Page.keyboardType', 'Page.keyboardUp', 'Page.mouseClick',
    'Page.mouseDown', 'Page.mouseMove', 'Page.mouseUp', 'Page.reload', 'Page.screenshot', 'Page.setViewportSize',
    'Tracing.tracingGroup',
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
            default => [],
        }];

        // Each call ends after it began, once; a log belongs to a call that runs.
        if ($type === 'before') {
            $started[$id] = isset($started[$id]) ? 'twice' : 'running';
        } elseif (in_array($type, ['after', 'log'], true) && ($started[$id] ?? null) !== 'running') {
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
    $tracing = $page->page()->context()->tracing();
    assert($tracing instanceof Tracing);
    $directory = new ReflectionProperty(Tracing::class, 'directory')->getValue($tracing);
    assert(is_string($directory) && is_dir($directory));

    return $directory;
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
        ->and(eventsOf($events, 'console')[0])->toMatchArray(['messageType' => 'log', 'text' => 'traced 42 {a: 1} undefined', 'args' => [['preview' => 'traced', 'value' => 'traced'], ['preview' => '42', 'value' => 42], ['preview' => '{a: 1}', 'value' => null], ['preview' => 'undefined', 'value' => null]]])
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
        // A thrown value that is no error is its message, as `String()` writes it.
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
    $leftover = new ReflectionProperty(Tracing::class, 'directory')->getValue(Tracing::start('leftover', []));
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
    assert($tracing instanceof Tracing);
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
