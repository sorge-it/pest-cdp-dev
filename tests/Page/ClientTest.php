<?php

declare(strict_types=1);

use Pest\Browser\Playwright\Client;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

/**
 * Runs the method on the page or the context as a test written for pest-plugin-browser does: with
 * the private `$guid` of the object.
 *
 * @param  array<string, mixed>  $params
 */
function execute(Page|Context $target, string $method, array $params = []): void
{
    $guid = (fn (): string => $this->guid)->call($target);

    iterator_to_array(Client::instance()->execute($guid, $method, $params));
}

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
    expect(static fn () => execute($page, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    'no x' => ['mouseMove', ['y' => 1], 'x: expected float, got undefined'],
    'a string as y' => ['mouseMove', ['x' => 1, 'y' => '1'], 'y: expected float, got string'],
    'a fraction of a step' => ['mouseMove', ['x' => 1, 'y' => 1, 'steps' => 1.5], 'steps: expected integer, got float 1.5'],
    'an unknown button' => ['mouseDown', ['button' => 'back'], 'button: expected one of (left|right|middle)'],
    'the id of a page for a call of a context' => ['clockInstall', [], 'Target page, context or browser has been closed'],
]);

it('names the method and the section Scope for any other method of Client::execute()', function (string $method): void {
    $page = opened(site().'/index.html')->page();

    expect(static fn () => execute($page, $method))
        ->toThrow(NotImplementedException::class, "`{$method}` of `Playwright\\Client::execute()` is out of scope for pest-plugin-browser-cdp. Scope: https://");
})->with(['click', 'clockPauseAt', 'keyboardDown']);

it('names the section Scope for a time as a string, which only the Node server parses', function (): void {
    $context = opened(site().'/index.html')->page()->context();

    expect(static fn () => execute($context, 'clockInstall', ['timeString' => '2030-01-01']))
        ->toThrow(NotImplementedException::class, '`timeString` of `clockInstall` of `Playwright\Client::execute()` is out of scope');
});

it('fails a call of Client::execute() on a page that is closed', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->close();

    expect(static fn () => execute($page, 'mouseDown'))->toThrow(ExpectationFailedException::class, 'Target page, context or browser has been closed');
});
