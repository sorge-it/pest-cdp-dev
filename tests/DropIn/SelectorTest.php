<?php

declare(strict_types=1);

use Pest\Browser\Support\Selector;

it('has the public static methods of Support\Selector of pest-plugin-browser', function (): void {
    $methods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        new ReflectionClass(Selector::class)->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_STATIC),
    );
    sort($methods);

    // The list of 4.3.1, read from its source.
    expect($methods)->toBe([
        'escapeForAttributeSelector', 'escapeForAttributeSelectorOrRegex', 'escapeForRegex', 'escapeForTextSelector',
        'getByAltTextSelector', 'getByAttributeTextSelector', 'getByLabelSelector', 'getByPlaceholderSelector',
        'getByRoleSelector', 'getByTestIdSelector', 'getByTextSelector', 'getByTitleSelector', 'isDataTest', 'isExplicit',
    ]);
});

it('reads a name of an array of inputs as a text, and a selector with brackets as CSS, as pest-plugin-browser does', function (): void {
    expect(Selector::isExplicit('items[]'))->toBeFalse()
        ->and(Selector::isExplicit('items[0]'))->toBeTrue();
});

it('reads a period before a letter, `_` or `-` as CSS, as pest-plugin-browser does', function (): void {
    expect(Selector::isExplicit('button.primary'))->toBeTrue()
        ->and(Selector::isExplicit('nav .item'))->toBeTrue()
        ->and(Selector::isExplicit('Version 1.5'))->toBeFalse()
        ->and(Selector::isExplicit('nav a'))->toBeFalse();
});

it('gives the selectors of pest-plugin-browser, character for character', function (string $method, array $arguments, string $expected): void {
    expect(Selector::{$method}(...$arguments))->toBe($expected);
})->with([
    // `json_encode()` without flags, as the original: a slash and a non-ASCII letter are escaped.
    'text, whole' => ['getByTextSelector', ['a/b "c" '.mb_chr(0xE4), true], 'internal:text="a\/b \"c\" \\'.'u00e4"s'],
    'text, a part' => ['escapeForTextSelector', ['Go on'], '"Go on"i'],
    // `json_encode()` fails on text that is not valid UTF-8, and the original appends to the `false`.
    'text, no UTF-8' => ['escapeForTextSelector', ["\xFF", true], 's'],
    'regex' => ['escapeForRegex', ['a.b/c'], 'a\.b\/c'],
    'attribute' => ['escapeForAttributeSelectorOrRegex', ['a\b"c', true], '"a\\\\b\"c"'],
    'test id' => ['getByTestIdSelector', ['data-testid', 'go'], 'internal:testid=[data-testid="go"]'],
    'alt text' => ['getByAltTextSelector', ['Logo', false], 'internal:attr=[alt="Logo"i]'],
    'title' => ['getByTitleSelector', ['Home', true], 'internal:attr=[title="Home"]'],
    'placeholder' => ['getByPlaceholderSelector', ['Name', false], 'internal:attr=[placeholder="Name"i]'],
    'label' => ['getByLabelSelector', ['Name', true], 'internal:label="Name"s'],
    'role' => [
        'getByRoleSelector',
        ['button', ['pressed' => true, 'name' => 'Go "on"', 'exact' => true, 'level' => 2, 'disabled' => false, 'checked' => true]],
        'internal:role=button[checked=true][disabled=false][level=2][name="Go \"on\""][pressed=true]',
    ],
    'role, the other options' => [
        'getByRoleSelector',
        ['tab', ['selected' => true, 'expanded' => false, 'includeHidden' => true, 'name' => 'Tab']],
        'internal:role=tab[selected=true][expanded=false][include-hidden=true][name="Tab"i]',
    ],
]);
