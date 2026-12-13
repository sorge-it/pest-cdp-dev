<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The message of `expect($actual)->not->toBe($actual, $message)`, as pest-plugin-browser fails
 * `assertValueIsNot()` and `assertNotSelected()`: Pest puts the message after the values, and Pest 4
 * shortens it.
 */
function negatedFailure(string $actual, string $message): string
{
    return failure(fn (): mixed => expect($actual)->not->toBe($actual, $message));
}

it('reads the value, the text and an attribute of an element', function (): void {
    $page = opened(site().'/states.html');

    // A field by its id or name, by CSS, and by the text of its label; then the value, not the
    // attribute, after a fill.
    expect($page->value('name'))->toBe('Ada')
        ->and($page->value('#notes'))->toBe('Old notes')
        ->and($page->value('Nickname'))->toBe('Grace')
        ->and($page->fill('name', 'Lovelace')->value('name'))->toBe('Lovelace')
        // As `textContent`: the text of each node, also the hidden `!`, with its whitespace as it stands.
        ->and($page->text('#intro'))->toBe('Hello world!')
        ->and($page->text('Nickname'))->toBe('Nickname ')
        ->and($page->attribute('#intro', 'title'))->toBe('Greeting')
        ->and($page->attribute('name', 'value'))->toBe('Ada')
        ->and($page->attribute('intro', 'lang'))->toBeNull();

    // A field that the page adds later is found by its id at a later check of the wait, as the
    // original guesses again.
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<input id=\"late\" value=\"Late\">'), 300)");

    expect($page->value('late'))->toBe('Late');

    Playwright::setTimeout(500);
    $url = site().'/states.html';

    expect(withoutPicture(failure(fn (): mixed => $page->value('#intro'))))
        ->toBe(sprintf('Reading the value of `#intro` on %s failed: Node is not an <input>, <textarea> or <select> element.', $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->text('#missing'))))
        ->toBe(sprintf('Reading the text of `#missing` did not happen within 500 ms on %s: no element matches. %s', $url, TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->attribute('.field', 'id'))))
        ->toBe(sprintf('The selector `.field` matches 2 elements on %s; a strict locator needs one.', $url));
});

it('asserts the value of a field, and names it when it differs', function (): void {
    $page = opened(site().'/states.html');

    $page->assertValue('name', 'Ada')
        ->assertValue('#notes', 'Old notes')
        ->assertValue('#count', 3)
        ->assertValue('Nickname', 'Grace')
        ->assertValueIsNot('name', 'Grace')
        // The value, which `fill()` changes, not the attribute.
        ->fill('name', 'Grace')
        ->assertValue('name', 'Grace')
        ->assertAttribute('name', 'value', 'Ada');

    Playwright::setTimeout(500);
    $url = site().'/states.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertValue('#notes', 'New notes'))))
        ->toBe(sprintf("Expected element [#notes] to have value [New notes] on the page initially with the url [%s], but found [Old notes].\nFailed asserting that two strings are identical.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertValueIsNot('name', 'Grace'))))
        ->toBe(negatedFailure('Grace', sprintf('Expected element [name] not to have value [Grace] on the page initially with the url [%s], but it did.', $url)))
        ->toStartWith("Expecting 'Grace' not to be 'Grace' 'Expected element [name]");
});

it('asserts that a checkbox is checked, not checked or indeterminate', function (): void {
    $page = opened(site().'/states.html');

    // By id, name, CSS, name and value, an explicit role with `aria-checked`, also both in upper
    // case as Playwright 1.65.1 reads them, an implicit role such as that of an `option`, and the
    // text of a label.
    $page->assertChecked('terms')
        ->assertChecked('#terms')
        ->assertNotChecked('news')
        ->assertChecked('topics[]', 'sports')
        ->assertNotChecked('topics[]', 'news')
        ->assertChecked('#toggle')
        ->assertChecked('#upper-toggle')
        ->assertChecked('#vanilla')
        ->assertIndeterminate('partial')
        ->assertIndeterminate('Partly')
        ->assertIndeterminate('parts[]', 'half');

    // A checkbox that the page adds later is found by its name at a later check of the wait.
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<input type=\"checkbox\" name=\"late\" checked>'), 300)");
    $page->assertChecked('late');

    Playwright::setTimeout(500);
    $url = site().'/states.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertChecked('news'))))
        ->toBe(sprintf("Expected checkbox [news] to be checked on the page initially with the url [%s], but it was not.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertChecked('topics[]', 'news'))))
        ->toBe(sprintf("Expected checkbox [topics[]] with value [news] to be checked on the page initially with the url [%s], but it was not.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertNotChecked('#terms'))))
        ->toBe(sprintf("Expected checkbox [#terms] not to be checked on the page initially with the url [%s], but it was.\nFailed asserting that true is false.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertIndeterminate('news'))))
        ->toBe(sprintf("Expected checkbox [news] to be in indeterminate state on the page initially with the url [%s], but it was not.\nFailed asserting that false is true.", $url))
        // A checked box fails as not checked first, as in pest-plugin-browser.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertIndeterminate('terms', 'yes'))))
        ->toBe(sprintf("Expected checkbox [terms] with value [yes] not to be checked on the page initially with the url [%s], but it was.\nFailed asserting that true is false.", $url))
        // The value takes the box of the name: the other one is not indeterminate.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertIndeterminate('parts[]', 'whole'))))
        ->toBe(sprintf("Expected checkbox [parts[]] with value [whole] to be in indeterminate state on the page initially with the url [%s], but it was not.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertChecked('#plain'))))
        ->toBe(sprintf('Reading the checked state of `#plain` on %s failed: Not a checkbox or radio button.', $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertChecked('topics[]', 'music'))))
        ->toBe('Selector [topics[]] does not match any element.');
});

it('asserts the selected option of a select', function (): void {
    $page = opened(site().'/states.html');

    $page->assertSelected('size', 'm')
        ->assertSelected('#size', 'm')
        ->assertNotSelected('size', 's')
        ->select('size', 'Small')
        ->assertSelected('size', 's')
        ->assertNotSelected('#size', 'm');

    Playwright::setTimeout(500);
    $url = site().'/states.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertSelected('size', 'm'))))
        ->toBe(sprintf("Expected dropdown [size] to have value [m] selected on the page initially with the url [%s], but found [s].\nFailed asserting that two strings are identical.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertNotSelected('size', 's'))))
        ->toBe(negatedFailure('s', sprintf('Expected dropdown [size] not to have value [s] selected on the page initially with the url [%s], but it was.', $url)))
        ->toStartWith("Expecting 's' not to be 's' 'Expected dropdown [size]");
});

it('asserts the selected radio of a name', function (): void {
    $page = opened(site().'/states.html');

    // Without a value, each radio of the group counts, also for a CSS selector of several.
    $page->assertRadioSelected('plan', 'pro')
        ->assertRadioNotSelected('plan', 'free')
        ->assertRadioNotSelected('color')
        ->assertRadioNotSelected('[name="color"]');

    Playwright::setTimeout(500);
    $url = site().'/states.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertRadioSelected('plan', 'free'))))
        ->toBe(sprintf("Expected radio button [plan] with value [free] to be selected on the page initially with the url [%s], but it was not.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertRadioNotSelected('plan', 'pro'))))
        ->toBe(sprintf("Expected radio button [plan] with value [pro] not to be selected on the page initially with the url [%s], but it was.\nFailed asserting that true is false.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertRadioNotSelected('plan'))))
        ->toBe(sprintf("Expected no radio buttons in group [plan] to be selected on the page initially with the url [%s], but at least one was selected.\nFailed asserting that true is false.", $url))
        // A field of the group that is not a radio fails, as `isChecked()` of it does.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertRadioNotSelected('mixed'))))
        ->toBe(sprintf('Reading the checked state of `[name="mixed"]` on %s failed: Not a checkbox or radio button.', $url));

    // The 101st radio counts too; 5.3.0 reads the first 100.
    $page->script("document.body.insertAdjacentHTML('beforeend', '<input type=\"radio\" name=\"many\">'.repeat(100) + '<input type=\"radio\" name=\"many\" checked>')");

    expect(withoutPicture(failure(fn (): mixed => $page->assertRadioNotSelected('many'))))
        ->toBe(sprintf("Expected no radio buttons in group [many] to be selected on the page initially with the url [%s], but at least one was selected.\nFailed asserting that true is false.", $url));
});

it('asserts that a field or a button is enabled or disabled', function (): void {
    $page = opened(site().'/states.html');
    // `aria-disabled` reaches into a shadow root, as in Playwright.
    $page->script("const host = document.body.appendChild(document.createElement('x-box')); host.setAttribute('aria-disabled', 'true'); host.attachShadow({ mode: 'open' }).innerHTML = '<button id=\"shadowed\">Shadowed</button>'");

    // As Playwright: by its attribute, a disabled fieldset outside its legend, a disabled optgroup,
    // the nearest `aria-disabled` for an element whose role takes it, also a role in upper case,
    // and the field of a label.
    $page->assertEnabled('active')
        ->assertDisabled('off')
        ->assertDisabled('Off field')
        ->assertDisabled('#fenced')
        ->assertEnabled('#in-legend')
        ->assertDisabled('#retired')
        ->assertDisabled('#aria-off')
        ->assertEnabled('#aria-on')
        ->assertDisabled('#aria-button')
        ->assertDisabled('#upper-button')
        ->assertEnabled('#aria-text')
        ->assertDisabled('#shadowed')
        ->assertButtonEnabled('Send')
        ->assertButtonDisabled('Wait')
        ->assertButtonDisabled('#wait');

    Playwright::setTimeout(500);
    $url = site().'/states.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertEnabled('#fenced'))))
        ->toBe(sprintf("Expected field [#fenced] to be enabled on the page initially with the url [%s], but it was disabled.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertDisabled('#aria-text'))))
        ->toBe(sprintf("Expected field [#aria-text] to be disabled on the page initially with the url [%s], but it was enabled.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertButtonEnabled('Wait'))))
        ->toBe(sprintf("Expected button [Wait] to be enabled on the page initially with the url [%s], but it was disabled.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertButtonDisabled('Send'))))
        ->toBe(sprintf("Expected button [Send] to be disabled on the page initially with the url [%s], but it was enabled.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertButtonEnabled('Missing'))))
        ->toBe(sprintf('Reading the enabled state of `[id="Missing"] or [name="Missing"] or internal:text="Missing"s` did not happen within 500 ms on %s: no element has this id, name or whole text. %s', $url, TimeoutException::RAISE));
});

it('asserts that an element has the focus or not', function (): void {
    $page = opened(site().'/states.html');
    $page->script("document.getElementById('first').focus()");

    // At once and for each match, as `evaluateAll()` of pest-plugin-browser: one of the two fields
    // of the class has the focus, and no element of a selector without a match has it.
    $page->assertFocused('first')
        ->assertFocused('.field')
        ->assertNotFocused('second')
        ->assertNotFocused('#nothing');

    // An element in a shadow root has the focus of its shadow root.
    $page->script("const host = document.body.appendChild(document.createElement('x-box')); host.attachShadow({ mode: 'open' }).innerHTML = '<input id=\"inner\">'; host.shadowRoot.getElementById('inner').focus()");
    $page->assertFocused('#inner')->assertNotFocused('first');

    Playwright::setTimeout(500);
    $url = site().'/states.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertFocused('first'))))
        ->toBe(sprintf("Expected element [first] to be focused on the page [%s], but it was not.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertNotFocused('#inner'))))
        ->toBe(sprintf("Expected element [#inner] not to be focused on the page [%s], but it was.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertFocused('#nothing'))))
        ->toBe(sprintf("Expected element [#nothing] to be focused on the page [%s], but it was not.\nFailed asserting that false is true.", $url));
});
