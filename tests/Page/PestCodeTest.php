<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

const ENTER_FRAME = ' >> internal:control=enter-frame >> ';

/**
 * The file that gets the code of the window for the page.
 *
 * @param  array<string, mixed>  $options  of `showRecorder`
 */
function recordedFile(Page $page, array $options = []): string
{
    $file = userDataDirectories().'/../recorded-'.uniqid().'.php';
    execute($page->context(), 'showRecorder', ['mode' => 'recording', 'language' => 'pest', 'outputFile' => $file, ...$options]);

    return $file;
}

/**
 * Waits until the file has the line, and gives the lines between the first and the last one.
 *
 * @return list<string>
 */
function recordedLines(Page $page, string $file, string $line): array
{
    for ($wait = 0; $wait < 100 && ! str_contains((string) file_get_contents($file), $line); $wait++) {
        messagesFor($page, 100);
    }

    $code = (string) file_get_contents($file);

    expect($code)->toContain($line)
        ->toStartWith("<?php\n\nit('replays the recording', function (): void {\n")
        ->toEndWith("\n});");

    return array_map(trim(...), array_slice(explode("\n", $code), 3, -1));
}

/**
 * Does each action in the main frame of the page.
 *
 * @param  list<array{0: string, 1: string, 2?: array<string, mixed>}>  $actions  the method, the selector and the other parameters
 */
function act(Page $page, array $actions): void
{
    foreach ($actions as $action) {
        execute(mainFrame($page), $action[0], ['selector' => $action[1], 'strict' => true, ...($action[2] ?? [])]);
    }
}

it('writes a Pest test for the actions of the user', function (): void {
    $page = opened(site().'/record.html')->page();
    $file = recordedFile($page, ['contextOptions' => ['locale' => 'de-DE', 'viewport' => null, 'geolocation' => ['latitude' => 51.3, 'longitude' => 12.4]]]);
    act($page, [
        ['fill', '[name=email]', ['value' => "O'Neil\\"]],
        ['fill', '#city', ['value' => 'Ulm']],
        ['fill', 'textarea', ['value' => "1\n\$2"]],
        ['check', '[value=pro]'],
        ['check', '[name=terms]'],
        ['uncheck', '[name=terms]'],
        ['press', '[name=email]', ['key' => 'Shift+Tab']],
        ['dblclick', 'button >> nth=0'],
        ['click', 'button >> nth=0', ['modifiers' => ['Alt']]],
        ['click', 'canvas', ['position' => ['x' => 5, 'y' => 6]]],
        ['fill', 'iframe[name=pay]'.ENTER_FRAME.'input', ['value' => '42']],
        ['selectOption', 'select', ['options' => [['valueOrLabel' => 'France']]]],
        ['click', 'a', ['button' => 'right']],
    ]);
    // A right click opens a menu, with `Hover` as its fourth item.
    execute($page, 'mouseClick', toolbarPart($page, 'x-pw-action-item', 3));
    recordedLines($page, $file, '->hover(');
    // The hover cannot open a document, so it does not hide this one.
    execute(mainFrame($page), 'goto', ['url' => site().'/second.html']);

    expect(recordedLines($page, $file, '->navigate('))->toBe([
        sprintf("\$page = visit('%s/record.html', ['locale' => 'de-DE', 'viewport' => null, 'geolocation' => ['latitude' => 51.3, 'longitude' => 12.4]]);", site()),
        '$page->fill(\'email\', \'O\\\'Neil\\\\\');',
        "\$page->fill('city', 'Ulm');",
        '$page->fill(\'note\', "1\n\$2");',
        "\$page->radio('plan', 'pro');",
        "\$page->check('terms');",
        "\$page->uncheck('terms');",
        "\$page->keys('email', 'Shift+Tab');",
        "\$page->click('Save all', ['clickCount' => 2]);",
        "\$page->click('Save all', ['modifiers' => ['Alt']]);",
        "\$page->click('css=canvas', ['position' => ['x' => 5, 'y' => 6]]);",
        "\$page->withinFrame('iframe[name=\"pay\"]', fn (\$frame) => \$frame->fill('card', '42'));",
        "\$page->select('country', 'fr');",
        "\$page->hover('@more');",
        sprintf("\$page->navigate('%s/second.html');", site()),
    ]);
});

it('writes the assertions that the user makes in the toolbar', function (): void {
    $page = opened(site().'/record.html')->page();
    $file = recordedFile($page);
    recorderWindow('document.querySelector("#expects").click()');
    $assert = static function (string $tool, string $title, string $selector) use ($page): void {
        execute($page, 'mouseClick', toolbarPart($page, $tool));
        untilWindow($page, isOn($title));
        act($page, [['hover', $selector], ['click', $selector]]);
    };
    $assert('visibility', 'Assert visibility', 'button >> nth=0');
    recordedLines($page, $file, "\$page->assertVisible('Save all');");
    $assert('value', 'Assert value', '[name=email]');
    recordedLines($page, $file, "\$page->assertValue('email', '');");
    $assert('value', 'Assert value', '[name=terms]');
    recordedLines($page, $file, "\$page->assertNotChecked('terms');");
    $assert('text', 'Assert text', 'a');
    execute($page, 'mouseClick', toolbarPart($page, 'accept'));
    recordedLines($page, $file, "\$page->assertSeeIn('@more', 'More');");

    // A picked element has the selector that a method of Pest takes.
    $assert('pick-locator', 'Pick locator', 'canvas');
    untilWindow($page, 'document.querySelector("#locator").textContent === "\'css=canvas\'"');
});

it('gives the code of each action, and opens the page with the first one', function (): void {
    [$page, $recording] = recordedPage('<input name="q"><button>Go</button><h1 hidden>Done</h1>', 'pest');
    $code = static fn (string $name): string => $recording->has($page, $name)[0]['code'];
    $recording->run(mainFrame($page), 'type', ['selector' => 'input', 'text' => 'abc', 'strict' => true]);
    $recording->run(mainFrame($page), 'click', ['selector' => 'button', 'button' => 'right', 'strict' => true]);

    expect($code('click'))->toBe("\$page->rightClick('Go');")
        // The code of an update takes the place of the code before.
        ->and($code('fill'))->toBe(sprintf("\$page = visit('%s/index.html'); \$page->fill('q', 'abc');", site()))
        ->and($recording->events)->toHaveCount(4);
});

it('runs the code of a recording', function (): void {
    $page = opened(site().'/record.html')->page();
    $file = recordedFile($page);
    act($page, [
        ['fill', '[name=email]', ['value' => "O'Neil\\"]],
        ['fill', '#city', ['value' => 'Ulm']],
        ['fill', '[aria-label=Zip]', ['value' => '89073']],
        ['fill', 'textarea', ['value' => "1\n\$2 \u{85}"]],
        ['check', '[value=pro]'],
        ['check', '[name=terms]'],
        ['check', '[value=b]'],
        ['selectOption', 'select', ['options' => [['valueOrLabel' => 'France']]]],
        ['press', '[name=email]', ['key' => 'Shift+X']],
        ['click', 'button >> nth=0'],
        ['dblclick', 'button >> nth=2'],
        ['click', 'a'],
        ['click', 'canvas'],
        ['fill', 'iframe[name=pay]'.ENTER_FRAME.'input', ['value' => '42']],
        ['click', 'iframe[name=pay]'.ENTER_FRAME.'button'],
        ['click', 'iframe[name=shop]'.ENTER_FRAME.'iframe'.ENTER_FRAME.'button'],
    ]);
    $lines = recordedLines($page, $file, 'Order');
    file_put_contents($file, sprintf("<?php\n\nreturn function () {\n%s\nreturn \$page;\n};", implode("\n", $lines)));
    $run = require $file;
    assert($run instanceof Closure);
    $replayed = $run();
    assert($replayed instanceof PendingAwaitablePage);

    expect($replayed->page()->evaluate('state()'))->toBe($page->evaluate('state()'))
        ->and($page->evaluate('state()'))->toContain('["plan","pro"],["terms","on"],["tags[]","b"],["country","fr"]')->toContain('button Order 1');
});

it('names an element as a Pest test does, or with its selector', function (string $html, string $call): void {
    [$page, $recording] = recordedPage($html, 'pest');
    $recording->run(mainFrame($page), 'click', ['selector' => '[data-it]', 'strict' => true]);

    expect($recording->has($page, 'click')[0]['code'])->toEndWith(sprintf(' $page->%s;', $call));
})->with([
    'its test id' => ['<button data-it data-testid="go">Go</button>', "click('@go')"],
    'a test id that another element has too' => ['<b data-test="go">1</b><button data-it data-testid="go">Go</button>', "click('Go')"],
    'its text' => ['<button data-it id="go">Go  on</button>', "click('Go on')"],
    'the text of an element in it' => ['<button data-it><i></i><span>Go</span></button>', "click('Go')"],
    'the value of a button' => ['<input data-it type="submit" value="Go" onclick="return false">', "click('Go')"],
    'its id, when another element has its text' => ['<p>Go</p><button data-it id="start">Go</button>', "click('start')"],
    'its id, when its text looks like a selector' => ['<button data-it id="start">Go (1)</button>', "click('start')"],
    'its id, when its text looks like a test id' => ['<button data-it id="start">@go</button>', "click('start')"],
    'its id, when its text is long' => [sprintf('<button data-it id="start">%s</button>', str_repeat('Go on ', 20)), "click('start')"],
    'the name of a field' => ['<input data-it name="email" id="field">', "click('email')"],
    'the id of a field, when another field has its name' => ['<input name="email"><input data-it name="email" id="second">', "click('second')"],
    'its selector, when another element has its text as an id' => ['<b id="Go">1</b><button data-it>Go</button>', "click('internal:role=button[name=\"Go\"i]')"],
    'its selector, when its id is random' => ['<p>Go</p><button data-it id="a1b2c3d4">Go</button>', "click('internal:role=button[name=\"Go\"i]')"],
    'its selector, when its text has a quote' => ['<button data-it>Say "Go"</button>', "click('internal:role=button[name=\"Say \\\\\"Go\\\\\"\"i]')"],
    'its selector, when its name has a bracket' => ['<input data-it name="user[zip]" aria-label="Zip">', "click('internal:role=textbox[name=\"Zip\"i]')"],
    'its selector, when its name has a line break' => ["<input data-it name=\"a\nb\" aria-label=\"Zip\">", "click('internal:role=textbox[name=\"Zip\"i]')"],
    'its selector, when its text is that of a button in it' => ['<div data-it style="width: 300px"><button>Go</button></div>', "click('css=div')"],
    'its selector, when it is a tag' => ['<canvas data-it></canvas>', "click('css=canvas', ['position' => ['x' => 150, 'y' => 75]])"],
]);

it('gives a value only to a method that takes one, and no text that the user has typed', function (): void {
    [$page, $recording] = recordedPage('<input type="radio" name="plan" value="free"><input type="radio" name="plan" value="pro" aria-label="Pro">', 'pest');
    $recording->run(mainFrame($page), 'press', ['selector' => '[value=pro]', 'key' => 'Enter', 'strict' => true]);

    expect($recording->has($page, 'press')[0]['code'])->toEndWith(" \$page->keys('internal:role=radio[name=\"Pro\"i]', 'Enter');");

    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => '<style>body { padding-top: 80px; }</style><div contenteditable role="textbox" aria-label="Note"></div>']);
    $file = recordedFile($page);
    act($page, [['type', 'div', ['text' => 'Hello']]]);

    expect(recordedLines($page, $file, "'Hello'")[1])->toBe("\$page->fill('internal:role=textbox[name=\"Note\"i]', 'Hello');");
});

it('opens the page where it was before the first fill', function (): void {
    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => '<input name="q" oninput="history.replaceState({}, 0, `?q=${this.value}`)">']);
    $recording = new Recording($page->context());
    $recording->run($page->context(), 'startRecording', ['language' => 'pest']);
    $recording->run(mainFrame($page), 'type', ['selector' => 'input', 'text' => 'abc', 'strict' => true]);

    expect($recording->has($page, 'fill')[0]['code'])->toBe(sprintf("\$page = visit('%s/index.html'); \$page->fill('q', 'abc');", site()));
});

it('keeps the document when only its fragment changes', function (): void {
    [$page, $recording] = recordedPage('<select name="tab" onchange="location.hash = this.value"><option>a<option>b</select>', 'pest');
    $recording->run(mainFrame($page), 'selectOption', ['selector' => 'select', 'options' => [['valueOrLabel' => 'b']], 'strict' => true]);

    expect($recording->has($page, 'navigate')[0]['code'])->toBe("\$page->script('location.hash = \"#b\"');");
});

it('tells an action also when a name of its element has a line break', function (string $html, string $code): void {
    [$page, $recording] = recordedPage($html);
    $recording->run(mainFrame($page), 'click', ['selector' => '[data-it]', 'strict' => true]);
    messagesFor($page, 700, $recording->hear(...));

    expect(array_column($recording->events, 'code'))->toBe([$code]);
})->with([
    'a value' => ["<input data-it type=\"checkbox\" name=\"t\" value=\"a\nb\">", "await page.getByRole('checkbox').check();"],
    'a test id' => ["<button data-it data-testid=\"a\nb\">Go</button>", "await page.getByTestId('a\\nb').click();"],
]);

it('says what a Pest test cannot do', function (): void {
    [$page, $recording] = recordedPage('<button onclick="alert(1)">Ask</button>', 'pest');
    $answer = static function (array $message) use ($recording): void {
        $recording->hear($message);

        if (($message['method'] ?? null) === 'dialog') {
            execute(guidOf($message, 'dialog'), 'accept');
        }
    };
    messages(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true], $answer);
    $dialog = $recording->has($page, 'dialog')[0]['code'];
    $other = $recording->context->newPage();
    $recording->run(mainFrame($other), 'goto', ['url' => site().'/second.html']);

    expect($dialog)->toEndWith("// The package dismisses the dialog that this opens. \$page->click('Ask');")
        ->and($recording->has($other, 'navigate')[0]['code'])
        ->toBe(sprintf("// This page has a browser context of its own, without the cookies of the page before. \$page1 = visit('%s/second.html');", site()));

    $shown = opened(site().'/record.html')->page();
    $file = recordedFile($shown);
    $files = array_map(static fn (string $name): array => ['name' => $name, 'mimeType' => 'text/plain', 'buffer' => base64_encode('1')], ['a.txt', 'b.txt']);
    act($shown, [
        ['setInputFiles', '[aria-label="PHP ?> file"]', ['payloads' => $files]],
        ['setInputFiles', '[type=file]', ['payloads' => [$files[0]]]],
    ]);

    // A closing tag of PHP ends also a comment.
    expect(array_slice(recordedLines($shown, $file, 'a.txt'), 1))->toBe([
        "// attach() takes one file, not 2: 'internal:role=button[name=\"PHP ? > file\"i]'",
        "\$page->attach('photos', 'a.txt');",
    ]);

    execute($shown, 'mouseClick', toolbarPart($shown, 'snapshot'));
    untilWindow($shown, isOn('Assert snapshot'));
    act($shown, [['hover', 'a'], ['click', 'a']]);
    recordedLines($shown, $file, "// Pest has no assertion for an ARIA snapshot: 'internal:testid=");

    $closed = $shown->context()->newPage();
    execute(mainFrame($closed), 'goto', ['url' => site().'/second.html']);
    recordedLines($shown, $file, sprintf("\$page1 = visit('%s/second.html');", site()));
    execute($closed, 'close');
    recordedLines($shown, $file, '// Pest closes its pages at the end of the test, not here: $page1');
});
