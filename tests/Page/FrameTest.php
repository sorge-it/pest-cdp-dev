<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Api\Webpage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\FrameManager;
use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;

/**
 * The events of `frame.html` in the frame since the last call; the list starts empty again.
 *
 * @return list<string>
 */
function frameEvents(AwaitableWebpage $frame): array
{
    $events = $frame->script('(() => { const taken = window.events; window.events = []; return taken; })()');
    assert(is_array($events));

    /** @var list<string> $events */
    return $events;
}

it('runs the callback in an iframe of the same origin and of another site', function (): void {
    $page = framesPage();
    $port = (string) parse_url(site(), PHP_URL_PORT);
    $seen = [];

    $page->withinFrame('#same', function (AwaitableWebpage $frame) use (&$seen): void {
        $seen[] = [$frame->text('#name'), $frame->url(), $frame->script('document.title')];
        $frame->assertSee('same');
    })->withinFrame('#cross', function (AwaitableWebpage $frame) use (&$seen, $port): void {
        $seen[] = [$frame->text('#name'), $frame->url(), $frame->script('document.title')];
        $frame->assertSee('cross')->navigate('http://localhost:'.$port.'/second.html')->assertSee('The second page');
        $seen[] = [$frame->url()];
    });

    // The frame of another site runs in its own process, and comes as a target of its own.
    $sessions = new ReflectionProperty(FrameManager::class, 'sessions')->getValue($page->page()->frames());

    expect($seen)->toBe([
        ['same', site().'/frame.html?name=same&inner=1', 'Frame'],
        ['cross', 'http://localhost:'.$port.'/frame.html?name=cross&inner=1', 'Frame'],
        ['http://localhost:'.$port.'/second.html'],
    ])
        ->and($sessions)->not->toBeEmpty()
        ->and($page->url())->toBe(site().'/frames.html');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->withinFrame('#same', static fn (AwaitableWebpage $frame): mixed => $frame->assertSee('cross')))))
        ->toBe(sprintf('Expected to see text [cross] on the page initially with the url [%s], but it was not found or not visible.', site().'/frames.html'));

    // A frame that the page removes is gone, of either kind.
    $gone = [];

    foreach (['same', 'cross'] as $id) {
        $page->withinFrame('#'.$id, function (AwaitableWebpage $frame) use ($page, $id, &$gone): void {
            $page->script(sprintf("document.getElementById('%s').remove()", $id));
            $gone[] = withoutPicture(failure(fn (): mixed => $frame->text('#name')));
        });
    }

    expect($gone)->toBe([
        sprintf('Reading the text of `#name` failed: the frame %s/frame.html?name=same&inner=1 is detached.', site()),
        sprintf('Reading the text of `#name` failed: the frame http://localhost:%s/second.html is detached.', $port),
    ]);
});

it('finds the iframe of the selector or the iframe in its element, and names the selector without one', function (): void {
    $page = framesPage();
    $names = [];

    // The iframe itself, an element that holds one, and a frame inside a frame of another site.
    $page->withinFrame('#same', function (AwaitableWebpage $frame) use (&$names): void {
        $names[] = $frame->text('#name');
    })->withinFrame('#box', function (AwaitableWebpage $frame) use (&$names): void {
        $names[] = $frame->text('#name');
        $frame->withinFrame('#inner', function (AwaitableWebpage $inner) use (&$names): void {
            $names[] = $inner->text('#name');
        });
    });

    expect($names)->toBe(['same', 'cross', 'inner']);

    Playwright::setTimeout(500);
    $url = site().'/frames.html';

    expect(withoutPicture(failure(fn (): mixed => $page->withinFrame('#plain', static fn (): null => null))))
        ->toBe(sprintf('Finding the visible iframe `#plain >> iframe` did not happen within 500 ms on %s: no element matches. %s', $url, TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->withinFrame('#missing', static fn (): null => null))))
        ->toBe(sprintf('Finding the frame of `#missing` did not happen within 500 ms on %s: no element matches. %s', $url, TimeoutException::RAISE));

    // Several iframes in the element fail, also for a guessed selector, whose locator is not strict.
    // `<html>` is an element with iframes, not the frame of the tab.
    foreach (['body', 'html'] as $selector) {
        expect(withoutPicture(failure(fn (): mixed => $page->withinFrame($selector, static fn (): null => null))))
            ->toBe(sprintf('The selector `%s >> iframe` matches 2 elements on %s; a strict locator needs one.', $selector, $url));
    }

    // The iframe in an element must be visible.
    $page->script("document.getElementById('cross').style.visibility = 'hidden'");

    expect(withoutPicture(failure(fn (): mixed => $page->withinFrame('#box', static fn (): null => null))))
        ->toBe(sprintf('Finding the visible iframe `#box >> iframe` did not happen within 500 ms on %s: the element is not visible. %s', $url, TimeoutException::RAISE));

    // An iframe whose frame the page does not hold, here as the browser did not tell of it.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message): ?array => ($message['method'] ?? null) === 'Page.frameAttached' ? null : $message);

    try {
        $page->script("document.body.insertAdjacentHTML('beforeend', '<div id=\"untold\"><iframe src=\"/frame.html?name=untold\"></iframe></div>')");

        // Pest gives the message of 5.3.0 as its version gives it: Pest 4 shortens it.
        expect(withoutPicture(failure(fn (): mixed => $page->withinFrame('#untold', static fn (): null => null))))
            ->toBe(failure(static fn (): mixed => expect()->not->toBeNull(sprintf('Expected to find iframe on the page initially with the url [%s] using the selector [#untold], but it was not found.', $url))));
    } finally {
        $restore();
    }
});

it('gives the iframe element of the selector or in its element with frameLocator(), once it is there', function (): void {
    $page = framesPage();
    $tab = $page->page();
    $plain = $tab->locator('#plain');

    // As in 5.3.0, the search covers the whole page, not the elements of the locator.
    expect($plain->frameLocator('#same')->getAttribute('id'))->toBe('same')
        ->and($plain->frameLocator('#same')->innerFrame()?->url())->toBe(site().'/frame.html?name=same&inner=1')
        ->and($plain->frameLocator('#box')->getAttribute('id'))->toBe('cross')
        ->and($tab->locator('html')->innerFrame())->toBeNull()
        // The strictness is the one of the locator.
        ->and($tab->unstrict(static fn (Page $tab): Locator => $tab->locator('h1'))->frameLocator('iframe')->getAttribute('id'))->toBe('same');

    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<iframe id=\"late\"></iframe>'), 300)");

    expect($plain->frameLocator('#late')->getAttribute('id'))->toBe('late');

    Playwright::setTimeout(500);
    $url = site().'/frames.html';

    expect(static fn (): Locator => $plain->frameLocator('#missing'))
        ->toThrow(TimeoutException::class, sprintf('Finding the frame of `#missing` did not happen within 500 ms on %s: no element matches.', $url))
        ->and(static fn (): Locator => $plain->frameLocator('#plain'))
        ->toThrow(TimeoutException::class, sprintf('Finding the visible iframe `#plain >> iframe` did not happen within 500 ms on %s: no element matches.', $url))
        ->and(static fn (): Locator => $plain->frameLocator('iframe'))
        ->toThrow(BrowserException::class, sprintf('The selector `iframe` matches 3 elements on %s; a strict locator needs one.', $url));
});

it('clicks, drags and types in a frame at the point of the element on the page', function (): void {
    $page = framesPage();
    $events = [];

    $page->withinFrame('#same', function (AwaitableWebpage $frame) use (&$events): void {
        $frame->click('#button')->typeSlowly('#field', 'Ab', 0)->drag('#source', '#target');
        $events['same'] = frameEvents($frame);
        $events['value'] = $frame->value('#field');
    })->withinFrame('#cross', function (AwaitableWebpage $frame) use (&$events): void {
        $frame->withinFrame('#inner', function (AwaitableWebpage $inner) use (&$events): void {
            $inner->click('#button')->typeSlowly('#field', 'c', 0)->drag('#source', '#target');
            $events['inner'] = frameEvents($inner);
        });
    });

    expect($events)->toBe([
        'same' => ['click false', 'keydown A', 'keydown b', 'drop drag'],
        'value' => 'Ab',
        'inner' => ['click false', 'keydown c', 'drop drag'],
    ]);

    // An element of the page over the iframe gets the click, as Playwright checks each frame.
    $page->script("document.body.insertAdjacentHTML('beforeend', '<div id=\"cover\"></div>')");
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->withinFrame('#same', static fn (AwaitableWebpage $frame): mixed => $frame->click('#button')))))
        ->toBe(sprintf('The click on `#button` did not happen within 500 ms on %s: <div id="cover"> receives the click instead. %s', site().'/frame.html?name=same&inner=1', TimeoutException::RAISE));
});

it('names the selector of a locator, its frame, the frame in its element and the one that holds it', function (): void {
    $page = framesPage();
    $button = $page->page()->locator('#plain');
    $guids = [];

    foreach (['#same', '#cross'] as $selector) {
        $frame = $page->page()->locator($selector)->innerFrame();
        assert($frame instanceof Frame);
        $guids[$selector] = $page->page()->inFrame($frame)->locator('#name')->page();

        expect($page->page()->locator($selector)->contentFrame())->toEqual((object) ['guid' => $guids[$selector]]);
    }

    expect($button->getByText('frame')->selector())->toBe('#plain >> internal:text="frame"i')
        ->and($button->page())->toBe('frame@'.$page->page()->frame()->id())
        ->and(array_unique([$button->page(), ...array_values($guids)]))->toHaveCount(3)
        ->and($button->contentFrame())->toBeNull()
        ->and($button->ownerFrame())->toEqual((object) ['guid' => $button->page()])
        ->and($page->page()->locator('#same >> internal:control=enter-frame >> #name')->ownerFrame())->toEqual((object) ['guid' => $guids['#same']])
        ->and($page->page()->locator('#cross >> internal:control=enter-frame >> #name')->ownerFrame())->toEqual((object) ['guid' => $guids['#cross']]);
});

it('runs the calls of the tab, such as screenshot() and withKeyDown(), on the tab inside a frame', function (): void {
    $page = framesPage();
    $page->navigate(site().'/frames.html#later');
    $page->script('window.marker = 1');

    $seen = [];

    $page->withinFrame('#same', function (AwaitableWebpage $frame) use ($page, &$seen): void {
        $frame->screenshot(fullPage: false, filename: 'frame-tab')
            ->withKeyDown('Shift', static fn (Webpage $frame): mixed => $frame->click('#button'))
            ->resize(800, 600)
            ->waitForEvent('load')
            ->back();
        $seen[] = frameEvents($frame);
        $seen[] = $frame->script('innerWidth');
        $seen[] = str_contains($frame->content(), '<p id="name" data-name="same">same</p>');
        $seen[] = $page->script('location.hash');
        $frame->refresh();
    });

    $size = getimagesize(Screenshot::path('frame-tab'));
    unlink(Screenshot::path('frame-tab'));
    assert(is_array($size));

    // The picture is of the tab, the viewport and the history of the tab changed, and the tab loaded again.
    expect([$size[0], $size[1]])->toBe([1728, 1117])
        ->and($seen)->toBe([['click true'], 440, true, ''])
        ->and($page->script('[innerWidth, window.marker]'))->toBe([800, null]);
});

it('keeps the JavaScript errors and the console logs of each frame apart, as 5.3.0 keeps them by frame', function (): void {
    $page = framesPage();
    $page->script("console.log('logged by the tab'); setTimeout(() => { throw new Error('broken by the tab'); })");
    // The assertion is repeated until the timeout, as in 5.3.0.
    Playwright::setTimeout(500);
    $messages = [];

    foreach (['#same', '#cross'] as $selector) {
        $page->withinFrame($selector, function (AwaitableWebpage $frame) use ($selector, &$messages): void {
            $frame->assertNoJavaScriptErrors()
                ->script(sprintf("console.log('logged by %1\$s'); setTimeout(() => { throw new Error('broken by %1\$s'); })", $selector));
            $frame->wait(0.1);
            $messages[$selector] = failure(fn (): mixed => $frame->assertNoJavaScriptErrors());
        });
    }

    $messages['tab'] = failure(fn (): mixed => $page->assertNoJavaScriptErrors());

    foreach (['#same', '#cross', 'tab'] as $owner) {
        $name = $owner === 'tab' ? 'the tab' : $owner;

        expect($messages[$owner])
            ->toStartWith(sprintf('Expected no JavaScript errors on the page initially with the url [%s], but found 1: Uncaught Error: broken by %s', site().'/frames.html', $name))
            ->toContain("The following console logs were found:\n- logged by ".$name."\n\nThe following JavaScript errors were found:\n- Uncaught Error: broken by ".$name);
    }
});

it('clicks an element whose iframe is out of view or transformed, and keeps a click that removes its own iframe', function (): void {
    $page = framesPage();
    $events = [];

    // Each parent scrolls the point into view, as `DOM.scrollIntoViewIfNeeded` of Playwright. The
    // viewport of the page is 1117 pixels high.
    $page->script("document.getElementById('same').style.marginTop = '1500px'");
    $page->withinFrame('#same', function (AwaitableWebpage $frame) use ($page, &$events): void {
        $frame->click('#button');
        $events['scrolled'] = [...frameEvents($frame), $page->script('scrollY') > 0];
        // An iframe inside a frame, turned and scaled: the point goes through its box on the page.
        $frame->script("document.getElementById('inner').style.transform = 'scale(.5) rotate(10deg)'");
        $frame->withinFrame('#inner', function (AwaitableWebpage $inner) use (&$events): void {
            $events['transformed'] = [$inner->click('#button')->script('window.events')];
        });
        $frame->script("document.getElementById('button').addEventListener('click', () => frameElement.remove())");
        $frame->click('#button');
    });

    expect($events)->toBe(['scrolled' => ['click false', true], 'transformed' => [['click false']]])
        ->and($page->script("document.getElementById('same')"))->toBeNull();
});

it('clicks at a position in an iframe of another site that is out of view', function (): void {
    $page = framesPage();
    $events = [];
    $page->script("window.outside = []; for (const type of ['pointermove', 'pointerdown', 'pointerup', 'click']) window.addEventListener(type, (event) => window.outside.push([type, event.target.outerHTML?.slice(0, 40), event.clientX, event.clientY].join(' ')), true); document.getElementById('cross').style.marginTop = '3000px'");

    $page->withinFrame('#cross', function (AwaitableWebpage $frame) use (&$events): void {
        $frame->script("window.inside = []; for (const type of ['pointermove', 'pointerdown', 'pointerup', 'click']) window.addEventListener(type, (event) => window.inside.push([type, event.target.id, event.clientX, event.clientY].join(' ')), true)");
        $events = frameEvents($frame->click('#button', ['position' => ['x' => 5, 'y' => 5]]));
        usleep(500_000);
        $events[] = $frame->script('JSON.stringify([window.inside, window.events])');
    });

    expect($events[0] ?? '')->toBe('click false', json_encode([$events, $page->script('JSON.stringify([window.outside, scrollY, document.getElementById("cross").getBoundingClientRect().top])')], JSON_THROW_ON_ERROR));
})->repeat(40);

it('sends the events in an iframe of another site again when only the page around it got them', function (): void {
    $page = framesPage();
    $missed = 1;
    $events = [];
    // The frame gets the events, and its answer says that it did not.
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use (&$missed): array {
        $sent = json_encode($call['params'] ?? [], JSON_THROW_ON_ERROR);

        if ($missed > 0 && str_contains(json_encode($message, JSON_THROW_ON_ERROR), '"decided":true')) {
            return array_replace_recursive($message, ['result' => ['result' => ['value' => ['decided' => false]]]]);
        }

        if ($missed > 0 && str_contains($sent, '__cdpGuard?.missed')) {
            $missed--;

            return array_replace_recursive($message, ['result' => ['result' => ['value' => true]]]);
        }

        return $message;
    });

    try {
        $page->withinFrame('#cross', function (AwaitableWebpage $frame) use (&$missed, &$events): void {
            $events[] = frameEvents($frame->click('#button'));
            $missed = 1;
            $events[] = frameEvents($frame->drag('#source', '#target'));
            $missed = PHP_INT_MAX;
            Playwright::usingTimeout(500, static function () use ($frame, &$events): void {
                $events[] = withoutPicture(failure(static fn (): mixed => $frame->click('#button')));
            });
        });
    } finally {
        $restore();
    }

    expect($events[0])->toBe(['click false', 'click false'])
        ->and($events[1])->toBe(['drop drag'])
        ->and($events[2])->toContain('The click on `#button` did not happen within 500 ms', 'the page does not show the frame yet');
});

it('keeps the events for an iframe of another site from the page around it until they are over', function (): void {
    $page = framesPage();
    $page->script("window.seen = []; for (const type of ['mousemove', 'mousedown', 'mouseup', 'click']) document.addEventListener(type, (event) => window.seen.push(type + ' ' + event.target.id))");

    $button = $page->page()->locator('#cross >> internal:control=enter-frame >> #button');
    $button->textContent();

    $frame = $button->frame();
    $seen = [];

    foreach (['click', 'hover', 'none'] as $action) {
        $point = $frame->pointOnPage(0, 0, $action, check: true, guard: $action !== 'none');
        assert(is_array($point));
        // The border of the `iframe`, which is seven pixels wide around a padding of five.
        $page->page()->mouse()->click($point[0] - 8, $point[1] - 8);
        $seen[$action] = [$frame->missed(), $page->script('(() => { const seen = window.seen; window.seen = []; return seen; })()')];
        $frame->unguard();
    }

    expect($seen)->toBe([
        'click' => [true, ['mousemove cross']],
        'hover' => [true, ['mousedown cross', 'mouseup cross', 'click cross']],
        'none' => [false, ['mousemove cross', 'mousedown cross', 'mouseup cross', 'click cross']],
    ]);
});

it('drags in a frame while another frame fails the listeners of the drag, as Playwright skips it', function (): void {
    $page = framesPage();
    $sessions = array_map(static fn (Session $session): string => $session->getSessionId(), $page->page()->frames()->sessions());
    $events = [];

    $page->withinFrame('#same', function (AwaitableWebpage $frame) use ($sessions, &$events): void {
        // As a frame of another site that the page removes: each of its calls fails.
        $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => in_array($call['sessionId'] ?? null, $sessions, true)
            ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32000, 'message' => 'Frame was detached']]
            : $message);

        try {
            $frame->drag('#source', '#target');
        } finally {
            $restore();
        }

        $events = frameEvents($frame);
    });

    expect($sessions)->not->toBeEmpty()
        ->and($events)->toBe(['drop drag']);
});

it('takes a frame of another site offline and online again with the page', function (): void {
    $page = framesPage();
    $fetch = "Promise.all([navigator.onLine, fetch('/second.html').then(() => 'loaded', (error) => error.message)])";
    $seen = [];

    $page->offline()->withinFrame('#cross', function (AwaitableWebpage $frame) use ($fetch, &$seen): void {
        $seen[] = $frame->script($fetch);
    })->online()->withinFrame('#cross', function (AwaitableWebpage $frame) use ($fetch, &$seen): void {
        $seen[] = $frame->script($fetch);
    });

    expect($seen)->toBe([[false, 'Failed to fetch'], [true, 'loaded']]);

    // As Playwright, a frame of another site whose session just left takes nothing, and the page goes offline.
    $sessions = array_map(static fn (Session $session): string => $session->getSessionId(), $page->page()->frames()->sessions());
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => in_array($call['sessionId'] ?? null, $sessions, true)
        ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32001, 'message' => 'Session with given id not found.']]
        : $message);

    try {
        $page->offline();
    } finally {
        $restore();
    }

    expect($sessions)->not->toBeEmpty()
        ->and($page->script($fetch))->toBe([false, 'Failed to fetch']);
});

it('runs in a frame that comes back into the process of the page, and fails a wait at once when the page removes its frame', function (): void {
    $page = framesPage();
    $seen = [];

    $page->withinFrame('#cross', function (AwaitableWebpage $frame) use (&$seen): void {
        // The frame of another site goes to the site of the page, and leaves its own process.
        $frame->navigate(site().'/frame.html?name=back');
        $seen[] = [$frame->text('#name'), $frame->script('document.title')];
    })->withinFrame('#same', function (AwaitableWebpage $frame) use (&$seen): void {
        $start = hrtime(true);
        $seen[] = withoutPicture(failure(fn (): mixed => $frame->navigate(site().'/frame.html?leave=1')));
        $seen[] = (hrtime(true) - $start) / 1e6 < 2_500;
    });

    expect($seen)->toBe([
        ['back', 'Frame'],
        sprintf('The event `load` on %s/frame.html?leave=1 failed: the frame is detached.', site()),
        true,
    ])->and($page->page()->frames()->sessions())->toBeEmpty();
});

it('waits on when a frame inside the page is gone during a check, as Playwright finds the frames again at each check', function (): void {
    $page = framesPage();
    $frames = $page->page()->frames();
    $parents = new ReflectionProperty(FrameManager::class, 'parents');
    $main = $frames->main()->id();
    /** @var array<string, string>|null $taken the frames that a check of the frame `#same` misses */
    $taken = null;
    $gone = 0;
    // The frames inside the page are gone from the first call of the engine in one of them until the next call.
    $restore = interceptSocket(workerChrome()->connection(), static function (string $data) use ($frames, $parents, $main, &$taken, &$gone): void {
        $call = json_decode($data, true);
        $params = is_array($call) && is_array($call['params'] ?? null) ? $call['params'] : [];

        if ($taken !== null) {
            $parents->setValue($frames, $taken);
            $taken = null;
        } elseif ($gone === 0 && is_array($call) && ($call['method'] ?? null) === 'Page.createIsolatedWorld' && ($params['frameId'] ?? $main) !== $main) {
            $taken = $parents->getValue($frames);
            $parents->setValue($frames, []);
            $gone++;
        }
    }, static fn (array $messages): array => $messages);

    try {
        $page->page()->locator('#same >> internal:control=enter-frame >> #button')->click();
    } finally {
        $restore();
    }

    expect($gone)->toBe(1)
        ->and($page->script("document.getElementById('same').contentWindow.events"))->toBe(['click false']);
});

it('ends the sessions of the frames of another site with the tab, and a later call reads no event of them', function (): void {
    $page = framesPage();
    $frames = $page->page()->frames();
    $sessions = $frames->sessions();
    $destroyed = new ReflectionProperty(Session::class, 'destroyed');
    // As if the browser told only of the end of the tab, not of the end of each frame in it.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message): ?array => ($message['method'] ?? null) === 'Target.detachedFromTarget' && isset($message['sessionId']) ? null : $message);

    try {
        Playwright::reset();
        $later = visit(site().'/index.html')->script('1');
    } finally {
        $restore();
    }

    expect($sessions)->not->toBeEmpty()
        ->and(array_map($destroyed->getValue(...), $sessions))->toBe(array_fill(0, count($sessions), true))
        ->and($frames->sessions())->toBeEmpty()
        ->and($later)->toBe(1);
});

it('takes a picture of an element in a scaled iframe at the size that the page shows', function (): void {
    $page = framesPage();
    $page->script("Object.assign(document.getElementById('same').style, { transform: 'scale(.5)', transformOrigin: '0 0' })");

    $picture = getimagesizefromstring((string) base64_decode($page->page()->locator('#same >> internal:control=enter-frame >> #source')->screenshot(), true));
    assert($picture !== false);

    // 60 by 30 in the frame; the picture has each pixel that the element touches.
    expect($picture[0])->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(32)
        ->and($picture[1])->toBeGreaterThanOrEqual(15)->toBeLessThanOrEqual(17);
});
