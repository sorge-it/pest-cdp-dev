<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

/**
 * A page with the object `playwright` of `exposeConsoleApi`.
 */
function consolePage(string $html): Page
{
    $page = opened(site().'/index.html')->page();
    $page->setContent($html);

    expect(execute($page->context(), 'exposeConsoleApi'))->toBe([]);

    return $page;
}

const CONSOLE_PAGE = <<<'HTML'
    <button data-testid="save" title="Save all">Save it</button>
    <button>Cancel</button>
    <label>Mail <input placeholder="ada@example.org"></label>
    <img alt="Ada at work">
    <ul><li>One</li><li>Two</li></ul>
    <iframe srcdoc="<b>Inside</b>"></iframe>
    HTML;

it('gives each document of a context the object `playwright` for the console', function (): void {
    $page = consolePage(CONSOLE_PAGE);
    $context = $page->context();
    $open = $page->evaluate("[playwright.\$('button').textContent, frames[0].playwright.\$('b').textContent, Object.keys(playwright)]");
    execute($context, 'exposeConsoleApi');
    $page->reload();
    $next = $context->newPage();

    expect($open)->toBe(['Save it', 'Inside', [
        '$', '$$', 'inspect', 'selector', 'generateLocator', 'ariaSnapshot', 'resume', 'locator', 'getByTestId', 'getByAltText', 'getByLabel', 'getByPlaceholder', 'getByText', 'getByTitle', 'getByRole',
    ]])
        ->and($page->evaluate('playwright.$$("body").length'))->toBe(1)
        ->and($next->evaluate('typeof playwright.$'))->toBe('function');
});

it('finds elements from the console with the selectors and the locators of Playwright', function (string $expression, mixed $expected): void {
    expect(consolePage(CONSOLE_PAGE)->evaluate($expression))->toBe($expected);
})->with([
    'the first match' => ['playwright.$("button").title', 'Save all'],
    'no match' => ['playwright.$("table") === undefined', true],
    'the one match of a strict call' => ['playwright.$("img", true).alt', 'Ada at work'],
    'each match' => ['playwright.$$("li").map((element) => element.textContent)', ['One', 'Two']],
    'a selector' => ['playwright.selector(document.querySelector("button"))', 'internal:testid=[data-testid="save"s]'],
    'a locator' => ['playwright.generateLocator(playwright.$("text=Cancel"))', "getByRole('button', { name: 'Cancel' })"],
    'a locator of another language' => ['playwright.generateLocator(document.querySelector("input"), "python")', 'get_by_role("textbox", name="Mail")'],
    'the snapshot of an element' => ['playwright.ariaSnapshot(document.querySelector("ul"))', "- list:\n  - listitem: One\n  - listitem: Two"],
    'a reference of the snapshot for ai' => ['(playwright.ariaSnapshot(document.querySelector("ul"), { mode: "ai" }), playwright.$("aria-ref=e2").textContent)', 'One'],
    'the snapshot of the page' => ['playwright.ariaSnapshot().includes(`button "Save it"`)', true],
    'the inspector of the browser' => ['(() => { let given; window.inspect = (element) => { given = element; }; playwright.inspect("img"); return given.alt; })()', 'Ada at work'],
    'no pause' => ['playwright.resume()', false],
    'a pause' => ['(() => { let count = 0; window.__pw_resume = async () => { count++; }; playwright.resume(); return count; })()', 1],
    'a test id' => ['playwright.getByTestId("save").elements.length', 1],
    'an alternative text' => ['playwright.getByAltText(/ada/i).element.alt', 'Ada at work'],
    'a label' => ['playwright.getByLabel("mail").element.tagName', 'INPUT'],
    'a placeholder' => ['playwright.getByPlaceholder("ada@example.org", { exact: true }).elements.length', 1],
    'a text' => ['playwright.getByText("two").element.outerHTML', '<li>Two</li>'],
    'a title' => ['playwright.getByTitle(\'say "all"\').elements.length', 0],
    'a role' => ['playwright.getByRole("button", { name: /it$/u, exact: true, disabled: false }).element.textContent', 'Save it'],
    'a role alone' => ['playwright.getByRole("button").elements.length', 2],
    'a filter by text' => ['playwright.locator("ul").locator("li", { hasText: "Two" }).elements.length', 1],
    'a filter by no text' => ['playwright.locator("li").filter({ hasNotText: "Two" }).element.textContent', 'One'],
    'a filter by an element' => ['playwright.locator("ul").filter({ has: playwright.locator("li"), hasNot: playwright.locator("p") }).elements.length', 1],
    'only what is visible' => ['playwright.locator("li").visible().elements.length', 2],
    'the first' => ['playwright.locator("li").first().element.textContent', 'One'],
    'the last' => ['playwright.locator("li").last().element.textContent', 'Two'],
    'the second' => ['playwright.locator("li").nth(1).element.textContent', 'Two'],
    'both of two' => ['playwright.locator("li").and(playwright.getByText("One")).elements.length', 1],
    'any of two' => ['playwright.locator("li").or(playwright.locator("button")).elements.length', 4],
]);

it('names a wrong call of the console as Playwright does', function (string $expression, string $message): void {
    $page = consolePage(str_repeat('<p>Row</p>', 11));

    expect(static fn (): mixed => $page->evaluate($expression))->toThrow(Exception::class, $message);
})->with([
    'no selector' => ['playwright.$()', "Usage: playwright.query('Playwright >> selector')."],
    'no selector for each match' => ['playwright.$$(1)', "Usage: playwright.$$('Playwright >> selector')."],
    'no selector to inspect' => ['playwright.inspect()', "Usage: playwright.inspect('Playwright >> selector')."],
    'no element for a selector' => ['playwright.selector("p")', 'Usage: playwright.selector(element).'],
    'no element for a locator' => ['playwright.generateLocator()', 'Usage: playwright.locator(element).'],
    'no element for a snapshot' => ['playwright.ariaSnapshot(document)', 'Can only capture aria snapshot of Element nodes.'],
    'a selector that is not valid' => ['(() => { try { playwright.$("*css=p >> nth=0"); } catch (error) { throw new Error(`${error.name} ${error.stack} ${error}`); } })()', "Error undefined Error: Can't query n-th element in a request with the capture."],
    'an unknown engine' => ['playwright.$("foo=1")', 'Unknown engine "foo" while parsing selector foo=1'],
    'more than one match' => ['playwright.$("p", true)', "strict mode violation: locator('p') resolved to 11 elements:\n    1) <p>Row</p> aka getByText('Row').first()\n    2) <p>Row</p> aka getByText('Row').nth(1)\n"],
    'the end of the matches' => ['playwright.$("p", true)', "    10) <p>Row</p> aka locator('p:nth-child(10)')\n    ...\n"],
    'an engine without the shadow roots' => ['playwright.$("text:light=Row >> nth=0")', "\"text:light\" selector is not supported: locator('text:light=Row').first() resolved to 1 element:\n    1) <p>Row</p>"],
]);

it('uses the test id and the selector engines of the context in the next document', function (): void {
    $page = consolePage('<p data-qa="row" data-own="cell">Row</p>');
    $context = $page->context();
    execute($context, 'setTestIdAttributeName', ['testIdAttributeName' => 'data-own,data-qa']);
    execute($context, 'registerSelectorEngine', ['selectorEngine' => ['name' => 'mine', 'source' => '({ queryAll: (root, name) => [...root.querySelectorAll(name)] })']]);
    $read = "(document.body.innerHTML = '<p data-qa=row>Row</p>', [playwright.getByTestId('row').elements.length, playwright.\$\$('mine=p').length])";
    $before = $page->evaluate("playwright.getByTestId('row').elements.length");
    $page->reload();

    expect($before)->toBe(0)
        ->and($page->evaluate($read))->toBe([1, 1]);
});

it('runs a selector engine of the context in a page whose policy forbids `eval()`', function (): void {
    $page = opened(site().'/csp.php?inner=1')->page();
    execute($page->context(), 'registerSelectorEngine', ['selectorEngine' => ['name' => 'mine', 'source' => '({ queryAll: (root, name) => [...root.querySelectorAll(name)] }) // by the name']]);
    execute($page->context(), 'exposeConsoleApi');

    // Not in the call itself, where the browser permits `eval()`.
    expect($page->evaluate("new Promise((resolve, reject) => setTimeout(() => { try { resolve(playwright.\$('mine=p').textContent); } catch (error) { reject(error); } }))"))->toBe('blocked');
});

it('takes a new test id during a dialog, for the next document', function (): void {
    $page = consolePage('<p data-qa="row">Row</p>');
    $context = $page->context();
    subscribe($page, ['dialog']);
    $seconds = 0.0;
    messagesOf($page, 'alert(1)', function (array $message) use ($context, &$seconds): void {
        if (($message['method'] ?? null) === 'dialog') {
            $start = microtime(true);
            execute($context, 'setTestIdAttributeName', ['testIdAttributeName' => 'data-a']);
            execute($context, 'setTestIdAttributeName', ['testIdAttributeName' => 'data-qa']);
            $seconds = microtime(true) - $start;
            execute(guidOf($message, 'dialog'), 'accept');
        }
    });
    $page->reload();

    expect($seconds)->toBeGreaterThan(0.0)->toBeLessThan(2.0)
        ->and($page->evaluate("(document.body.innerHTML = '<p data-qa=row>Row</p>', playwright.getByTestId('row').elements.length)"))->toBe(1);
});

it('writes the locator of a selector in each language as Playwright does', function (): void {
    $page = opened(site().'/index.html')->page();
    /** @var array<string, array<string, string>> $expected */
    $expected = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/locators.json'), true, flags: JSON_THROW_ON_ERROR);
    $script = <<<'JS_WRAP'
    (() => {
        const read = {};
        %s([], 'console', { use: (tools) => {
            const asLocator = %s(tools);
            Object.entries(%s).forEach(([selector, languages]) => {
                read[selector] = Object.fromEntries(Object.keys(languages).map((language) => [language, asLocator(language, selector)]));
            });
        } });

        return read;
    })()
    JS_WRAP;

    expect($page->evaluate(sprintf($script, Locator::source(false, true), rtrim((string) file_get_contents(__DIR__.'/../../src/Playwright/locators.js')), json_encode($expected, JSON_THROW_ON_ERROR))))->toBe($expected);
});
