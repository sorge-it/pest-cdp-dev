<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The events of `pointer.html` since the last call, each as `type target button detail`, of the
 * types given; the list starts empty again.
 *
 * @param  list<string>  $types
 * @return list<string>
 */
function pointerEvents(PendingAwaitablePage $page, array $types): array
{
    $events = $page->script(sprintf(
        '(() => { const taken = window.events.filter((event) => %s.includes(event.type)).map((event) => `${event.type} ${event.target} ${event.button} ${event.detail}`); window.events = []; return taken; })()',
        json_encode($types, JSON_THROW_ON_ERROR),
    ));
    assert(is_array($events));

    /** @var list<string> $events */
    return $events;
}

/**
 * The centre of the element of `pointer.html`, in CSS pixels of the viewport.
 *
 * @return array{float, float}
 */
function centre(PendingAwaitablePage $page, string $id): array
{
    $point = $page->script(sprintf("(() => { const box = document.getElementById('%s').getBoundingClientRect(); return [box.left + box.width / 2, box.top + box.height / 2]; })()", $id));
    assert(is_array($point) && is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null));

    return [(float) $point[0], (float) $point[1]];
}

it('clicks with the options of Playwright, and names an option with a wrong value', function (): void {
    $page = opened(site().'/pointer.html');
    $mouse = ['mousedown', 'mouseup', 'click', 'dblclick', 'auxclick', 'contextmenu'];

    // The button, the number of clicks and the delay between the down and the up of each.
    $page->click('#target', ['button' => 'middle']);
    $middle = pointerEvents($page, $mouse);
    $page->click('#target', ['clickCount' => 2.0]);
    $double = pointerEvents($page, $mouse);
    $page->press('#target', ['delay' => 150, 'clickCount' => 2]);
    $times = $page->script("window.events.filter((event) => ['mousedown', 'mouseup'].includes(event.type)).map((event) => event.time)");
    assert(is_array($times) && count($times) === 4 && is_numeric($times[0]) && is_numeric($times[1]) && is_numeric($times[2]));
    pointerEvents($page, []);

    expect($middle)->toBe(['mousedown target 1 1', 'mouseup target 1 1', 'auxclick target 1 1'])
        ->and($double)->toBe(['mousedown target 0 1', 'mouseup target 0 1', 'click target 0 1', 'mousedown target 0 2', 'mouseup target 0 2', 'click target 0 2', 'dblclick target 0 2'])
        ->and($times[1] - $times[0])->toBeGreaterThanOrEqual(140)
        ->and($times[2] - $times[1])->toBeGreaterThanOrEqual(140);

    // The modifiers are held for the click and let go after it.
    $page->click('#target', ['modifiers' => ['Shift', 'ControlOrMeta']])->click('#target');
    $modifiers = $page->script("window.events.filter((event) => event.type === 'click').map((event) => [event.shift, event.control || event.meta])");
    // A position counts from the padding box, inside the border of 10 pixels.
    $page->click('#target', ['position' => ['x' => 5, 'y' => 7.0]]);
    $offset = $page->script("window.events.filter((event) => event.type === 'click').map((event) => [event.offsetX, event.offsetY]).at(-1)");
    // A position low in an element taller than the viewport scrolls its point into view, not the
    // centre of the element.
    $page->script('window.scrollTo(0, 0)');
    $page->click('#tall', ['position' => ['x' => 10, 'y' => 2900]]);

    $low = $page->script("window.events.filter((event) => event.type === 'click').map((event) => [event.target, Math.round(event.offsetY)]).at(-1)");
    pointerEvents($page, []);
    // Each step is a move, from the point of the mouse to the point of the click. Chrome may join
    // moves within one frame.
    $page->click('#menu')->click('#target', ['steps' => 4]);
    $moves = $page->script("window.events.filter((event) => event.type === 'mousemove').length");

    expect($modifiers)->toBe([[true, true], [false, false]])
        ->and($offset)->toBe([5, 7])
        ->and($low)->toBe(['tall', 2900])
        ->and($moves)->toBeGreaterThan(2);

    // `force` skips the checks; `strict` and `selector` replace those of the locator; another key
    // changes nothing.
    $page->click('#inert', ['force' => true])
        ->click('.pair', ['strict' => false])
        ->click('#target', ['selector' => '#far', 'noWaitAfter' => true, 'other' => 'dropped']);

    expect($page->script('[window.inert, window.pair, window.far]'))->toBe([true, 'first', true]);

    // A trial makes the checks and stops each event of the click in the page.
    pointerEvents($page, []);
    $page->click('#target', ['trial' => true]);

    expect(pointerEvents($page, $mouse))->toBe([])
        ->and(withoutPicture(failure(fn (): mixed => $page->click('#covered', ['trial' => true, 'timeout' => 500]))))
        ->toBe(sprintf('The click on `#covered` did not happen within 500 ms on %s/pointer.html: <span id="cover"> receives the click instead. %s', site(), TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->click('#inert', ['timeout' => 500]))))
        ->toBe(sprintf('The click on `#inert` did not happen within 500 ms on %s/pointer.html: the element is not enabled. %s', site(), TimeoutException::RAISE));

    // Without the scroll, an element below the viewport stays out of reach.
    $page->script('window.scrollTo(0, 0)');

    expect(withoutPicture(failure(fn (): mixed => $page->click('#far', ['scroll' => 'none', 'timeout' => 500]))))
        ->toBe(sprintf('The click on `#far` did not happen within 500 ms on %s/pointer.html: the element is outside of the viewport. %s', site(), TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->click('#target', ['timeout' => -1]))))
        ->toBe(sprintf('The click on `#target` did not happen within -1 ms on %s/pointer.html. %s', site(), TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->click('#target', ['force' => true, 'scroll' => 'none', 'selector' => '#far']))))
        ->toBe(sprintf('The click on `#far` on %s/pointer.html failed: Element is outside of the viewport.', site()))
        ->and(withoutPicture(failure(fn (): mixed => $page->click('#target', ['force' => true, 'selector' => '#hidden']))))
        ->toBe(sprintf('The click on `#hidden` on %s/pointer.html failed: Element is not visible.', site()));

    // Each wrong value fails with the message of the validator of Playwright, which checks the keys
    // in its order, before any event.
    pointerEvents($page, []);
    $wrong = [
        'button: expected one of (left|right|middle)' => ['button' => 'side'],
        'clickCount: expected integer, got string' => ['clickCount' => '2'],
        'clickCount: expected integer, got float 1.5' => ['clickCount' => 1.5],
        'delay: expected float, got object' => ['delay' => null],
        'delay: expected a finite number, got NAN' => ['delay' => NAN],
        'steps: expected a finite number, got -INF' => ['steps' => -INF],
        'force: expected boolean, got number' => ['force' => 1],
        'modifiers: expected array, got string' => ['modifiers' => 'Shift'],
        'modifiers: expected array, got object' => ['modifiers' => ['first' => 'Shift']],
        'modifiers[1]: expected one of (Alt|Control|ControlOrMeta|Meta|Shift)' => ['modifiers' => ['Shift', 'Hyper']],
        'position: expected object, got null' => ['position' => null],
        'position: expected object, got boolean' => ['position' => true],
        'position.x: expected float, got undefined' => ['position' => [1, 2]],
        'position.y: expected float, got string' => ['position' => ['x' => 1, 'y' => '2']],
        'scroll: expected one of (auto|none)' => ['scroll' => 'never'],
        'selector: expected string, got number' => ['selector' => 1],
        'strict: expected boolean, got string' => ['strict' => 'no'],
        'noWaitAfter: expected boolean, got object' => ['noWaitAfter' => []],
        'trial: expected boolean, got string' => ['steps' => 'many', 'trial' => 'yes'],
    ];

    foreach ($wrong as $message => $options) {
        expect(withoutPicture(failure(fn (): mixed => $page->click('#target', $options))))->toBe($message);
    }

    expect(pointerEvents($page, $mouse))->toBe([]);
});

it('waits for an element that moves in the viewport without a scroll', function (int $moves): void {
    $page = opened(site().'/pointer.html');
    // The box moves in each frame, near no edge and not in the centre; the page notes each scroll.
    $page->script(sprintf(<<<'JS'
        (() => {
            document.body.innerHTML = '<div style="height: 1500px"></div><button id="sliding" onclick="window.slid = true">Sliding</button><div style="height: 3000px"></div>';
            window.scrolls = [];
            const button = document.getElementById('sliding');
            button.style.position = 'relative';
            window.scrollTo(0, 1300);
            const end = performance.now() + %d;
            const move = (left) => {
                window.moving = performance.now() < end;
                button.style.left = `${left %% 100}px`;

                if (window.moving) {
                    requestAnimationFrame(() => move(left + 1));
                }
            };
            requestAnimationFrame(() => requestAnimationFrame(() => {
                document.addEventListener('scroll', () => window.scrolls.push(scrollY));
                move(1);
            }));
        })()
        JS, $moves));
    $page->click('#sliding');

    expect($page->script('window.slid ?? false'))->toBeTrue()
        ->and($page->script('window.moving'))->toBeFalse()
        ->and($page->script('new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(window.scrolls))))'))->toBe([]);
})->with([300, 400, 500]);

it('scrolls an element from under a fixed bar, as Playwright', function (string $bars, int $from, string $tops): void {
    $page = opened(site().'/pointer.html');
    $page->resize(1280, 720);

    $covers = implode('', array_map(static fn (string $inset): string => sprintf('<div style="position: fixed; inset: %s; background: gray"></div>', $inset), explode(', ', $bars)));
    $page->script(sprintf(
        <<<'JS'
            document.body.innerHTML = %s;
            window.tops = [];
            document.addEventListener('scroll', () => window.tops.push(Math.round(document.getElementById('under').getBoundingClientRect().top)));
            window.scrollTo(0, 2000 - %d);
            JS,
        json_encode('<div style="height: 5000px"></div><button id="under" style="position: absolute; top: 2000px; left: 10px; width: 100px; height: 40px">Under</button>'.$covers, JSON_THROW_ON_ERROR),
        $from,
    ));
    pointerEvents($page, []);
    $page->click('#under');

    // The browser gives the event of the last scroll in the next frame, so after the click.
    expect(pointerEvents($page, ['click']))->toBe(['click under 0 1'])
        ->and($page->script("new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(window.tops.join(', ')))))"))->toBe($tops);
})->with([
    'in view and free, so without a scroll' => ['0 0 620px 0', 300, '300'],
    'free at the bottom' => ['0 0 100px 0', 300, '300, 680'],
    'free in the centre' => ['0 0 520px 0, 520px 0 0 0', 20, '20, 680, 340'],
    'free at the top' => ['100px 0 0 0', 300, '300, 680, 340, 0'],
]);

it('scrolls the box around an element that is in the viewport', function (): void {
    $page = opened(site().'/pointer.html');
    $page->script(<<<'JS'
        document.body.innerHTML = `<div id="box" style="height: 200px; overflow: auto">
            <div style="height: 400px"></div>
            <button id="item" style="display: block; width: 100px; height: 40px; border: 0">Item</button>
            <button id="fixed" style="position: fixed; top: 300px; left: 0; width: 100px; height: 40px; border: 0">Fixed</button>
            <div style="height: 400px"></div>
        </div>`
        JS);
    $scrolled = static fn (): mixed => $page->script("document.getElementById('box').scrollTop");
    $page->click('#item');
    $centred = $scrolled();
    $page->script("document.getElementById('box').scrollTop = 0");
    $page->click('#item', ['position' => ['x' => 5, 'y' => 7]]);

    $offset = $page->script("window.events.filter((event) => event.type === 'click').map((event) => [event.target, event.offsetX, event.offsetY]).at(-1)");
    $page->script("document.getElementById('box').scrollTop = 0");
    $page->click('#fixed', ['position' => ['x' => 5, 'y' => 7]]);

    expect($centred)->toBeGreaterThan(240)
        ->and($offset)->toBe(['item', 5, 7])
        ->and(pointerEvents($page, ['click']))->toBe(['click item 0 1', 'click item 0 1', 'click fixed 0 1'])
        ->and($scrolled())->toBe(0);
});

it('scrolls at once to an element on a page that scrolls smoothly', function (): void {
    $page = opened(site().'/pointer.html');
    $page->script("document.documentElement.style.scrollBehavior = 'smooth'");
    $page->click('#far', ['force' => true]);

    expect($page->script('window.far'))->toBeTrue()
        ->and($page->script('getComputedStyle(document.documentElement).scrollBehavior'))->toBe('smooth');
});

it('clicks an element whose button or link gets the click', function (string $around): void {
    $page = opened(site().'/pointer.html');
    $page->script(sprintf('document.body.innerHTML = %s', json_encode(sprintf($around, '<span id="text">Text</span><span id="icon" style="position: absolute; inset: 0"></span>'), JSON_THROW_ON_ERROR)));
    $page->click('#text');

    expect(pointerEvents($page, ['click']))->toBe(['click icon 0 1']);
})->with([
    'button' => '<button style="position: relative">%s</button>',
    'role button' => '<div role="button" style="position: relative">%s</div>',
    'link' => '<a href="#there" style="position: relative">%s</a>',
    'role link' => '<div role="link" style="position: relative">%s</div>',
]);

it('clicks with the right button, and names an element that is not found', function (): void {
    $page = opened(site().'/pointer.html');
    $page->rightClick('Menu');

    // The order of `contextmenu` and `mouseup` depends on the system.
    expect(pointerEvents($page, ['mousedown', 'mouseup', 'contextmenu', 'click', 'auxclick']))->toEqualCanonicalizing(['mousedown menu 2 1', 'contextmenu menu 2 0', 'mouseup menu 2 1', 'auxclick menu 2 1']);

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->rightClick('#nothing'))))
        ->toBe(sprintf('The click on `#nothing` did not happen within 500 ms on %s/pointer.html: no element matches. %s', site(), TimeoutException::RAISE));
});

it('clicks an element twice with the options of Playwright, and names what stopped it', function (): void {
    $page = opened(site().'/pointer.html');
    $mouse = ['mousedown', 'mouseup', 'click', 'dblclick'];
    $twice = static fn (string $id): array => ["mousedown {$id} 0 1", "mouseup {$id} 0 1", "click {$id} 0 1", "mousedown {$id} 0 2", "mouseup {$id} 0 2", "click {$id} 0 2", "dblclick {$id} 0 2"];
    $target = $page->page()->locator('#target');

    $target->dblclick();

    $plain = pointerEvents($page, $mouse);
    // As in Playwright, `clickCount` and `noWaitAfter` are no options of a double click.
    $target->dblclick(['modifiers' => ['Shift'], 'position' => ['x' => 5, 'y' => 7], 'clickCount' => 5, 'noWaitAfter' => 'yes']);
    $placed = $page->script("window.events.filter((event) => event.type === 'dblclick').map((event) => [event.shift, event.offsetX, event.offsetY])");
    $placedEvents = pointerEvents($page, $mouse);
    $target->dblclick(['selector' => '#menu']);
    $other = pointerEvents($page, $mouse);
    $page->page()->locator('.pair')->dblclick(['strict' => false]);

    expect($plain)->toBe($twice('target'))
        ->and([$placed, $placedEvents])->toBe([[[true, 5, 7]], $twice('target')])
        ->and($other)->toBe($twice('menu'))
        ->and($page->script('window.pair'))->toBe('first')
        ->and(fn () => $page->page()->locator('.pair')->dblclick())->toThrow(BrowserException::class, 'The selector `.pair` matches 2 elements')
        ->and(fn () => $target->dblclick(['button' => 'side']))->toThrow(BrowserException::class, 'button: expected one of (left|right|middle)')
        ->and(fn () => $page->page()->locator('#inert')->dblclick(['timeout' => 300]))
        ->toThrow(TimeoutException::class, sprintf('The double click on `#inert` did not happen within 300 ms on %s/pointer.html: the element is not enabled.', site()));
});

it('taps the element of a locator, also on a page without touch', function (): void {
    $page = opened(site().'/pointer.html');
    $page->script(<<<'JS'
        window.taps = [];
        for (const type of ['touchstart', 'touchend', 'click']) {
            document.addEventListener(type, (event) => {
                const { clientX, clientY } = event.changedTouches?.[0] ?? event;
                window.taps.push([type, event.target.id, event.shiftKey, Math.round(clientX), Math.round(clientY)]);
            }, true);
        }
        JS);
    $page->page()->locator('#target')->tap(['modifiers' => ['Shift'], 'position' => ['x' => 5, 'y' => 7]]);

    // The click of a tap comes after the answer to its events.
    expect(within(5, fn (): bool => $page->script('window.taps.length') === 3))->toBeTrue()
        ->and($page->script('window.taps'))->toBe([['touchstart', 'target', true, 25, 27], ['touchend', 'target', true, 25, 27], ['click', 'target', true, 25, 27]])
        ->and(fn () => $page->page()->locator('.pair')->tap())->toThrow(BrowserException::class, 'The selector `.pair` matches 2 elements');
});

it('hovers over an element with the options of Playwright', function (): void {
    $page = opened(site().'/pointer.html');
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);

    $locator('#target')->hover(['modifiers' => ['Shift'], 'position' => ['x' => 5, 'y' => 7]]);
    $placed = $page->script("window.events.filter((event) => event.type === 'mousemove').map((event) => [event.target, event.shift, event.offsetX, event.offsetY]).at(-1)");
    pointerEvents($page, []);
    // A trial does the checks, and no event reaches the page.
    $locator('#menu')->hover(['trial' => true]);
    $tried = pointerEvents($page, ['mousemove']);
    $locator('#covered')->hover(['force' => true]);
    $forced = pointerEvents($page, ['mousemove']);
    $locator('.pair')->hover(['strict' => false]);
    $locator('#target')->hover(['selector' => '#menu']);

    expect($placed)->toBe(['target', true, 5, 7])
        ->and($tried)->toBe([])
        ->and($forced)->toContain('mousemove cover 0 0')
        ->and(pointerEvents($page, ['mousemove']))->toContain('mousemove menu 0 0')
        ->and(fn () => $locator('#covered')->hover(['timeout' => 300]))
        ->toThrow(TimeoutException::class, sprintf('The hover over `#covered` did not happen within 300 ms on %s/pointer.html: <span id="cover"> receives the hover instead.', site()));
});

it('drags with the options of Playwright', function (): void {
    $page = opened(site().'/pointer.html');
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);

    $locator('#handle')->dragTo($locator('#pad'), ['sourcePosition' => ['x' => 3, 'y' => 4], 'targetPosition' => ['x' => 50, 'y' => 60], 'steps' => 5]);
    $moves = $page->script("window.events.filter((event) => event.type === 'mousemove').length");
    $ends = $page->script("window.events.filter((event) => ['mousedown', 'mouseup'].includes(event.type)).map((event) => [event.type, event.target, Math.round(event.offsetX), Math.round(event.offsetY)])");
    pointerEvents($page, []);
    // The drag selected the text, and Chrome would drag a selection.
    $page->script('getSelection().removeAllRanges()');
    $locator('#handle')->dragTo($locator('#covered'), ['force' => true]);
    $forced = pointerEvents($page, ['mousedown', 'mouseup']);
    // The strictness is the one of both locators.
    $locator('.pair')->dragTo($locator('.pair'), ['strict' => false]);

    expect($ends)->toBe([['mousedown', 'handle', 3, 4], ['mouseup', 'pad', 50, 60]])
        // Chrome may join moves within one frame.
        ->and($moves)->toBeGreaterThan(2)
        ->and($forced)->toBe(['mousedown handle 0 1', 'mouseup cover 0 1'])
        ->and(fn () => $locator('.pair')->dragTo($locator('#pad')))->toThrow(BrowserException::class, 'The selector `.pair` matches 2 elements')
        ->and(fn () => $locator('#handle')->dragTo($locator('#pad'), ['sourcePosition' => [1, 2]]))->toThrow(BrowserException::class, 'sourcePosition.x: expected float, got undefined')
        ->and(fn () => $locator('#handle')->dragTo($locator('#pad'), ['targetPosition' => ['x' => 1]]))->toThrow(BrowserException::class, 'targetPosition.y: expected float, got undefined')
        ->and(fn () => $locator('#handle')->dragTo($locator('#covered'), ['timeout' => 300]))
        ->toThrow(TimeoutException::class, sprintf('The drop onto `#covered` did not happen within 300 ms on %s/pointer.html: <span id="cover"> receives the drop instead.', site()));
});

it('holds a key for the delay of a press, and waits for its navigation unless noWaitAfter is true', function (): void {
    $page = opened(site().'/pointer.html');
    $page->page()->locator('#target')->press('a', ['delay' => 150]);
    $times = $page->script("window.events.filter((event) => event.key === 'a').map((event) => event.time)");
    assert(is_array($times) && is_numeric($times[0]) && is_numeric($times[1]));

    expect($times[1] - $times[0])->toBeGreaterThanOrEqual(140);

    $late = static function (): Locator {
        $page = opened(site().'/navigation.html');
        $page->script("document.body.innerHTML = '<a id=\"late\" href=\"/hang.php?ms=3000\">Late</a>'");

        return $page->page()->locator('#late');
    };
    $free = $late();
    $start = hrtime(true);
    $free->press('Enter', ['timeout' => 1_000, 'noWaitAfter' => true]);

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(1_000);

    $waiting = $late();

    expect(fn () => $waiting->press('Enter', ['timeout' => 1_000]))
        ->toThrow(TimeoutException::class, sprintf('The commit of the navigation that the press of Enter on `#late` started did not happen within 1000 ms on %s/navigation.html', site()));
});

it('drags an element onto another, with the drag events of HTML and with the mouse events', function (): void {
    $page = opened(site().'/pointer.html');
    $drag = ['dragstart', 'dragenter', 'dragover', 'drop', 'dragend'];

    // A draggable element gets the drag events, and the target takes its data.
    $page->drag('#source', '#zone');
    $html = pointerEvents($page, $drag);

    expect(array_values(array_unique($html)))->toBe(['dragstart source 0 0', 'dragenter zone 0 0', 'dragover zone 0 0', 'drop zone 0 0', 'dragend source 0 0'])
        ->and($page->script("document.getElementById('zone').textContent"))->toBe('Dropped carried');

    // Any other element gets the events of the mouse.
    $page->drag('#handle', '#pad');

    expect(pointerEvents($page, ['mousedown', 'mouseup']))->toBe(['mousedown handle 0 1', 'mouseup pad 0 1']);

    // As in Playwright, Escape ends a drag, a move in it is a move over the target, and a click
    // in it drops.
    $mouse = $page->page()->mouse();
    [$sourceX, $sourceY] = centre($page, 'source');
    [$zoneX, $zoneY] = centre($page, 'zone');
    $page->script("document.getElementById('zone').textContent = 'Zone'");
    $mouse->move($sourceX, $sourceY);
    $mouse->down();
    $mouse->move($zoneX, $zoneY);
    $mouse->move($zoneX + 10, $zoneY, steps: 2);
    $page->page()->keyboard()->press('Escape');
    $mouse->up();
    $cancelled = pointerEvents($page, $drag);
    $mouse->move($sourceX, $sourceY);
    $mouse->down();
    $mouse->move($zoneX, $zoneY);
    $mouse->click($zoneX, $zoneY);

    expect(array_values(array_unique($cancelled)))->toBe(['dragstart source 0 0', 'dragenter zone 0 0', 'dragover zone 0 0', 'dragend source 0 0'])
        ->and($page->script("document.getElementById('zone').textContent"))->toBe('Dropped carried');

    // The message names the source or the target.
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->drag('#nothing', '#zone'))))
        ->toBe(sprintf('The drag of `#nothing` did not happen within 500 ms on %s/pointer.html: no element matches. %s', site(), TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->drag('#source', '#nothing'))))
        ->toBe(sprintf('The drop onto `#nothing` did not happen within 500 ms on %s/pointer.html: no element matches. %s', site(), TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->drag('#source', '#covered'))))
        ->toBe(sprintf('The drop onto `#covered` did not happen within 500 ms on %s/pointer.html: <span id="cover"> receives the drop instead. %s', site(), TimeoutException::RAISE));

    // One timeout covers the drag and the drop: the source comes after 1000 ms, so the drop has
    // what is left of the 2000 ms. Two timeouts would take at least 3000 ms.
    Playwright::setTimeout(2000);
    $page->script("document.getElementById('handle').hidden = true; setTimeout(() => { document.getElementById('handle').hidden = false; }, 1000)");
    $start = hrtime(true);

    expect(withoutPicture(failure(fn (): mixed => $page->drag('#handle', '#nothing'))))
        ->toBe(sprintf('The drop onto `#nothing` did not happen within 2000 ms on %s/pointer.html: no element matches. %s', site(), TimeoutException::RAISE))
        ->and((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(2_000)->toBeLessThan(2_900);
});

it('presses a button, then waits the seconds while the app answers the page', function (): void {
    $page = opened(site().'/pointer.html');
    $start = hrtime(true);

    $page->pressAndWaitFor('Fetch', 0.5);

    // The page asked its server during the wait; the app of Laravel answers in the run below.
    expect((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(500)
        ->and($page->script('window.fetched'))->toBeGreaterThan(0);

    $coverage = childCoverage();
    $run = pestRun(['tests/Fixtures/pause/PressTest.php'], coverage: $coverage);
    $run->run();

    if ($coverage !== null) {
        appendChildCoverage($coverage, plainOutput($run));
    }

    expect(plainOutput($run))->toContain('Tests:    1 passed')
        ->and($run->getExitCode())->toBe(0, plainOutput($run));

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->pressAndWaitFor('#nothing'))))
        ->toBe(withoutPicture(failure(fn (): mixed => $page->click('#nothing'))))
        ->toBe(sprintf('The click on `#nothing` did not happen within 500 ms on %s/pointer.html: no element matches. %s', site(), TimeoutException::RAISE));
});

it('names the commit of the navigation that a click started when it does not come in time', function (): void {
    $page = visit(site().'/navigation.html');
    $page->script("document.body.innerHTML = '<a id=\"late\" href=\"/hang.php?ms=3000\">Late</a>'");

    expect(withoutPicture(failure(fn (): mixed => $page->click('#late', ['timeout' => 1_000]))))
        ->toBe(sprintf('The commit of the navigation that the click on `#late` started did not happen within 1000 ms on %s/navigation.html. %s', site(), TimeoutException::RAISE));
});

it('ends the wait of click() at a navigation that becomes a download', function (): void {
    // The answer of `download.php` is a file: the navigation ends without a commit.
    $page = visit(site().'/options.html')->click('#download', ['timeout' => 3_000]);

    expect($page->script('document.title'))->toBe('Options');
});

it('ends the wait of click() when the page closes itself during the navigation, as Playwright does', function (): void {
    // A page with one entry in its history may close itself.
    $page = Worker::newContext([])->newPage();
    $page->evaluate(sprintf("document.body.innerHTML = '<a id=\"late\" href=\"%s/hang.php?ms=6000\" onclick=\"setTimeout(() => window.close(), 300)\">Late</a>'", site()));
    $page->locator('#late')->click();

    expect($page->isOpen())->toBeFalse();
});
