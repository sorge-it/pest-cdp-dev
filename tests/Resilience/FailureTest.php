<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use Symfony\Component\Process\Process;

/**
 * Wall time alone misses a loop that spins until the deadline at full load; CPU time shows it.
 */
function cpu(): float
{
    /** @var array<string, int> $usage getrusage() fails only for an unknown `who` */
    $usage = getrusage();

    return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
}

beforeEach(function (): void {
    $this->chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());
    $this->page = Context::create($this->chrome, [])->newPage()->goto(site().'/index.html');
});

afterEach(function (): void {
    $this->chrome->close();
});

it('fails at once and without spinning when the browser ends during a call or a wait (C5)', function (Closure $call, string $message): void {
    // A wait that spins until the kill after 1 s takes about that much CPU time, twice the bound.
    $kill = new Process(['sh', '-c', 'sleep 1; kill -9 '.$this->chrome->pid()]);
    $kill->start();

    $start = hrtime(true);
    $cpu = cpu();

    expect(fn (): mixed => $call($this->page))->toThrow(GoneException::class, $message)
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500)
        ->and(cpu() - $cpu)->toBeLessThan(0.5)
        ->and($this->chrome->isRunning())->toBeFalse();

    $kill->wait();
})->with([
    'a call' => [static fn (Page $page): array => $page->send('Runtime.evaluate', ['expression' => 'new Promise(r => setTimeout(r, 20000))', 'awaitPromise' => true], 4_000), 'Runtime.evaluate failed: the browser ended'],
    // The answer comes at once; the image holds `load` back for 3 s.
    'a wait without a timeout' => [static fn (Page $page): mixed => $page->goto(site().'/hanging.html', ['timeout' => 0]), 'The event `load` on '],
]);

it('fails a wait at once when the renderer of the page dies', function (): void {
    // Only the renderers below this browser, which the test started. On Linux they hang below the
    // zygote, not below the browser; the page keeps its renderer for a page of the same site.
    $renderers = [];
    $todo = [$this->chrome->pid()];

    while ($todo !== []) {
        foreach (children(array_pop($todo)) as $child) {
            $todo[] = $child;
            $ps = new Process(['ps', '-o', 'command=', '-p', (string) $child]);
            $ps->run();

            if (str_contains($ps->getOutput(), '--type=renderer')) {
                $renderers[] = $child;
            }
        }
    }

    expect($renderers)->not->toBe([]);
    $kill = new Process(['sh', '-c', 'sleep 0.3; kill -9 '.implode(' ', $renderers)]);
    $kill->start();

    $start = hrtime(true);

    expect(fn (): mixed => $this->page->goto(site().'/hanging.html', ['timeout' => 0]))
        ->toThrow(GoneException::class, 'The event `load` on '.site().'/hanging.html failed: the page '.site().'/hanging.html crashed.')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500);

    $kill->wait();
});

it('fails a call at once when the page closes itself', function (): void {
    // A page with one entry in its history may close itself; `goto()` has not committed yet.
    $page = Context::create($this->chrome, [])->newPage();
    $page->evaluate('setTimeout(() => window.close(), 300)');

    $start = hrtime(true);

    expect(fn (): mixed => $page->goto(site().'/hang.php?ms=6000', ['timeout' => 4_000]))->toThrow(GoneException::class, 'is closed')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500);
});

it('writes a large message to a browser that reads all of it', function (): void {
    $result = $this->page->send('Runtime.evaluate', ['expression' => '"'.str_repeat('x', 24 << 20).'".length'], 10_000);

    expect(data_get($result, 'result.value'))->toBe(24 << 20)
        ->and($this->chrome->isRunning())->toBeTrue();
});

it('closes a context at once when the browser has ended', function (): void {
    $context = Context::create($this->chrome, []);
    $context->newPage();

    $open = $context->isClosed();
    posix_kill($this->chrome->pid(), 9);
    usleep(300_000);
    $ended = $context->isClosed();
    $start = hrtime(true);
    $cpu = cpu();

    $context->close();

    expect([$open, $ended])->toBe([false, true])
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_000)
        ->and(cpu() - $cpu)->toBeLessThan(0.3);
});

it('closes a context of a browser that does not answer, and ends the browser', function (): void {
    [$stop] = stopAndContinue();
    $context = Context::create($this->chrome, []);
    $context->newPage();
    posix_kill($this->chrome->pid(), $stop);
    $start = hrtime(true);

    Playwright::usingTimeout(500, $context->close(...));

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(2_000)
        ->and($this->chrome->isRunning())->toBeFalse()
        ->and(posix_kill($this->chrome->pid(), 0))->toBeFalse();
});

it('fails a wait for a message that chrome-php cannot read, and names the page', function (): void {
    $restore = forgeMessages($this->chrome->connection(), static fn (array $message): array|string => ($message['method'] ?? null) === 'Runtime.consoleAPICalled' ? '{"broken' : $message);

    try {
        $this->page->evaluate("setTimeout(() => console.log('late'), 50)");

        expect(fn () => $this->page->wait(1))
            ->toThrow(BrowserException::class, 'The wait on '.site().'/index.html failed: Response from chrome remote interface is not a valid JSON response');
    } finally {
        $restore();
    }
});

it('fails at once when the page crashes, also for each later call', function (): void {
    $start = hrtime(true);

    expect(fn (): array => $this->page->send('Page.crash'))->toThrow(GoneException::class, 'the page '.site().'/index.html crashed')
        ->and(fn (): mixed => $this->page->evaluate('1'))->toThrow(GoneException::class, 'crashed')
        // Below the 5 s after which a call that does not see the crash times out.
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(4_000);
});

it('gives up a write the stopped browser does not read within the timeout, and leaves the pipe closed', function (): void {
    [$stop, $continue] = stopAndContinue();
    posix_kill($this->chrome->pid(), $stop);
    $start = hrtime(true);

    try {
        Playwright::usingTimeout(500, fn (): mixed => expect(fn (): array => $this->page->send('Runtime.evaluate', ['expression' => '"'.str_repeat('x', 4 << 20).'".length']))
            ->toThrow(GoneException::class, 'the connection is closed'));
    } finally {
        posix_kill($this->chrome->pid(), $continue);
    }

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500)
        ->and($this->chrome->isRunning())->toBeFalse();
});

it('takes half of a surrogate pair in a message or a value as U+FFFD', function (): void {
    // The console event and the title both carry the lone high surrogate.
    $this->page->evaluate("console.log('😀'.slice(0, 1)); document.title = '😀'.slice(0, 1)");

    expect($this->page->evaluate('document.title'))->toBe("\u{FFFD}")
        ->and($this->page->evaluate('"a😀b"'))->toBe('a😀b')
        ->and($this->page->content())->toContain('<title>'."\u{FFFD}".'</title>');
});

it('reports a crashed page in a test as a failed expectation, at once', function (): void {
    $page = visit(site().'/index.html');
    $page->url();

    $start = hrtime(true);

    try {
        $page->page()->send('Page.crash');
    } catch (GoneException) {
        // Page.crash never answers: the call ends with the crash, and only the next one is under test.
    }

    expect(fn (): mixed => $page->script('1'))->toThrow(ExpectationFailedException::class, 'crashed')
        // Below the 5 s after which a call that does not see the crash times out.
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(4_000);
});

it('names a browser error that is not a crash as a browser error', function (): void {
    expect(fn (): array => $this->page->send('Page.noSuchMethod'))->toThrow(BrowserException::class, "'Page.noSuchMethod' wasn't found");
});
