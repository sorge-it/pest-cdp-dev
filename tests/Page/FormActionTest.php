<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * What `form.php` received from the form, once the page shows its answer.
 *
 * @return array<array-key, mixed>
 */
function received(AwaitableWebpage $page): array
{
    $text = $page->assertPathIs('/form.php')->assertSee('fields')->script('document.body.textContent');
    assert(is_string($text));
    $received = unserialize($text, ['allowed_classes' => false]);
    assert(is_array($received));

    return $received;
}

/**
 * The failure of the call under a timeout of 1500 ms, and whether it took most of it: a call that
 * fails each attempt is repeated until the timeout has passed, if it is over 1000 ms.
 *
 * @return array{string, bool}
 */
function repeatedFailure(callable $call): array
{
    Playwright::setTimeout(1_500);
    $start = hrtime(true);
    $message = withoutPicture(failure($call));

    return [$message, (hrtime(true) - $start) / 1e6 > 1_400];
}

it('selects an option by its value or its label, and several in a multiple select, with input and change', function (): void {
    $page = visit(site().'/actions.html')->select('size', 'm')->select('#size', 'Small')->select('tags', ['a', 'Gamma']);

    expect($page->script("[document.getElementById('size').value, [...document.getElementById('tags').selectedOptions].map((option) => option.value), window.events]"))
        ->toBe(['s', ['a', 'c'], ['input size', 'change size', 'input size', 'change size', 'input tags', 'change tags']]);

    // A field that is not a select fails each attempt, which is repeated, as pest-plugin-browser
    // repeats each error of Playwright.
    expect(repeatedFailure(fn (): mixed => $page->select('#name', 'Ada')))
        ->toBe([sprintf('The select of `#name` on %s/actions.html failed: Element is not a <select> element.', site()), true]);

    // As in Playwright, an option that is missing or disabled is waited for.
    Playwright::setTimeout(500);
    $miss = sprintf('did not happen within 500 ms on %s/actions.html', site());

    expect(withoutPicture(failure(fn (): mixed => $page->select('#size', 'Large'))))
        ->toBe(sprintf('The select of `#size` %s: the option being selected is not enabled. %s', $miss, TimeoutException::RAISE))
        ->and(withoutPicture(failure(fn (): mixed => $page->select('#tags', ['a', 'Delta']))))
        ->toBe(sprintf('The select of `#tags` %s: did not find some options. %s', $miss, TimeoutException::RAISE))
        ->and($page->script("[document.getElementById('size').value, window.events.length]"))->toBe(['s', 6]);
});

it('checks and unchecks a checkbox, also by its name and value, and fails for an element that is not a checkbox', function (): void {
    // The second check finds the box checked and clicks nothing, as in Playwright.
    $page = visit(site().'/actions.html')->check('terms')->check('#terms')->check('topics[]', 'sports')->check('@consent', 'yes')->uncheck('terms');

    expect($page->script("[...document.querySelectorAll('[type=checkbox]')].map((box) => box.checked)"))->toBe([false, false, true, true, false])
        ->and($page->script('window.events'))->toBe([
            'click terms', 'input terms', 'change terms',
            'click topics[]', 'input topics[]', 'change topics[]',
            'click consent', 'input consent', 'change consent',
            'click terms', 'input terms', 'change terms',
        ]);

    // An element with an explicit role that allows `aria-checked` has a state too, as in Playwright.
    expect($page->check('#toggle')->script("document.getElementById('toggle').getAttribute('aria-checked')"))->toBe('true')
        ->and($page->check('#toggle')->uncheck('#toggle')->script("document.getElementById('toggle').getAttribute('aria-checked')"))->toBe('false');

    // Each failure is repeated until the timeout, as pest-plugin-browser repeats each error of
    // Playwright: the box that stays unchecked takes a click at each attempt.
    $failed = sprintf('on %s/actions.html failed:', site());

    expect(repeatedFailure(fn (): mixed => $page->check('#plain')))
        ->toBe([sprintf('The check of `#plain` %s Not a checkbox or radio button.', $failed), true])
        ->and(repeatedFailure(fn (): mixed => $page->check('#stuck')))
        ->toBe([sprintf('The check of `#stuck` %s Clicking the checkbox did not change its state.', $failed), true])
        ->and($page->script('window.clicks'))->toBeGreaterThan(1)
        ->and(repeatedFailure(fn (): mixed => $page->uncheck('#chosen')))
        ->toBe([sprintf('The uncheck of `#chosen` %s Cannot uncheck radio button. Radio buttons can only be unchecked by selecting another radio button in the same group.', $failed), true]);

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->check('topics[]', 'music'))))->toStartWith('Selector [topics[]] does not match any element.');
});

it('selects an option by a label whose white space differs, as Playwright does', function (): void {
    $page = visit(site().'/actions.html');
    $page->script("document.getElementById('size').insertAdjacentHTML('beforeend', '<option value=\"k10\"> 10&nbsp;kg </option>')");

    expect($page->select('#size', '10 kg')->script("document.getElementById('size').value"))->toBe('k10');
});

it('waits until no element around the field is inert, and names it, as Playwright does', function (Closure $act, string $what): void {
    $page = opened(site().'/actions.html');
    $page->script("document.body.inert = true; document.getElementById('name').blur()");
    Playwright::setTimeout(500);

    expect(fn (): mixed => $act($page->page()))
        ->toThrow(TimeoutException::class, sprintf('%s did not happen within 500 ms on %s/actions.html: the element is inert.', $what, site()))
        ->and($page->script("[document.getElementById('name').value, window.events]"))->toBe(['Ada', []]);

    Playwright::setTimeout(5_000);
    $page->script('setTimeout(() => { document.body.inert = false; }, 200)');
    $act($page->page());

    expect($page->script('window.events.length'))->toBeGreaterThan(0);
})->with([
    'fill()' => [static fn (Page $page) => $page->locator('#name')->fill('Grace'), 'The fill of `#name`'],
    'selectOption()' => [static fn (Page $page) => $page->locator('#size')->selectOption('m'), 'The select of `#size`'],
    'check()' => [static fn (Page $page) => $page->locator('#terms')->check(), 'The check of `#terms`'],
]);

it('reads the state of the box that it clicked, also when the selector matches another one after the click', function (): void {
    $page = opened(site().'/actions.html');
    $page->script("document.body.innerHTML = '<input id=\"a\" type=\"checkbox\"><input id=\"b\" type=\"checkbox\">'");

    $state = "[...document.querySelectorAll('input')].map((box) => box.checked)";

    $page->page()->getByRole('checkbox', ['checked' => false])->first()->check();

    expect($page->script($state))->toBe([true, false]);

    $page->page()->locator('input:checked')->uncheck();

    expect($page->script($state))->toBe([false, false]);
});

it('finds the box again when the click replaces it, and fails at the timeout when each click does', function (): void {
    $page = opened(site().'/actions.html');
    // The click puts a new box in the place of the old one, checked from the second click on.
    $page->script(<<<'JS'
        (() => {
            window.clicks = 0;
            const render = () => {
                document.body.innerHTML = `<input id="box" type="checkbox" ${window.clicks > 1 ? 'checked' : ''}>`;
                document.getElementById('box').addEventListener('click', () => {
                    window.clicks++;
                    render();
                });
            };
            render();
        })()
        JS);

    $page->page()->locator('#box')->check();

    expect($page->script("[document.getElementById('box').checked, window.clicks]"))->toBe([true, 2]);

    $page->script("document.body.innerHTML = '<input id=\"box\" type=\"checkbox\">'");
    Playwright::setTimeout(500);
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call): array {
        $expression = data_get($call, 'params.expression');

        if (is_string($expression) && str_contains($expression, ', "clicked state", ')) {
            usleep(600_000);
            Arr::set($message, 'result.result.value', ['count' => 0]);
        }

        return $message;
    });

    try {
        expect(fn () => $page->page()->locator('#box')->check())
            ->toThrow(TimeoutException::class, 'The check of `#box` did not happen within 500 ms on '.site().'/actions.html: the element is not attached to the DOM.');
    } finally {
        $restore();
    }
});

it('checks a box whose click leaves the document or removes its iframe', function (): void {
    $page = opened(site().'/actions.html');
    /** @var string|null $error null for no answer */
    $error = 'Execution context was destroyed.';
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use (&$error): ?array {
        $expression = data_get($call, 'params.expression');

        return match (true) {
            ! is_string($expression) || ! str_contains($expression, ', "clicked state", ') => $message,
            $error === null => null,
            default => [...array_intersect_key($message, ['id' => true, 'sessionId' => true]), 'error' => ['code' => -32000, 'message' => $error]],
        };
    });

    try {
        $page->page()->locator('#terms')->check();
        // Any other error ends the call.
        $error = 'Forged by the test';

        expect(fn () => $page->page()->locator('#terms')->uncheck())->toThrow(BrowserException::class, 'Forged by the test');

        // A page that does not answer.
        $error = null;
        Playwright::setTimeout(1_000);

        expect(fn () => $page->page()->locator('#terms')->check())
            ->toThrow(TimeoutException::class, 'The check of `#terms` did not happen within 1000 ms on '.site().'/actions.html.');
    } finally {
        $restore();
    }

    $page->script(<<<'JS'
        (() => {
            const frame = document.createElement('iframe');
            document.body.prepend(frame);
            frame.contentDocument.body.innerHTML = '<input id="inside" type="checkbox">';
            frame.contentDocument.getElementById('inside').addEventListener('click', () => frame.remove());
        })()
        JS);

    expect(fn () => $page->page()->locator('iframe >> internal:control=enter-frame >> #inside')->check())
        ->toThrow(TimeoutException::class, 'no element matches')
        ->and($page->script("[document.getElementById('terms').checked, document.querySelector('iframe')]"))->toBe([true, null]);
});

it('selects the radio of a name and a value', function (): void {
    // The first radio of the name and the value, as pest-plugin-browser takes it.
    $page = visit(site().'/actions.html')->radio('plan', 'pro');

    expect($page->script("[...document.getElementsByName('plan')].map((radio) => radio.checked)"))->toBe([false, true, false])
        ->and($page->script('window.events'))->toBe(['click plan', 'input plan', 'change plan']);
});

it('clears a field', function (): void {
    $state = "[document.getElementById('name').value, document.getElementById('notes').value, window.events]";
    $page = visit(site().'/actions.html');

    expect($page->script($state))->toBe(['Ada', 'Old notes', []]);

    $cleared = $page->clear('name')->clear('#notes')->script($state);

    // As in Playwright, clear() is a fill with an empty value: the same fields of a new page end the same.
    expect($cleared)->toBe(['', '', ['keydown name', 'input name', 'change name', 'keydown notes', 'input notes']])
        ->and(visit(site().'/actions.html')->fill('name', '')->fill('#notes', '')->script($state))->toBe($cleared);
});

it('types a text one key at a time with the delay, with key events for each character', function (): void {
    // `é` has no key of the US layout: as in Playwright, it comes as inserted text after the delay.
    $page = visit(site().'/actions.html')->typeSlowly('typed', 'A@b.é', 60);
    /** @var list<array{string, string, string, int, int|float}> $keys type, key or data, code or input type, key code, time */
    $keys = $page->script('window.keys');
    $at = array_column($keys, 4);

    expect($page->script("document.getElementById('typed').value"))->toBe('A@b.é')
        ->and(array_map(static fn (array $event): array => array_slice($event, 0, 4), $keys))->toBe([
            ['keydown', 'A', 'KeyA', 65], ['input', 'A', 'insertText', 0], ['keyup', 'A', 'KeyA', 65],
            ['keydown', '@', 'Digit2', 50], ['input', '@', 'insertText', 0], ['keyup', '@', 'Digit2', 50],
            ['keydown', 'b', 'KeyB', 66], ['input', 'b', 'insertText', 0], ['keyup', 'b', 'KeyB', 66],
            ['keydown', '.', 'Period', 190], ['input', '.', 'insertText', 0], ['keyup', '.', 'Period', 190],
            ['input', 'é', 'insertText', 0],
        ])
        ->and([$at[2] - $at[0], $at[5] - $at[3], $at[8] - $at[6], $at[11] - $at[9], $at[12] - $at[11]])->each->toBeGreaterThanOrEqual(50)
        // An input without the focus gets the caret at its start, as in Playwright.
        ->and($page->typeSlowly('name', 'X', 10)->script("document.getElementById('name').value"))->toBe('XAda');

    // One timeout covers the focus and every key, and grows by the delay of each character, as in
    // pest-plugin-browser: 10 keys of 300 ms take twice the timeout of 1500 ms.
    Playwright::setTimeout(1_500);
    $text = str_repeat('ab', 5);

    expect($page->typeSlowly('#typed', $text, 300)->script("document.getElementById('typed').value"))->toBe($text.'A@b.é');

    // A page that holds each key for 200 ms outlasts the 10 ms of its delay: the typing runs out.
    $page->script("document.getElementById('name').addEventListener('keydown', () => { const end = Date.now() + 200; while (Date.now() < end); })");

    expect(withoutPicture(failure(fn (): mixed => $page->typeSlowly('#name', str_repeat('c', 20), 10))))
        ->toBe(sprintf('The typing into `#name` did not happen within 1700 ms on %s/actions.html. %s', site(), TimeoutException::RAISE));
});

it('attaches a file to a file input, and the app receives it', function (): void {
    // The input is hidden: as in Playwright, it takes the file all the same.
    $page = visit(site().'/actions.html')->attach('cv', __DIR__.'/../Fixtures/cv.txt');

    expect($page->script('window.events'))->toBe(['input cv', 'change cv'])
        ->and(fn (): mixed => $page->attach('cv', 'tests/Fixtures/missing.txt'))->toThrow(RuntimeException::class, 'Unable to read file [tests/Fixtures/missing.txt].')
        ->and(fn (): mixed => $page->attach('cv', 'tests/Fixtures'))->toThrow(RuntimeException::class, 'Unable to read file [tests/Fixtures].')
        ->and(received($page->click('Send'))['files'] ?? null)->toBe(['cv' => ['cv.txt', 'text/plain', UPLOAD_ERR_OK, "Ada Lovelace, analyst.\n"]]);
});

it('submits the form with its submit button', function (): void {
    // The name and the value of the button come only with a click on it, not with `form.submit()`.
    expect(received(visit(site().'/actions.html')->submit())['fields'] ?? null)->toBe(['name' => 'Ada', 'notes' => 'Old notes', 'size' => 's', 'action' => 'send']);
});

it('appends a text to the value of a field', function (): void {
    $page = visit(site().'/actions.html')->append('name', ' Lovelace')->append('#notes', ' and new ones');

    expect($page->script("[document.getElementById('name').value, document.getElementById('notes').value]"))->toBe(['Ada Lovelace', 'Old notes and new ones']);
});
