<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

it('fills a field in place of its text as one input without key events, fires a change on leaving it, and fills through type() and the label of the field', function (): void {
    $page = visit(site().'/form.html')
        ->fill('#name', 'Ada')
        ->type('#notes', 'Line')
        ->fill('#editor', 'New text')
        ->fill('Email', 'ada@example.org')
        ->fill('#note', 'New note')
        ->fill('#switch', 'On');

    // An editable element is read-only by `aria-readonly` only with a role that allows it, and the
    // label of a switch hands the fill to its input, as in Playwright.
    expect($page->script("[document.getElementById('name').value, document.getElementById('notes').value, document.getElementById('editor').textContent, document.querySelector('[name=email]').value, document.getElementById('note').textContent, document.getElementById('beside').value, window.events]"))
        ->toBe(['Ada', 'Line', 'New text', 'ada@example.org', 'New note', 'On', ['input name', 'change name', 'input notes', 'change notes', 'input editor', 'input email', 'change email', 'input note', 'input beside']]);
});

it('fills an input of each text type, and a number, as one input, and fires a change on leaving it', function (string $id, string $value): void {
    $page = visit(site().'/form.html')->fill('#'.$id, $value);

    // The change comes with the next focus, not with the fill, as for a field that gets the text as input.
    expect($page->script("[document.getElementById('{$id}').value, window.events]"))->toBe([$value, ['input '.$id]])
        ->and($page->fill('#name', 'Ada')->script('window.events.slice(0, 2)'))->toBe(['input '.$id, 'change '.$id]);
})->with([
    'email' => ['mail', 'ada@example.org'],
    'password' => ['secret', 's3cret'],
    'search' => ['query', 'news'],
    'tel' => ['phone', '+49 341 1'],
    'url' => ['link', 'https://example.org'],
    'an unknown type' => ['odd', 'any text'],
    'a valid number' => ['age', '42'],
]);

it('fills the first field of a guessed name, which is not strict, and a field by its test id, as pest-plugin-browser does', function (): void {
    $page = visit(site().'/form.html')->fill('twin', 'Ada')->fill('@probe', 'Probe');

    expect($page->script("[...[...document.getElementsByName('twin')].map((field) => field.value), document.querySelector('[data-testid=probe]').value]"))->toBe(['Ada', '', 'Probe']);
});

it('takes one element of the selector of assertSeeIn() with >> nth=N, not one of the text', function (): void {
    $page = visit(site().'/form.html')->assertSeeIn(':root section >> nth=1', 'Elsewhere');

    expect(failure(fn (): mixed => $page->assertSeeIn(':root section >> nth=1', 'Fresh item')))
        ->toStartWith('Expected to see text [Fresh item] within element [:root section >> nth=1]');
});

it('empties a field with Delete, and sets a date and a colour at once with their input and change events', function (): void {
    $page = visit(site().'/form.html')->fill('#name', '')->fill('#born', ' 2026-11-28 ')->fill('#paint', '#FF0000');

    expect($page->script("[document.getElementById('name').value, document.getElementById('born').value, document.getElementById('paint').value, window.events]"))
        ->toBe(['', '2026-11-28', '#ff0000', ['keydown name', 'input name', 'change name', 'input born', 'change born', 'input paint', 'change paint']]);
});

it('leaves a value that a date or a range does not take to the browser, with its input and change events, as Playwright does', function (): void {
    $page = visit(site().'/form.html');
    $page->script("document.body.insertAdjacentHTML('beforeend', '<input id=\"level\" type=\"range\" max=\"100\">')");
    $page->fill('#born', 'yesterday')->fill('#level', '150');

    expect($page->script("[document.getElementById('born').value, document.getElementById('level').value, window.events.filter((event) => event.endsWith('born'))]"))
        ->toBe(['', '100', ['input born', 'change born']]);
});

it('fails for a field it cannot fill, names why, and fills nothing', function (string $selector, string $value, string $reason): void {
    $page = opened(site().'/form.html');

    expect(withoutPicture(failure(fn (): mixed => $page->fill($selector, $value))))
        ->toBe(sprintf('The fill of `%s` on %s/form.html failed: %s.', $selector, site(), $reason))
        ->and($page->script('window.events'))->toBe([]);
})->with([
    'text into a number' => ['#age', 'many', 'Cannot type text into input[type=number]'],
    'a checkbox' => ['#tick', 'on', 'Input of type "checkbox" cannot be filled'],
    'a select' => ['#pick', 'One', 'Element is not an <input>, <textarea> or [contenteditable] element'],
    'an element without a field' => ['#plain', 'x', 'Element is not an <input>, <textarea>, <select> or [contenteditable] and does not have a role allowing [aria-readonly]'],
    // As in Playwright, a text inside a button stays with the button, not with the field of the label.
    'a text inside a button of a label' => ['#inside', 'x', 'Element is not an <input>, <textarea>, <select> or [contenteditable] and does not have a role allowing [aria-readonly]'],
]);

it('repeats a fill whose attempt failed before it reached the page, as pest-plugin-browser does', function (): void {
    $page = visit(site().'/form.html');
    // A second field of the selector for 300 ms: the first attempt fails the strict check.
    $page->script("document.getElementById('name').classList.add('field'); const twin = document.body.appendChild(Object.assign(document.createElement('input'), { className: 'field' })); setTimeout(() => twin.remove(), 300)");

    expect($page->fill('.field', 'Ada')->script("[document.getElementById('name').value, window.events]"))->toBe(['Ada', ['input name']]);
});

it('fails a CSS selector of two fields before it fills one', function (): void {
    $page = opened(site().'/form.html');

    expect(withoutPicture(failure(fn (): mixed => $page->fill('#name, #notes', 'New'))))
        ->toBe('The selector `#name, #notes` matches 2 elements on '.site().'/form.html; a strict locator needs one.')
        ->and($page->script("[document.getElementById('name').value, document.activeElement.nodeName, window.events]"))->toBe(['Old name', 'BODY', []]);
});

it('waits until a field can take the fill, and names why it could not', function (string $selector, string $reason): void {
    $page = opened(site().'/form.html');
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->fill($selector, 'New'))))
        ->toBe(sprintf('The fill of `%s` did not happen within 500 ms on %s/form.html: %s. %s', $selector, site(), $reason, TimeoutException::RAISE))
        ->and($page->script('window.events'))->toBe([]);
})->with([
    'hidden' => ['#later', 'the element is not visible'],
    'disabled' => ['#off', 'the element is not enabled'],
    'read-only' => ['#locked', 'the element is not editable'],
    'read-only by its role' => ['#box', 'the element is not editable'],
    // As Playwright 1.65.1 reads them, in lower case.
    'read-only by its role in upper case' => ['#upper-box', 'the element is not editable'],
    // The implicit role counts too: a `th` of a column is a column header.
    'read-only by its implicit role' => ['#header', 'the element is not editable'],
    // The field of the label decides, as in Playwright, not the label.
    'disabled by the field of its label' => ['#off-label', 'the element is not enabled'],
    'read-only by the field of its label' => ['#fixed-label', 'the element is not editable'],
    'missing' => ['#missing', 'no element matches'],
]);

it('fills a field once it shows', function (): void {
    $page = visit(site().'/form.html');
    $page->script("setTimeout(() => { document.getElementById('later').style.display = 'inline'; }, 200)");

    expect($page->fill('#later', 'Shown')->script("document.getElementById('later').value"))->toBe('Shown');
});

it('guesses the id, the name or the text again while it waits to fill or hover, as pest-plugin-browser guesses again at each attempt, and names each guess', function (): void {
    $page = visit(site().'/form.html');
    $page->script("setTimeout(() => document.body.append(Object.assign(document.createElement('input'), { name: 'late' }), Object.assign(document.createElement('span'), { id: 'tip', textContent: 'Tip' })), 200)");
    $page->fill('late', 'Ada')->hover('tip');
    Playwright::setTimeout(500);

    expect($page->script("[document.querySelector('[name=late]').value, document.getElementById('tip').matches(':hover')]"))->toBe(['Ada', true])
        ->and(withoutPicture(failure(fn (): mixed => $page->fill('nowhere', 'x'))))
        ->toBe(sprintf('The fill of `[id="nowhere"] or [name="nowhere"] or internal:text="nowhere"s` did not happen within 500 ms on %s/form.html: no element has this id, name or whole text. %s', site(), TimeoutException::RAISE));
});

it('names the tag of a word that matches no id, name or whole text but an element, as `:root` with the tag', function (): void {
    // `h2` is one visible element, `section` two, and `title` none that is visible. An `<article>`
    // that comes during the wait gets no hint: the wait asks for the tag once.
    $page = visit(site().'/form.html');
    Playwright::setTimeout(500);
    $miss = sprintf('did not happen within 500 ms on %s/form.html: no element has this', site());

    expect(withoutPicture(failure(fn (): mixed => $page->click('section'))))
        ->toBe(sprintf('The click on `internal:text="section"s` %s whole text, but the tag matches 2 elements: write `:root section >> nth=0` for the first. %s', $miss, TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->fill('h2', 'x'))))
        ->toBe(sprintf('The fill of `[id="h2"] or [name="h2"] or internal:text="h2"s` %s id, name or whole text, but the tag matches an element: write `:root h2` for it. %s', $miss, TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->hover('section'))))
        ->toBe(sprintf('The hover over `[id="section"] or [name="section"] or internal:text="section"s` %s id, name or whole text, but the tag matches 2 elements: write `:root section >> nth=0` for the first. %s', $miss, TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->click('title'))))
        ->toBe(sprintf('The click on `internal:text="title"s` %s whole text. %s', $miss, TimeoutException::RAISE))
        ->and(withoutPicture(failure(function () use ($page): mixed {
            $page->script("setTimeout(() => document.body.append(Object.assign(document.createElement('article'), {textContent: 'Late'})), 200)");

            return $page->hover('article');
        })))
        ->toBe(sprintf('The hover over `[id="article"] or [name="article"] or internal:text="article"s` %s id, name or whole text. %s', $miss, TimeoutException::RAISE))
        ->and($page->script("document.querySelectorAll('article').length"))->toBe(1)
        ->and(withoutPicture(failure(fn (): mixed => $page->assertPresent('section'))))
        ->toBe(sprintf("Expected element [section] to be present in the DOM on the page initially with the url [%s/form.html], but it was not found.\nFailed asserting that 0 is greater than 0.", site()));
});

it('finds a text inside each scope of a chain, the outermost first', function (): void {
    $page = visit(site().'/form.html');

    expect($page->page()->locator('#news')->getByText('Fresh')->getByText('item')->count())->toBe(1)
        ->and($page->page()->locator('#other')->getByText('Fresh')->getByText('item')->count())->toBe(0);
});

it('moves the mouse over an element, also a disabled one, without a click', function (): void {
    $page = visit(site().'/form.html')->hover('#target');

    expect($page->script("[window.hovered, getComputedStyle(document.getElementById('target')).color]"))->toBe([1, 'rgb(255, 0, 0)'])
        ->and($page->hover('Idle')->script("[document.getElementById('idle').matches(':hover'), window.events]"))->toBe([true, []]);
});

it('waits until no other element takes the hover, and names it', function (): void {
    $page = opened(site().'/form.html');
    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->hover('#under'))))
        ->toBe(sprintf('The hover over `#under` did not happen within 500 ms on %s/form.html: <span id="cover"> receives the hover instead. %s', site(), TimeoutException::RAISE))
        ->and($page->script('window.underHovered ?? false'))->toBeFalse();
});

it('sees a visible text inside an element, also when other elements hold it, as 5.3.0 does, and fails for a hidden one and one elsewhere, and names it', function (): void {
    // The text inside both elements of `.nest` is one match, and the element and its shadow root
    // count, as in Playwright. `item` is in a visible and a hidden element of `#news`.
    $page = visit(site().'/form.html')->assertSeeIn('#news', 'fresh ITEM')->assertSeeIn('news', 'News')->assertSeeIn('.nest', 'Nested item')
        ->assertSeeIn('#status', 'Saved')
        ->assertSeeIn('.alert', 'Profile updated')
        ->assertSeeIn('#host', 'Shadow text')
        ->assertSeeIn('#news', 'item');
    $page->script("document.querySelector('#other').insertAdjacentHTML('beforeend', '<p hidden>Gone</p><p hidden>Gone</p>')");
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertSeeIn('#news', 'Old item')))
        ->toStartWith('Expected to see text [Old item] within element [#news] on the page initially with the url ['.site().'/form.html], but it was not found or not visible.')
        ->and(failure(fn (): mixed => $page->assertSeeIn('#news', 'Elsewhere')))
        ->toStartWith('Expected to see text [Elsewhere] within element [#news] on the page initially with the url ['.site().'/form.html], but it was not found or not visible.')
        ->and(failure(fn (): mixed => $page->assertSeeIn('#other', 'Gone')))
        ->toStartWith('Expected to see text [Gone] within element [#other] on the page initially with the url ['.site().'/form.html], but it was not found or not visible.');
});

it('asserts that an element is in the document, also a hidden one, and fails for a missing one, and names it', function (): void {
    $page = visit(site().'/form.html')->assertPresent('#hidden')->assertPresent('email');
    Playwright::setTimeout(500);

    expect(failure(fn (): mixed => $page->assertPresent('#missing')))
        ->toStartWith('Expected element [#missing] to be present in the DOM on the page initially with the url ['.site().'/form.html], but it was not found.');
});
