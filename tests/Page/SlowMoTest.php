<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Configuration;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Plugin;

/**
 * The milliseconds that the call took.
 */
function took(callable $call): float
{
    $start = hrtime(true);
    $call();

    return (hrtime(true) - $start) / 1e6;
}

/**
 * The class and the message of what the call threw.
 */
function thrown(callable $call): string
{
    try {
        $call();
    } catch (Throwable $throwable) {
        return $throwable::class.': '.$throwable->getMessage();
    }

    return 'nothing';
}

it('waits the time of slowMo after each action that Playwright slows down, set by slowMo() or --slow-mo', function (): void {
    $slow = 1_500;
    // Each action of Playwright with `slowMo` in `protocolMetainfo.ts` that the page can call.
    $short = 400;
    $settings = [];

    try {
        // The options of 5.3.0: without a number 500 ms, a number after a space or after `=`.
        foreach ([['--slow-mo'], ['--slow-mo', '250'], ['--slow-mo=300'], ['--slow-mo', '0'], ['--slow-mo', '--filter=x']] as $options) {
            $arguments = (new Plugin)->handleArguments(['pest', ...$options]);
            $settings[] = [Playwright::slowMo(), $arguments];
        }

        $configuration = pest()->browser()->slowMo();
        $settings[] = [Playwright::slowMo()];
        pest()->browser()->slowMo($slow);

        $page = visit(site().'/form.html');
        $actions = [
            'goto' => took(fn (): mixed => $page->url()),
            'click' => took(fn (): mixed => $page->click('#tick')),
            'fill' => took(fn (): mixed => $page->fill('#name', 'New name')),
            'hover' => took(fn (): mixed => $page->hover('#target')),
            'keyboard down and up' => took(fn (): mixed => $page->withKeyDown('Shift', static function (): void {})),
            'navigate' => took(fn (): mixed => $page->navigate(site().'/second.html')),
            'back' => took(fn (): mixed => $page->back()),
        ];
        $reads = [
            'script' => took(fn (): mixed => $page->script('window.events.length')),
            'value' => took(fn (): mixed => $page->value('#name')),
            'assertSee' => took(fn (): mixed => $page->assertSee('Hover me')),
        ];
        $name = $page->value('#name');
        // A call of the keyboard or the mouse waits once, as one call of Playwright, though it
        // sends several events.
        $direct = [
            'keyboard press' => took(fn () => $page->page()->keyboard()->press('Shift+Tab')),
            'mouse click' => took(fn () => $page->page()->mouse()->click(10, 10, clickCount: 2)),
        ];

        // A failed action waits too, and fails as it does without slowMo.
        Playwright::setTimeout(300);
        $start = hrtime(true);
        $slowFailure = withoutPicture(failure(fn (): mixed => $page->click('#nothing')));
        $failed = (hrtime(true) - $start) / 1e6;
        Playwright::setSlowMo(0);
        $plainFailure = withoutPicture(failure(fn (): mixed => $page->click('#nothing')));
        Playwright::setTimeout(5_000);

        Playwright::setSlowMo($short);
        $raw = visit(site().'/actions.html')->page();
        $each = [
            'click' => took(fn () => $raw->locator('#plain')->click()),
            'hover' => took(fn () => $raw->locator('#plain')->hover()),
            'dragTo' => took(fn () => $raw->locator('#plain')->dragTo($raw->locator('#typed'))),
            'fill' => took(fn () => $raw->locator('#name')->fill('Grace')),
            'clear' => took(fn () => $raw->locator('#name')->clear()),
            'selectOption' => took(fn () => $raw->locator('#size')->selectOption('m')),
            'check' => took(fn () => $raw->locator('#terms')->check()),
            'uncheck' => took(fn () => $raw->locator('#terms')->uncheck()),
            'type' => took(fn () => $raw->locator('#typed')->type('ab')),
            'press' => took(fn () => $raw->locator('#typed')->press('ArrowLeft')),
            'setInputFiles' => took(fn () => $raw->locator('#cv')->setInputFiles(__FILE__)),
            'Frame.setInputFiles' => took(fn (): mixed => execute($raw->frameGuid(), 'setInputFiles', ['selector' => '#cv', 'localPaths' => [__FILE__]])),
            'Frame.drop' => took(fn (): string => failure(static fn (): mixed => execute($raw->frameGuid(), 'drop', ['selector' => '#plain']))),
            'Frame.dispatchEvent' => took(fn (): mixed => execute($raw->frameGuid(), 'dispatchEvent', ['selector' => '#plain', 'type' => 'click', 'eventInit' => ['value' => ['o' => [], 'id' => 1], ...HANDLES]])),
            'ElementHandle.click' => took(fn (): mixed => execute(elementIn($raw->frameGuid(), '#plain'), 'click')),
            'Frame.tap' => took(fn (): string => failure(static fn (): mixed => execute($raw->frameGuid(), 'tap', ['selector' => '#plain']))),
            'Page.mouseWheel' => took(fn (): mixed => execute($raw, 'mouseWheel', ['deltaX' => 0, 'deltaY' => 1])),
            'Page.touchscreenTap' => took(fn (): string => failure(static fn (): mixed => execute($raw, 'touchscreenTap', ['x' => 1, 'y' => 1]))),
            'keyboard down' => took(fn () => $raw->keyboard()->down('Shift')),
            'keyboard up' => took(fn () => $raw->keyboard()->up('Shift')),
            'goto' => took(fn (): Page => $raw->goto(site().'/second.html')),
            'reload' => took(fn (): Page => $raw->reload()),
            'back' => took(fn (): Page => $raw->back()),
            'forward' => took(fn (): Page => $raw->forward()),
        ];

        // A click whose page closes itself during the wait waits on the browser, not on the closed
        // page. A script may close a page only while its history has one entry, as a popup has. It
        // closes the page after the click, which then has its answers.
        Playwright::setSlowMo(1_000);
        $closing = Worker::newContext([])->newPage();
        $closing->evaluate("document.body.innerHTML = '<button id=\"close\" onclick=\"setTimeout(() => window.close(), 200)\">Close</button>'");
        $closed = [thrown(fn () => $closing->locator('#close')->click()), $closing->isOpen()];
        Playwright::setSlowMo($short);

        // The wait does not fail when the browser ends meanwhile, as the timer of Playwright: a
        // failed action keeps its own error, and the next call names the end.
        $kill = static fn (): bool => posix_kill(workerChrome()->pid(), 9);
        $ending = visit(site().'/form.html')->page();
        $ended = [
            thrown(fn (): mixed => $ending->action('Page', 'evaluate', [], static function () use ($kill): never {
                $kill();

                throw new RuntimeException('The action failed.');
            })),
        ];
        $ending = visit(site().'/form.html')->page();
        $ended[] = thrown(fn (): mixed => $ending->action('Page', 'evaluate', [], $kill));
        $ended[] = thrown(fn (): mixed => $ending->evaluate('1'));
    } finally {
        Playwright::setSlowMo(0);
        Playwright::setTimeout(5_000);
        Playwright::close();
    }

    expect($settings)->toBe([
        [500, ['pest']],
        [250, ['pest']],
        [300, ['pest']],
        [0, ['pest']],
        [500, ['pest', '--filter=x']],
        [500],
    ])
        ->and($configuration)->toBeInstanceOf(Configuration::class)
        ->and(Playwright::DEFAULT_SLOW_MO)->toBe(500)
        ->and($name)->toBe('New name')
        ->and(array_filter($actions, static fn (float $ms): bool => $ms < $slow))->toBe([])
        // An action inside another one, such as the scroll before a click, does not wait again;
        // withKeyDown() is two actions, as in 5.3.0.
        ->and($actions['click'])->toBeLessThan(2 * $slow)
        ->and($actions['keyboard down and up'])->toBeGreaterThanOrEqual(2 * $slow)
        ->and(array_filter($reads, static fn (float $ms): bool => $ms >= $slow))->toBe([])
        ->and(array_filter($direct, static fn (float $ms): bool => $ms < $slow || $ms >= 2 * $slow))->toBe([])
        ->and($failed)->toBeGreaterThanOrEqual(300 + $slow)
        ->and($slowFailure)->toBe($plainFailure)
        ->and($plainFailure)->toContain('#nothing')
        ->and($each)->toHaveCount(24)
        ->and(array_filter($each, static fn (float $ms): bool => $ms < $short))->toBe([])
        ->and($closed)->toBe(['nothing', false])
        ->and(array_slice($ended, 0, 2))->toBe(['RuntimeException: The action failed.', 'nothing'])
        ->and($ended[2])->toStartWith(GoneException::class.': ');
});
