<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Api\Webpage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Keyboard;

/**
 * The events of `keyboard.html` since the last call; the list starts empty again.
 *
 * @return list<string>
 */
function keyEvents(PendingAwaitablePage $page): array
{
    $events = $page->script('(() => { const taken = window.events; window.events = []; return taken; })()');
    assert(is_array($events));

    /** @var list<string> $events */
    return $events;
}

it('presses a key with modifiers, such as Shift+Tab and ControlOrMeta+A, as Playwright does', function (): void {
    $page = opened(site().'/keyboard.html');
    // `ControlOrMeta` is Meta on macOS, as for Playwright on the machine of the test.
    $control = PHP_OS_FAMILY === 'Darwin' ? 'Meta' : 'Control';

    $page->keys('#second', 'Shift+Tab');

    expect($page->script('document.activeElement.id'))->toBe('first')
        ->and(keyEvents($page))->toBe(['keydown Shift at 1 with Shift', 'keydown Tab with Shift', 'keyup Tab with Shift', 'keyup Shift at 1']);

    // A modifier alone, and the right one of two keys by its code.
    $page->keys('#second', ['Shift', 'ControlRight']);

    expect(keyEvents($page))->toBe(['keydown Shift at 1 with Shift', 'keyup Shift at 1', 'keydown Control at 2 with Control', 'keyup Control at 2']);

    // The shortcut selects the whole value, which the next key replaces.
    $page->keys('#first', ['ControlOrMeta+A', 'KeyB']);

    expect($page->script("document.getElementById('first').value"))->toBe('b')
        ->and(keyEvents($page))->toBe(["keydown {$control} at 1 with {$control}", "keydown A with {$control}", "keyup A with {$control}", "keyup {$control} at 1", 'keydown b', 'keyup b']);

    // On macOS the key sends the editing command of the shortcut, which Chrome runs on each system.
    // Blink knows Control+A itself on each system but macOS, so there the caret stays at the end.
    foreach (['Meta' => true, 'Control' => false] as $modifier => $mac) {
        $page->script("const field = document.getElementById('first'); field.value = 'Ada Lovelace'; field.focus(); field.setSelectionRange(12, 12); window.events = []");
        $keyboard = new Keyboard($page->page(), mac: $mac);
        $keyboard->press('ControlOrMeta+A');
        $keyboard->press('KeyC');

        expect($page->script("document.getElementById('first').value"))->toBe($mac || PHP_OS_FAMILY !== 'Darwin' ? 'c' : 'Ada Lovelacec', $modifier)
            ->and(keyEvents($page))->toBe(["keydown {$modifier} at 1 with {$modifier}", "keydown A with {$modifier}", "keyup A with {$modifier}", "keyup {$modifier} at 1", 'keydown c', 'keyup c']);
    }

    expect(fn (): mixed => $page->keys('#second', 'Shift+Hyper'))
        ->toThrow(InvalidArgumentException::class, '`Shift+Hyper` is not a key: keys() and Locator::press() take a key, such as `Enter` or `Shift+Tab`; keys() also takes an array of keys; fill() and type() take a text.');
});

it('holds a key from keyDown() to keyUp() of page()', function (): void {
    $page = opened(site().'/keyboard.html');
    $page->click('#second');
    keyEvents($page);
    $tab = $page->page();

    $tab->keyDown('Shift');
    $tab->keyDown('KeyA');
    $tab->keyUp('KeyA');
    $tab->keyUp('Shift');
    $tab->keyDown('b');
    $tab->keyUp('b');

    expect($page->script("document.getElementById('second').value"))->toBe('Ab')
        ->and(keyEvents($page))->toBe(['keydown Shift at 1 with Shift', 'keydown A with Shift', 'keyup A with Shift', 'keyup Shift at 1', 'keydown b', 'keyup b'])
        ->and(fn () => $tab->keyDown('Hyper'))->toThrow(BrowserException::class, 'Unknown key: "Hyper"')
        ->and(fn () => $tab->keyUp('Hyper'))->toThrow(BrowserException::class, 'Unknown key: "Hyper"');
});

it('holds a key down while the callback runs, and lets it go after a failure', function (): void {
    $page = opened(site().'/keyboard.html');

    $page->withKeyDown('Shift', function (Webpage $page): void {
        // The code of a key gives its shifted key; a named letter stays as named, as in Playwright.
        $page->click('#button')->keys('#second', ['KeyA', 'b']);
    });

    expect($page->script("document.getElementById('second').value"))->toBe('Ab')
        ->and(keyEvents($page))->toBe(['keydown Shift at 1 with Shift', 'click button with Shift', 'keydown A with Shift', 'keyup A with Shift', 'keydown b with Shift', 'keyup b with Shift', 'keyup Shift at 1']);

    expect(fn (): mixed => $page->withKeyDown('Alt', static fn (): never => throw new RuntimeException('The callback failed.')))
        ->toThrow(RuntimeException::class, 'The callback failed.');

    // The key after the failure has no modifier.
    $page->keys('#second', 'c');

    expect(keyEvents($page))->toBe(['keydown Alt at 1 with Alt', 'keyup Alt at 1', 'keydown c', 'keyup c'])
        ->and(withoutPicture(failure(fn (): mixed => $page->withKeyDown('Hyper', static fn (): null => null))))->toBe('Unknown key: "Hyper"');

    // Each call in the callback runs once, as in 5.3.0: a text that comes later is not waited for.
    $runs = 0;
    $page->script("setTimeout(() => document.body.insertAdjacentHTML('beforeend', '<p>Later</p>'), 300)");

    expect(withoutPicture(failure(function () use ($page, &$runs): void {
        $page->withKeyDown('Shift', function (Webpage $page) use (&$runs): void {
            $runs++;
            $page->assertSee('Later');
        });
    })))->toBe(sprintf('Expected to see text [Later] on the page initially with the url [%s/keyboard.html], but it was not found or not visible.', site()))
        ->and($runs)->toBe(1);

    // Outside the callback, the assertion waits for the text.
    $page->assertSee('Later');
});
