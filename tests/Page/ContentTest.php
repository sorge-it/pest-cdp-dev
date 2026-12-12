<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

it('asserts that an element lacks a text, holds some text or holds none', function (): void {
    $page = opened(site().'/content.html');

    // By CSS and by id, in each match of a class, and the text of each node, hidden or not: a
    // space is text.
    $page->assertDontSeeIn('#news', 'Snow')
        ->assertDontSeeIn('news', 'Snow')
        ->assertDontSeeIn('.card', 'Third')
        ->assertSeeAnythingIn('#news')
        ->assertSeeAnythingIn('news')
        ->assertSeeAnythingIn('#spaced')
        ->assertSeeNothingIn('#empty');

    // An element that the page adds later is found by its id at a later check of the wait.
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<div id=\"late\">Late</div>'), 300)");
    $page->assertSeeAnythingIn('late');

    Playwright::setTimeout(500);
    $url = site().'/content.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertDontSeeIn('#news', 'RAIN'))))
        ->toBe(sprintf("Expected not to see text [RAIN] within element [#news] on the page initially with the url [%s], but it was found.\nFailed asserting that 1 is identical to 0.", $url))
        // As in 5.3.0, a hidden text is found, and each match of the class counts.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertDontSeeIn('#news', 'secret'))))
        ->toBe(sprintf("Expected not to see text [secret] within element [#news] on the page initially with the url [%s], but it was found.\nFailed asserting that 1 is identical to 0.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertDontSeeIn('.card', 'card'))))
        ->toBe(sprintf("Expected not to see text [card] within element [.card] on the page initially with the url [%s], but it was found.\nFailed asserting that 2 is identical to 0.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSeeAnythingIn('#empty'))))
        ->toBe(failure(fn (): mixed => expect('')->not->toBeEmpty(sprintf('Expected element [#empty] to contain some text on the page initially with the url [%s], but it was empty.', $url))))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSeeNothingIn('#spaced'))))
        ->toBe(sprintf("Expected element [#spaced] to be empty on the page initially with the url [%s], but it contained text: [ ].\nFailed asserting that a string is empty.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSeeNothingIn('#news'))))
        ->toBe(sprintf("Expected element [#news] to be empty on the page initially with the url [%s], but it contained text: [NewsRain todaySecret plan].\nFailed asserting that a string is empty.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSeeNothingIn('#missing'))))
        ->toBe(sprintf('Reading the text of `#missing` did not happen within 500 ms on %s: no element matches. %s', $url, TimeoutException::RAISE));
});

it('asserts that a link is seen or not seen', function (): void {
    $page = opened(site().'/content.html');

    // By its whole text, its id, its name and CSS, as pest-plugin-browser guesses it; any element,
    // not only a link, such as the span `New`. A part of the text does not match.
    $page->assertSeeLink('Docs')
        ->assertSeeLink('docs')
        ->assertSeeLink('subscribe')
        ->assertSeeLink('nav a[href="/docs"]')
        ->assertSeeLink('New')
        ->assertDontSeeLink('Blog')
        ->assertDontSeeLink('#blog')
        ->assertDontSeeLink('Doc');

    Playwright::setTimeout(500);
    $url = site().'/content.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertSeeLink('Help'))))
        ->toBe(sprintf("Expected to see link with text [Help] on the page initially with the url [%s], but it was not found or not visible.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSeeLink('Doc'))))
        ->toBe(sprintf("Expected to see link with text [Doc] on the page initially with the url [%s], but it was not found or not visible.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSeeLink('Blog'))))
        ->toBe(sprintf("Expected to see link with text [Blog] on the page initially with the url [%s], but it was not found or not visible.\nFailed asserting that false is true.", $url))
        // A CSS selector is strict, as `isVisible()` of Playwright.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSeeLink('nav > a'))))
        ->toBe(sprintf('The selector `nav > a` matches 2 elements on %s; a strict locator needs one.', $url))
        // A hidden link is in the document, so it is seen.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertDontSeeLink('Help'))))
        ->toBe(sprintf("Expected not to see link with text [Help] on the page initially with the url [%s], but it was found.\nFailed asserting that 1 is identical to 0.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertDontSeeLink('nav > a'))))
        ->toBe(sprintf("Expected not to see link with text [nav > a] on the page initially with the url [%s], but it was found.\nFailed asserting that 2 is identical to 0.", $url));
});

it('counts every element of a selector, also beyond 100', function (): void {
    $page = opened(site().'/content.html');

    $page->assertCount('.card', 2)
        ->assertCount('body > section', 3)
        ->assertCount('#list li', 0)
        ->assertNotPresent('#list li')
        ->assertNotPresent('Blog');

    // 150 items, each counted; 5.3.0 stops at 100.
    $page->script("document.getElementById('list').innerHTML = '<li>Item</li>'.repeat(150)");
    $page->assertCount('#list li', 150)
        ->assertCount('Item', 150);

    Playwright::setTimeout(500);
    $url = site().'/content.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount('#list li', 100))))
        ->toBe(sprintf("Expected to find 100 elements matching [#list li] on the page initially with the url [%s], but found 150.\nFailed asserting that 150 is identical to 100.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertNotPresent('#list li'))))
        ->toBe(sprintf("Expected element [#list li] not to be present in the DOM on the page initially with the url [%s], but it was found.\nFailed asserting that 150 is identical to 0.", $url))
        // A hidden element is present.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertNotPresent('Help'))))
        ->toBe(sprintf("Expected element [Help] not to be present in the DOM on the page initially with the url [%s], but it was found.\nFailed asserting that 1 is identical to 0.", $url));
});

it('asserts the source of the page and of an element', function (): void {
    $page = opened(site().'/content.html');

    // The HTML of the page as it is now, with its doctype, and the HTML inside an element by CSS
    // and by id, without the element itself.
    $page->assertSourceHas('<!DOCTYPE html>')
        ->assertSourceHas('<p hidden="">Secret plan</p>')
        ->assertSourceMissing('<blink>')
        ->assertSourceInHas('#news', '<b>today</b>')
        ->assertSourceInHas('news', '<h2>News</h2>')
        ->assertSourceInMissing('#news', '<section')
        ->assertSourceInMissing('.card >> nth=0', 'Second card');

    $page->script("document.getElementById('empty').innerHTML = '<em>Filled</em>'");
    $page->assertSourceHas('<div id="empty"><em>Filled</em></div>')
        ->assertSourceInHas('empty', '<em>Filled</em>');

    // An element that the page adds later is found by its id at a later check of the wait.
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<div id=\"late\"><i>Late</i></div>'), 300)");
    $page->assertSourceInHas('late', '<i>Late</i>');

    Playwright::setTimeout(500);
    $url = site().'/content.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertSourceHas('<blink>'))))
        ->toBe(sprintf("Expected page source to contain [<blink>] on the page initially with the url [%s], but it was not found.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSourceMissing('<h2>News</h2>'))))
        ->toBe(sprintf("Expected page source not to contain [<h2>News</h2>] on the page initially with the url [%s], but it was found.\nFailed asserting that true is false.", $url))
        // As in 5.3.0, the message of an element names the page source.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSourceInHas('#news', 'First card'))))
        ->toBe(sprintf("Expected page source to contain [First card] on the page initially with the url [%s], but it was not found.\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSourceInMissing('#news', '<b>today</b>'))))
        ->toBe(sprintf("Expected page source not to contain [<b>today</b>] on the page initially with the url [%s], but it was found.\nFailed asserting that true is false.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSourceInHas('.card', 'card'))))
        ->toBe(sprintf('The selector `.card` matches 2 elements on %s; a strict locator needs one.', $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertSourceInHas('#missing', 'x'))))
        ->toBe(sprintf('Reading the HTML of `#missing` did not happen within 500 ms on %s: no element matches. %s', $url, TimeoutException::RAISE));
});

it('asserts a part of an attribute, an aria attribute and a data attribute', function (): void {
    $page = opened(site().'/content.html');

    // Without the attribute, `assertAttributeDoesntContain()` passes and counts no assertion, as
    // in 5.3.0.
    $count = Assert::getCount();
    $page->assertAttributeDoesntContain('#hint', 'rel', 'badge');

    expect(Assert::getCount() - $count)->toBe(0);

    // By CSS and by id.
    $page->assertAttributeContains('#hint', 'class', 'badge-new')
        ->assertAttributeContains('hint', 'title', 'Fre')
        ->assertAttributeDoesntContain('#hint', 'class', 'old')
        ->assertAriaAttribute('#hint', 'label', 'New items')
        ->assertAriaAttribute('hint', 'expanded', 'false')
        ->assertDataAttribute('#hint', 'count', 3)
        ->assertDataAttribute('hint', 'state', 'ready');

    // An attribute that the page sets later is read at a later check of the wait.
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<i id=\"late\" class=\"late badge\" data-step=\"2\"></i>'), 300)");
    $page->assertAttributeContains('late', 'class', 'late')
        ->assertDataAttribute('late', 'step', 2);

    Playwright::setTimeout(500);
    $url = site().'/content.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertAttributeContains('#hint', 'class', 'Badge'))))
        ->toBe(sprintf("Expected attribute [class] of element [#hint] to contain [Badge] on the page initially with the url [%s], but found [badge badge-new].\nFailed asserting that false is true.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertAttributeContains('#hint', 'rel', 'badge'))))
        ->toBe(failure(fn (): mixed => expect()->not->toBeNull(sprintf('Expected element [#hint] to have attribute [rel] on the page initially with the url [%s], but it was not found.', $url))))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertAttributeDoesntContain('#hint', 'class', 'new'))))
        ->toBe(sprintf("Expected attribute [class] of element [#hint] not to contain [new] on the page initially with the url [%s], but found [badge badge-new].\nFailed asserting that true is false.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertAriaAttribute('#hint', 'expanded', 'true'))))
        ->toBe(sprintf("Expected element [#hint] to have attribute [aria-expanded] with value [true] on the page initially with the url [%s], but found [false].\nFailed asserting that two strings are identical.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertDataAttribute('#hint', 'count', 4))))
        ->toBe(sprintf("Expected element [#hint] to have attribute [data-count] with value [4] on the page initially with the url [%s], but found [3].\nFailed asserting that two strings are identical.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertAttributeContains('#missing', 'class', 'x'))))
        ->toBe(sprintf('Reading the attribute class of `#missing` did not happen within 500 ms on %s: no element matches. %s', $url, TimeoutException::RAISE));
});

it('asserts the value of a script, and names both values when they differ', function (): void {
    $page = opened(site().'/content.html');

    // An expression, a comparison, a function, and a promise, which is awaited.
    $page->assertScript('window.answer', 42)
        ->assertScript("document.title === 'Content'")
        ->assertScript('document.title', 'Content')
        ->assertScript('function() { return 1 + 1; }', 2)
        ->assertScript('Promise.resolve(7)', 7)
        ->assertScript('null', null);

    Playwright::setTimeout(500);
    $url = site().'/content.html';

    // An expression without a comparison becomes the body of a function, and the message names it so.
    expect(withoutPicture(failure(fn (): mixed => $page->assertScript('document.title', 'Other'))))
        ->toBe(sprintf("Expected JavaScript expression [function() { return document.title; }] to evaluate to 'Other' on the page initially with the url [%s], but got 'Content'.\nFailed asserting that two strings are identical.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertScript('window.answer > 50'))))
        ->toBe(sprintf("Expected JavaScript expression [window.answer > 50] to evaluate to true on the page initially with the url [%s], but got false.\nFailed asserting that false is identical to true.", $url))
        // The types must match: a number is not its string.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertScript('window.answer', '42'))))
        ->toBe(sprintf("Expected JavaScript expression [function() { return window.answer; }] to evaluate to '42' on the page initially with the url [%s], but got 42.\nFailed asserting that 42 is identical to '42'.", $url))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertScript('[1, 2]', 2))))
        ->toStartWith(sprintf('Expected JavaScript expression [function() { return [1, 2]; }] to evaluate to 2 on the page initially with the url [%s], but got array.', $url))
        // As in 5.3.0, an expression that starts with `return ` stays as it is, which the browser
        // does not parse.
        ->and(withoutPicture(failure(fn (): mixed => $page->assertScript('return 1', 1))))
        ->toContain('Illegal return statement');
});
