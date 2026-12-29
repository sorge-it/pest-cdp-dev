<?php

declare(strict_types=1);

use Pest\Browser\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\Selector;

/**
 * The id of each element of the locator, in the order of Playwright, or its text when it has
 * no id.
 *
 * @return list<string>
 */
function foundBy(Locator $locator): array
{
    return array_map(static fn (Locator $element): string => $element->getAttribute('id') ?? trim((string) $element->textContent()), $locator->all());
}

/**
 * As `foundBy()`, for a selector on the page.
 *
 * @return list<string>
 */
function matchesOf(PendingAwaitablePage $page, string $selector): array
{
    return foundBy($page->page()->locator($selector));
}

/**
 * The message of the error of a selector that Playwright rejects.
 */
function rejection(PendingAwaitablePage $page, string $selector): string
{
    try {
        $page->page()->locator($selector)->count();
    } catch (BrowserException $browserException) {
        return $browserException->getMessage();
    }

    throw new RuntimeException('The selector did not fail.');
}

it('finds elements by the pseudo-classes of Playwright in CSS', function (): void {
    $page = opened(site().'/engines.html');

    // `:text()` takes the smallest element with the text; `:text-is()` the whole text; `:light()`
    // does not enter a shadow root.
    expect(matchesOf($page, 'button.action:visible'))->toBe(['go'])
        ->and(matchesOf($page, 'css=button.action:visible'))->toBe(['go'])
        ->and(matchesOf($page, 'section:has-text("hello world")'))->toBe(['texts'])
        ->and(matchesOf($page, ':text("hello world")'))->toBe(['greeting'])
        ->and(matchesOf($page, 'css=:text-is("Go on")'))->toBe(['go'])
        ->and(matchesOf($page, ':text-is("go on")'))->toBe([])
        ->and(matchesOf($page, 'span:text-matches("^price: [0-9]+ eur$", "i")'))->toBe(['price'])
        ->and(matchesOf($page, ':nth-match(#list li, 2)'))->toBe(['Two more'])
        ->and(matchesOf($page, 'x-shadow span'))->toBe(['shadowed'])
        ->and(matchesOf($page, ':light(x-shadow span)'))->toBe([])
        ->and(matchesOf($page, ':light(#go)'))->toBe(['go'])
        ->and(matchesOf($page, 'css:light=#go'))->toBe(['go'])
        ->and(matchesOf($page, 'css:light=x-shadow span'))->toBe([]);

    $page->assertCount('button.action:visible', 1);

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount('button.action:visible', 2))))
        ->toBe(sprintf("Expected to find 2 elements matching [button.action:visible] on the page initially with the url [%s], but found 1.\nFailed asserting that 1 is identical to 2.", site().'/engines.html'))
        ->and(rejection($page, ':nth-match(li)'))
        ->toBe(sprintf('The selector `:nth-match(li)` on %s is not valid: Error: "nth-match" engine expects non-empty selector list and an index argument', site().'/engines.html'));
});

it('finds elements by their position to other elements', function (): void {
    $page = opened(site().'/engines.html');

    // The closest element comes first, by the last of the pseudo-classes; `:near()` takes 50
    // pixels, or the given distance.
    expect(matchesOf($page, '.layout span:left-of(#center)'))->toBe(['west'])
        ->and(matchesOf($page, '.layout span:right-of(#center)'))->toBe(['east', 'far'])
        ->and(matchesOf($page, '.layout span:above(#center)'))->toBe(['north'])
        ->and(matchesOf($page, '.layout span:below(#center)'))->toBe(['south'])
        ->and(matchesOf($page, '.layout span:near(#center)'))->toBe(['east', 'west', 'north', 'south'])
        ->and(matchesOf($page, '.layout span:near(#center, 30)'))->toBe(['east'])
        ->and(matchesOf($page, '.layout span:right-of(#west):left-of(#far)'))->toBe(['east', 'center', 'north', 'south']);

    $page->assertVisible('.layout span:right-of(#center) >> nth=0');

    Playwright::setTimeout(500);
    $url = site().'/engines.html';

    // The server of Playwright 1.65.1 knows no engine of these names, so it rejects them.
    expect(withoutPicture(failure(fn (): mixed => $page->assertCount('.layout span:above(#north)', 1))))
        ->toBe(sprintf("Expected to find 1 elements matching [.layout span:above(#north)] on the page initially with the url [%s], but found 0.\nFailed asserting that 0 is identical to 1.", $url))
        ->and(rejection($page, '.layout span >> left-of="#center"'))
        ->toBe(sprintf('The selector `.layout span >> left-of="#center"` on %s is not valid: Error: Unknown engine "left-of" while parsing selector .layout span >> left-of="#center"', $url))
        ->and(array_map(static fn (string $name): string => rejection($page, sprintf('.layout span >> %s="#center"', $name)), ['right-of', 'above', 'below', 'near']))
        ->toBe(array_map(static fn (string $name): string => sprintf('The selector `.layout span >> %1$s="#center"` on %2$s is not valid: Error: Unknown engine "%1$s" while parsing selector .layout span >> %1$s="#center"', $name, $url), ['right-of', 'above', 'below', 'near']))
        ->and(rejection($page, 'near="#center"'))
        ->toBe(sprintf('The selector `near="#center"` on %s is not valid: Error: "near" selector cannot be first', $url));

    // A method of the page repeats the call until the timeout, as the original does; `click()`
    // runs once, so it fails at once.
    Playwright::setTimeout(1_500);
    $start = hrtime(true);
    $message = withoutPicture(failure(fn (): mixed => $page->assertCount('.layout span >> left-of="#center"', 1)));
    $repeated = (hrtime(true) - $start) / 1e9;
    $start = hrtime(true);
    $once = withoutPicture(failure(fn (): mixed => $page->click('.layout span >> left-of="#center"')));

    expect($message)->toContain('is not valid: Error: Unknown engine "left-of" while parsing selector .layout span >> left-of="#center"')
        ->and($repeated)->toBeGreaterThanOrEqual(1.4)
        ->and($once)->toContain('is not valid: Error: Unknown engine "left-of"')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(1.4);
});

it('finds elements by XPath', function (): void {
    $page = opened(site().'/engines.html');

    // An XPath does not enter a shadow root.
    expect($page->page()->locator('xpath=//button')->count())->toBe(8)
        ->and($page->page()->locator('//button')->count())->toBe(8)
        ->and(matchesOf($page, '(//ul/li)[2]'))->toBe(['Two more'])
        ->and(matchesOf($page, '#greeting >> ..'))->toBe(['texts'])
        ->and(matchesOf($page, 'xpath=//span[@id="center"]/following-sibling::span[1]'))->toBe(['west'])
        ->and(matchesOf($page, '#list >> xpath=li[last()]'))->toBe(['Three'])
        ->and(matchesOf($page, 'xpath=//span[@id="shadowed"]'))->toBe([]);

    // A method of the page reads `//path` as an id, a name or a text, as the original does.
    expect($page->text('//path'))->toBe('//path');

    $page->assertCount('xpath=//ul/li', 3);

    Playwright::setTimeout(500);
    $url = site().'/engines.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount('xpath=//ul/li', 2))))
        ->toBe(sprintf("Expected to find 2 elements matching [xpath=//ul/li] on the page initially with the url [%s], but found 3.\nFailed asserting that 3 is identical to 2.", $url))
        ->and(rejection($page, 'xpath=//li['))
        ->toStartWith(sprintf('The selector `xpath=//li[` on %s is not valid: SyntaxError: ', $url));
});

it('finds elements by text=, a text in quotes and a regular expression', function (): void {
    $page = opened(site().'/engines.html');

    // Without quotes the text matches a part, in any case; in quotes the whole text of one text
    // node, but in `internal:text` the whole text of the element. Each takes the smallest element,
    // and `text=` enters a shadow root, `text:light=` does not.
    expect(matchesOf($page, 'text=go on'))->toBe(['go'])
        ->and(matchesOf($page, 'text=hello WORLD'))->toBe(['greeting'])
        ->and(matchesOf($page, 'text="Go on"'))->toBe(['go'])
        ->and(matchesOf($page, 'text="Go"'))->toBe([])
        ->and(matchesOf($page, '"Hello"'))->toBe(['greeting'])
        ->and(matchesOf($page, '"Hello world"'))->toBe([])
        ->and(matchesOf($page, "'Go on'"))->toBe(['go'])
        ->and(matchesOf($page, 'text=/^price: \d+/i'))->toBe(['price'])
        ->and(matchesOf($page, 'internal:text=/price: \d+ eur/i'))->toBe(['price'])
        ->and(matchesOf($page, 'text=Shadow text'))->toBe(['shadowed'])
        ->and(matchesOf($page, 'text:light=Shadow text'))->toBe([])
        ->and(matchesOf($page, 'text:light=Go on'))->toBe(['go'])
        ->and(matchesOf($page, 'internal:text="hello"i'))->toBe(['greeting'])
        ->and(matchesOf($page, 'internal:text="Hello world"s'))->toBe(['greeting'])
        ->and(matchesOf($page, Selector::getByTextSelector('Go on', true)))->toBe(['go']);

    $page->assertCount('text="Go on"', 1);

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount('text="Go"', 1))))
        ->toBe(sprintf("Expected to find 1 elements matching [text=\"Go\"] on the page initially with the url [%s], but found 0.\nFailed asserting that 0 is identical to 1.", site().'/engines.html'))
        // A method of the page guesses an id first, and a text in quotes breaks that CSS, as in the
        // original.
        ->and(withoutPicture(failure(fn (): mixed => $page->text('"quoted"'))))
        ->toContain("SyntaxError: Failed to execute 'querySelectorAll' on 'Document': '[id=\"\"quoted\"\"]' is not a valid selector.");
});

it('finds elements by an attribute engine and by the attribute selectors of Support\Selector', function (): void {
    $page = opened(site().'/engines.html');

    // Each engine enters a shadow root, but not with `:light`.
    expect(matchesOf($page, 'id=go'))->toBe(['go'])
        ->and(matchesOf($page, 'data-testid=go-button'))->toBe(['go'])
        ->and(matchesOf($page, 'data-test-id=go-id'))->toBe(['go'])
        ->and(matchesOf($page, 'data-test=go-test'))->toBe(['go'])
        ->and(matchesOf($page, 'data-testid=inner'))->toBe(['Inside'])
        ->and(matchesOf($page, 'data-testid:light=inner'))->toBe([])
        ->and(matchesOf($page, 'id:light=go'))->toBe(['go'])
        ->and(matchesOf($page, 'data-testid:light=go-button'))->toBe(['go'])
        ->and(matchesOf($page, 'data-test-id:light=go-id'))->toBe(['go'])
        ->and(matchesOf($page, 'data-test:light=go-test'))->toBe(['go'])
        ->and(matchesOf($page, 'data-test-id=deep-id'))->toBe(['Deep'])
        ->and(matchesOf($page, 'data-test-id:light=deep-id'))->toBe([])
        ->and(matchesOf($page, 'data-test=deep-test'))->toBe(['Deep'])
        ->and(matchesOf($page, 'data-test:light=deep-test'))->toBe([])
        ->and(matchesOf($page, 'id:light=shadowed'))->toBe([])
        ->and(matchesOf($page, 'internal:attr=[title="start"i]'))->toBe(['go'])
        ->and(matchesOf($page, 'internal:attr=[title=/^St/]'))->toBe(['go'])
        ->and(matchesOf($page, 'internal:testid=[data-testid="inner"s]'))->toBe(['Inside'])
        ->and(matchesOf($page, Selector::getByPlaceholderSelector('search', false)))->toBe(['search'])
        ->and(matchesOf($page, Selector::getByPlaceholderSelector('Search here', true)))->toBe(['search'])
        ->and(matchesOf($page, Selector::getByPlaceholderSelector('search', true)))->toBe([])
        ->and(matchesOf($page, Selector::getByAltTextSelector('logo', false)))->toBe(['logo'])
        ->and(matchesOf($page, Selector::getByTitleSelector('Start', true)))->toBe(['go'])
        ->and(matchesOf($page, Selector::getByTestIdSelector('data-testid', 'go-button')))->toBe(['go'])
        ->and(matchesOf($page, Selector::getByAttributeTextSelector('data-test', 'GO', false)))->toBe(['go']);

    $page->assertCount(Selector::getByTestIdSelector('data-test', 'go-test'), 1);

    Playwright::setTimeout(500);
    $url = site().'/engines.html';

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount(Selector::getByTestIdSelector('data-testid', 'go'), 1))))
        ->toBe(sprintf("Expected to find 1 elements matching [internal:testid=[data-testid=\"go\"]] on the page initially with the url [%s], but found 0.\nFailed asserting that 0 is identical to 1.", $url))
        ->and(rejection($page, 'internal:attr=[title="Start"][id="go"]'))
        ->toBe(sprintf('The selector `internal:attr=[title="Start"][id="go"]` on %s is not valid: Error: Malformed attribute selector: [title="Start"][id="go"]', $url));
});

it('chains selectors with >>, nth=, visible=, * and the nested engines of Playwright', function (): void {
    $page = opened(site().'/engines.html');

    expect(matchesOf($page, '#list >> li'))->toBe(['One', 'Two more', 'Three'])
        ->and(matchesOf($page, '#list >> li >> nth=1'))->toBe(['Two more'])
        ->and(matchesOf($page, '#list li >> nth=-1'))->toBe(['Three'])
        ->and(matchesOf($page, '#list li >> nth=1 >> span'))->toBe(['more'])
        ->and(matchesOf($page, '#list li >> nth=0 >> span'))->toBe([])
        ->and(matchesOf($page, 'button.action >> visible=true'))->toBe(['go'])
        ->and(matchesOf($page, 'button.action >> visible=false'))->toBe(['stop'])
        ->and(matchesOf($page, '.card >> internal:has="text=Apple" >> button'))->toBe(['Buy'])
        ->and(matchesOf($page, '.card >> internal:has-not="text=Apple" >> button'))->toBe(['Sell'])
        ->and(matchesOf($page, '.card >> internal:has-text="pear"i >> button'))->toBe(['Sell'])
        ->and(matchesOf($page, '.card >> internal:has-not-text="pear"i >> button'))->toBe(['Buy'])
        ->and(matchesOf($page, 'button >> internal:and="[title]"'))->toBe(['go'])
        ->and(matchesOf($page, '#price >> internal:or="#go"'))->toBe(['go', 'price'])
        ->and(matchesOf($page, '#list >> internal:chain="li >> nth=2"'))->toBe(['Three'])
        ->and(matchesOf($page, '#go >> internal:describe="The start button"'))->toBe(['go'])
        ->and(matchesOf($page, '#greeting >> internal:control=component'))->toBe(['world'])
        ->and(matchesOf($page, '#list >> internal:control=component'))->toBe(['list'])
        ->and(matchesOf($page, '#go >> internal:control=return-empty'))->toBe([])
        // Playwright finds an element of `aria-ref=` only in its last ARIA snapshot.
        ->and(matchesOf($page, 'aria-ref=e2'))->toBe([]);

    // `*` takes the element of its part that holds the parts after it; a locator inside another
    // joins both with `>>`.
    expect($page->page()->locator('*css=ul >> text=Two')->getAttribute('id'))->toBe('list')
        ->and($page->page()->locator('#list >> *css=li >> span')->textContent())->toBe('Two more')
        // `nth=` first takes one of the roots, and the page is the only one.
        ->and($page->page()->locator('nth=0 >> #list li')->count())->toBe(3)
        ->and($page->page()->locator('nth=1 >> #list li')->count())->toBe(0)
        ->and($page->page()->locator('.card')->getByText('Sell')->count())->toBe(1);

    $page->click('.card >> internal:has="text=Apple" >> button');

    expect($page->script('window.bought'))->toBe('Apple');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount('#list >> li >> visible=false', 1))))
        ->toBe(sprintf("Expected to find 1 elements matching [#list >> li >> visible=false] on the page initially with the url [%s], but found 0.\nFailed asserting that 0 is identical to 1.", site().'/engines.html'));
});

it('finds a field by its label, aria-labelledby and aria-label', function (): void {
    $page = opened(site().'/engines.html');

    expect(matchesOf($page, Selector::getByLabelSelector('your name', false)))->toBe(['name'])
        ->and(matchesOf($page, Selector::getByLabelSelector('Your name', true)))->toBe(['name'])
        ->and(matchesOf($page, Selector::getByLabelSelector('Your', true)))->toBe([])
        ->and(matchesOf($page, Selector::getByLabelSelector('Email', true)))->toBe(['email'])
        ->and(matchesOf($page, Selector::getByLabelSelector('phone', false)))->toBe(['phone'])
        ->and(matchesOf($page, Selector::getByLabelSelector('City', true)))->toBe(['city'])
        ->and(matchesOf($page, Selector::getByLabelSelector('Terms', true)))->toBe(['terms'])
        ->and(matchesOf($page, 'internal:label=/^ma/i'))->toBe(['Home Blog']);

    $page->fill(Selector::getByLabelSelector('City', true), 'Berlin')
        ->assertValue('#city', 'Berlin');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount(Selector::getByLabelSelector('Your', true), 1))))
        ->toBe(sprintf("Expected to find 1 elements matching [internal:label=\"Your\"s] on the page initially with the url [%s], but found 0.\nFailed asserting that 0 is identical to 1.", site().'/engines.html'));
});

it('finds elements by role, accessible name and state, as Playwright does', function (): void {
    $page = opened(site().'/engines.html');

    // An element hidden by its style or by `aria-hidden` has no role, unless `include-hidden`;
    // the name comes from the text, a label, `alt`, `aria-label` and the content of `::before`.
    // `role=` compares the whole name, with `i` in any case; `internal:role` with `i` a part of it.
    expect($page->page()->locator('role=button')->count())->toBe(7)
        ->and($page->page()->locator('role=button[include-hidden]')->count())->toBe(9)
        ->and(matchesOf($page, 'role=button[name="Go on"]'))->toBe(['go'])
        ->and(matchesOf($page, 'role=button[name="go on"]'))->toBe([])
        ->and(matchesOf($page, 'role=button[name="go on"i]'))->toBe(['go'])
        ->and(matchesOf($page, 'role=button[name="go"i]'))->toBe([])
        ->and(matchesOf($page, 'role=button[name=valueOf]'))->toBe([])
        ->and(matchesOf($page, 'internal:role=button[name="go"i]'))->toBe(['go'])
        ->and(matchesOf($page, 'role=button[name=/^(Buy|Sell)$/]'))->toBe(['Buy', 'Sell'])
        ->and(matchesOf($page, 'role=button[disabled]'))->toBe(['Send'])
        ->and(matchesOf($page, 'role=button[pressed]'))->toBe(['Bold'])
        ->and(matchesOf($page, 'role=button[expanded=false]'))->toBe(['Menu'])
        ->and(matchesOf($page, 'role=checkbox[checked]'))->toBe(['terms'])
        ->and(matchesOf($page, 'role=checkbox[checked=false]'))->toBe(['news'])
        ->and(matchesOf($page, 'role=tab[selected]'))->toBe(['First'])
        ->and($page->page()->locator('role=heading')->count())->toBe(5)
        ->and(matchesOf($page, 'role=heading[level=4]'))->toBe(['Apple', 'Pear'])
        ->and(matchesOf($page, 'role=heading[name="Tick Sub"s]'))->toBe(['tick'])
        ->and(matchesOf($page, 'role=link[description="Articles and notes"]'))->toBe(['Blog'])
        ->and(matchesOf($page, 'role=navigation[name="Main"]'))->toBe(['Home Blog'])
        ->and(matchesOf($page, 'role=textbox[name="Your name"]'))->toBe(['name'])
        ->and(matchesOf($page, 'role=textbox[name="Phone number"]'))->toBe(['phone'])
        ->and(matchesOf($page, 'role=img[name="Company logo"]'))->toBe(['logo'])
        ->and(matchesOf($page, Selector::getByRoleSelector('button', ['name' => 'Go on', 'exact' => true])))->toBe(['go'])
        ->and(matchesOf($page, Selector::getByRoleSelector('checkbox', ['checked' => false])))->toBe(['news'])
        ->and(matchesOf($page, Selector::getByRoleSelector('button', ['name' => 'Ghost', 'includeHidden' => true])))->toBe(['Ghost']);

    $page->check(Selector::getByRoleSelector('checkbox', ['name' => 'News']));

    expect($page->page()->locator('#news')->isChecked())->toBeTrue();

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertCount('role=button[name="Ghost"]', 1))))
        ->toBe(sprintf("Expected to find 1 elements matching [role=button[name=\"Ghost\"]] on the page initially with the url [%s], but found 0.\nFailed asserting that 0 is identical to 1.", site().'/engines.html'));
});

it('finds elements by each getBy method on the page and inside a locator', function (): void {
    $page = opened(site().'/engines.html')->page();
    $texts = $page->locator('#texts');
    $form = $page->locator('#form');

    // By default a part of the text in any case, with `$exact` the whole text.
    expect(foundBy($page->getByText('hello')))->toBe(['greeting'])
        ->and(foundBy($page->getByAltText('logo')))->toBe(['logo'])
        ->and(foundBy($page->getByAltText('logo', true)))->toBe([])
        ->and(foundBy($page->getByLabel('your name')))->toBe(['name'])
        ->and(foundBy($page->getByLabel('your name', true)))->toBe([])
        ->and(foundBy($page->getByPlaceholder('search')))->toBe(['search'])
        ->and(foundBy($page->getByPlaceholder('search', true)))->toBe([])
        ->and(foundBy($page->getByTitle('start')))->toBe(['go'])
        ->and(foundBy($page->getByTitle('start', true)))->toBe([])
        ->and(foundBy($page->getByTestId('go-button')))->toBe(['go'])
        ->and(foundBy($page->getByTestId('go')))->toBe([])
        ->and(foundBy($page->getByRole('tab')))->toBe(['First', 'Second'])
        ->and(foundBy($page->getByRole('button', ['name' => 'go'])))->toBe(['go'])
        ->and(foundBy($page->getByRole('button', ['name' => 'go', 'exact' => true])))->toBe([]);

    expect(foundBy($texts->getByText('hello')))->toBe(['greeting'])
        ->and(foundBy($texts->getByText('hello', true)))->toBe([])
        ->and(foundBy($texts->getByText('Hello world', true)))->toBe(['greeting'])
        ->and(foundBy($texts->getByAltText('logo')))->toBe(['logo'])
        ->and(foundBy($texts->getByAltText('logo', true)))->toBe([])
        ->and(foundBy($form->getByAltText('logo')))->toBe([])
        ->and(foundBy($form->getByLabel('your name')))->toBe(['name'])
        ->and(foundBy($form->getByLabel('your name', true)))->toBe([])
        ->and(foundBy($texts->getByLabel('your name')))->toBe([])
        ->and(foundBy($texts->getByPlaceholder('search')))->toBe(['search'])
        ->and(foundBy($texts->getByPlaceholder('search', true)))->toBe([])
        ->and(foundBy($form->getByPlaceholder('search')))->toBe([])
        ->and(foundBy($texts->getByTitle('start')))->toBe(['go'])
        ->and(foundBy($texts->getByTitle('start', true)))->toBe([])
        ->and(foundBy($form->getByTitle('start')))->toBe([])
        ->and(foundBy($texts->getByTestId('go-button')))->toBe(['go'])
        ->and(foundBy($form->getByTestId('go-button')))->toBe([])
        ->and(foundBy($page->locator('.cards')->getByRole('button')))->toBe(['Buy', 'Sell'])
        ->and(foundBy($form->getByRole('checkbox', ['checked' => true])))->toBe(['terms']);
});

it('takes the first, the last, the nth or all elements of a locator, and searches in them', function (): void {
    $page = opened(site().'/engines.html');
    $list = $page->page()->locator('#list');
    $items = $list->locator('li');

    expect($items->first()->textContent())->toBe('One')
        ->and($items->last()->textContent())->toBe('Three')
        ->and($items->nth(1)->textContent())->toBe('Two more')
        ->and($items->nth(3)->count())->toBe(0)
        ->and(foundBy($items->nth(1)->locator('span')))->toBe(['more'])
        ->and(array_map(static fn (Locator $item): ?string => $item->textContent(), $items->all()))->toBe(['One', 'Two more', 'Three'])
        ->and($list->locator('.nope')->all())->toBe([]);

    $page->script("document.getElementById('list').insertAdjacentHTML('beforeend', '<li>More</li>'.repeat(117))");

    expect($items->all())->toHaveCount(120);
});

it('filters a locator by a text and by another locator, and combines two locators', function (): void {
    $page = opened(site().'/engines.html')->page();
    $cards = $page->locator('.card');
    $buttons = static fn (Locator $locator): array => foundBy($locator->locator('button'));

    expect($buttons($cards->filter(['hasText' => 'apple'])))->toBe(['Buy'])
        ->and($buttons($cards->filter(['hasNotText' => 'apple'])))->toBe(['Sell'])
        ->and($buttons($cards->filter(['has' => $page->getByRole('button', ['name' => 'Buy'])])))->toBe(['Buy'])
        ->and($buttons($cards->filter(['hasNot' => $page->getByRole('button', ['name' => 'Buy'])])))->toBe(['Sell'])
        ->and($buttons($cards->filter(['has' => $page->locator('h4')->filter(['hasText' => 'Pear'])])))->toBe(['Sell'])
        ->and($buttons($cards->filter(['hasText' => 'Apple', 'has' => $page->getByText('Sell')])))->toBe([])
        ->and($buttons($cards->nth(1)->filter(['hasText' => 'pear'])))->toBe(['Sell'])
        ->and($buttons($cards->filter()))->toBe(['Buy', 'Sell'])
        ->and($buttons($cards->filterBySelector('h4:text("Pear")')))->toBe(['Sell'])
        ->and($buttons($cards->filterBySelector('> h4')))->toBe(['Buy', 'Sell'])
        // A string searches inside, as `locator()`.
        ->and(foundBy($cards->filter('h4')))->toBe(['Apple', 'Pear']);

    expect(foundBy($page->locator('button')->and($page->getByTitle('Start'))))->toBe(['go'])
        ->and(foundBy($cards->locator('button')->and($page->getByTitle('Start'))))->toBe([])
        ->and(foundBy($page->locator('#price')->or($page->getByText('Go on'))))->toBe(['go', 'price'])
        ->and(foundBy($page->locator('#list')->locator('li')->or($page->locator('#go'))))->toBe(['go', 'One', 'Two more', 'Three']);

    $page->evaluate("document.querySelector('.card h4').textContent = 'The \"red\" >> apple'");

    expect($buttons($cards->filter(['hasText' => '"red" >> a'])))->toBe(['Buy']);
});

it('fails for a chained locator without an element, or with several, and names its selector', function (): void {
    $page = opened(site().'/engines.html')->page();
    $url = site().'/engines.html';
    $cards = $page->unstrict(static fn (Page $page): Locator => $page->locator('.card'));
    Playwright::setTimeout(500);

    // Each locator from another one is strict, also from one that is not.
    expect($cards->textContent())->toContain('Apple')
        ->and(static fn (): ?string => $cards->filter()->textContent())
        ->toThrow(BrowserException::class, sprintf('The selector `.card` matches 2 elements on %s; a strict locator needs one.', $url))
        ->and(static fn () => $cards->getByRole('button')->click())
        ->toThrow(BrowserException::class, sprintf('The selector `.card >> internal:role=button` matches 2 elements on %s; a strict locator needs one.', $url))
        ->and(static fn () => $cards->filter(['has' => $page->locator('li')])->click())
        ->toThrow(TimeoutException::class, sprintf('The click on `.card >> internal:has="li"` did not happen within 500 ms on %s: no element matches.', $url))
        ->and(static fn () => $page->getByTitle('Nope')->click())
        ->toThrow(TimeoutException::class, sprintf('The click on `internal:attr=[title="Nope"i]` did not happen within 500 ms on %s: no element matches.', $url))
        // No hint at the `section` of the page, which is not inside the locator.
        ->and(static fn () => $cards->getByText('section', true)->click())
        ->toThrow(TimeoutException::class, sprintf('The click on `.card >> internal:text="section"s` did not happen within 500 ms on %s: no element matches.', $url));
});

it('fails at once for a selector that Playwright does not parse, and names it', function (string $selector, string $exception, string $message): void {
    $page = opened(site().'/engines.html');
    $url = site().'/engines.html';

    // Within the default timeout of five seconds, so the click does not wait for the selector.
    $start = hrtime(true);

    expect(static function () use ($page, $selector): void {
        $page->page()->locator($selector)->click();
    })
        ->toThrow($exception, str_replace(['{selector}', '{url}'], [$selector, $url], $message))
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(2.5);
})->with([
    'an unknown engine' => ['foo=bar', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Unknown engine "foo" while parsing selector foo=bar'],
    'an unknown engine in a nested one' => ['#go >> internal:has="foo=bar"', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Unknown engine "foo" while parsing selector #go >> internal:has="foo=bar"'],
    'a nested engine without JSON' => ['#go >> internal:has=#go', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Malformed selector: internal:has=#go'],
    'a nested engine first' => ['internal:has="#go"', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: "internal:has" selector cannot be first'],
    'two captures' => ['*css=#list >> *css=li', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Only one of the selectors can capture using * modifier'],
    'a capture with nth=' => ['*css=#list >> li >> nth=0', BrowserException::class, "The selector `{selector}` on {url} is not valid: Error: Can't query n-th element in a request with the capture."],
    'an attribute without its end' => ['role=button[name="Go]', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Unexpected end of selector while parsing selector `button[name="Go]`'],
    'a state that the role does not take' => ['role=button[level=2]', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: "level" attribute is only supported for roles: "heading", "listitem", "row", "treeitem"'],
    'an unknown attribute of a role' => ['role=button[color="red"]', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Unknown attribute "color", must be one of "checked", "description", "disabled", "expanded", "include-hidden", "level", "name", "pressed", "selected".'],
    'a string for a selector list' => [':light("x-shadow")', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Malformed selector "x-shadow"'],
    'a string for a selector list of the layout' => ['.layout span:near("#center")', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Malformed selector "#center"'],
    // An engine that fails as the code of Playwright fails, not with a message of its own, fails
    // the script.
    'an attribute without a value' => ['internal:attr=[title]', BrowserException::class, "The script failed on {url}: TypeError: Cannot read properties of null (reading 'toLowerCase')"],
    'an unknown control' => ['#go >> internal:control=foo', BrowserException::class, 'The selector `{selector}` on {url} is not valid: Error: Internal error, unknown internal:control selector foo'],
    'an engine of the main world' => ['_react=App', BrowserException::class, "The script failed on {url}: TypeError: Cannot read properties of undefined (reading 'queryAll')"],
    'an ARIA template with a wrong pattern' => ['aria-template={"kind":"role","role":"button","name":{"pattern":"("}}', BrowserException::class, 'The selector `{selector}` on {url} is not valid: SyntaxError: Invalid regular expression: /(/'],
    'an ARIA template that is no JSON' => ['aria-template=- button', BrowserException::class, 'The selector `{selector}` on {url} is not valid: SyntaxError: '],
]);

it('finds the elements of an ARIA template', function (string $selector, string $texts): void {
    $frame = mainFrame(opened(site().'/matchers.html')->page());

    expect(data_get(execute($frame, 'evalOnSelectorAll', ['selector' => $selector, 'expression' => '(elements) => elements.map((element) => element.textContent || element.id).join()', 'isFunction' => true, 'arg' => NO_ARGUMENT]), 'value.s'))->toBe($texts)
        ->and(execute($frame, 'queryCount', ['selector' => $selector]))->toBe(['value' => count(array_filter(explode(',', $texts)))])
        ->and(execute($frame, 'isVisible', ['selector' => $selector]))->toBe(['value' => $texts !== '']);
})->with([
    'a role' => ['aria-template={"kind":"role","role":"listitem"}', 'One,Two'],
    'a name' => ['aria-template={"kind":"role","role":"button","name":"Off","disabled":true}', 'Off'],
    'a text' => ['aria-template={"kind":"text","text":{"raw":"Two","normalized":"Two"}}', 'Two'],
    'after another selector' => ['ul >> aria-template={"kind":"role","role":"listitem"} >> nth=1', 'Two'],
    'none' => ['aria-template={"kind":"role","role":"table"}', ''],
    'a space before the template' => ['aria-template ={"kind":"role","role":"button","disabled":true}', 'Off'],
]);

it('enters a frame with internal:control=enter-frame and searches each frame with any-frame', function (): void {
    $page = framesPage();
    $url = site().'/frames.html';
    $locator = static fn (string $selector): Locator => $page->page()->locator($selector);

    // Into a frame of the same origin, through a frame of another site, and in any frame.
    expect($locator('#same >> internal:control=enter-frame >> #name')->textContent())->toBe('same')
        ->and($locator('#box >> iframe >> internal:control=enter-frame >> #inner >> internal:control=enter-frame >> #name')->textContent())->toBe('inner')
        ->and($locator('internal:control=any-frame >> [data-name=cross]')->textContent())->toBe('cross')
        ->and($locator('internal:control=any-frame >> h1')->textContent())->toBe('Frames')
        // A count goes into the first of the frames, as `queryCount()` of Playwright.
        ->and($locator('iframe >> internal:control=enter-frame >> #name')->count())->toBe(1)
        ->and($locator('internal:control=any-frame >> #missing')->count())->toBe(0);

    // An iframe whose frame the page does not hold, as the browser did not tell of it, has no match.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message): ?array => ($message['method'] ?? null) === 'Page.frameAttached' ? null : $message);

    try {
        $page->script("document.body.insertAdjacentHTML('beforeend', '<iframe id=\"untold\" src=\"/frame.html?name=untold\"></iframe>')");

        expect($locator('#untold >> internal:control=enter-frame >> #name')->count())->toBe(0);
    } finally {
        $restore();
    }

    $locator('#same >> internal:control=enter-frame >> #button')->click();

    expect($page->script("document.getElementById('same').contentWindow.events"))->toBe(['click false'])
        ->and($locator('#same >> internal:control=enter-frame >> #button')->isVisible())->toBeTrue();

    // As Playwright, each frame of `any-frame` is read before the one frame with matches acts.
    $page->script("const same = document.getElementById('same').contentDocument; for (const frame of [same, same.getElementById('inner').contentDocument]) frame.body.insertAdjacentHTML('beforeend', '<select id=\"pick\"><option>a</option><option>b</option></select>')");

    expect(fn () => $locator('internal:control=any-frame >> #pick')->selectOption('b'))
        ->toThrow(BrowserException::class, sprintf('The selector `internal:control=any-frame >> #pick` on %s failed: frameLocator() matched elements in multiple frames.', $url))
        ->and($page->script("document.getElementById('same').contentDocument.getElementById('pick').value"))->toBe('a');

    $page->script("document.getElementById('same').contentDocument.getElementById('inner').contentDocument.getElementById('pick').remove()");

    // An element in a hidden frame is not visible, and a click, a fill and a select wait for the frame.
    $page->script("document.getElementById('same').style.visibility = 'hidden'");
    Playwright::setTimeout(500);

    expect($locator('#same >> internal:control=enter-frame >> #button')->isVisible())->toBeFalse()
        ->and(fn () => $locator('#same >> internal:control=enter-frame >> #button')->click())
        ->toThrow(TimeoutException::class, sprintf('The click on `#same >> internal:control=enter-frame >> #button` did not happen within 500 ms on %s: the element is inside a hidden frame.', $url))
        ->and(fn () => $locator('#same >> internal:control=enter-frame >> #field')->fill('a'))
        ->toThrow(TimeoutException::class, sprintf('The fill of `#same >> internal:control=enter-frame >> #field` did not happen within 500 ms on %s: the element is inside a hidden frame.', $url))
        ->and(fn () => $locator('#same >> internal:control=enter-frame >> #pick')->selectOption('a'))
        ->toThrow(TimeoutException::class, sprintf('The select of `#same >> internal:control=enter-frame >> #pick` did not happen within 500 ms on %s: the element is inside a hidden frame.', $url));

    // As `frameSelectors.ts` of Playwright, a wrong use fails at once.
    expect(rejection($page, '#plain >> internal:control=enter-frame >> #button'))
        ->toBe(sprintf('The selector `#plain >> internal:control=enter-frame >> #button` on %s failed: Selector "#plain" resolved to <div id="plain">, <iframe> was expected.', $url))
        ->and(rejection($page, 'internal:control=any-frame >> [data-name=inner]'))
        ->toBe(sprintf('The selector `internal:control=any-frame >> [data-name=inner]` on %s failed: frameLocator() matched elements in multiple frames.', $url));

    foreach ([
        'body >> internal:control=any-frame >> p' => '"any-frame" is only allowed as the first selector token, while parsing selector body >> internal:control=any-frame >> p',
        'internal:control=enter-frame >> p' => 'Selector cannot start with entering frame, select the iframe first',
        '#same >> internal:control=enter-frame' => 'Selector cannot end with entering frame, while parsing selector #same >> internal:control=enter-frame',
        'internal:control=any-frame' => 'Selector cannot be empty after frameLocator(), while parsing selector internal:control=any-frame',
        '*css=#same >> internal:control=enter-frame >> p' => 'Can not capture the selector before diving into the frame. Only use * after the last frame has been selected',
        'body >> internal:has="#same >> internal:control=enter-frame >> p"' => 'Frame locators are not allowed inside composite locators, while querying "body >> internal:has="#same >> internal:control=enter-frame >> p""',
        'body >> internal:has="internal:control=any-frame >> p"' => 'frameLocator() is not allowed inside composite locators, while querying "body >> internal:has="internal:control=any-frame >> p""',
    ] as $selector => $message) {
        expect(rejection($page, $selector))->toBe(sprintf('The selector `%s` on %s is not valid: Error: %s', $selector, $url, $message));
    }
});
