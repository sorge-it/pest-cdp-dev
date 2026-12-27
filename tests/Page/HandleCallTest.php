<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Element;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;

/** The argument `undefined` of the protocol. */
const NO_ARGUMENT = ['value' => ['v' => 'undefined'], 'handles' => []];

const GONE = 'Target page, context or browser has been closed';

/**
 * The guid at the key of the result, such as `element` or `handle`.
 */
function guidIn(mixed $result, string $key): string
{
    $guid = data_get($result, $key.'.guid');
    assert(is_string($guid));

    return $guid;
}

/**
 * The guid of the element of the selector in the frame or in the element of the guid.
 */
function elementIn(string $guid, string $selector): string
{
    return guidIn(execute($guid, 'querySelector', ['selector' => $selector]), 'element');
}

/**
 * The guid of the value of the expression where the page of the frame runs.
 */
function handleOf(string $frame, string $expression): string
{
    return guidIn(execute($frame, 'evaluateExpressionHandle', ['expression' => $expression, 'arg' => NO_ARGUMENT]), 'handle');
}

/**
 * The value of the function for the frame or the handle, as the protocol writes it.
 *
 * @param  list<string>  $handles  the guids that the argument names by their index
 * @param  array<string, mixed>  $argument
 */
function evaluated(string $guid, string $function, array $handles = [], array $argument = ['v' => 'undefined']): mixed
{
    return called($guid, 'evaluateExpression', [
        'expression' => $function,
        'isFunction' => true,
        'arg' => ['value' => $argument, 'handles' => array_map(static fn (string $handle): array => ['guid' => $handle], $handles)],
    ]);
}

it('runs the actions of Playwright on an element, in a frame of the page and in one of another site', function (bool $otherSite): void {
    $page = framesPage()->page();
    $frame = frameGuid($page, $otherSite);
    $inside = pageInFrame($page, $frame);
    [$button, $field, $source] = [elementIn($frame, '#button'), elementIn($frame, '#field'), elementIn($frame, '#source')];
    // Chrome sends the mouse into a frame of another site only once it has drawn the frame.
    $page->picture(false);
    $results = [
        execute($button, 'click', ['modifiers' => ['Shift']]),
        execute($button, 'dblclick'),
        execute($source, 'hover', ['position' => ['x' => 3, 'y' => 3]]),
    ];
    $hovered = $inside->evaluate("document.querySelectorAll('#source:hover').length");
    $results = [
        ...$results,
        execute($field, 'fill', ['value' => 'a']),
        execute($field, 'type', ['text' => 'b']),
        execute($field, 'press', ['key' => 'c']),
        execute($field, 'selectText'),
        execute($button, 'scrollIntoViewIfNeeded'),
        execute($button, 'waitForElementState', ['state' => 'stable']),
        execute($button, 'focus'),
    ];
    $picture = data_get(execute($button, 'screenshot', ['type' => 'jpeg']), 'binary');

    expect($results)->each->toBe([])
        ->and($hovered)->toBe(1)
        ->and($inside->evaluate('window.events'))->toBe(['click true', 'click false', 'click false', 'keydown b', 'keydown c'])
        ->and($inside->evaluate("[document.activeElement.id, document.querySelector('#field').selectionStart, document.querySelector('#field').selectionEnd]"))->toBe(['button', 0, 3])
        ->and(called($field, 'inputValue'))->toBe('abc')
        ->and(called($button, 'textContent'))->toBe('Press')
        ->and(called(elementIn($frame, '#name'), 'getAttribute', ['name' => 'data-name']))->toBe($otherSite ? 'cross' : 'same')
        ->and(evaluated($button, '(button, field) => [button.id, field.value]', [$field], ['h' => 0]))->toBe(['a' => [['s' => 'button'], ['s' => 'abc']], 'id' => 1])
        ->and(execute($button, 'ownerFrame'))->toBe(['frame' => ['guid' => $frame]])
        ->and(execute($button, 'contentFrame'))->toBe([])
        ->and(execute(elementIn(mainFrame($page), $otherSite ? '#cross' : '#same'), 'contentFrame'))->toBe(['frame' => ['guid' => $frame]])
        ->and(called(guidIn(execute($frame, 'frameElement'), 'element'), 'getAttribute', ['name' => 'id']))->toBe($otherSite ? 'cross' : 'same')
        ->and(is_string($picture) ? pictureOf($picture)[2] : null)->toBe('image/jpeg');
})->with(['same site' => false, 'another site' => true]);

it('sets the state of an element, and gives its texts, its states and its box', function (): void {
    $page = opened(site().'/states.html', ['hasTouch' => true])->page();
    $frame = mainFrame($page);
    [$terms, $size, $plain, $intro] = array_map(static fn (string $selector): string => elementIn($frame, $selector), ['#terms', '#size', '#plain', '#intro']);
    $page->evaluate("(() => { document.body.insertAdjacentHTML('beforeend', '<input type=\"file\" id=\"file\">'); document.querySelector('#plain').addEventListener('touchstart', () => { window.touched = true; }); })()");
    $checked = [called($terms, 'isChecked')];
    execute($terms, 'uncheck');
    $checked[] = called($terms, 'isChecked');
    execute($terms, 'check');
    $checked[] = called($terms, 'isChecked');
    execute($plain, 'tap');
    execute(elementIn($frame, '#file'), 'setInputFiles', ['payloads' => [['name' => 'a.txt', 'buffer' => base64_encode('A')]]]);
    $states = static fn (string $selector): array => array_map(static fn (string $state): mixed => called(elementIn($frame, $selector), $state), ['isDisabled', 'isEnabled', 'isEditable', 'isHidden', 'isVisible']);

    expect($checked)->toBe([true, false, true])
        ->and($page->evaluate('window.touched'))->toBeTrue()
        ->and(filesIn($page, '#file'))->toBe([['a.txt', 'text/plain', 'A']])
        ->and(execute($size, 'selectOption', ['elements' => [['guid' => elementIn($size, 'option >> nth=0')]]]))->toBe(['values' => ['s']])
        ->and(execute($frame, 'selectOption', ['selector' => '#size', 'elements' => [['guid' => elementIn($size, 'option >> nth=1')]]]))->toBe(['values' => ['m']])
        ->and(execute($size, 'selectOption', ['options' => [['value' => 's']]]))->toBe(['values' => ['s']])
        ->and(called($intro, 'innerText'))->toBe('Hello world')
        ->and(called($intro, 'innerHTML'))->toBe('Hello <b>world</b><span hidden="">!</span>')
        ->and(execute($intro, 'getAttribute', ['name' => 'lang']))->toBe([])
        ->and($states('#name'))->toBe([false, true, true, false, true])
        ->and($states('#off'))->toBe([true, false, false, false, true])
        ->and(data_get(execute($plain, 'boundingBox'), 'value'))->toHaveKeys(['x', 'y', 'width', 'height'])
        ->and(execute(elementIn($frame, '#intro span'), 'boundingBox'))->toBe([])
        ->and(failure(static fn (): mixed => execute($plain, 'waitForElementState', ['state' => 'hidden', 'timeout' => 200])))->toContain('did not happen within 200 ms');
});

it('finds elements in the page and in an element, and runs code with them', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $list = elementIn($frame, 'ul');
    $items = data_get(execute($list, 'querySelectorAll', ['selector' => 'li']), 'elements.*.guid');
    assert(is_array($items));
    $texts = array_map(static fn (mixed $guid): mixed => is_string($guid) ? called($guid, 'textContent') : null, $items);
    $one = static fn (string $guid, string $selector): mixed => called($guid, 'evalOnSelector', ['selector' => $selector, 'expression' => '(element, argument) => element.textContent + argument', 'arg' => ['value' => ['s' => '!'], 'handles' => []]]);
    $all = static fn (string $guid, string $selector): mixed => called($guid, 'evalOnSelectorAll', ['selector' => $selector, 'expression' => '(elements, list) => [elements.length, list.tagName]', 'arg' => ['value' => ['h' => 0], 'handles' => [['guid' => $list]]]]);

    expect($texts)->toBe(['One', 'Two'])
        ->and(execute($frame, 'querySelectorAll', ['selector' => 'li']))->toHaveKey('elements')
        ->and(execute($list, 'querySelector', ['selector' => '#zone']))->toBe([])
        ->and(execute($frame, 'querySelector', ['selector' => '#missing']))->toBe([])
        ->and($one($list, 'li'))->toBe(['s' => 'One!'])
        ->and($one($frame, 'li.c'))->toBe(['s' => 'Two!'])
        ->and($all($list, 'li'))->toBe(['a' => [['n' => 2], ['s' => 'UL']], 'id' => 1])
        ->and($all($frame, 'option'))->toBe(['a' => [['n' => 3], ['s' => 'UL']], 'id' => 1])
        ->and($all($list, 'option'))->toBe(['a' => [['n' => 0], ['s' => 'UL']], 'id' => 1])
        ->and(failure(static fn (): mixed => $one($list, '#zone')))->toContain('Failed to find element matching selector "#zone"')
        ->and(failure(static fn (): mixed => execute($list, 'querySelector', ['selector' => 'li', 'strict' => true])))->toContain('matches 2 elements');
});

it('waits for a selector in an element until the element leaves the page', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $list = elementIn(mainFrame($page), 'ul');
    $wait = static fn (array $params): mixed => execute($list, 'waitForSelector', $params);
    $page->evaluate("setTimeout(() => document.querySelector('ul').insertAdjacentHTML('beforeend', '<li id=\"late\">Three</li>'), 200)");

    expect(called(guidIn($wait(['selector' => '#late']), 'element'), 'textContent'))->toBe('Three')
        ->and($wait(['selector' => '#zone', 'state' => 'detached']))->toBe([])
        ->and(failure(static fn (): mixed => $wait(['selector' => '#zone', 'timeout' => 200])))->toContain('did not happen within 200 ms');

    $page->evaluate("document.querySelector('ul').remove()");

    expect(failure(static fn (): mixed => $wait(['selector' => 'li'])))->toContain('Element is not attached to the DOM');
});

it('fails an action on an element that left the page, whose text stays readable', function (string $method, array $params = []): void {
    $page = opened(site().'/states.html')->page();
    $name = elementIn(mainFrame($page), '#name');
    $page->evaluate("document.querySelector('#name').remove()");

    expect(failure(static fn (): mixed => execute($name, $method, $params)))->toContain('Element is not attached to the DOM')
        ->and(called($name, 'textContent'))->toBe('');
})->with([
    ['fill', ['value' => 'a']],
    ['type', ['text' => 'a']],
    ['press', ['key' => 'a']],
    ['focus'],
    ['selectOption', ['options' => [['value' => 's']]]],
    ['check'],
    ['isChecked'],
    ['isEnabled'],
    ['isDisabled'],
    ['isEditable'],
]);

it('acts on the element around a text node, and names a node that is none', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $page->evaluate("(() => { document.body.insertAdjacentHTML('afterbegin', '<button id=\"press\" onclick=\"window.pressed = true\">Press</button><p id=\"unseen\" style=\"visibility: hidden\">Unseen</p>'); })()");
    $text = handleOf($frame, "document.querySelector('#press').firstChild");

    expect(execute($text, 'click'))->toBe([])
        ->and($page->evaluate('window.pressed'))->toBeTrue()
        ->and(called($text, 'isEnabled'))->toBeTrue()
        ->and(called($text, 'textContent'))->toBe('Press')
        ->and(called($text, 'isVisible'))->toBeTrue()
        ->and(called(handleOf($frame, "document.querySelector('#unseen').firstChild"), 'isVisible'))->toBeFalse()
        ->and(called(handleOf($frame, 'document'), 'isVisible'))->toBeFalse()
        ->and(called(handleOf($frame, 'document'), 'isHidden'))->toBeTrue()
        ->and(failure(static fn (): mixed => called(handleOf($frame, 'document'), 'inputValue')))->toContain('Node is not an <input>, <textarea> or <select> element')
        ->and(failure(static fn (): mixed => execute($text, 'focus')))->toContain('Node is not an element')
        ->and(failure(static fn (): mixed => execute($text, 'press', ['key' => 'a'])))->toContain('Node is not an element')
        ->and(failure(static fn (): mixed => execute(handleOf($frame, 'document'), 'click')))->toContain('Element is not attached to the DOM');
});

it('taps an element also without touch in the options, as only a frame needs it', function (): void {
    $page = opened(site().'/states.html')->page();
    $frame = mainFrame($page);
    $page->evaluate("(() => { document.querySelector('#plain').addEventListener('touchstart', () => { window.touched = true; }); })()");

    expect(execute(elementIn($frame, '#plain'), 'tap'))->toBe([])
        ->and($page->evaluate('window.touched'))->toBeTrue()
        ->and(failure(static fn (): mixed => execute($frame, 'tap', ['selector' => '#plain'])))->toContain('The page does not support tap.');
});

it('gives a value of a frame inside the page to a selector that goes into it', function (): void {
    $page = framesPage()->page();
    [$main, $same] = [mainFrame($page), frameGuid($page, false)];
    pageInFrame($page, $same)->evaluate("(() => { document.body.insertAdjacentHTML('beforeend', '<select id=\"pick\"><option value=\"a\">A</option><option value=\"b\">B</option></select>'); document.querySelector('#pick').addEventListener('drop', (event) => { window.got = event.dataTransfer.getData('text/plain'); }); })()");
    [$first, $option] = [elementIn($same, '#pick option >> nth=0'), elementIn($same, '#pick option >> nth=1')];
    $transfer = handleOf($same, "(() => { const transfer = new DataTransfer(); transfer.setData('text/plain', 'From a handle'); return transfer; })()");
    $selector = '#same >> internal:control=enter-frame >> #pick';
    $anywhere = 'internal:control=any-frame >> #pick';
    execute($main, 'dispatchEvent', ['selector' => $anywhere, 'type' => 'drop', 'eventInit' => ['value' => ['o' => [['k' => 'dataTransfer', 'v' => ['h' => 0]]], 'id' => 1], 'handles' => [['guid' => $transfer]]]]);
    $page->evaluate("setTimeout(() => document.querySelector('#same').classList.add('ready'), 200)");

    expect(execute($main, 'selectOption', ['selector' => 'iframe.ready >> internal:control=enter-frame >> #pick', 'elements' => [['guid' => $option]]]))->toBe(['values' => ['b']])
        ->and(execute($main, 'selectOption', ['selector' => $anywhere, 'elements' => [['guid' => $first]]]))->toBe(['values' => ['a']])
        ->and(pageInFrame($page, $same)->evaluate('window.got'))->toBe('From a handle')
        ->and(called($main, 'evalOnSelectorAll', ['selector' => $selector, 'expression' => '(elements, option) => elements[0].contains(option)', 'arg' => ['value' => ['h' => 0], 'handles' => [['guid' => $option]]]]))->toBe(['b' => true]);
});

it('gives the value of code as the protocol writes it', function (string $expression, array $value, ?array $ofHandle = null): void {
    $frame = mainFrame(opened(site().'/index.html')->page());
    $handle = handleOf($frame, $expression);

    expect(called($frame, 'evaluateExpression', ['expression' => $expression, 'arg' => NO_ARGUMENT]))->toBe($value)
        ->and(called($handle, 'jsonValue'))->toBe($ofHandle ?? $value)
        ->and(evaluated($handle, '(value) => value'))->toBe($ofHandle ?? $value)
        ->and(evaluated($frame, '(value) => value', [$handle], ['h' => 0]))->toBe($ofHandle ?? $value);
})->with([
    'a text' => ["'text'", ['s' => 'text']],
    'a boolean' => ['false', ['b' => false]],
    'a number' => ['1.5', ['n' => 1.5]],
    'no number' => ['0 / 0', ['v' => 'NaN']],
    'minus zero' => ['-0', ['v' => '-0']],
    'a bigint, which a handle does not know' => ['12n', ['bi' => '12'], ['v' => 'undefined']],
    'null' => ['null', ['v' => 'null']],
    'undefined' => ['undefined', ['v' => 'undefined']],
    'an object' => ['({ list: [1] })', ['o' => [['k' => 'list', 'v' => ['a' => [['n' => 1]], 'id' => 2]]], 'id' => 1]],
    'the elements of a list' => ['[document.body]', ['a' => [['s' => 'ref: <Node>']], 'id' => 1]],
    'an element in an object' => ['({ body: document.body })', ['o' => [['k' => 'body', 'v' => ['s' => 'ref: <Node>']]], 'id' => 1]],
    'a promise' => ['Promise.resolve(3)', ['n' => 3]],
    'a function' => ['() => 4', ['n' => 4]],
    'a declared function' => ['function () { return 5; }', ['n' => 5]],
]);

it('runs a method of an object, and names code that is no function', function (): void {
    $frame = mainFrame(opened(site().'/index.html')->page());
    $run = static fn (string $expression, ?bool $isFunction = null): mixed => called($frame, 'evaluateExpression', ['expression' => $expression, 'arg' => ['value' => ['n' => 2], 'handles' => []], ...($isFunction === null ? [] : ['isFunction' => $isFunction])]);

    expect($run('double(value) { return value * 2; }', true))->toBe(['n' => 4])
        ->and($run('async double(value) { return value * 2; }', true))->toBe(['n' => 4])
        ->and($run('() => 1', false))->toBe(['v' => 'undefined'])
        ->and(failure(static fn (): mixed => $run('1 +', true)))->toContain('Passed function is not well-serializable!')
        ->and(failure(static fn (): mixed => $run("() => { throw new Error('Wrong') }")))->toContain('Wrong');
});

it('gives the properties of a value, each as a handle', function (): void {
    $frame = mainFrame(opened(site().'/index.html')->page());
    $object = handleOf($frame, "({ one: 1, body: document.body, later: Promise.resolve(2), get hidden() { return 3; }, [Symbol('key')]: 'symbol' })");
    $properties = data_get(execute($object, 'getPropertyList'), 'properties');
    assert(is_array($properties));
    $list = array_column(array_map(static fn (mixed $property): array => [data_get($property, 'name'), guidIn($property, 'value')], $properties), 1, 0);
    $property = static fn (string $guid, string $name): string => guidIn(execute($guid, 'getProperty', ['name' => $name]), 'handle');

    expect(array_keys($list))->toBe(['one', 'body', 'later', 'Symbol(key)'])
        ->and(called($list['one'], 'jsonValue'))->toBe(['n' => 1])
        ->and(called($list['body'], 'innerText'))->toBe('Hello')
        ->and(evaluated($list['later'], '(promise) => promise instanceof Promise'))->toBe(['b' => true])
        ->and(called($property($object, 'hidden'), 'jsonValue'))->toBe(['n' => 3])
        ->and(called($property($object, 'missing'), 'jsonValue'))->toBe(['v' => 'undefined'])
        ->and(evaluated($property($object, 'later'), '(promise) => promise instanceof Promise'))->toBe(['b' => true])
        ->and(called($property($list['body'], 'tagName'), 'jsonValue'))->toBe(['s' => 'BODY'])
        ->and(execute(handleOf($frame, '1'), 'getPropertyList'))->toBe(['properties' => []]);
});

it('gives a handle for the value of code, which each call takes until its end', function (): void {
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);
    $object = handleOf($frame, '({ count: 1 })');
    $next = guidIn(execute($object, 'evaluateExpressionHandle', ['expression' => '(object) => ({ count: object.count + 1 })', 'arg' => NO_ARGUMENT]), 'handle');
    $heading = guidIn(execute(elementIn($frame, 'body'), 'evaluateExpressionHandle', ['expression' => "(body) => body.querySelector('h1')", 'arg' => NO_ARGUMENT]), 'handle');
    $mine = $page->evaluateHandle('document.body');
    $ofMine = (fn (): string => $this->guid)->call($mine);
    $texts = [evaluated($next, '(object) => object.count'), called($heading, 'textContent'), called($ofMine, 'getAttribute', ['name' => 'id'])];
    $results = array_map(static fn (string $guid): mixed => execute($guid, 'dispose'), [$object, $heading, handleOf($frame, '1')]);
    $mine->dispose();
    // A read of the id after the end does not bring the handle back.
    (fn (): string => $this->guid)->call($mine);

    expect($texts)->toBe([['n' => 2], 'Hello', null])
        ->and($results)->each->toBe([]);

    foreach ([[$object, 'jsonValue'], [$heading, 'textContent'], [$heading, 'dispose'], [$ofMine, 'textContent']] as [$guid, $method]) {
        expect(static fn (): mixed => execute($guid, $method))->toThrow(ExpectationFailedException::class, GONE);
    }

    expect(evaluated($next, '(object) => object.count'))->toBe(['n' => 2])
        ->and(static fn (): mixed => $mine->jsonValue())->toThrow('JSHandle is disposed!')
        ->and(static fn (): mixed => evaluated($next, '(object, other) => other', [$object], ['h' => 0]))->toThrow(ExpectationFailedException::class, 'arg.handles[0]: no object with guid '.$object);
});

it('fails a handle in another document as Playwright does, but a primitive value goes to each', function (): void {
    $page = framesPage()->page();
    [$main, $same, $cross] = [mainFrame($page), frameGuid($page, false), frameGuid($page, true)];
    [$object, $number, $body] = [handleOf($same, '({})'), handleOf($same, '7'), elementIn($same, 'body')];
    $give = static fn (string $frame, string $guid): mixed => evaluated($frame, '(value) => String(value)', [$guid], ['h' => 0]);
    $world = 'JSHandles can be evaluated only in the context they were created!';

    expect($give($main, $number))->toBe(['s' => '7'])
        ->and($give($same, $body))->toBe(['s' => '[object HTMLBodyElement]'])
        ->and(failure(static fn (): mixed => $give($main, $object)))->toContain($world)
        ->and(failure(static fn (): mixed => $give($cross, $object)))->toContain($world)
        ->and(failure(static fn (): mixed => $give($cross, $body)))->toContain('Unable to adopt element handle from a different document')
        ->and(failure(static fn (): mixed => execute($same, 'selectOption', ['selector' => 'body', 'elements' => [['guid' => $object]]])))->toContain('elements[0]: object with guid '.$object.' has type JSHandle, expected ElementHandle');

    pageInFrame($page, $same)->goto(site().'/second.html');
    $gone = 'Execution context was destroyed, most likely because of a navigation.';

    expect(failure(static fn (): mixed => called($object, 'jsonValue')))->toContain($gone)
        ->and(failure(static fn (): mixed => execute($body, 'click')))->toContain($gone)
        ->and(failure(static fn (): mixed => execute($body, 'dispatchEvent', ['type' => 'click', 'eventInit' => NO_ARGUMENT])))->toContain($gone)
        ->and(failure(static fn (): mixed => $give($same, $body)))->toContain('Unable to adopt element handle from a different document')
        ->and(failure(static fn (): mixed => $give($same, $object)))->toContain($world)
        ->and(failure(static fn (): mixed => execute($same, 'waitForFunction', ['expression' => '(body) => false', 'arg' => ['value' => ['h' => 0], 'handles' => [['guid' => $body]]]])))->toContain('Unable to adopt element handle from a different document')
        ->and(called($number, 'jsonValue'))->toBe(['n' => 7]);
});

it('disposes a handle also after its page has closed', function (): void {
    $page = opened(site().'/index.html')->page();
    $handle = $page->evaluateHandle('({ count: 1 })');
    $page->close();
    $handle->dispose();

    expect(static fn (): mixed => $handle->jsonValue())->toThrow('JSHandle is disposed!');
});

it('fails code whose document goes during the call', function (): void {
    $page = opened(site().'/index.html')->page();
    $body = elementIn(mainFrame($page), 'body');

    expect(failure(static fn (): mixed => evaluated($body, "() => { location.href = '/second.html'; return new Promise(() => {}); }")))->toContain('Execution context was destroyed');
});

it('sends an event of the class of its type to an element', function (string $type, string $class, array $init = [], ?string $read = null): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $page->evaluate(sprintf("document.querySelector('#hidden').addEventListener('%s', (event) => { window.got = [event.constructor.name, event.bubbles, event.cancelable, event.composed, %s]; })", $type, $read ?? 'null'));
    $event = ['type' => $type, 'eventInit' => ['value' => ['o' => $init, 'id' => 1], 'handles' => []]];
    $answers = [execute($frame, 'dispatchEvent', ['selector' => '#hidden', ...$event])];
    $first = $page->evaluate('window.got');
    $page->evaluate('window.got = null');
    $answers[] = execute(elementIn($frame, '#hidden'), 'dispatchEvent', $event);

    expect($answers)->toBe([[], []])
        ->and($first)->toBe([$class, true, true, true, $read === null ? null : 5])
        ->and($page->evaluate('window.got'))->toBe($first);
})->with([
    ['click', 'MouseEvent', [['k' => 'clientX', 'v' => ['n' => 5]]], 'event.clientX'],
    ['keydown', 'KeyboardEvent', [['k' => 'keyCode', 'v' => ['n' => 5]]], 'event.keyCode'],
    ['touchstart', 'TouchEvent', [['k' => 'touches', 'v' => ['a' => [['o' => [['k' => 'identifier', 'v' => ['n' => 5]]], 'id' => 3]], 'id' => 2]]], 'event.touches[0].identifier'],
    ['pointerdown', 'PointerEvent', [['k' => 'pointerId', 'v' => ['n' => 5]]], 'event.pointerId'],
    ['focus', 'FocusEvent'],
    ['drop', 'DragEvent'],
    ['wheel', 'WheelEvent', [['k' => 'deltaY', 'v' => ['n' => 5]]], 'event.deltaY'],
    ['deviceorientation', 'DeviceOrientationEvent', [['k' => 'alpha', 'v' => ['n' => 5]]], 'event.alpha'],
    ['devicemotion', 'DeviceMotionEvent', [['k' => 'interval', 'v' => ['n' => 5]]], 'event.interval'],
    ['input', 'Event'],
]);

it('sends an event with a value of the page', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $transfer = handleOf($frame, "(() => { const transfer = new DataTransfer(); transfer.setData('text/plain', 'From a handle'); return transfer; })()");
    $page->evaluate("document.querySelector('#closed').addEventListener('drop', (event) => { window.got = event.dataTransfer.getData('text/plain'); })");
    execute($frame, 'dispatchEvent', ['selector' => '#closed', 'type' => 'drop', 'eventInit' => ['value' => ['o' => [['k' => 'dataTransfer', 'v' => ['h' => 0]]], 'id' => 1], 'handles' => [['guid' => $transfer]]]]);

    expect($page->evaluate('window.got'))->toBe('From a handle');
});

it('adds a script or a style to a frame by its URL or its text, and gives the element', function (): void {
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);
    $page->evaluate("(() => { const blob = (text, type) => URL.createObjectURL(new Blob([text], { type })); window.urls = [blob('window.first = 1', 'text/javascript'), blob('h1 { color: rgb(1, 2, 3) }', 'text/css')]; })()");
    $urls = $page->evaluate('window.urls');
    assert(is_array($urls));
    $html = static fn (string $method, array $params): mixed => called(guidIn(execute($frame, $method, $params), 'element'), 'innerHTML');
    $attribute = static fn (string $method, array $params, string $name): mixed => called(guidIn(execute($frame, $method, $params), 'element'), 'getAttribute', ['name' => $name]);

    expect($attribute('addScriptTag', ['url' => $urls[0]], 'src'))->toBe($urls[0])
        ->and($html('addScriptTag', ['content' => 'window.second = 2']))->toBe('window.second = 2')
        ->and($attribute('addScriptTag', ['content' => 'window.third = 3', 'type' => 'module'], 'type'))->toBe('module')
        ->and($attribute('addScriptTag', ['url' => $urls[0]], 'type'))->toBeNull()
        ->and($attribute('addStyleTag', ['url' => $urls[1]], 'rel'))->toBe('stylesheet')
        ->and($attribute('addStyleTag', ['content' => 'h2 { margin: 0 }'], 'type'))->toBe('text/css')
        ->and($html('addStyleTag', ['content' => 'h1 { margin: 4px }']))->toBe('h1 { margin: 4px }')
        ->and($page->evaluate("[window.first, window.second, getComputedStyle(document.querySelector('h1')).color, getComputedStyle(document.querySelector('h1')).marginTop]"))->toBe([1, 2, 'rgb(1, 2, 3)', '4px'])
        ->and(failure(static fn (): mixed => execute($frame, 'addScriptTag', ['url' => '/missing.php'])))->toContain('Failed to load script at '.site().'/missing.php')
        ->and(failure(static fn (): mixed => execute($frame, 'addStyleTag', ['url' => '/missing.php'])))->toContain('Failed to load style at '.site().'/missing.php')
        ->and(failure(static fn (): mixed => execute($frame, 'addScriptTag')))->toContain('Provide an object with a `url`, `path` or `content` property');
});

it('names the policy of a page that forbids a script or a style', function (): void {
    $page = opened(site().'/csp.php?inner=1')->page();
    $frame = mainFrame($page);
    $message = 'Content Security Policy';

    expect(failure(static fn (): mixed => execute($frame, 'addScriptTag', ['content' => 'window.ran = 1'])))->toContain($message)
        ->and(failure(static fn (): mixed => execute($frame, 'addScriptTag', ['url' => '/network.js'])))->toContain($message)
        ->and(execute($frame, 'addStyleTag', ['content' => 'p { margin: 0 }']))->toHaveKey('element');
});

it('adds a style after an error of the policy before the call', function (): void {
    $page = opened(site().'/csp.php?inner=1')->page();
    $page->evaluate("(() => { setTimeout(() => document.body.append(Object.assign(document.createElement('script'), { textContent: '1' })), 50); })()");
    // No call reads the error before that of the test.
    usleep(300_000);

    expect(execute(mainFrame($page), 'addStyleTag', ['content' => 'p { margin: 7px }']))->toHaveKey('element');
});

it('adds a style to a page whose policy only reports it', function (): void {
    $page = opened(site().'/csp.php?inner=1&report=1')->page();
    $frame = mainFrame($page);

    expect(execute($frame, 'addStyleTag', ['content' => 'p { margin: 7px }']))->toHaveKey('element')
        ->and($page->evaluate("getComputedStyle(document.querySelector('p')).marginTop"))->toBe('7px');
});

it('waits until a function gives a value that is true, and gives its handle', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $list = elementIn($frame, 'ul');
    $wait = static fn (string $expression, array $params = [], array $handles = []): mixed => execute($frame, 'waitForFunction', ['expression' => $expression, 'arg' => ['value' => $handles === [] ? ['n' => 3] : ['h' => 0], 'handles' => $handles], ...$params]);
    $page->evaluate('window.runs = 0');
    $start = hrtime(true);
    $third = $wait('(limit) => ++window.runs === limit && { runs: window.runs }', ['pollingInterval' => 150]);
    $lasted = (hrtime(true) - $start) / 1e6;
    $page->evaluate("setTimeout(() => document.querySelector('ul').append(document.createElement('li')), 200)");
    $grown = $wait('(list) => list.children.length === 3 && list', [], [['guid' => $list]]);

    expect(called(guidIn($third, 'handle'), 'jsonValue'))->toBe(['o' => [['k' => 'runs', 'v' => ['n' => 3]]], 'id' => 1])
        ->and($lasted)->toBeGreaterThanOrEqual(290.0)
        ->and(called(guidIn($grown, 'handle'), 'innerText'))->toContain('One')
        ->and(called(guidIn($wait("'text'", ['isFunction' => false]), 'handle'), 'jsonValue'))->toBe(['s' => 'text'])
        ->and(failure(static fn (): mixed => $wait('() => false', ['timeout' => 200])))->toContain('The wait for the function')
        ->and(failure(static fn (): mixed => $wait('() => true', ['pollingInterval' => 0])))->toContain('Cannot poll with non-positive interval: 0')
        ->and(failure(static fn (): mixed => $wait("() => { throw new Error('Wrong') }")))->toContain('Wrong');
});

it('waits until a function gives a value that is true for the element of a selector', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $list = elementIn($frame, 'ul');
    $wait = static fn (string $expression, array $params = []): mixed => execute($frame, 'waitForFunction', ['selector' => '#zone', 'expression' => $expression, 'arg' => ['value' => ['h' => 0], 'handles' => [['guid' => $list]]], ...$params]);
    $page->evaluate("setTimeout(() => { document.querySelector('#zone').textContent = 'Ready'; }, 200)");

    expect($wait("(zone, list) => zone.textContent === 'Ready' && list.children.length === 2"))->toBe([])
        ->and(failure(static fn (): mixed => $wait('() => false', ['timeout' => 200])))->toContain('The wait for the function on `#zone`');
});

it('gives the element of the frame of a page around it, but none of the main frame or of a frame that left', function (): void {
    $page = framesPage()->page();
    $same = frameGuid($page, false);
    $inner = array_find($page->frames()->all(), static fn (Frame $frame): bool => str_ends_with($frame->url(), 'name=inner'));
    assert($inner instanceof Frame);

    expect(called(guidIn(execute('frame@'.$inner->id(), 'frameElement'), 'element'), 'getAttribute', ['name' => 'id']))->toBe('inner')
        ->and(failure(static fn (): mixed => execute(mainFrame($page), 'frameElement')))->toContain('Frame has been detached.');

    // A frame can leave before its page knows it.
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'DOM.getFrameOwner'
        ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32000, 'message' => 'Frame with the given id was not found.']]
        : $message);

    try {
        expect(failure(static fn (): mixed => execute($same, 'frameElement')))->toContain('Frame has been detached.');
    } finally {
        $restore();
    }
});

it('shows an element in the text of a message of the console as Playwright does, and gives a handle for each value', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->evaluate(<<<'JS'
        () => {
            const make = (html) => Object.assign(document.createElement('div'), { innerHTML: html }).firstChild;
            console.log(make('<p id="a" class="note" style="top: 0">A\n\ttext</p>'), make('<input disabled value="1">'), make('<b><i></i></b>'), make('Only text'), document);
            console.log(make(`<p>${'x'.repeat(60)}</p>`));
            console.log('last', { a: 1 }, document.querySelector('h1'));
        }
        JS);
    $messages = data_get(execute($page, 'consoleMessages'), 'messages');
    assert(is_array($messages));
    [$text, $object, $heading] = array_map(static fn (int $index): string => guidIn($messages, '2.args.'.$index), [0, 1, 2]);

    expect(array_column($messages, 'text'))->toBe([
        'JSHandle@<p id="a" class="note">A↵⇆text</p> JSHandle@<input disabled value="1"/> JSHandle@<b>…</b> JSHandle@#text=Only text JSHandle@<#document />',
        'JSHandle@<p>'.str_repeat('x', 49).'…</p>',
        'last {a: 1} JSHandle@<h1>Hello</h1>',
    ])
        ->and(called($text, 'jsonValue'))->toBe(['s' => 'last'])
        ->and(called($object, 'jsonValue'))->toBe(['o' => [['k' => 'a', 'v' => ['n' => 1]]], 'id' => 1])
        ->and(called($heading, 'textContent'))->toBe('Hello');

    $page->goto(site().'/second.html');

    expect(data_get(execute($page, 'consoleMessages', ['filter' => 'all']), 'messages.2.text'))->toBe('last {a: 1} JSHandle@<h1>Hello</h1>');
});

it('shows an element of a frame of another site in the text of a message, and one of a page that is gone without its tag', function (): void {
    $page = framesPage()->page();
    $cross = frameGuid($page, true);
    $element = pageInFrame($page, $cross)->keptHandle(elementIn($cross, 'body'));
    assert($element instanceof Element);
    pageInFrame($page, $cross)->evaluate("setTimeout(() => console.log(Object.assign(document.createElement('b'), { textContent: 'Cross' })), 0)");
    $page->wait(0.2);

    expect(data_get(execute($page, 'consoleMessages'), 'messages.0.text'))->toBe('JSHandle@<b>Cross</b>');

    $page->close();
    $element->askPreview();

    expect($element->preview())->toBe('JSHandle@node');
});

it('names a method that a value or an element does not have', function (): void {
    $frame = mainFrame(opened(site().'/index.html')->page());

    expect(static fn (): mixed => execute(handleOf($frame, '({})'), 'click'))->toThrow(NotImplementedException::class, '`JSHandle.click` of `Playwright\Client::execute()`')
        ->and(static fn (): mixed => execute(elementIn($frame, 'h1'), 'goto', ['url' => '/']))->toThrow(NotImplementedException::class, '`ElementHandle.goto` of `Playwright\Client::execute()`');
});

it('names a wrong parameter of a call to a handle or a frame as the validator of Playwright does', function (string $target, string $method, array $params, string $message): void {
    $page = opened(site().'/index.html')->page();
    $guid = $target === 'frame' ? mainFrame($page) : elementIn(mainFrame($page), 'h1');

    expect(static fn (): mixed => execute($guid, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    ['element', 'click', ['clickCount' => '2'], 'clickCount: expected integer, got string'],
    ['element', 'fill', [], 'value: expected string, got undefined'],
    ['element', 'press', [], 'key: expected string, got undefined'],
    ['element', 'press', ['key' => 'Nothing'], 'Unknown key: "Nothing"'],
    ['element', 'press', ['key' => 'a', 'noWaitAfter' => 1, 'delay' => 'x'], 'delay: expected float, got string'],
    ['element', 'type', [], 'text: expected string, got undefined'],
    ['element', 'getAttribute', [], 'name: expected string, got undefined'],
    ['element', 'getProperty', [], 'name: expected string, got undefined'],
    ['element', 'querySelector', [], 'selector: expected string, got undefined'],
    ['element', 'querySelector', ['selector' => 'a', 'strict' => 1], 'strict: expected boolean, got number'],
    ['element', 'waitForSelector', ['selector' => 'a', 'state' => 'other'], 'state: expected one of (attached|detached|visible|hidden)'],
    ['element', 'waitForElementState', [], 'state: expected one of (visible|hidden|stable|enabled|disabled|editable)'],
    ['element', 'waitForElementState', ['state' => 'other'], 'state: expected one of (visible|hidden|stable|enabled|disabled|editable)'],
    ['element', 'selectText', ['force' => 'yes'], 'force: expected boolean, got string'],
    ['element', 'screenshot', ['type' => 'gif'], 'type: expected one of (png|jpeg|webp)'],
    ['element', 'screenshot', ['mask' => [['frame' => ['guid' => 'frame@missing'], 'selector' => 'a']]], 'mask[0].frame: no object with guid frame@missing'],
    ['element', 'dispatchEvent', ['eventInit' => NO_ARGUMENT], 'type: expected string, got undefined'],
    ['element', 'dispatchEvent', ['type' => 'click'], 'eventInit: expected object, got undefined'],
    ['element', 'evaluateExpression', ['arg' => NO_ARGUMENT], 'expression: expected string, got undefined'],
    ['element', 'evaluateExpression', ['expression' => '1'], 'arg: expected object, got undefined'],
    ['element', 'evaluateExpression', ['expression' => '1', 'arg' => ['value' => ['n' => 1]]], 'arg.handles: expected array, got undefined'],
    ['frame', 'evaluateExpression', ['expression' => '1', 'isFunction' => 'no', 'arg' => NO_ARGUMENT], 'isFunction: expected boolean, got string'],
    ['frame', 'evalOnSelector', ['expression' => '1', 'arg' => NO_ARGUMENT], 'selector: expected string, got undefined'],
    ['frame', 'waitForFunction', ['expression' => '1', 'arg' => NO_ARGUMENT, 'pollingInterval' => 'x'], 'pollingInterval: expected float, got string'],
    ['frame', 'addScriptTag', ['url' => 1], 'url: expected string, got number'],
]);

it('takes only a handle in the argument of code', function (): void {
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);

    expect(static fn (): mixed => evaluated($frame, '(value) => value', [$frame], ['h' => 0]))->toThrow(ExpectationFailedException::class, 'arg.handles[0]: expected JSHandle');
});
