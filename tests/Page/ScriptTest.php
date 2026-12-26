<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

beforeEach(function (): void {
    $this->webpage = visit(site().'/index.html');
});

it('gives the value as the serializer of pest-plugin-browser parses it', function (string $script, mixed $value): void {
    expect($this->webpage->script($script))->toEqual($value);
})->with([
    'string' => ['document.title', 'Fixture'],
    'number' => ['1 + 1', 2],
    'float' => ['0.5', 0.5],
    'boolean' => ['false', false],
    'null' => ['null', null],
    'undefined' => ['undefined', null],
    'array' => ['[1, "a", null]', [1, 'a', null]],
    'object' => ['({a: {b: [1]}})', ['a' => ['b' => [1]]]],
    'undefined in an object' => ['({a: undefined})', ['a' => null]],
    'Infinity in an array' => ['[Infinity, -Infinity]', [INF, -INF]],
    'date' => ['new Date(0)', new DateTimeImmutable('1970-01-01T00:00:00.000Z')],
    'BigInt' => ['2n ** 70n', '1180591620717411303424'],
    '-0' => ['-0', '-0'],
    'function value' => ['({f: () => 1})', ['f' => null]],
    'promise' => ['new Promise(resolve => setTimeout(() => resolve("later"), 50))', 'later'],
    'function' => ['() => document.querySelector("h1").textContent', 'Hello'],
    'function expression' => ['function () { return 3 }', 3],
    'async function with a semicolon' => ['async () => 7;', 7],
    'statements' => ['const a = 20; a + 1', 21],
]);

it('gives NaN as NaN', function (): void {
    expect($this->webpage->script('NaN'))->toBeNan()
        ->and(data_get($this->webpage->script('[NaN]'), 0))->toBeNan();
});

it('marks a value it has seen before by its id, as Playwright does', function (): void {
    expect($this->webpage->script('(() => { const o = {}; o.self = o; return o; })()'))->toBe(['self' => ['ref' => 1]]);
});

it('gives a window, a document and a node as a reference string, as Playwright does', function (string $script, string $value): void {
    expect($this->webpage->script($script))->toBe($value);
})->with([
    'window' => ['window', 'ref: <Window>'],
    'document' => ['document', 'ref: <Document>'],
    'node' => ['document.body', 'ref: <Node>'],
]);

it('gives an object without own keys through its toJSON(), as Playwright does', function (): void {
    expect($this->webpage->script('document.querySelector("h1").getBoundingClientRect()'))->toHaveKeys(['x', 'y', 'width', 'height', 'top', 'right', 'bottom', 'left']);
});

it('leaves out a key whose getter throws, and gives a typed array in its raw form', function (): void {
    expect($this->webpage->script('({a: 1, get b() { throw new Error("no") }})'))->toBe(['a' => 1])
        ->and($this->webpage->script('new Uint8Array([7, 8])'))->toBe(['ta' => ['b' => 'Bwg=', 'k' => 'ui8']]);
});

it('calls a function with the argument null', function (): void {
    expect($this->webpage->script('(x = 5) => x'))->toBeNull();
});

it('gives the function of evaluate() its argument with the types of 5.3.0', function (): void {
    $argument = [
        'list' => [1, 'é"', true, null, 1.5],
        'empty' => [],
        'numbers' => [NAN, INF, -INF],
        'big' => PHP_INT_MAX,
        'date' => new DateTimeImmutable('2026-01-02T03:04:05+00:00'),
        'object' => (object) ['name' => 'Ada'],
    ];

    expect($this->webpage->page()->evaluate('(x) => x + 1', 41))->toBe(42)
        ->and($this->webpage->page()->evaluate('(x) => [x.list, Array.isArray(x.empty), x.numbers.map(String), typeof x.big, String(x.big), x.date.toISOString(), x.object.name]', $argument))
        ->toBe([[1, 'é"', true, null, 1.5], false, ['NaN', 'Infinity', '-Infinity'], 'bigint', '9223372036854775807', '2026-01-02T03:04:05.000Z', 'Ada']);
});

it('keeps a const of one call out of the next', function (): void {
    expect($this->webpage->script('const a = 1; a'))->toBe(1)
        ->and($this->webpage->script('const a = 2; a'))->toBe(2);
});

it('changes the page', function (): void {
    $this->webpage->script('document.querySelector("h1").textContent = "Changed"');

    expect($this->webpage->content())->toContain('<h1>Changed</h1>');
});

it('fails with the error of the page and names the page', function (string $script, string $message): void {
    Playwright::setTimeout(1_000);

    expect(fn (): mixed => $this->webpage->script($script))
        ->toThrow(ExpectationFailedException::class, 'The script failed on '.site().'/index.html: '.$message);
})->with([
    'thrown' => ['(() => { throw new Error("boom") })()', 'Error: boom'],
    'rejected' => ['Promise.reject(new TypeError("no"))', 'TypeError: no'],
    'syntax' => ['function (', 'SyntaxError'],
    'thrown string' => ['(() => { throw "x" })()', 'Uncaught "x"'],
]);

it('fails for a value of a page that replaced JSON.stringify, and names the page', function (): void {
    expect(fn (): mixed => $this->webpage->page()->evaluate('JSON.stringify = () => "{"; 1'))
        ->toThrow(BrowserException::class, 'The value of the script on '.site().'/index.html is not valid JSON: Syntax error');
});

it('calls a function with the list of the elements of a locator and an argument, where the page runs', function (): void {
    $page = visit(site().'/form.html');
    $page->script('window.marker = "page"');

    $twins = $page->page()->locator('input[name=twin]');
    $argument = [
        'list' => [1, 'a', null, true],
        'object' => (object) ['key' => 0.5],
        'none' => [],
        'big' => PHP_INT_MAX,
        'date' => new DateTimeImmutable('1970-01-01T00:00:01Z'),
        'numbers' => [NAN, INF, -INF],
    ];

    expect($twins->evaluateAll('(elements, suffix) => elements.map((element) => element.name + suffix)', '!'))->toBe(['twin!', 'twin!'])
        ->and($twins->evaluateAll('async function (elements) { return [Array.isArray(elements), window.marker]; }'))->toBe([true, 'page'])
        ->and($twins->evaluateAll('(elements) => elements[0]'))->toBe('ref: <Node>')
        ->and($page->page()->locator('#missing')->evaluateAll('(elements, none) => [elements.length, none]'))->toBe([0, null])
        ->and($page->page()->locator('#missing >> internal:control=enter-frame >> p')->evaluateAll('(elements) => elements.length'))->toBe(0)
        ->and($twins->evaluateAll('(elements, { list, object, none, big, date, numbers }) => [list, object, JSON.stringify(none), String(big), date.getTime(), numbers.map(String)]', $argument))
        ->toBe([[1, 'a', null, true], ['key' => 0.5], '{}', '9223372036854775807', 1_000, ['NaN', 'Infinity', '-Infinity']])
        ->and(fn (): mixed => $twins->evaluateAll('() => { throw new Error("boom") }'))
        ->toThrow(BrowserException::class, 'The script failed on '.site().'/form.html: Error: boom');
});

it('calls a function with the elements of a page whose policy forbids each script', function (): void {
    expect(visit(site().'/csp.php')->page()->locator('#state')->evaluateAll('(elements) => elements[0].textContent'))->toBe('blocked');
});

it('keeps the error of the browser as the cause of the failure', function (): void {
    Playwright::setTimeout(1_000);

    try {
        $this->webpage->script('nothing.here');
        $this->fail('The script did not fail.');
    } catch (ExpectationFailedException $expectationFailedException) {
        expect($expectationFailedException->getPrevious())->toBeInstanceOf(BrowserException::class);
    }
});

it('runs a script that takes longer than a second once, and gives its value', function (): void {
    $script = 'new Promise((resolve) => { window.runs = (window.runs || 0) + 1; setTimeout(() => resolve(window.runs), 1500) })';

    expect($this->webpage->script($script))->toBe(1)
        ->and($this->webpage->script('window.runs'))->toBe(1);
});

it('fails a script that does not end within the timeout, and does not run it again', function (): void {
    Playwright::setTimeout(1_500);

    expect(fn (): mixed => $this->webpage->script('new Promise(() => { window.runs = (window.runs || 0) + 1 })'))
        ->toThrow(ExpectationFailedException::class, 'did not respond to Runtime.evaluate within')
        ->and($this->webpage->script('window.runs'))->toBe(1);
});

it('takes the timeout 0 as a day, so that each call still has an end', function (): void {
    Playwright::setTimeout(0);

    expect(visit(site().'/index.html')->script('new Promise((resolve) => setTimeout(() => resolve(2), 200))'))->toBe(2)
        ->and(Defaults::callTimeout())->toBe(86_400_000);
});

it('repeats a call until it succeeds within the timeout, as pest-plugin-browser does', function (): void {
    $page = visit(site().'/late-ready.html');

    expect($page->script('window.ready.ok'))->toBeTrue();
});

it('gives the value of a script on a page whose globals have the names of classes, as Playwright does', function (): void {
    $page = opened(site().'/index.html');
    $page->script("const script = document.createElement('script'); script.textContent = 'var URL = \"/api\"; var Node = {}; var Date = 1;'; document.head.append(script)");

    expect($page->script("({ a: [1, 'b'] })"))->toBe(['a' => [1, 'b']]);
});

it('gives a date, a regular expression, bytes and an error of an iframe as those of the page', function (): void {
    $values = opened(site().'/index.html')->script(<<<'JS'
        (() => {
            const { contentWindow } = document.body.appendChild(document.createElement('iframe'));

            return contentWindow.eval("[new Date(0), /a/g, new Uint8Array([1]), new URL('https://example.org/'), new Error('broken')]");
        })()
        JS);
    assert(is_array($values));

    expect($values[0])->toEqual(new DateTimeImmutable('1970-01-01T00:00:00.000Z'))
        ->and(array_slice($values, 1, 3))->toBe([['r' => ['p' => 'a', 'f' => 'g']], ['ta' => ['b' => 'AQ==', 'k' => 'ui8']], ['u' => 'https://example.org/']])
        ->and(data_get($values, '4.e.m'))->toBe('broken');
});
