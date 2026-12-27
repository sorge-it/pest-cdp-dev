<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Pest\Browser\Support\GuessLocator;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\Webpage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;

it('sees a visible text case-insensitively and with its white space normalized, also across elements', function (): void {
    visit(site().'/elements.html')
        ->assertSee('welcome TO the fixture')
        ->assertSee('Go on')
        ->assertDontSee('Hidden text')
        ->assertDontSee('Invisible text')
        ->assertDontSee('Not on the page');
});

it('sees and clicks a text without its zero-width spaces and soft hyphens, as Playwright', function (): void {
    $page = visit(site().'/elements.html');
    $page->script("document.body.insertAdjacentHTML('beforeend', '<p>Silben&shy;trennung</p><p>Zero\u{200B}width</p><button onclick=\"window.sent = true\">Ab&shy;senden</button>')");

    expect($page->assertSee('Silbentrennung')->assertSee('Zerowidth')->click('Absenden')->script('window.sent'))->toBeTrue();
});

it('fails to see a text that is hidden, and names the text and the page', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertSee('Hidden text'))))
        ->toBe('Expected to see text [Hidden text] on the page initially with the url ['.site().'/elements.html], but it was not found or not visible.')
        ->and(withoutPicture(failure(fn (): mixed => $page->assertDontSee('go on'))))
        ->toBe('Expected not to see text [go on] on the page initially with the url ['.site().'/elements.html], but it was found.');
});

it('waits for a text that comes after the load', function (): void {
    $page = visit(site().'/elements.html');

    expect($page->script("document.body.innerText.includes('Arrived late')"))->toBeFalse()
        ->and($page->assertSee('Arrived late')->script("document.body.innerText.includes('Arrived late')"))->toBeTrue();
});

it('waits with waitForText() as with assertSee(), with the deprecation of 5.3.0', function (): void {
    $page = visit(site().'/elements.html');
    $deprecations = deprecations(static fn (): mixed => $page->waitForText('Arrived late'));

    expect($page->script("document.body.innerText.includes('Arrived late')"))->toBeTrue()
        ->and(array_values(array_unique($deprecations)))->toBe(['Method '.Webpage::class.'::waitForText() is deprecated, Use `assertSee` instead.']);
});

it('clicks an element by its whole text once, and by CSS', function (): void {
    // The paragraph that comes late moves the button; a click before it can miss.
    $page = visit(site().'/elements.html')->assertSee('Arrived late')->click('Go on')->click('#far');

    expect($page->script('[window.clicks, window.farClicked, scrollY > 0]'))->toBe([1, true, true]);
});

it('presses a button by its whole text and by CSS, as click() does in pest-plugin-browser', function (): void {
    $page = visit(site().'/elements.html')->assertSee('Arrived late')->press('Go on')->press('#go');

    expect($page->script('window.clicks'))->toBe(2);
});

it('clicks the first element of a text, which is not strict, but fails a CSS selector of two before it scrolls', function (): void {
    $page = visit(site().'/elements.html')->click('twice');
    Playwright::setTimeout(500);
    // Two matches below the viewport: a strict click fails before it scrolls to the first.
    $page->script("document.body.insertAdjacentHTML('beforeend', '<span class=\"below\">below</span><span class=\"below\">below</span>')");

    expect($page->script('window.twice'))->toBe('first')
        ->and(withoutPicture(failure(fn (): mixed => $page->click('.twice'))))
        ->toBe('The selector `.twice` matches 2 elements on '.site().'/elements.html; a strict locator needs one.')
        ->and(withoutPicture(failure(fn (): mixed => $page->click('.below'))))
        ->toBe('The selector `.below` matches 2 elements on '.site().'/elements.html; a strict locator needs one.')
        ->and($page->script('scrollY'))->toBe(0);
});

it('waits until an element can take the click, and names why it could not', function (string $selector, string $reason, string $flag): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->click($selector))))
        ->toBe(sprintf('The click on `%s` did not happen within 500 ms on %s/elements.html: %s. %s', $selector, site(), $reason, TimeoutException::RAISE))
        ->and($page->script("window.{$flag} ?? false"))->toBeFalse();
})->with([
    'disabled' => ['button[disabled]', 'the element is not enabled', 'disabledClicked'],
    'covered' => ['#covered', '<span id="cover"> receives the click instead', 'coveredClicked'],
    'moving' => ['#moving', 'the element is not stable', 'movingClicked'],
    'hidden' => ['p[style="display: none"]', 'the element is not visible', 'none'],
    'missing' => ['#missing', 'no element matches', 'none'],
]);

it('waits for a button in an element with aria-disabled, as Playwright does', function (): void {
    $page = opened(site().'/elements.html');
    $page->script("document.body.insertAdjacentHTML('beforeend', '<div aria-disabled=\"true\"><p><span><button id=\"aria-off\" onclick=\"window.ariaClicked = true\">Off</button></span></p></div>')");
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->click('#aria-off'))))
        ->toBe(sprintf('The click on `#aria-off` did not happen within 500 ms on %s/elements.html: the element is not enabled. %s', site(), TimeoutException::RAISE))
        ->and($page->script('window.ariaClicked ?? false'))->toBeFalse();

    // As Playwright, a click checks the button around a span and the field of a label.
    $page->script("document.body.insertAdjacentHTML('beforeend', '<button disabled><span id=\"in-disabled\">In</span></button><label id=\"off-label\">Off <input disabled></label>')");

    foreach (['#in-disabled', '#off-label'] as $selector) {
        expect(withoutPicture(failure(fn (): mixed => $page->click($selector))))
            ->toBe(sprintf('The click on `%s` did not happen within 500 ms on %s/elements.html: the element is not enabled. %s', $selector, site(), TimeoutException::RAISE));
    }

    // Once the attribute goes, the waiting click happens.
    Playwright::setTimeout(2000);
    $page->script("setTimeout(() => document.querySelector('[aria-disabled]').removeAttribute('aria-disabled'), 200)");
    $page->click('#aria-off');

    expect($page->script('window.ariaClicked ?? false'))->toBeTrue();
});

it('clicks, fills and selects under aria-disabled where the role does not take it or a nearer one is false, as Playwright does', function (): void {
    $page = opened(site().'/elements.html');
    $page->script(<<<'JS'
        document.body.insertAdjacentHTML('beforeend', '<div aria-disabled="true"><span id="aria-span" onclick="window.spanClicked = true">Span</span>'
            + '<div aria-disabled="false"><input id="aria-field"><select id="aria-select"><option>a</option><option>b</option></select></div></div>');
        JS);

    expect($page->click('#aria-span')->fill('#aria-field', 'on')->select('#aria-select', 'b')->script("[window.spanClicked ?? false, document.getElementById('aria-field').value, document.getElementById('aria-select').value]"))
        ->toBe([true, 'on', 'b']);
});

it('names the whole text that no element has when a click by text waits until the timeout', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    // `Go` is a part of the text of the button `Go on`.
    expect(withoutPicture(failure(fn (): mixed => $page->click('Go'))))
        ->toBe('The click on `internal:text="Go"s` did not happen within 500 ms on '.site().'/elements.html: no element has this whole text. '.TimeoutException::RAISE);
});

it('names the wait and the reason of the last answer when the check pending at the timeout gets its answer too late', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);
    $checks = 0;
    // The browser answers the first check of the click, and the next one too late, as on a busy host.
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use (&$checks): ?array {
        $expression = data_get($call, 'params.expression');

        return is_string($expression) && str_contains($expression, ', "point", ') && ++$checks > 1 ? null : $message;
    });

    try {
        $message = failure(fn (): mixed => $page->click('Go'));
    } finally {
        $restore();
    }

    expect($message)->toBe('The click on `internal:text="Go"s` did not happen within 500 ms on '.site().'/elements.html: no element has this whole text. '.TimeoutException::RAISE)
        ->and($checks)->toBe(2);
});

it('stops a click whose events reach an element that came between the check and the click, and clicks again', function (): void {
    $page = visit(site().'/index.html');
    // The move of the mouse to the button before the press puts a cover over it, for 200 ms. The
    // move that Chromium on Linux makes by itself after a change of the layout reaches no button.
    $page->script(<<<'JS'
        document.body.insertAdjacentHTML('beforeend', '<button id="target" style="position: fixed; top: 10px; left: 10px; width: 100px; height: 40px" onclick="window.targetClicks = (window.targetClicks || 0) + 1">Target</button>');
        let covered = false;
        document.addEventListener('mousemove', (event) => {
            if (covered || event.target.id !== 'target') return;
            covered = window.covered = true;
            const cover = Object.assign(document.createElement('div'), { id: 'late-cover' });
            cover.style.cssText = 'position: fixed; top: 0; left: 0; width: 300px; height: 100px; z-index: 9';
            cover.onclick = () => { window.coverClicks = (window.coverClicks || 0) + 1; };
            document.body.append(cover);
            setTimeout(() => cover.remove(), 200);
        });
        JS);

    $page->click('#target');

    expect($page->script('[window.targetClicks ?? 0, window.coverClicks ?? 0, window.covered ?? false]'))->toBe([1, 0, true]);
});

it('counts a click whose check after it finds the document gone, as Playwright does', function (): void {
    // The page opens at its first call, and with it the browser whose connection the test forges.
    // The paragraph that comes late moves the button, and the forged check does not see a miss.
    $page = visit(site().'/elements.html');
    $page->assertSee('Arrived late');

    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call): array {
        // The answer to the check of the hit target after the click, as when the click left the document.
        $expression = data_get($call, 'params.expression');

        return is_string($expression) && str_contains($expression, ', "hit", ')
            ? ['id' => $message['id'], 'error' => ['code' => -32000, 'message' => 'Inspected target navigated or closed']]
            : $message;
    });

    try {
        $page->click('#go');
    } finally {
        $restore();
    }

    expect($page->script('window.clicks'))->toBe(1);
});

it('goes on with a wait whose check a navigation ends, or whose iframe the page removes, as Playwright does', function (): void {
    $page = opened(site().'/elements.html');
    $page->assertSee('Arrived late');
    $page->script(<<<'JS'
        (() => {
            const frame = document.createElement('iframe');
            document.body.append(frame);
            frame.contentDocument.body.innerHTML = '<button id="inside" onclick="parent.inside = true">Inside</button>';
        })()
        JS);
    /** @var list<string> $forged */
    $forged = [];
    // Once each: the error that Chrome gives when the document or the frame of the call is gone.
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use (&$forged): array {
        $expression = data_get($call, 'params.expression');
        $expression = is_string($expression) ? $expression : '';
        [$kind, $error] = match (true) {
            str_contains($expression, ', "point", ') => ['point', 'Inspected target navigated or closed'],
            str_contains($expression, ', "first visible", ') => ['state', 'Execution context was destroyed.'],
            str_contains($expression, '__cdpFrameOwners?.[') => ['owner', 'Cannot find context with specified id'],
            ($call['method'] ?? null) === 'DOM.describeNode' => ['node', 'Could not find object with given id'],
            ($call['method'] ?? null) === 'DOM.getFrameOwner' => ['frame', 'Frame with the given id was not found.'],
            default => [null, ''],
        };

        if ($kind === null || in_array($kind, $forged, true)) {
            return $message;
        }

        $forged[] = $kind;

        return [...array_intersect_key($message, ['id' => true, 'sessionId' => true]), 'error' => ['code' => -32000, 'message' => $error]];
    });

    try {
        $page->page()->locator('#go')->click();
        $page->page()->locator('#go')->waitFor();
        $first = $forged;
        $forged = [];
        $page->page()->locator('iframe >> internal:control=enter-frame >> #inside')->click();
    } finally {
        $restore();
    }

    expect($first)->toBe(['point', 'state', 'owner', 'node'])
        ->and($forged)->toEqualCanonicalizing(['owner', 'node', 'point', 'frame'])
        ->and($page->script('[window.clicks, window.inside]'))->toBe([1, true]);
});

it('clicks a button in a shadow root on an element that its slot shows, as Playwright does', function (): void {
    $page = opened(site().'/elements.html');
    $page->script(<<<'JS'
        (() => {
            document.body.innerHTML = '<div id="host"><span>Save</span></div>';
            const root = document.getElementById('host').attachShadow({ mode: 'open' });
            root.innerHTML = '<button><slot></slot></button>';
            root.querySelector('button').addEventListener('click', () => { window.saved = true; });
        })()
        JS);

    $page->page()->getByRole('button', ['name' => 'Save'])->click(['timeout' => 2_000]);

    expect($page->script('window.saved'))->toBeTrue();
});

it('names a selector for which the page gives no answer, and waits for a point to click', function (): void {
    // The paragraph that comes late moves the button; after it, the button stands still.
    $page = visit(site().'/elements.html')->assertSee('Arrived late');
    Playwright::setTimeout(500);
    $locator = $page->page()->locator('#go');
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message): array {
        $value = data_get($message, 'result.result.value');

        // An answer of the locator without a value, one without a count, and one with a match but no point.
        if (is_array($value) && array_keys($value) === ['count']) {
            Arr::set($message, 'result.result', ['type' => 'undefined']);
        } elseif (is_array($value) && array_keys($value) === ['count', 'visible']) {
            Arr::set($message, 'result.result.value', new stdClass);
        } elseif (is_array($value) && array_key_exists('x', $value)) {
            Arr::forget($message, 'result.result.value.x');
        }

        return $message;
    });

    try {
        expect(fn (): int => $locator->count())
            ->toThrow(BrowserException::class, 'The page '.site().'/elements.html gave no response for the selector `#go`.')
            ->and(fn (): bool => $locator->isAnyVisible())
            ->toThrow(BrowserException::class, 'The page '.site().'/elements.html gave no response for the selector `#go`.')
            ->and(fn () => $locator->click())
            ->toThrow(TimeoutException::class, 'The click on `#go` did not happen within 500 ms on '.site().'/elements.html. '.TimeoutException::RAISE);
    } finally {
        $restore();
    }

    expect($page->script('window.clicks ?? 0'))->toBe(0);
});

it('finds an element by its test id, and one by its value with CSS, its id or its name, as pest-plugin-browser does', function (): void {
    $page = visit(site().'/elements.html');
    $page->script("document.body.insertAdjacentHTML('beforeend', '<button data-testid=\"save\">Save</button><p data-test=\"note\">Note</p><input name=\"choice\" value=\"a\"><input name=\"choice\" value=\"b\"><input id=\"pick\" value=\"c\">')");
    $page->assertVisible('@save')->assertVisible('@note');

    $guess = new GuessLocator($page->page());

    expect($guess->for('#pick', 'c')->count())->toBe(1)
        ->and($guess->for('pick', 'c')->count())->toBe(1)
        ->and($guess->for('choice', 'b')->count())->toBe(1)
        ->and(fn (): Locator => $guess->for('choice', 'z'))
        ->toThrow(ExpectationFailedException::class, 'Selector [choice] does not match any element.');
});

it('lets a label hand the click to its input, and a click of the page itself pass, once each', function (): void {
    $page = opened(site().'/index.html');
    Playwright::setTimeout(1_000);
    // The first move of the mouse clicks another button through the page, before the first
    // trusted event of the click.
    $page->script(<<<'JS'
        document.body.insertAdjacentHTML('beforeend', '<input type="checkbox" id="remember"><label for="remember"><span>Remember me</span></label>'
            + '<button id="trigger" onclick="window.triggers = (window.triggers || 0) + 1">Trigger</button>'
            + '<button id="other" onclick="window.others = (window.others || 0) + 1">Other</button>');
        let moved = false;
        document.addEventListener('mousemove', () => { if (!moved) { moved = true; document.getElementById('other').click(); } });
        JS);

    $page->click('#trigger')->click('Remember me');

    expect($page->script("[document.getElementById('remember').checked, window.triggers ?? 0, window.others ?? 0]"))->toBe([true, 1, 1]);
});

it('reports a failed wait of a click as a timeout of the browser', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    try {
        $page->click('#missing');
        $this->fail('The click did not fail.');
    } catch (ExpectationFailedException $expectationFailedException) {
        expect($expectationFailedException->getPrevious())->toBeInstanceOf(TimeoutException::class);
    }
});

it('fails a click on a page that its mousedown blocks within one timeout, and names the call of the click', function (string $style): void {
    Playwright::setTimeout(2_000);
    $page = visit(site().'/index.html');
    // Hidden first, the button gives an earlier attempt the reason "not visible", which no longer
    // holds when the click itself gets no answer.
    $page->script(sprintf(<<<'JS'
        document.body.insertAdjacentHTML('beforeend', '<button id="busy" style="%s" onmousedown="const end = Date.now() + 5000; while (Date.now() < end);">Busy</button>');
        setTimeout(() => document.getElementById('busy').style.display = '', 300);
        JS, $style));
    $start = hrtime(true);

    $message = failure(fn (): mixed => $page->click('#busy'));

    // A click that also waits for the end of its interceptor takes 4000 ms.
    expect($message)->toBe('The browser did not respond to Input.dispatchMouseEvent within 2000 ms on '.site().'/index.html.')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(3_300)
        ->and(failureScreenshot())->toBeNull();
})->with(['visible' => [''], 'visible after 300 ms' => ['display: none']]);

it('follows a link it clicks, and asserts the path of the new page', function (): void {
    visit(site().'/elements.html')
        ->click('Next page')
        ->assertPathIs('/second.html')
        ->assertPathIs('/sec*')
        ->assertSee('The second page');
});

it('fails for another path, and names both', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertPathIs('/second.html')))
        ->toStartWith('Actual path [/elements.html] does not equal expected path [/second.html].');
});

it('reads an attribute by CSS, by name and by id, also of an element that the page adds later', function (): void {
    $page = visit(site().'/elements.html')
        ->assertAttribute('input[name="title"]', 'readonly', 'readonly')
        ->assertAttribute('title', 'value', 'Imprint')
        ->assertAttribute('second', 'id', 'second')
        ->assertAttributeMissing('input[name="free"]', 'readonly')
        ->assertAttributeMissing('free', 'readonly');

    // Found by its id or name at a later check of the wait, as the original guesses again.
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<input id=\"late-title\" title=\"Late\">'), 300)");
    $page->assertAttribute('late-title', 'title', 'Late');

    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<input name=\"later-free\">'), 300)");
    $page->assertAttributeMissing('later-free', 'readonly');
});

it('fails for an attribute of another value or a missing one, and names it', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertAttribute('title', 'value', 'Other')))
        ->toStartWith('Expected element [title] to have attribute [value] with value [Other] on the page initially with the url ['.site().'/elements.html], but found [Imprint].')
        ->and(failure(fn (): mixed => $page->assertAttributeMissing('title', 'readonly')))
        ->toStartWith('Expected element [title] not to have attribute [readonly] on the page initially with the url ['.site().'/elements.html], but it had value [readonly].')
        ->and(withoutPicture(failure(fn (): mixed => $page->assertAttribute('#missing', 'id', 'missing'))))
        ->toBe('Reading the attribute id of `#missing` did not happen within 500 ms on '.site().'/elements.html: no element matches. '.TimeoutException::RAISE)
        ->and(withoutPicture(failure(fn (): mixed => $page->assertAttribute('nowhere', 'id', 'nowhere'))))
        ->toBe('Reading the attribute id of `[id="nowhere"] or [name="nowhere"] or internal:text="nowhere"s` did not happen within 500 ms on '.site().'/elements.html: no element has this id, name or whole text. '.TimeoutException::RAISE);
});

it('asserts that an element is visible or missing, at once, and counts no match as missing', function (): void {
    visit(site().'/elements.html')
        ->assertVisible('#go')
        ->assertVisible('Go on')
        ->assertMissing('p[style="display: none"]')
        ->assertMissing('p[style="visibility: hidden"]')
        ->assertMissing('#nothing');
});

it('reads a tag name as a text, as pest-plugin-browser does, so assertMissing() passes for a button the page shows', function (): void {
    visit(site().'/elements.html')
        ->assertVisible('#go')
        ->assertMissing('button');
});

it('fails for an element that is not as asserted, and a CSS selector of two', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertVisible('#nothing')))
        ->toStartWith('Expected element [#nothing] to be visible on the page initially with the url ['.site().'/elements.html], but it was not.')
        ->and(failure(fn (): mixed => $page->assertMissing('#go')))
        ->toStartWith('Expected element [#go] not to be visible on the page initially with the url ['.site().'/elements.html], but it was.')
        ->and(withoutPicture(failure(fn (): mixed => $page->assertVisible('.twice'))))
        ->toBe('The selector `.twice` matches 2 elements on '.site().'/elements.html; a strict locator needs one.');
});

it('takes the match at the index of `>> nth=N`, from the end when negative, without a strict check', function (): void {
    $page = visit(site().'/elements.html')
        ->assertVisible('.twice >> nth=0')
        ->assertMissing('.twice >> nth=2')
        ->assertMissing('.twice >> nth=-3')
        ->click('.twice >> nth=1');

    expect($page->script('window.twice'))->toBe('second');

    $page->click('.twice>>nth=-2');

    expect($page->script('window.twice'))->toBe('first');

    $page->page()->locator('internal:text="twice"s >> nth=-1')->click();

    expect($page->script('window.twice'))->toBe('second');
});

it('waits for the match at the index of `>> nth=N`, and names the selector at the timeout', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->click('.twice >> nth=2'))))
        ->toBe('The click on `.twice >> nth=2` did not happen within 500 ms on '.site().'/elements.html: no element matches. '.TimeoutException::RAISE);
});

it('presses keys on the element it focuses, with the key code of each', function (): void {
    $page = visit(site().'/elements.html');
    // The key code of a letter is the one of its capital, and `@` the key of `2`, as on a US keyboard.
    $page->script("document.addEventListener('keydown', (event) => { window.codes = [...(window.codes || []), event.keyCode]; })");
    $page->keys('#first', 'Tab')
        ->keys('html > body', ['Escape', 'a', '7', '@', 'F1']);

    expect($page->script('[document.activeElement.id, window.keys, window.codes]'))->toBe(['second', ['Tab', 'Escape', 'a', '7', '@', 'F1'], [9, 27, 65, 55, 50, 112]]);
});

it('types a text into a field with one key for each item of the array, such as from str_split()', function (): void {
    $page = visit(site().'/elements.html');
    // The field keeps the focus between the keys, so the caret stays after each key and does not go
    // back to the start, also in a second call.
    expect($page->keys('#first', str_split('Ada Lovelace 7'))->script("document.getElementById('first').value"))->toBe('Ada Lovelace 7')
        ->and($page->keys('#first', ['x'])->script("document.getElementById('first').value"))->toBe('Ada Lovelace 7x');
});

it('submits the form of a field on Enter, as a typed carriage return does', function (): void {
    $page = visit(site().'/elements.html');
    $page->script("document.body.insertAdjacentHTML('beforeend', '<form onsubmit=\"window.submitted = true; return false\"><input id=\"field\"></form>')");

    expect($page->keys('#field', 'Enter')->script('window.submitted ?? false'))->toBeTrue();
});

it('names the wait of a key whose check got no answer, without the reason of the key before it', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(1_000);
    // The field comes after 300 ms, so the first key waits for it. The keyup takes the focus away;
    // the focus for the second key blocks the page.
    $page->script(<<<'JS'
        setTimeout(() => {
            document.body.insertAdjacentHTML('beforeend', '<input id="late">');
            const field = document.getElementById('late');
            field.addEventListener('keyup', () => { window.pressed = true; field.blur(); });
            field.addEventListener('focus', () => { if (window.pressed) { const end = Date.now() + 3000; while (Date.now() < end); } });
        }, 300);
        JS);

    expect(failure(fn (): mixed => $page->keys('#late', ['a', 'b'])))->toBe('The press of b on `#late` did not happen within 1000 ms on '.site().'/elements.html. '.TimeoutException::RAISE);
});

it('names the wait of a click whose check got no answer before the timeout, as Playwright does', function (): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(1_000);
    // After 300 ms the page blocks its main thread longer than the timeout, and with it each check.
    $page->script('setTimeout(() => { const end = Date.now() + 3000; while (Date.now() < end); }, 300)');

    expect(failure(fn (): mixed => $page->click('p[style="display: none"]')))
        ->toStartWith('The click on `p[style="display: none"]` did not happen within 1000 ms on '.site().'/elements.html')
        ->toEndWith(TimeoutException::RAISE)
        ->and(failureScreenshot())->toBeNull();
});

it('refuses a word or a character without a key of the US layout as no key, and names fill()', function (string $key): void {
    expect(fn (): mixed => visit(site().'/elements.html')->keys('#first', $key))
        ->toThrow(InvalidArgumentException::class, "`{$key}` is not a key: keys() and Locator::press() take a key, such as `Enter` or `Shift+Tab`; keys() also takes an array of keys; fill() and type() take a text.");
})->with(['a word' => 'Ada', 'a character' => 'é']);

it('sees a text with >> or :visible in it as text, not as a selector of Playwright', function (): void {
    $page = visit(site().'/elements.html');
    $page->script("document.body.insertAdjacentHTML('beforeend', '<p>Next &gt;&gt; is a:visible link</p>')");

    $page->assertSee('Next >>')->assertSee('a:visible')->assertDontSee('Back >>');
});

it('finds an element in an open shadow root by CSS, also with a combinator from its host, as Playwright does', function (): void {
    $page = visit(site().'/elements.html');
    $page->script(<<<'JS'
        const host = document.body.appendChild(document.createElement('x-card'));
        host.id = 'card';
        host.attachShadow({ mode: 'open' }).innerHTML = '<p class="shadowed">In the shadow</p><button id="inner" onclick="window.inner = true">Inner</button><x-nested></x-nested>';
        host.shadowRoot.querySelector('x-nested').attachShadow({ mode: 'open' }).innerHTML = '<span class="deep">Deep</span>';
        document.body.insertAdjacentHTML('beforeend', '<p class="light" id="123">Light</p>');
        JS);

    $page->assertSee('In the shadow')
        ->assertVisible('.shadowed')
        ->assertPresent('#card .shadowed')
        ->assertPresent('x-card > p.shadowed')
        ->assertPresent('p.shadowed + #inner')
        ->assertPresent('body #card x-nested > .deep')
        ->assertMissing('#card > x-nested + .deep')
        ->assertMissing('#card > .deep')
        ->assertSeeIn('#card .shadowed', 'In the shadow')
        ->click('#card #inner');

    expect($page->script('window.inner'))->toBeTrue()
        ->and($page->page()->locator(':scope > body .deep')->count())->toBe(1)
        ->and($page->page()->locator('.deep, .shadowed >> nth=0')->getAttribute('class'))->toBe('shadowed')
        ->and($page->page()->locator(':is(.light, .shadowed) >> nth=0')->getAttribute('class'))->toBe('shadowed')
        ->and($page->page()->locator('#card')->getByText('Inner')->after('button')->count())->toBe(1)
        ->and(array_map(static fn (string $selector): int => $page->page()->locator($selector)->count(), [
            'x-card:has(.deep)', ':is(#card .shadowed)', '.shadowed:where(x-card *)', ':where(#card) x-nested .deep',
            '#card button:not(x-card > #inner)', 'x-card:has(.nothing)', ':is(#card)', 'x-nested:has(x-card .deep)',
            'x-card:has(> p.shadowed)', 'x-card:has(:scope > p.shadowed)', 'x-nested:has(> .deep)', '#card:has(> .deep)', '> body',
            'x-card:has(:is(:scope > p.shadowed))', 'x-card:has(:SCOPE > p.shadowed)', 'x-card:has(p.shadowed:not(:scope > *))', 'html:has(:scope)',
            'x-card:has(> p.shadowed:has(+ #inner))', 'x-card /* a comment */ > p.shadowed', '#\\31 23', 'p.shadowed:has(+ #inner + x-nested)',
        ]))->toBe([1, 1, 1, 1, 0, 0, 1, 0, 1, 1, 1, 0, 1, 1, 1, 0, 1, 0, 1, 1, 1]);

    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertMissing('.shadowed')))->toStartWith('Expected element [.shadowed] not to be visible');
});

it('answers at once for a selector that matches nothing on a deep page, and for a relative :has() on a big table', function (): void {
    $page = visit(site().'/elements.html');
    $page->script("let node = document.body; for (let i = 0; i < 40; i++) { node = node.appendChild(document.createElement('div')); } node.innerHTML = '<span></span>'.repeat(200)");
    $page->script("document.body.insertAdjacentHTML('beforeend', '<table><tbody>' + '<tr><td>1</td><td class=\"n\">2</td></tr>'.repeat(5000) + '</tbody></table>')");

    // Without an open shadow root, the browser answers.
    $start = hrtime(true);

    expect($page->page()->locator('tr:has(~ tr .nope)')->count())->toBe(0)
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(4.0);

    // With one, the engine of the package does.
    $page->script("document.body.appendChild(document.createElement('x-host')).attachShadow({ mode: 'open' })");
    $start = hrtime(true);

    expect($page->page()->locator('.nope div div div div div span')->count())->toBe(0)
        ->and($page->page()->locator('div div div div div span')->count())->toBe(200)
        ->and($page->page()->locator('tr:has(> td.n)')->count())->toBe(5000)
        ->and($page->page()->locator('tr:has(+ tr)')->count())->toBe(4999)
        ->and($page->page()->locator('tr:has(+ .nope)')->count())->toBe(0)
        ->and($page->page()->locator('tr:has(~ tr > td.n)')->count())->toBe(4999)
        ->and($page->page()->locator('tr:has(~ tr:nth-child(2))')->count())->toBe(1)
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(4.0);
});

it('reads a selector with a combinator inside brackets, parentheses and quotes as one compound', function (): void {
    $page = visit(site().'/elements.html')
        ->assertVisible('a[href*="second > third"], a[href*="second"]')
        ->assertVisible('button:not(p > button, [disabled]):not([id=covered]):not([id=moving]):not([id=far])');

    // On a page without a shadow root too, `:scope` in `:has()` is the element, a `:has()` may be
    // inside another, and `:has(> x)` finds no child of `<html>`, as in Playwright.
    expect($page->page()->locator('body:has(:scope > #go)')->count())->toBe(1)
        ->and($page->page()->locator('html:has(> body), :root:has(> body) #go')->count())->toBe(0)
        ->and($page->page()->locator('body:has(> #go)')->count())->toBe(1)
        ->and($page->page()->locator('body:has(span:has(#covered))')->count())->toBe(1)
        ->and($page->page()->locator('body:has(:is(span:has(> #cover)))')->count())->toBe(1);
});

it('fails for a selector with a combinator or a comma out of place, or an empty argument, and names the selector', function (string $selector): void {
    $page = opened(site().'/elements.html');
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertPresent($selector)))->toContain("SyntaxError: '{$selector}' is not a valid selector.");
})->with(['#go >', '#go, , p', '#go > > p', 'p:has()', 'p:is(#go, > )', 'x-card::part(x)']);

it('finds, clicks and pictures elements on a page that replaces requestAnimationFrame and querySelectorAll (P2)', function (): void {
    $page = visit(site().'/fake-timers.html');
    // The picture has the timeout of the page; 2000 ms leave it room on a loaded host.
    Playwright::setTimeout(2_000);

    $page->assertSee('fake timers')
        ->assertVisible('#go')
        ->assertMissing('#nothing')
        ->click('Go on')
        ->click('#go')
        ->screenshot(fullPage: false, filename: 'fake-timers');
    unlink(Screenshot::path('fake-timers'));

    // The page itself keeps its own functions: script() runs where the page runs.
    expect($page->script('[window.clicks, window.requestAnimationFrame(() => {})]'))->toBe([2, 0])
        ->and($page->content())->toContain('<title>Fake timers</title>')
        ->and($page->url())->toBe(site().'/fake-timers.html');
});

it('makes the isolated world again for each document, also before the event of the old one is read', function (): void {
    $page = visit(site().'/elements.html')->assertSee('Go on')->navigate(site().'/second.html')->assertSee('The second page');

    // A world that no document has, as after a navigation whose event has not arrived yet.
    $frame = (fn (): Frame => $this->frame)->call($page->page());
    (fn (): int => $this->isolatedWorld = 999_999)->call($frame);

    expect($page->assertSee('The second page')->refresh()->assertSee('The second page')->url())->toBe(site().'/second.html');
});

it('reads a selector with = inside brackets as CSS', function (): void {
    visit(site().'/elements.html')
        ->assertAttribute('input[name=title]', 'value', 'Imprint')
        ->assertVisible('a[href*="second"]')
        ->assertVisible('button:not([id=covered]):not([disabled]):not([id=moving]):not([id=far])');
});

it('waits the seconds it is given', function (): void {
    $page = visit(site().'/elements.html');
    $page->url();

    $start = hrtime(true);

    $page->wait(0.3);

    // A wait rounded up to the second would take 1000 ms.
    expect((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(300)->toBeLessThan(1_000);
});

it('finds no JavaScript error on a clean page, and fails on an uncaught error or a rejected promise and names it (R5)', function (): void {
    $clean = opened(site().'/elements.html');
    $error = opened(site().'/error.html');
    $rejection = opened(site().'/rejection.html');
    Playwright::setTimeout(500);
    $clean->assertNoJavaScriptErrors();

    expect(failure(fn (): mixed => $error->assertNoJavaScriptErrors()))
        ->toStartWith('Expected no JavaScript errors on the page initially with the url ['.site().'/error.html], but found 1: Uncaught Error: broken by the page')
        ->and(failure(fn (): mixed => $rejection->assertNoJavaScriptErrors()))
        ->toStartWith('Expected no JavaScript errors on the page initially with the url ['.site().'/rejection.html], but found 1: rejected by the page');
});

it('keeps each JavaScript error of the page across a redirect by script, navigate() and refresh(), as 5.3.0 does', function (): void {
    $redirected = visit(site().'/error-redirect.html')->assertSee('The second page');
    $navigated = opened(site().'/error.html')->navigate(site().'/second.html')->assertSee('The second page');
    $refreshed = opened(site().'/error.html')->refresh();
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $redirected->assertNoJavaScriptErrors()))
        ->toStartWith('Expected no JavaScript errors on the page initially with the url ['.site().'/error-redirect.html], but found 1: Uncaught Error: broken before the redirect')
        ->and(failure(fn (): mixed => $navigated->assertNoJavaScriptErrors()))
        ->toStartWith('Expected no JavaScript errors on the page initially with the url ['.site().'/error.html], but found 1: Uncaught Error: broken by the page')
        ->and(failure(fn (): mixed => $refreshed->assertNoJavaScriptErrors()))
        ->toStartWith('Expected no JavaScript errors on the page initially with the url ['.site().'/error.html], but found 2: Uncaught Error: broken by the page, Uncaught Error: broken by the page');
});

it('keeps the JavaScript errors and the console logs out of reach of page code that replaces the list, the binding or JSON', function (): void {
    $page = opened(site().'/error.html');
    $page->script(<<<'JS_WRAP'
    console.log('logged by the page');
    window.__pestBrowser = {jsErrors: [], consoleLogs: []};
    window.__pestBrowserReport = () => {};
    JSON.stringify = () => '{}';
    document.body.append(Object.assign(document.createElement('button'), {id: 'thrower', textContent: 'Throw', onclick: () => { throw new Error('thrown by a click'); }}));
    JS_WRAP);
    $page->click('#thrower');
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertNoJavaScriptErrors()))
        ->toStartWith('Expected no JavaScript errors on the page initially with the url ['.site().'/error.html], but found 2: Uncaught Error: broken by the page, Uncaught Error: thrown by a click')
        ->and($page->page()->consoleLogs())->toBe([['message' => 'logged by the page']]);
});

it('drops a call of the binding by page code that is not a report, and takes a report without a message as an empty one', function (): void {
    $page = opened(site().'/elements.html');
    $page->script(<<<'JS_WRAP'
    window.__pestBrowserReport('no JSON');
    window.__pestBrowserReport('{"kind":"other","message":"no kind of report"}');
    window.__pestBrowserReport('{"kind":"log"}');
    JS_WRAP);

    expect($page->page()->consoleLogs())->toBe([['message' => '']])
        ->and($page->page()->javaScriptErrors())->toBe([]);
});

it('sends the move, the press and the release of a click in that order, all to the element', function (): void {
    $page = visit(site().'/elements.html')->assertSee('Arrived late');
    $page->script(<<<'JS'
        window.order = [];
        for (const type of ['mousemove', 'mousedown', 'mouseup', 'click']) {
            document.getElementById('go').addEventListener(type, () => window.order.push(type));
        }
        JS);

    expect($page->click('#go')->script('window.order'))->toBe(['mousemove', 'mousedown', 'mouseup', 'click']);
});

it('reads the text of one element once it is there, and the texts of all elements at once', function (): void {
    $page = opened(site().'/form.html');
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);
    // More than 100 elements: 5.3.0 asks for one after the other and stops there.
    $page->script(<<<'JS'
        document.body.innerHTML = `<div id="list"><p>Ann <b style="text-transform: uppercase">b</b><span hidden>c</span></p><p>Dan</p></div>
            <svg id="drawing"><text>e</text></svg>${'<i>i</i>'.repeat(101)}`;
        setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<u>Late</u>'), 300);
        JS);

    expect($locator('u')->innerText())->toBe('Late')
        ->and($locator('#list p >> nth=0')->innerText())->toBe('Ann B')
        ->and($locator('#list p')->allInnerTexts())->toBe(['Ann B', 'Dan'])
        ->and($locator('#list p')->allTextContents())->toBe(['Ann bc', 'Dan'])
        ->and($locator('#drawing text')->allTextContents())->toBe(['e'])
        ->and([$locator('i')->allInnerTexts(), $locator('i')->allTextContents()])->toBe([array_fill(0, 101, 'i'), array_fill(0, 101, 'i')])
        ->and([$locator('#missing')->allInnerTexts(), $locator('#missing')->allTextContents()])->toBe([[], []]);

    Playwright::setTimeout(500);

    expect(fn (): string => $locator('#missing')->innerText())
        ->toThrow(TimeoutException::class, sprintf('Reading the text of `#missing` did not happen within 500 ms on %s/form.html: no element matches.', site()))
        ->and(fn (): string => $locator('#list p')->innerText())->toThrow(BrowserException::class, 'The selector `#list p` matches 2 elements')
        ->and(fn (): string => $locator('#drawing')->innerText())->toThrow(BrowserException::class, sprintf('Reading the text of `#drawing` on %s/form.html failed: Node is not an HTMLElement.', site()))
        ->and(fn (): array => $locator('#drawing')->allInnerTexts())->toThrow(BrowserException::class, 'failed: Node is not an HTMLElement.');
});

it('tells whether an element is hidden, at once, and whether it is editable, once it is there', function (): void {
    $page = opened(site().'/form.html');
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);
    $hidden = static fn (string $selector): bool => $locator($selector)->isHidden();
    $editable = static fn (string $selector): bool => $locator($selector)->isEditable();
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<input id=\"fresh\">'), 300)");

    // A label stands for its field; `#plain` takes no text.
    expect(array_map($hidden, ['#hidden', '#missing', '#plain']))->toBe([true, true, false])
        ->and(array_map($editable, ['#fresh', '#name', '#editor', '#locked', '#off', '#fixed-label', '#box', '#plain']))->toBe([true, true, true, false, false, false, false, false]);

    Playwright::setTimeout(500);

    expect(static fn (): bool => $hidden('input[name=twin]'))->toThrow(BrowserException::class, 'The selector `input[name=twin]` matches 2 elements')
        ->and(static fn (): bool => $editable('input[name=twin]'))->toThrow(BrowserException::class, 'The selector `input[name=twin]` matches 2 elements')
        ->and(static fn (): bool => $editable('#missing'))->toThrow(TimeoutException::class, 'Reading the editable state of `#missing` did not happen within 500 ms');
});

it('gives the box of an element at once, null without an element or a box, and scrolls to an element', function (): void {
    $page = opened(site().'/form.html');
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);
    $page->script("document.body.insertAdjacentHTML('beforeend', '<div id=\"placed\" style=\"position: absolute; left: 10px; top: 20px; width: 30px; height: 40px\"></div><div id=\"far\" style=\"margin-top: 3000px\">Far</div>')");

    expect($locator('#placed')->boundingBox())->toBe(['x' => 10.0, 'y' => 20.0, 'width' => 30.0, 'height' => 40.0])
        ->and([$locator('#hidden')->boundingBox(), $locator('#missing')->boundingBox()])->toBe([null, null])
        ->and($page->script('scrollY'))->toBe(0)
        ->and(fn (): ?array => $locator('input[name=twin]')->boundingBox())->toThrow(BrowserException::class, 'The selector `input[name=twin]` matches 2 elements');

    $locator('#far')->scrollIntoViewIfNeeded();

    expect($page->script('scrollY'))->toBeGreaterThan(1_000)
        ->and(fn () => $locator('#hidden')->scrollIntoViewIfNeeded(['timeout' => 300]))
        ->toThrow(TimeoutException::class, 'The scroll to `#hidden` did not happen within 300 ms');
});

it('stays on the element that it found when another one takes its selector during the wait', function (Closure $act): void {
    $page = opened(site().'/form.html');
    // The other element is ready long before the first one.
    $page->script(<<<'JS'
        (() => {
            document.body.innerHTML = '<input id="field" style="display: none">';
            const first = document.getElementById('field');
            window.ready = false;
            setTimeout(() => {
                first.id = '';
                document.body.insertAdjacentHTML('beforeend', '<input id="field">');
            }, 500);
            setTimeout(() => {
                first.style.display = '';
                window.ready = true;
            }, 1500);
        })()
        JS);

    $act($page->page()->locator('#field'));

    expect($page->script('window.ready'))->toBeTrue();
})->with([
    'tap()' => [static fn (Locator $locator) => $locator->tap()],
    'selectText()' => [static fn (Locator $locator) => $locator->selectText()],
    'scrollIntoViewIfNeeded()' => [static fn (Locator $locator) => $locator->scrollIntoViewIfNeeded()],
    'screenshot()' => [static fn (Locator $locator): string => $locator->screenshot()],
    'waitForElementState()' => [static fn (Locator $locator) => $locator->waitForElementState('visible')],
]);

it('fails at once without an element, where 5.3.0 needs a handle', function (Closure $act): void {
    $page = opened(site().'/form.html');

    expect(fn (): mixed => $act($page->page()->locator('#missing')))->toThrow(RuntimeException::class, 'Element not found');
})->with([
    'tap()' => [static fn (Locator $locator) => $locator->tap()],
    'selectText()' => [static fn (Locator $locator) => $locator->selectText()],
    'scrollIntoViewIfNeeded()' => [static fn (Locator $locator) => $locator->scrollIntoViewIfNeeded()],
    'screenshot()' => [static fn (Locator $locator): string => $locator->screenshot()],
    'waitForElementState()' => [static fn (Locator $locator) => $locator->waitForElementState('visible')],
    'waitForState()' => [static fn (Locator $locator) => $locator->waitForState('hidden')],
    'contentFrame()' => [static fn (Locator $locator): ?object => $locator->contentFrame()],
    'ownerFrame()' => [static fn (Locator $locator): ?object => $locator->ownerFrame()],
]);

it('focuses an element with its selection as it was, and selects the text of a field', function (): void {
    $page = opened(site().'/form.html');
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);
    $selected = static fn (): mixed => $page->script('[document.activeElement.id, document.activeElement.selectionStart, document.activeElement.selectionEnd]');
    $page->script("document.getElementById('name').setSelectionRange(2, 4); setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<button id=\"fresh\">Fresh</button>'), 300)");

    $locator('#name')->focus();
    $focused = $selected();
    $locator('#fresh')->focus();
    $fresh = $page->script('document.activeElement.id');
    $locator('#name')->selectText();

    expect($focused)->toBe(['name', 2, 4])
        ->and($fresh)->toBe('fresh')
        ->and($selected())->toBe(['name', 0, 8]);

    Playwright::setTimeout(500);

    expect(fn () => $locator('#missing')->focus())->toThrow(TimeoutException::class, 'The focus of `#missing` did not happen within 500 ms')
        ->and(fn () => $locator('input[name=twin]')->focus())->toThrow(BrowserException::class, 'The selector `input[name=twin]` matches 2 elements');
});

it('fills, types and reads a value with the options of Playwright', function (): void {
    $page = opened(site().'/form.html');
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);

    // `force` fills a field that is not editable.
    $locator('#box')->fill('Forced', ['force' => true]);
    $locator('#name')->fill('Other', ['selector' => '#notes']);
    $locator('input[name=twin]')->fill('First', ['strict' => false]);
    $locator('#query')->type('ab', ['delay' => 0.5, 'selector' => '#mail']);

    $start = hrtime(true);
    $locator('#query')->type('ab', ['delay' => 100]);

    expect((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(200)
        ->and($page->script("document.getElementById('box').textContent"))->toBe('Forced')
        ->and([$locator('#query')->inputValue(), $locator('#mail')->inputValue()])->toBe(['ab', 'ab'])
        ->and($locator('#name')->inputValue(['selector' => '#notes']))->toBe('Other')
        ->and($locator('input[name=twin]')->inputValue(['strict' => false]))->toBe('First')
        ->and(fn () => $locator('#plain')->fill('a', ['force' => true]))
        ->toThrow(BrowserException::class, sprintf('The fill of `#plain` on %s/form.html failed: Element is not an <input>, <textarea> or [contenteditable] element.', site()))
        ->and(fn () => $locator('#box')->fill('a', ['timeout' => 300]))
        ->toThrow(TimeoutException::class, sprintf('The fill of `#box` did not happen within 300 ms on %s/form.html: the element is not editable.', site()))
        ->and(fn () => $locator('#name')->type('abc', ['delay' => 300, 'timeout' => 400]))
        ->toThrow(TimeoutException::class, 'The typing into `#name` did not happen within 400 ms')
        ->and(fn (): string => $locator('#missing')->inputValue(['timeout' => 300]))
        ->toThrow(TimeoutException::class, 'Reading the value of `#missing` did not happen within 300 ms');
});

it('waits for a state of a selector and of an element', function (string $selector, string $change, Closure $wait): void {
    $page = opened(site().'/form.html');
    $page->script(sprintf('window.changed = false; setTimeout(() => { %s; window.changed = true; }, 300); undefined', $change));

    $wait($page->page()->locator($selector));

    expect($page->script('window.changed'))->toBeTrue();
})->with([
    'visible' => ['#hidden', "document.getElementById('hidden').style.display = ''", static fn (Locator $locator) => $locator->waitFor()],
    'attached' => ['#fresh', "document.body.insertAdjacentHTML('beforeend', '<i id=\"fresh\" hidden></i>')", static fn (Locator $locator) => $locator->waitFor(['state' => 'attached'])],
    'detached' => ['#hidden', "document.getElementById('hidden').remove()", static fn (Locator $locator) => $locator->waitFor(['state' => 'detached'])],
    'hidden' => ['#plain', "document.getElementById('plain').hidden = true", static fn (Locator $locator) => $locator->waitFor(['state' => 'hidden'])],
    'the selector and the strictness of the options' => ['#plain', "document.body.insertAdjacentHTML('beforeend', '<i>1</i><i>2</i>')", static fn (Locator $locator) => $locator->getByText('Plain')->waitFor(['selector' => 'i', 'strict' => false])],
    'an element that shows' => ['#hidden', "document.getElementById('hidden').style.display = ''", static fn (Locator $locator) => $locator->waitForState()],
    'an element that goes' => ['#plain', "document.getElementById('plain').remove()", static fn (Locator $locator) => $locator->waitForState('hidden')],
    'an enabled element' => ['#off', "document.getElementById('off').disabled = false", static fn (Locator $locator) => $locator->waitForElementState('enabled')],
]);

it('names the state that a wait did not reach', function (string $selector, Closure $wait, string $message): void {
    $page = opened(site().'/form.html');

    expect(fn (): mixed => $wait($page->page()->locator($selector)))->toThrow(RuntimeException::class, str_replace('%s', site().'/form.html', $message));
})->with([
    'visible' => ['#hidden', static fn (Locator $locator) => $locator->waitFor(['timeout' => 300]), 'The state `visible` of `#hidden` did not happen within 300 ms on %s: the element is not visible.'],
    'hidden' => ['#plain', static fn (Locator $locator) => $locator->waitFor(['state' => 'hidden', 'timeout' => 300]), 'The state `hidden` of `#plain` did not happen within 300 ms on %s: the element is visible.'],
    'attached' => ['#missing', static fn (Locator $locator) => $locator->waitFor(['state' => 'attached', 'timeout' => 300]), 'The state `attached` of `#missing` did not happen within 300 ms on %s: no element matches.'],
    'detached' => ['#hidden', static fn (Locator $locator) => $locator->waitFor(['state' => 'detached', 'timeout' => 300]), 'The state `detached` of `#hidden` did not happen within 300 ms on %s: the element is attached.'],
    'a timeout below 0' => ['#plain', static fn (Locator $locator) => $locator->waitFor(['timeout' => -1]), 'The state `visible` of `#plain` did not happen within -1 ms on %s'],
    'several elements' => ['input[name=twin]', static fn (Locator $locator) => $locator->waitFor(), 'The selector `input[name=twin]` matches 2 elements on %s; a strict locator needs one.'],
    'an unknown state' => ['#plain', static fn (Locator $locator) => $locator->waitFor(['state' => 'gone']), 'state: expected one of (attached|detached|visible|hidden)'],
    'a state of the element' => ['#off', static fn (Locator $locator) => $locator->waitForElementState('enabled', ['timeout' => 300]), 'The state `enabled` of `#off` did not happen within 300 ms on %s: the element is not enabled.'],
]);
