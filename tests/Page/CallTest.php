<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Connection;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use HeadlessChromium\Page as CdpPage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

/**
 * Records each message the page sends to the browser, until the returned function is called.
 *
 * @return array{ArrayObject<int, string>, Closure(): void}
 */
function recordSent(Page|Connection $page): array
{
    if ($page instanceof Page) {
        $cdpPage = new ReflectionProperty(Page::class, 'page')->getValue($page);
        assert($cdpPage instanceof CdpPage);
        $connection = $cdpPage->getSession()->getConnection();
    } else {
        $connection = $page;
    }

    /** @var ArrayObject<int, string> $sent */
    $sent = new ArrayObject;

    return [$sent, interceptSocket($connection, static function (string $message) use ($sent): void {
        $sent->append($message);
    }, static fn (array $messages): array => $messages)];
}

/**
 * The messages that carry the engine of the locator: it is the only one that calls `byText`.
 *
 * @param  ArrayObject<int, string>  $sent
 */
function engines(ArrayObject $sent): int
{
    return count(array_filter($sent->getArrayCopy(), static fn (string $message): bool => str_contains($message, 'byText')));
}

it('turns the emulation of touch on again after a picture beyond the viewport, which ends it, as Playwright does', function (): void {
    $page = opened(site().'/pointer.html', ['hasTouch' => true])->page();
    [$tall, $target] = [$page->locator('#tall')->elementHandle(), $page->locator('#target')->elementHandle()];
    [$sent, $stop] = recordSent($page);

    try {
        $target?->screenshot();
        $tall?->screenshot();
    } finally {
        $stop();
    }

    $methods = array_map(static fn (string $message): mixed => data_get(json_decode($message, true), 'method'), $sent->getArrayCopy());

    expect(array_values(array_filter($methods, static fn (mixed $method): bool => in_array($method, ['Page.captureScreenshot', 'Emulation.setTouchEmulationEnabled'], true))))
        ->toBe(['Page.captureScreenshot', 'Page.captureScreenshot', 'Emulation.setTouchEmulationEnabled'])
        ->and($page->evaluate('navigator.maxTouchPoints > 0'))->toBeTrue();
});

it('sends the engine of the locator once for each document, then its name and the arguments (P3)', function (): void {
    $page = visit(site().'/elements.html');
    [$sent, $stop] = recordSent($page->page());

    try {
        $page->assertVisible('#go')->assertAttribute('#go', 'id', 'go')->click('#far');

        expect(engines($sent))->toBe(1);

        $calls = array_filter($sent->getArrayCopy(), static fn (string $message): bool => str_contains($message, '__pest_browser_cdp_') && ! str_contains($message, 'byText'));

        expect($calls)->not->toBeEmpty()
            ->and(max([0, ...array_map(strlen(...), $calls)]))->toBeLessThan(1_000);

        $page->navigate(site().'/second.html')->assertVisible('body > p');

        expect(engines($sent))->toBe(2);
    } finally {
        $stop();
    }
});

it('sends the engine again when the world of the document lost it', function (): void {
    $page = visit(site().'/elements.html')->assertVisible('#go');
    [$sent, $stop] = recordSent($page->page());

    try {
        // As when a new document comes between the definition and the call.
        $page->page()->call('() => { for (const name of Object.keys(globalThis)) if (name.startsWith("__pest_browser_cdp_")) delete globalThis[name]; }');
        $page->assertVisible('#go');

        expect(engines($sent))->toBe(1);
    } finally {
        $stop();
    }
});

it('makes the isolated world of a new document without a call to the world of the document before', function (): void {
    $page = visit(site().'/elements.html')->assertSee('Go on');
    $frame = (fn (): Frame => $this->frame)->call($page->page());
    $world = (fn (): ?int => $this->isolatedWorld)->call($frame);
    [$sent, $stop] = recordSent($page->page());

    try {
        $page->navigate(site().'/second.html')->assertSee('The second page');
    } finally {
        $stop();
    }

    // The event of the new document drops the old world; a call to it would fail and be sent again.
    expect($world)->toBeInt()
        ->and(preg_grep('/"contextId":'.$world.'\\b/', $sent->getArrayCopy()))->toBe([]);
});

it('fails a call as gone when its page closes while it waits', function (): void {
    $page = visit(site().'/elements.html')->page();
    $cdpPage = new ReflectionProperty(Page::class, 'page')->getValue($page);
    assert($cdpPage instanceof CdpPage);
    $session = $cdpPage->getSession();
    $connection = workerChrome()->connection();
    $closed = false;
    // The check of the wait closes the page once, while the call waits for a promise that never ends.
    $broken = static function () use (&$closed, $connection, $session): ?string {
        if (! $closed) {
            $closed = true;
            $connection->abandon($connection->sendMessage(new Message('Target.closeTarget', ['targetId' => $session->getTargetId()]))->getMessage()->getId());
        }

        return null;
    };

    expect(fn (): array => Call::send($session, 'Runtime.evaluate', ['expression' => 'new Promise(() => {})', 'awaitPromise' => true], 5_000, $broken))
        ->toThrow(GoneException::class, 'Runtime.evaluate failed: the page is closed.');
});

it('fails for a response of the browser without the value it needs, and names it', function (): void {
    expect(fn (): string => Call::string(['other' => 'value'], 'data'))
        ->toThrow(BrowserException::class, 'The response of the browser has no data.');
});

it('names the error of a function that throws a value with no description, as the browser names it', function (): void {
    $page = visit(site().'/elements.html')->page();

    expect(fn (): mixed => $page->call('() => { throw undefined; }'))
        ->toThrow(BrowserException::class, 'The script failed on '.site().'/elements.html: Uncaught');
});

it('keeps the user agent of the browser for a page with a locale, without asking the browser for it', function (): void {
    // A new browser, recorded from its first page on: a value it kept from an earlier page would hide the call.
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());
    [$sent, $stop] = recordSent($chrome->connection());

    try {
        $default = Context::create($chrome, [])->newPage()->goto(site().'/echo.php')->evaluate('navigator.userAgent');
        $page = Context::create($chrome, ['locale' => 'fr-FR'])->newPage()->goto(site().'/echo.php');
        $headers = $page->evaluate('headers');

        expect(data_get($headers, 'acceptLanguage'))->toBe('fr-FR')
            ->and(data_get($headers, 'userAgent'))->toBe($default)
            ->and($page->evaluate('navigator.userAgent'))->toBe($default)
            ->and(array_filter($sent->getArrayCopy(), static fn (string $message): bool => str_contains($message, 'Browser.getVersion')))->toBe([]);
    } finally {
        $stop();
        $chrome->close();
    }
});

it('sends the move, the press and the release of a click before it reads an answer, then reads the answer to each, as Playwright does', function (): void {
    $page = visit(site().'/elements.html')->assertSee('Arrived late');
    $connection = workerChrome()->connection();
    $before = abandonedIds();
    /** @var ArrayObject<int, string> $log */
    $log = new ArrayObject;
    /** @var ArrayObject<int, string> $types */
    $types = new ArrayObject;
    $stop = interceptSocket($connection, static function (string $message) use ($log, $types): void {
        /** @var array{id?: int, method?: string, params?: array{type?: string}} $data */
        $data = json_decode($message, true);

        if (($data['method'] ?? null) === 'Input.dispatchMouseEvent') {
            $types[(int) ($data['id'] ?? 0)] = (string) ($data['params']['type'] ?? '');
            $log->append('sent '.$types[(int) ($data['id'] ?? 0)]);
        }
    }, static function (array $messages) use ($log, $types): array {
        foreach ($messages as $message) {
            /** @var array{id?: int} $data */
            $data = json_decode($message, true);

            if (isset($types[$data['id'] ?? 0])) {
                $log->append('answered '.$types[$data['id'] ?? 0]);
            }
        }

        return $messages;
    });

    try {
        $page->click('#go');
    } finally {
        $stop();
    }

    // Chrome holds a mouse move until its next frame; the press that follows makes Chrome run the
    // move at once.
    expect($log->getArrayCopy())->toBe(['sent mouseMoved', 'sent mousePressed', 'sent mouseReleased', 'answered mouseMoved', 'answered mousePressed', 'answered mouseReleased'])
        ->and($page->script('window.clicks'))->toBe(1)
        ->and(array_diff(abandonedIds(), $before))->toBe([])
        ->and(bufferedAnswers())->toBe(0);
});

it('fails with the error of the first failing call of those sent together, and drops the answers to the calls after it', function (): void {
    $page = visit(site().'/elements.html');
    $frame = (fn (): Frame => $this->frame)->call($page->page());
    $before = abandonedIds();

    expect(fn (): array => $frame->sendAll([
        ['Runtime.evaluate', ['expression' => 'window.first = true']],
        ['Nothing.atAll', []],
        ['Runtime.evaluate', ['expression' => 'window.third = true']],
        ['Nothing.else', []],
    ]))->toThrow(BrowserException::class, 'Nothing.atAll failed: ');

    // The calls after the failing one ran; their answers are dropped when they arrive.
    expect($page->script('[window.first, window.third]'))->toBe([true, true])
        ->and(array_diff(abandonedIds(), $before))->toBe([])
        ->and(bufferedAnswers())->toBe(0);
});

it('settles each call of those sent together on its own, until one deadline, and drops the answers that do not come in time', function (): void {
    $page = visit(site().'/elements.html')->page();
    $cdpPage = new ReflectionProperty(Page::class, 'page')->getValue($page);
    assert($cdpPage instanceof CdpPage);
    $session = $cdpPage->getSession();
    $connection = workerChrome()->connection();
    $before = abandonedIds();
    $closed = new Session('gone', 'gone', $connection);
    $closed->destroy();

    $never = ['expression' => 'new Promise(() => {})', 'awaitPromise' => true];
    $start = hrtime(true);

    // The deadline is 500 ms away; the message names the timeout that it ends, 5000 ms. The frame
    // of the call `detached` is gone: its call fails as gone, not at the deadline.
    $results = Call::settleAll([
        'closed' => [$closed, 'Runtime.evaluate', ['expression' => '1'], null, null],
        'detached' => [$session, 'Runtime.evaluate', $never, static fn (): string => 'the frame is detached', site().'/frame.html'],
        'never' => [$session, 'Runtime.evaluate', $never, null, site().'/elements.html'],
        'error' => [$session, 'Nothing.atAll', [], null, null],
        'later' => [$session, 'Runtime.evaluate', $never, null, site().'/second.html'],
        'answer' => [$session, 'Runtime.evaluate', ['expression' => '1 + 1', 'returnByValue' => true], null, null],
    ], $start + 500_000_000, 5_000);
    $elapsed = (hrtime(true) - $start) / 1e6;
    $messages = array_map(static fn (mixed $result): mixed => $result instanceof Throwable ? [$result::class, $result->getMessage()] : $result, $results);

    expect($messages)->toBe([
        'closed' => [GoneException::class, 'Runtime.evaluate failed: the page is closed.'],
        'detached' => [GoneException::class, 'Runtime.evaluate failed: the frame is detached.'],
        'never' => [TimeoutException::class, sprintf('The browser did not respond to Runtime.evaluate within 5000 ms on %s/elements.html.', site())],
        'error' => [BrowserException::class, "Nothing.atAll failed: -32601 - 'Nothing.atAll' wasn't found"],
        'later' => [TimeoutException::class, sprintf('The browser did not respond to Runtime.evaluate within 5000 ms on %s/second.html.', site())],
        'answer' => ['result' => ['type' => 'number', 'value' => 2, 'description' => '2']],
    ])
        ->and($elapsed)->toBeLessThan(1_300)
        // detached, never and later
        ->and(array_diff(abandonedIds(), $before))->toHaveCount(3);
});
