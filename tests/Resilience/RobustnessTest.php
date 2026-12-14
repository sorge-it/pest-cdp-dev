<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Connection as ChromePhpConnection;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Limits;

it('waits for the load of a document the page went to on its own', function (): void {
    $page = visit(site().'/index.html');
    // The answer comes after 400 ms, the image 400 ms later; the events wait in the pipe meanwhile.
    $page->script("location.href = '/slow.php?ms=400'");
    usleep(600_000);

    expect($page->waitForEvent('load')->script('[location.pathname, document.readyState]'))->toBe(['/slow.php', 'complete']);
});

it('waits on refresh for the new document, not for events of an earlier one', function (): void {
    $page = visit(site().'/index.html');
    $page->script("location.href = '/slow.php?ms=300'");
    usleep(1_500_000);
    $start = hrtime(true);

    expect($page->refresh()->script('document.readyState'))->toBe('complete')
        ->and((hrtime(true) - $start) / 1e6)->toBeGreaterThan(300);
});

it('dismisses each dialog, as Playwright does without a handler', function (): void {
    $page = visit(site().'/dialog.html');

    expect($page->script('window.answer'))->toBeFalse()
        ->and($page->script('confirm("again?")'))->toBeFalse()
        ->and($page->script('prompt("name?")'))->toBeNull()
        ->and($page->script('alert("x") ?? "closed"'))->toBe('closed');
});

it('reads a flood of events at once', function (): void {
    $page = visit(site().'/index.html');
    $page->script('for (let i = 0; i < 3000; i++) console.log("line " + i)');

    $start = hrtime(true);

    expect($page->script('1'))->toBe(1)
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_000);
});

// chrome-php 1.16.1 and older leave messages in the buffer when they wait; 1.16.2 reads them first.
it('answers a wait at once while messages wait in the buffer', function (): void {
    expect(visit(site().'/index.html')->script('document.readyState'))->toBe('complete');
    $connection = workerChrome()->connection();
    // The page sends events for about a second after its load; then only the buffer can answer.
    while ($connection->waitForData(1.0)) {
        $connection->readData();
    }

    $buffer = new ReflectionProperty(ChromePhpConnection::class, 'receivedData');
    $buffer->setValue($connection, ['{"method":"Test.waiting","params":{}}']);

    $start = hrtime(true);

    expect($connection->waitForData(5.0))->toBeTrue()
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500)
        ->and($connection->readData())->toBeTrue()
        ->and($buffer->getValue($connection))->toBe([]);
});

it('drops the answer of a call that timed out when it arrives later (C2)', function (): void {
    $page = visit(site().'/index.html')->page();
    $page->send('Runtime.evaluate', ['expression' => '1']);

    // An earlier test may have given up a call on a page that closed; its id is forgotten later.
    $before = abandonedIds();

    $late = static fn (): array => $page->send('Runtime.evaluate', ['expression' => 'new Promise(r => setTimeout(() => r("x".repeat(1e6)), 300))', 'awaitPromise' => true], 50);

    // The second call is given up while the answer of the first is still on its way.
    expect($late)->toThrow(TimeoutException::class)
        ->and($late)->toThrow(TimeoutException::class);

    usleep(500_000);
    // The late answer, a string, does not become the answer of the next call.
    $next = $page->send('Runtime.evaluate', ['expression' => '1']);

    expect(data_get($next, 'result.value'))->toBe(1)
        ->and(bufferedAnswers())->toBe(0)
        ->and(array_diff(abandonedIds(), $before))->toBe([]);
});

it('fails a call whose answer is over the limit at once and names it, and runs it once', function (): void {
    $page = visit(site().'/index.html');
    Limits::setMessage(1 << 20);
    $start = microtime(true);

    try {
        expect(fn (): mixed => $page->script("window.runs = (window.runs || 0) + 1; 'x'.repeat(2 << 20)"))
            ->toThrow(ExpectationFailedException::class, 'larger than 1048576 bytes');
    } finally {
        Limits::setMessage(16 << 20);
    }

    // Repeated, the script would run until the timeout, with each of its side effects.
    expect($page->script('window.runs'))->toBe(1)
        ->and(microtime(true) - $start)->toBeLessThan(2);
});

it('fails a call whose answer would not fit in the memory when read, below the limit of bytes', function (): void {
    $page = visit(site().'/index.html');
    $limit = ini_get('memory_limit');
    // 32 MB over what the run holds: a fixed limit left too little under coverage to receive the rows at all.
    $megabytes = (memory_get_usage(true) >> 20) + 32;
    ini_set('memory_limit', $megabytes.'M');

    try {
        // 4.8 MB of rows took more than 128 MB to read.
        expect(fn (): mixed => $page->script('Array.from({length: 60000}, (_, i) => ({id: i, name: "row " + i}))'))
            ->toThrow(ExpectationFailedException::class, 'more than the memory_limit of '.$megabytes.' MB leaves')
            ->and($page->script('Array.from({length: 1000}, (_, i) => ({id: i}))'))->toHaveCount(1000);

        // Data in the text of a page, such as the points of a map, costs its bytes, not more.
        $page->script("document.body.insertAdjacentHTML('beforeend', '<p>' + '[13.4,52.5],'.repeat(250000) + '</p>')");

        expect(strlen($page->content()))->toBeGreaterThan(3_000_000);
    } finally {
        ini_set('memory_limit', $limit);
    }
});

it('navigates away from a page that asks before it unloads', function (): void {
    $page = visit(site().'/index.html');
    $page->script("addEventListener('beforeunload', (event) => { event.preventDefault(); event.returnValue = ''; })");

    expect($page->navigate(site().'/echo.php')->script('document.title'))->toBe('Echo');
});
