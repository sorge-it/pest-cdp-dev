<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Element;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The element of the selector, which the page has.
 */
function elementOf(Page $page, string $selector): Element
{
    $element = $page->locator($selector)->elementHandle();
    assert($element instanceof Element);

    return $element;
}

/**
 * The size and the MIME type of the picture in base64.
 *
 * @return array{int, int, string}
 */
function pictureOf(string $picture): array
{
    $size = getimagesizefromstring((string) base64_decode($picture, true));
    assert($size !== false);

    return [$size[0], $size[1], $size['mime']];
}

/**
 * The image of the picture in base64.
 */
function imageOf(string $picture): GdImage
{
    $image = imagecreatefromstring((string) base64_decode($picture, true));
    assert($image instanceof GdImage);

    return $image;
}

it('gives the element of a selector at once, null without a match, and stays on it when the page changes', function (): void {
    $page = opened(site().'/states.html')->page();
    $plain = elementOf($page, '#plain');
    $page->evaluate("(() => { const plain = document.getElementById('plain'); plain.id = 'renamed'; plain.textContent = 'Changed'; document.body.insertAdjacentHTML('beforeend', '<div id=\"plain\">Another</div>'); })()");

    expect($plain->textContent())->toBe('Changed')
        ->and($page->locator('#plain')->elementHandle()?->textContent())->toBe('Another')
        ->and($page->locator('#missing')->elementHandle())->toBeNull()
        ->and(fn (): ?Element => $page->locator('.field')->elementHandle())
        ->toThrow(BrowserException::class, 'The selector `.field` matches 2 elements on '.site().'/states.html; a strict locator needs one.')
        ->and($page->unstrict(static fn (Page $page): ?Element => $page->locator('.field')->elementHandle()))->toBeInstanceOf(Element::class);
});

it('gives the element of querySelector() with the deprecation of 5.3.0', function (): void {
    $page = opened(site().'/states.html')->page();
    $texts = [];
    $deprecations = deprecations(function () use ($page, &$texts): void {
        $texts = [$page->querySelector('#plain')?->textContent(), $page->querySelector('#missing')];
    });
    $message = 'Method '.Page::class.'::querySelector() is deprecated, Use locator($selector)->elementHandle() instead for Element compatibility, or use locator($selector) for Locator-first approach';

    expect($texts)->toBe([$page->locator('#plain')->textContent(), null])
        ->and($deprecations)->toBe([$message, $message]);
});

it('gives each element of a selector in the order of the document, and an empty array without a match', function (): void {
    $page = opened(site().'/states.html')->page();
    $page->evaluate("document.body.insertAdjacentHTML('beforeend', '<ul><li>One</li><li>Two</li><li>Three</li></ul>')");

    expect(array_map(static fn (Element $element): ?string => $element->textContent(), $page->querySelectorAll('li')))->toBe(['One', 'Two', 'Three'])
        ->and($page->querySelectorAll('#missing'))->toBe([]);
});

it('gives the element of a selector engine that runs in the world of the page', function (): void {
    $engine = ['name' => 'tag', 'source' => '({ queryAll: (root, selector) => root.querySelectorAll(selector) })'];
    $page = opened(site().'/pointer.html', ['selectorEngines' => [$engine]])->page();
    $target = elementOf($page, 'tag=#target');

    expect($target->innerText())->toBe('Target')
        ->and($target->screenshot())->not->toBe('');
});

it('reads the text of an element, also once the page removed it', function (): void {
    $page = opened(site().'/states.html')->page();
    $intro = elementOf($page, '#intro');
    $page->evaluate("document.body.insertAdjacentHTML('beforeend', '<svg id=\"logo\"><text>Logo</text></svg>')");
    $logo = elementOf($page, '#logo');

    expect($intro->textContent())->toBe('Hello world!')
        ->and($intro->innerText())->toBe('Hello world')
        ->and($logo->textContent())->toBe('Logo')
        ->and(fn (): string => $logo->innerText())
        ->toThrow(BrowserException::class, 'Reading the text of `#logo` on '.site().'/states.html failed: Node is not an HTMLElement.');

    $page->evaluate("document.getElementById('intro').remove()");

    expect($intro->textContent())->toBe('Hello world!');
});

it('fails each call on an element after a navigation, but gives no box', function (): void {
    $page = opened(site().'/pointer.html')->page();
    $target = elementOf($page, '#target');
    $page->goto(site().'/second.html');
    $gone = 'Execution context was destroyed, most likely because of a navigation. The page is at '.site().'/second.html.';

    expect($target->boundingBox())->toBeNull()
        ->and(fn (): ?string => $target->textContent())->toThrow(BrowserException::class, $gone)
        ->and(fn (): string => $target->innerText())->toThrow(BrowserException::class, $gone)
        ->and(fn () => $target->tap())->toThrow(BrowserException::class, $gone)
        ->and(fn (): string => $target->screenshot())->toThrow(BrowserException::class, $gone)
        ->and(fn () => $target->scrollIntoViewIfNeeded())->toThrow(BrowserException::class, $gone)
        ->and(fn () => $target->selectText())->toThrow(BrowserException::class, $gone)
        ->and(fn () => $target->waitForElementState('hidden'))->toThrow(BrowserException::class, $gone)
        ->and(fn (): ?object => $target->contentFrame())->toThrow(BrowserException::class, $gone)
        ->and(fn (): ?object => $target->ownerFrame())->toThrow(BrowserException::class, $gone);
});

it('gives the border box of an element in the viewport of the page, also in a frame, and null without a box', function (): void {
    $page = opened(site().'/pointer.html')->page();

    expect(elementOf($page, '#target')->boundingBox())->toBe(['x' => 10.0, 'y' => 10.0, 'width' => 200.0, 'height' => 60.0])
        ->and(elementOf($page, '#hidden')->boundingBox())->toBeNull();

    $frames = framesPage()->page();
    // The corner of the `iframe`, its border of 7 and its padding of 5 pixels, and the 4 pixels of
    // the body in it.
    $corners = array_map(static function (string $iframe) use ($frames): array {
        $box = elementOf($frames, $iframe.' >> internal:control=enter-frame >> #name')->boundingBox();

        return [$box['x'] ?? null, $box['y'] ?? null, $box['width'] ?? null];
    }, ['#same', '#cross']);

    expect($corners)->toBe([[46.0, 54.0, 432.0], [46.0, 296.0, 432.0]]);
});

it('scrolls an element into view once it is stable, and names why it cannot', function (): void {
    $page = opened(site().'/pointer.html')->page();
    $far = elementOf($page, '#far');
    $before = $far->boundingBox();
    $far->scrollIntoViewIfNeeded();
    $after = $far->boundingBox();

    expect($before['y'] ?? null)->toBeGreaterThan(3_000.0)
        ->and($after['y'] ?? null)->toBeBetween(0.0, 1_117.0)
        ->and(fn () => elementOf($page, '#hidden')->scrollIntoViewIfNeeded(['timeout' => 500]))
        ->toThrow(TimeoutException::class, 'The scroll to `#hidden` did not happen within 500 ms on '.site().'/pointer.html: the element is not visible.');

    $moving = opened(site().'/elements.html')->page();

    expect(fn () => elementOf($moving, '#moving')->scrollIntoViewIfNeeded(['timeout' => 500]))
        ->toThrow(TimeoutException::class, 'The scroll to `#moving` did not happen within 500 ms on '.site().'/elements.html: the element is not stable.');
});

it('fails an action at once on an element that the page removed', function (): void {
    $page = opened(site().'/pointer.html')->page();
    $target = elementOf($page, '#target');
    $page->evaluate("document.getElementById('target').remove()");
    $failed = static fn (string $what): string => sprintf('%s `#target` on %s/pointer.html failed: Element is not attached to the DOM.', $what, site());

    expect($target->boundingBox())->toBeNull()
        ->and(fn () => $target->tap())->toThrow(BrowserException::class, $failed('The tap on'))
        ->and(fn (): string => $target->screenshot())->toThrow(BrowserException::class, $failed('The screenshot of'))
        ->and(fn () => $target->scrollIntoViewIfNeeded())->toThrow(BrowserException::class, $failed('The scroll to'))
        ->and(fn () => $target->selectText())->toThrow(BrowserException::class, $failed('The text selection of'))
        ->and(fn () => $target->waitForElementState('visible'))->toThrow(BrowserException::class, $failed('The state `visible` of'));

    // As in Playwright, the element does not move any more.
    $target->waitForElementState('stable');
});

it('selects the text of a field, of the field of a label and of any other element, and focuses it', function (string $selector, string $focused, string $selected): void {
    $page = opened(site().'/states.html')->page();
    $page->evaluate("document.body.insertAdjacentHTML('beforeend', '<div id=\"host\" contenteditable=\"true\"><b id=\"part\">Bold</b> rest</div>')");

    elementOf($page, $selector)->selectText();

    expect($page->evaluate('document.activeElement.id'))->toBe($focused)
        ->and($page->evaluate('(() => { const field = document.activeElement; return field.setSelectionRange ? field.value.slice(field.selectionStart, field.selectionEnd) : getSelection().toString(); })()'))->toBe($selected);
})->with([
    'an input' => ['#name', 'name', 'Ada'],
    'a text area' => ['#notes', 'notes', 'Old notes'],
    'a label' => ['label:has(#nickname)', 'nickname', 'Grace'],
    'a part of an editable element' => ['#part', 'host', 'Bold'],
    'a paragraph' => ['#intro', '', 'Hello world'],
]);

it('waits until the element is visible before it selects the text, but not with force', function (): void {
    $page = opened(site().'/states.html')->page();
    $hidden = elementOf($page, '#intro span');

    expect(fn () => $hidden->selectText(['timeout' => 500]))
        ->toThrow(TimeoutException::class, 'The text selection of `#intro span` did not happen within 500 ms on '.site().'/states.html: the element is not visible.')
        ->and(fn () => $hidden->selectText(['force' => 1]))->toThrow(BrowserException::class, 'force: expected boolean, got number');

    $hidden->selectText(['force' => true]);

    expect($page->evaluate('getSelection().anchorNode.nodeName'))->toBe('SPAN');
});

it('waits for a state of an element', function (): void {
    $page = opened(site().'/states.html')->page();
    // An option keeps its own state: only another element takes that of the field of its label.
    $page->evaluate("document.body.insertAdjacentHTML('beforeend', '<label>Plan <select><optgroup id=\"old\" disabled><option id=\"gone\">Gone</option></optgroup><option id=\"none\" disabled>None</option></select></label>')");

    $states = [['visible', '#name'], ['hidden', '#intro span'], ['stable', '#name'], ['enabled', '#send'], ['disabled', '#wait'], ['editable', '#name'], ['disabled', 'label:has(#off)'], ['disabled', '#none'], ['disabled', '#old']];

    foreach ($states as [$state, $selector]) {
        elementOf($page, $selector)->waitForElementState($state);
    }

    $wait = elementOf($page, '#wait');
    $page->evaluate("setTimeout(() => { document.getElementById('wait').disabled = false; }, 200)");
    $wait->waitForElementState('enabled');

    expect($page->evaluate("document.getElementById('wait').disabled"))->toBeFalse();

    // An element that the page removed is hidden.
    $page->evaluate("setTimeout(() => document.getElementById('wait').remove(), 200)");
    $wait->waitForElementState('hidden');

    expect($page->locator('#wait')->elementHandle())->toBeNull();
});

it('takes an icon that turns in a still button as stable, for each action on it', function (): void {
    $page = opened(site().'/states.html', ['hasTouch' => true])->page();
    $page->evaluate("document.body.insertAdjacentHTML('beforeend', '<style>@keyframes spin { to { transform: rotate(360deg) } }</style><button id=\"busy\" onclick=\"window.clicks = (window.clicks || 0) + 1\"><span id=\"icon\" style=\"display: inline-block; width: 40px; height: 10px; animation: spin 1s linear infinite\"></span></button>')");

    Playwright::setTimeout(3_000);
    $icon = elementOf($page, '#icon');
    $icon->waitForElementState('stable');
    $icon->scrollIntoViewIfNeeded();
    $icon->tap();

    $page->waitForFunction('window.clicks === 1');
    $page->locator('#icon')->click();

    expect($icon->screenshot())->not->toBe('')
        ->and($page->evaluate('window.clicks'))->toBe(2);
});

it('names why an element is not in the state', function (string $state, string $selector, string $reason): void {
    $page = opened(site().'/states.html')->page();
    $page->evaluate("document.getElementById('count').readOnly = true");

    expect(fn () => elementOf($page, $selector)->waitForElementState($state, ['timeout' => 500]))
        ->toThrow(TimeoutException::class, sprintf('The state `%s` of `%s` did not happen within 500 ms on %s/states.html: the element is %s.', $state, $selector, site(), $reason));
})->with([
    ['visible', '#intro span', 'not visible'],
    ['hidden', '#name', 'visible'],
    ['enabled', '#off', 'not enabled'],
    ['disabled', '#send', 'enabled'],
    ['editable', '#off', 'not enabled'],
    ['editable', '#count', 'not editable'],
]);

it('fails the wait for a state that Playwright does not have, or that the element cannot have', function (): void {
    $page = opened(site().'/states.html')->page();
    $moving = opened(site().'/elements.html')->page();

    expect(fn () => elementOf($page, '#name')->waitForElementState('checked'))
        ->toThrow(BrowserException::class, 'state: expected one of (visible|hidden|stable|enabled|disabled|editable)')
        ->and(fn () => elementOf($page, '#plain')->waitForElementState('editable'))
        ->toThrow(BrowserException::class, 'Element is not an <input>, <textarea>, <select> or [contenteditable] and does not have a role allowing [aria-readonly]')
        ->and(fn () => elementOf($moving, '#moving')->waitForElementState('stable', ['timeout' => 500]))
        ->toThrow(TimeoutException::class, 'the element is not stable');
});

it('taps an element with the options of Playwright, and names what receives the tap instead', function (): void {
    $page = opened(site().'/pointer.html', ['hasTouch' => true])->page();
    $page->evaluate(<<<'JS'
        window.taps = [];
        for (const type of ['touchstart', 'touchend', 'click']) {
            document.addEventListener(type, (event) => window.taps.push([type, event.target.id, event.shiftKey]), { capture: true });
        }
        document.addEventListener('touchstart', (event) => { window.point = [event.touches[0].clientX, event.touches[0].clientY]; }, { capture: true });
        JS);
    $target = elementOf($page, '#target');

    // A trial makes the checks and stops each event in the page.
    $target->tap(['trial' => true]);

    expect($page->evaluate('window.taps'))->toBe([]);

    // A position counts from the padding box, inside the border of 10 pixels.
    $target->tap(['modifiers' => ['Shift'], 'position' => ['x' => 5, 'y' => 7]]);
    $page->waitForFunction("window.taps.some(([type]) => type === 'click')");

    expect($page->evaluate('window.taps.slice(0, 2)'))->toBe([['touchstart', 'target', true], ['touchend', 'target', true]])
        ->and($page->evaluate('window.point'))->toBe([25, 27])
        ->and(fn () => elementOf($page, '#covered')->tap(['timeout' => 500]))
        ->toThrow(TimeoutException::class, 'The tap on `#covered` did not happen within 500 ms on '.site().'/pointer.html: <span id="cover"> receives the tap instead.')
        ->and(fn () => elementOf($page, '#inert')->tap(['timeout' => 500]))
        ->toThrow(TimeoutException::class, 'The tap on `#inert` did not happen within 500 ms on '.site().'/pointer.html: the element is not enabled.')
        ->and(fn () => $target->tap(['timeout' => -1]))
        ->toThrow(TimeoutException::class, 'The tap on `#target` did not happen within -1 ms on '.site().'/pointer.html.')
        ->and(fn () => $target->tap(['modifiers' => 'Shift']))->toThrow(BrowserException::class, 'modifiers: expected array, got string');
});

it('takes a picture of an element in base64, with the options of Playwright', function (): void {
    $page = opened(site().'/screenshot.html', ['deviceScaleFactor' => 2])->page();
    $page->evaluate("document.body.insertAdjacentHTML('afterbegin', '<div id=\"clear\" style=\"width: 20px; height: 20px\"></div>')");

    $box = elementOf($page, '#box');
    $clear = elementOf($page, '#clear');
    $alpha = static fn (string $picture): int => imagecolorat(imageOf($picture), 5, 5) >> 24 & 0x7F;
    $animated = elementOf($page, '#animated');

    expect(pictureOf($box->screenshot()))->toBe([400, 200, 'image/png'])
        ->and(pixel(imageOf($box->screenshot()), 10, 10))->toBe('#0000ff')
        ->and(pictureOf($box->screenshot(['scale' => 'css', 'type' => 'jpeg'])))->toBe([200, 100, 'image/jpeg'])
        ->and(pictureOf($box->screenshot(['type' => 'webp'])))->toBe([400, 200, 'image/webp'])
        ->and($box->screenshot(['type' => 'webp', 'quality' => 50]))->not->toBe($box->screenshot(['type' => 'webp']))
        ->and(pixel(imageOf($box->screenshot(['style' => '#box { background: #00ff00 !important; }'])), 10, 10))->toBe('#00ff00')
        ->and($page->evaluate("document.querySelectorAll('style').length"))->toBe(1)
        // Opaque is 0 in GD, transparent 127.
        ->and($alpha($clear->screenshot()))->toBe(0)
        ->and($alpha($clear->screenshot(['omitBackground' => true])))->toBe(127)
        ->and($alpha($clear->screenshot()))->toBe(0)
        ->and(pixel(imageOf($animated->screenshot(['animations' => 'disabled'])), 10, 10))->toBe('#0000ff');
});

it('puts the style of a picture into each open shadow root, and shows the caret when it is asked to', function (): void {
    $page = opened(site().'/screenshot.html')->page();
    $page->evaluate("(() => { const host = document.createElement('div'); document.body.prepend(host); host.attachShadow({ mode: 'open' }).innerHTML = '<p id=\"inside\" style=\"margin: 0; width: 20px; height: 20px\"></p>'; })()");
    // The styles that a picture adds to the document, each as its text.
    $page->evaluate('window.added = []; new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach((node) => window.added.push(node.textContent)))).observe(document.documentElement, { childList: true })');

    $picture = elementOf($page, '#inside')->screenshot(['style' => '#inside { background: #ff0000; }', 'caret' => 'initial']);

    expect(pixel(imageOf($picture), 5, 5))->toBe('#ff0000')
        ->and($page->evaluate('window.added'))->toBe(['#inside { background: #ff0000; }']);
});

it('ends each finite animation for a picture with disabled animations: in a shadow root, of an element that shows during the wait, but not one that stands still', function (): void {
    $page = opened(site().'/screenshot.html')->page();
    $page->evaluate("(() => { const host = document.createElement('div'); document.body.prepend(host); host.attachShadow({ mode: 'open' }).innerHTML = '<style>@keyframes turn { to { background: #0000ff; } } p { margin: 0; width: 20px; height: 20px; background: #ff0000; animation: turn 60s linear forwards; }</style><p id=\"inside\"></p>'; })()");
    $page->evaluate("document.getElementById('box').animate([{ opacity: 1 }, { opacity: 1 }], 1000).playbackRate = 0");

    $inside = elementOf($page, '#inside')->screenshot(['animations' => 'disabled']);
    $page->evaluate("(() => { const late = document.getElementById('late'); late.style.animation = 'turn 60s linear forwards'; setTimeout(() => { late.style.display = 'block'; }, 300); })()");
    $late = elementOf($page, '#late')->screenshot(['animations' => 'disabled']);

    expect(pixel(imageOf($inside), 5, 5))->toBe('#0000ff')
        ->and(pixel(imageOf($late), 5, 5))->toBe('#0000ff');
});

it('covers each element of the masks of a picture, in the frame that the mask names', function (): void {
    $page = framesPage()->page();
    $plain = elementOf($page, '#plain');
    $same = elementOf($page, '#same');
    $cross = elementOf($page, '#cross');
    $frame = $page->locator('#same')->innerFrame();

    // Inside the border of 7, the padding of 5 and the 4 pixels of the body of the frame.
    expect(pixel(imageOf($same->screenshot(['mask' => [['frame' => $frame, 'selector' => 'p']]])), 100, 20))->toBe('#ff00ff')
        ->and(pixel(imageOf($cross->screenshot(['mask' => [['frame' => $cross->contentFrame(), 'selector' => 'p']], 'maskColor' => '#00ffff'])), 100, 20))->toBe('#00ffff')
        ->and(pixel(imageOf($plain->screenshot(['mask' => [['frame' => get_object_vars($plain->ownerFrame() ?? new stdClass), 'selector' => 'div']]])), 300, 5))->toBe('#ff00ff')
        ->and(pixel(imageOf($same->screenshot()), 100, 20))->toBe('#ffffff')
        ->and($page->evaluate("document.querySelectorAll('x-pw-glass').length"))->toBe(0)
        ->and(fn (): string => $plain->screenshot(['mask' => [['selector' => 'div']]]))->toThrow(BrowserException::class, 'mask[0].frame: expected guid for Frame')
        ->and(fn (): string => $plain->screenshot(['mask' => [['frame' => ['guid' => 'frame@none'], 'selector' => 'div']]]))->toThrow(BrowserException::class, 'mask[0].frame: no object with guid frame@none');
});

it('taps, takes a picture and keeps a value inside an iframe', function (string $iframe, string $name): void {
    Chromium::addArguments('--site-per-process');
    $page = opened(site().'/frames.html', ['deviceScaleFactor' => 1, 'hasTouch' => true])->page();
    $frame = $page->locator($iframe)->innerFrame();
    assert($frame instanceof Frame);
    $inside = $page->inFrame($frame);
    $button = elementOf($inside, '#button');
    // Right after the load, Chrome can still give a touch in a frame of another site to its iframe,
    // and as in 5.3.0 a tap without an event counts as done.
    $tapped = within(5, static function () use ($inside, $button): bool {
        $button->tap();

        return $inside->evaluate("window.events.includes('click false')") === true;
    });
    // On whole pixels: in its line, the element starts at a fraction of one.
    $inside->evaluate("document.getElementById('source').style.cssText = 'position: absolute; left: 100px; top: 100px'");

    $picture = elementOf($page, $iframe.' >> internal:control=enter-frame >> #source')->screenshot();

    expect($tapped)->toBeTrue()
        ->and(pictureOf($picture))->toBe([60, 30, 'image/png'])
        ->and(pixel(imageOf($picture), 50, 25))->toBe('#cc3333')
        ->and($inside->evaluateHandle('document.getElementById("name").dataset')->evaluate('(data) => data.name'))->toBe($name);
})->with([
    'of the same site' => ['#same', 'same'],
    'of another site' => ['#cross', 'cross'],
]);

it('fails a picture of an element with a wrong option, or of one that stays hidden', function (): void {
    $page = opened(site().'/screenshot.html')->page();
    $box = elementOf($page, '#box');

    expect(fn (): string => $box->screenshot(['type' => 'gif']))->toThrow(BrowserException::class, 'type: expected one of (png|jpeg|webp)')
        ->and(fn (): string => $box->screenshot(['quality' => 50]))->toThrow(BrowserException::class, 'options.quality is unsupported for the png screenshots')
        ->and(fn (): string => $box->screenshot(['type' => 'jpeg', 'quality' => 101]))->toThrow(BrowserException::class, 'Expected options.quality to be between 0 and 100 (inclusive), got 101')
        ->and(fn (): string => elementOf($page, '#late')->screenshot(['timeout' => 500]))
        ->toThrow(TimeoutException::class, 'The screenshot of `#late` did not happen within 500 ms on '.site().'/screenshot.html: the element is not visible.');
});

it('gives the frame in an iframe and the frame that holds an element, each by its guid', function (): void {
    $page = framesPage()->page();
    $main = elementOf($page, '#plain')->ownerFrame();

    foreach (['#same', '#cross'] as $selector) {
        $iframe = elementOf($page, $selector);
        $inside = elementOf($page, $selector.' >> internal:control=enter-frame >> #name');

        expect($iframe->contentFrame())->toEqual($inside->ownerFrame())->not->toBeNull()
            ->and($iframe->ownerFrame())->toEqual($main)->not->toEqual($inside->ownerFrame());
    }

    expect($main)->toHaveProperty('guid')
        ->and(elementOf($page, '#plain')->contentFrame())->toBeNull()
        ->and(elementOf($page, 'html')->contentFrame())->toBeNull();
});

it('keeps a value in the page as a handle, and evaluates with it', function (): void {
    $page = opened(site().'/index.html')->page();
    $kept = $page->evaluateHandle('window.kept = { count: 1 }');
    $page->evaluate('window.kept.count = 2');
    $number = $page->evaluateHandle('async (value) => value + 1', 41);

    expect($kept->jsonValue())->toBe(['count' => 2])
        ->and($kept->evaluate('(value, more) => value.count + more', 3))->toBe(5)
        ->and($kept->evaluate('function (value) { return value === window.kept; }'))->toBeTrue()
        ->and($kept->evaluate('1 + 1'))->toBe(2)
        ->and($number->jsonValue())->toBe(42)
        ->and($number->guid())->not->toBe($kept->guid())
        ->and($page->evaluateHandle('document.querySelector("h1")')->evaluate('(heading) => heading.textContent'))->toBe('Hello')
        ->and(fn (): mixed => $kept->evaluate('() => { throw new Error("no"); }'))
        ->toThrow(BrowserException::class, 'The script failed on '.site().'/index.html: Error: no')
        ->and(fn (): mixed => $page->evaluateHandle('nothing.here'))
        ->toThrow(BrowserException::class, 'The script failed on '.site().'/index.html: ReferenceError: nothing is not defined');
});

it('gives a function its argument with the type of 5.3.0', function (mixed $argument, string $inPage): void {
    $page = opened(site().'/index.html')->page();
    $read = '(value) => typeof value + " " + (typeof value === "object" ? (value instanceof Date ? value.toISOString() : JSON.stringify(value)) : String(value))';

    expect($page->evaluateHandle($read, $argument)->jsonValue())->toBe($inPage);
})->with([
    'null' => [null, 'object null'],
    'a boolean' => [true, 'boolean true'],
    'an integer' => [7, 'number 7'],
    'an integer beyond 2^53' => [PHP_INT_MAX, 'bigint 9223372036854775807'],
    'a float' => [1.5, 'number 1.5'],
    'NaN' => [NAN, 'number NaN'],
    'the infinity' => [INF, 'number Infinity'],
    'the negative infinity' => [-INF, 'number -Infinity'],
    'a string' => ["a \"b\"\n</script>", "string a \"b\"\n</script>"],
    'a list' => [[1, ['b']], 'object [1,["b"]]'],
    // 5.3.0 loses the key `__proto__`.
    'an array with keys' => [['a' => 1, '__proto__' => 2], 'object {"a":1,"__proto__":2}'],
    'an empty array' => [[], 'object {}'],
    'an object' => [(object) ['a' => null], 'object {"a":null}'],
    'a date' => [new DateTimeImmutable('2026-01-02T03:04:05+00:00'), 'object 2026-01-02T03:04:05.000Z'],
]);

it('gives the value of a handle as a string', function (string $script, string $string): void {
    expect(opened(site().'/index.html')->page()->evaluateHandle($script)->toString())->toBe($string);
})->with([
    'a string' => ['"text"', 'text'],
    'a number' => ['4.5', '4.5'],
    'null' => ['null', ''],
    'an array' => ['[1, "ä/b"]', '[1,"ä/b"]'],
    'an object' => ['({ a: { b: true } })', '{"a":{"b":true}}'],
    'a node' => ['document.body', 'ref: <Node>'],
]);

it('fails each call on a handle after dispose()', function (): void {
    $handle = opened(site().'/index.html')->page()->evaluateHandle('1');
    $handle->dispose();

    $disposed = 'JSHandle is disposed!';

    expect(fn (): mixed => $handle->jsonValue())->toThrow(BrowserException::class, $disposed)
        ->and(fn (): mixed => $handle->evaluate('1'))->toThrow(BrowserException::class, $disposed)
        ->and(fn () => $handle->dispose())->toThrow(BrowserException::class, $disposed);
});

it('drops the object of a handle without a wait for a page that is busy, as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    $handle = $page->evaluateHandle('({ a: 1 })');
    $page->evaluate('setTimeout(() => { const end = Date.now() + 1500; while (Date.now() < end); }, 0)');
    usleep(100_000);
    $start = hrtime(true);
    $handle->dispose();

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(1_000)
        ->and(fn (): mixed => $handle->jsonValue())->toThrow(BrowserException::class, 'JSHandle is disposed!');
});

it('keeps the value of a primitive after a navigation, and fails each other call on a handle', function (): void {
    $page = opened(site().'/index.html')->page();
    $number = $page->evaluateHandle('2');
    $object = $page->evaluateHandle('({ a: 1 })');
    $page->goto(site().'/second.html');
    $gone = 'Execution context was destroyed, most likely because of a navigation. The page is at '.site().'/second.html.';

    expect($number->jsonValue())->toBe(2)
        ->and($number->toString())->toBe('2')
        ->and(fn (): mixed => $number->evaluate('(value) => value'))->toThrow(BrowserException::class, $gone)
        ->and(fn (): mixed => $object->jsonValue())->toThrow(BrowserException::class, $gone);

    // As in Playwright, the first `dispose()` passes: the page holds nothing any more, or is closed.
    $object->dispose();
    $page->close();
    $number->dispose();
});

it('waits until an expression or a function is true, also across a navigation', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->evaluate('setTimeout(() => { window.count = 3; }, 200)');

    expect($page->waitForFunction('(count) => window.count === count', 3))->toBe($page)
        ->and($page->evaluate('window.count'))->toBe(3);

    $page->evaluate("setTimeout(() => { location.href = '/second.html'; }, 200)");
    $page->waitForFunction("document.title === 'Second'");

    expect($page->title())->toBe('Second');
});

it('fails the wait for a function at its error, and at the timeout', function (): void {
    $page = opened(site().'/index.html')->page();
    Playwright::setTimeout(500);

    expect(fn (): Page => $page->waitForFunction('() => { throw new Error("no"); }'))
        ->toThrow(BrowserException::class, 'The script failed on '.site().'/index.html: Error: no')
        ->and(fn (): Page => $page->waitForFunction('() => { window.checks = (window.checks || 0) + 1; return false; }'))
        ->toThrow(TimeoutException::class, 'The wait for the function did not happen within 500 ms on '.site().'/index.html.')
        ->and($page->evaluate('window.checks'))->toBeGreaterThan(1);
});

it('waits for the element of a selector in a state, and gives it', function (): void {
    $page = opened(site().'/states.html')->page();
    $page->evaluate("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<p id=\"late\">Late</p>'), 200)");

    expect($page->waitForSelector('#late')?->textContent())->toBe('Late')
        ->and($page->waitForSelector('#intro span', ['state' => 'attached'])?->textContent())->toBe('!')
        ->and($page->waitForSelector('#intro span', ['state' => 'hidden']))->toBeInstanceOf(Element::class)
        ->and($page->waitForSelector('#missing', ['state' => 'hidden']))->toBeNull();

    $page->evaluate("setTimeout(() => document.getElementById('late').remove(), 200)");

    expect($page->waitForSelector('#late', ['state' => 'detached']))->toBeNull();
});

it('names why the element of a selector is not in the state', function (string $selector, string $state, string $reason): void {
    $page = opened(site().'/states.html')->page();

    expect(fn (): ?Element => $page->waitForSelector($selector, ['state' => $state, 'timeout' => 500]))
        ->toThrow(TimeoutException::class, sprintf('The state `%s` of `%s` did not happen within 500 ms on %s/states.html: %s.', $state, $selector, site(), $reason));
})->with([
    ['#missing', 'visible', 'no element matches'],
    ['#intro span', 'visible', 'the element is not visible'],
    ['#name', 'hidden', 'the element is visible'],
    ['#name', 'detached', 'the element is attached'],
]);

it('fails the wait for a selector at once with more than one match, or with a state that Playwright does not have', function (): void {
    $page = opened(site().'/states.html')->page();

    expect(fn (): ?Element => $page->waitForSelector('.field'))
        ->toThrow(BrowserException::class, 'The selector `.field` matches 2 elements on '.site().'/states.html; a strict locator needs one.')
        ->and(fn (): ?Element => $page->waitForSelector('#name', ['state' => 'enabled']))
        ->toThrow(BrowserException::class, 'state: expected one of (attached|detached|visible|hidden)');
});
