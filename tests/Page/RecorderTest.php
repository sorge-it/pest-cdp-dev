<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Message;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Client;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\HelperTab;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * What a recording told, in order.
 */
final class Recording
{
    /** @var list<array{event: string, name: string, data: mixed, code: string, page: string}> */
    public array $events = [];

    public function __construct(public readonly Context $context)
    {
        subscribe($context, ['dialog']);
    }

    /** @param  array<array-key, mixed>  $params */
    public function run(Page|Context|string $target, string $method, array $params = []): void
    {
        messages($target, $method, $params, $this->hear(...));
    }

    /**
     * Waits until the recording has the number of events of the name.
     *
     * @return list<array{event: string, name: string, data: mixed, code: string, page: string}>
     */
    public function has(Page $page, string $name, int $count = 1): array
    {
        $found = [];

        for ($wait = 0; $wait < 100 && count($found) < $count; $wait++) {
            messagesFor($page, 100, $this->hear(...));
            $found = $this->named($name);
        }

        expect($found)->toHaveCount($count);

        return $found;
    }

    /**
     * The events of the name; an update takes the place of its action.
     *
     * @return list<array{event: string, name: string, data: mixed, code: string, page: string}>
     */
    public function named(string $name): array
    {
        $found = [];

        foreach ($this->events as $event) {
            if ($event['event'] === 'actionUpdated') {
                array_pop($found);
            }

            $found[] = $event;
        }

        return array_values(array_filter($found, static fn (array $event): bool => $event['name'] === $name));
    }

    /** @param  array<array-key, mixed>  $message */
    public function hear(array $message): void
    {
        if (($message['method'] ?? null) === 'recorderEvent') {
            $this->events[] = [
                'event' => traceText(data_get($message, 'params.event')),
                'name' => traceText(data_get($message, 'params.data.name')),
                'data' => data_get($message, 'params.data'),
                'code' => trim((string) preg_replace('/\s+/', ' ', traceText(data_get($message, 'params.code')))),
                'page' => traceText(data_get($message, 'params.page.guid')),
            ];
        }
    }
}

/**
 * A page of a new context that records, with the HTML in it.
 *
 * @return array{Page, Recording}
 */
function recordedPage(string $html, ?string $language = null): array
{
    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => $html]);
    $recording = new Recording($page->context());
    $recording->run($page->context(), 'startRecording', $language === null ? [] : ['language' => $language]);

    return [$page, $recording];
}

/**
 * The value of the expression in the window of the recorder; false without a window.
 */
function recorderWindow(string $expression): mixed
{
    $chrome = workerChrome();
    $target = recorderWindowId();

    if ($target === null) {
        return false;
    }

    $id = Call::string($chrome->send('Target.attachToTarget', ['targetId' => $target, 'flatten' => true]), 'sessionId');
    $session = $chrome->connection()->createSession($target, $id);
    $value = data_get(Call::send($session, 'Runtime.evaluate', ['expression' => $expression]), 'result.value');
    $chrome->send('Target.detachFromTarget', ['sessionId' => $id]);

    return $value;
}

/**
 * The URL of each target of the browser, by its id.
 *
 * @return array<string, string>
 */
function targetUrls(): array
{
    $targets = data_get(workerChrome()->send('Target.getTargets'), 'targetInfos');
    $urls = [];

    foreach (is_array($targets) ? $targets : [] as $target) {
        $urls[traceText(data_get($target, 'targetId'))] = traceText(data_get($target, 'url'));
    }

    return $urls;
}

/**
 * The ids of the targets of the browser.
 *
 * @return list<string>
 */
function targetIds(): array
{
    return array_keys(targetUrls());
}

/**
 * The id of the target of the window, if it is open.
 */
function recorderWindowId(): ?string
{
    $targets = data_get(workerChrome()->send('Target.getTargets'), 'targetInfos');
    $windows = array_filter(is_array($targets) ? $targets : [], static fn (mixed $target): bool => data_get($target, 'title') === 'Recorder');
    $id = data_get(array_values($windows), '0.targetId');

    return is_string($id) ? $id : null;
}

/**
 * Waits until the expression is true in the window of the recorder, while the page goes on.
 */
function untilWindow(Page $page, string $expression): void
{
    for ($wait = 0; $wait < 100 && recorderWindow($expression) !== true; $wait++) {
        messagesFor($page, 50);
    }

    expect(recorderWindow($expression))->toBeTrue($expression);
}

/**
 * Whether the button of the window is on, as an expression.
 */
function isOn(string $title): string
{
    return sprintf('[...document.querySelectorAll("button")].some((button) => button.textContent === "%s" && button.ariaPressed === "true")', $title);
}

/**
 * The centre of a part of the toolbar in the page. Its shadow root is closed, so only CDP finds it.
 *
 * @param  string  $part  the class or the name of its element
 * @param  int  $nth  0 for the first one
 * @return array{x: float, y: float}
 */
function toolbarPart(Page $page, string $part, int $nth = 0): array
{
    $page->send('DOM.enable');

    for ($wait = 0; $wait < 100; $wait++) {
        $page->send('DOM.getDocument');
        $nodes = data_get($page->send('DOM.getFlattenedDocument', ['depth' => -1, 'pierce' => true]), 'nodes');
        $before = $nth;

        foreach (is_array($nodes) ? $nodes : [] as $node) {
            $attributes = data_get($node, 'attributes');
            $at = is_array($attributes) ? array_search('class', $attributes, true) : false;
            $classes = is_int($at) ? explode(' ', traceText(data_get($attributes, $at + 1))) : [];

            if (str_starts_with(traceText(data_get($node, 'localName')), 'x-pw-') && in_array($part, [data_get($node, 'localName'), ...$classes], true) && $before-- === 0) {
                $box = data_get($page->send('DOM.getBoxModel', ['nodeId' => data_get($node, 'nodeId')]), 'model.border');
                [$left, $top, , , $right, $bottom] = array_map(floatval(...), array_filter(is_array($box) ? $box : [], is_numeric(...)));

                return ['x' => ($left + $right) / 2, 'y' => ($top + $bottom) / 2];
            }
        }

        messagesFor($page, 100);
    }

    throw new RuntimeException(sprintf('The toolbar has no "%s".', $part));
}

it('tells each action of a test with the code that Playwright writes for it', function (string $html, string $method, array $params, string $name, array $data, string $code): void {
    [$page, $recording] = recordedPage($html);
    $recording->run(mainFrame($page), $method, ['strict' => true, ...$params]);
    $action = $recording->has($page, $name)[0];

    expect($action['data'])->toMatchArray($data)
        ->and($action['code'])->toBe($code)
        ->and($action['page'])->toBe($page->guid());
})->with([
    'a click' => ['<button>Submit</button>', 'click', ['selector' => 'button'], 'click', [
        'selector' => 'internal:role=button[name="Submit"i]', 'ref' => 'e2', 'ariaSnapshot' => '- button "Submit" [active] [ref=e2]', 'clickCount' => 1,
    ], "await page.getByRole('button', { name: 'Submit' }).click();"],
    'a double click' => ['<button>Submit</button>', 'dblclick', ['selector' => 'button'], 'click', ['clickCount' => 2, 'ref' => 'e2'], "await page.getByRole('button', { name: 'Submit' }).dblclick();"],
    'a right click' => ['<button>Submit</button>', 'click', ['selector' => 'button', 'button' => 'right'], 'click', ['button' => 'right'], "await page.getByRole('button', { name: 'Submit' }).click({ button: 'right' });"],
    'a click with keys' => ['<button>Submit</button>', 'click', ['selector' => 'button', 'modifiers' => ['Shift', 'Alt']], 'click', ['modifiers' => 9], "await page.getByRole('button', { name: 'Submit' }).click({ modifiers: ['Alt', 'Shift'] });"],
    'a click on a canvas' => ['<canvas width="50" height="50"></canvas>', 'click', ['selector' => 'canvas', 'position' => ['x' => 10, 'y' => 20]], 'click', ['position' => ['x' => 10, 'y' => 20]], "await page.locator('canvas').click({ position: { x: 10, y: 20 } });"],
    'a text' => ['<input type="text">', 'type', ['selector' => 'input', 'text' => 'Hello'], 'fill', [
        'selector' => 'internal:role=textbox', 'ref' => 'e2', 'ariaSnapshot' => '- textbox [active] [ref=e2]: Hello', 'text' => 'Hello',
    ], "await page.getByRole('textbox').fill('Hello');"],
    'a key' => ['<input type="text">', 'press', ['selector' => 'input', 'key' => 'Enter'], 'press', ['key' => 'Enter'], "await page.getByRole('textbox').press('Enter');"],
    'a check' => ['<input type="checkbox">', 'check', ['selector' => 'input'], 'check', [], "await page.getByRole('checkbox').check();"],
    'a choice' => ['<select><option>A</option><option>B</option></select>', 'selectOption', ['selector' => 'select', 'options' => [['valueOrLabel' => 'B']]], 'select', ['options' => ['B']], "await page.getByRole('combobox').selectOption('B');"],
]);

it('tells a new page and where it goes, and writes the code in the language', function (): void {
    [, $recording] = recordedPage('', 'python');
    $page = $recording->context->newPage();
    $recording->run(mainFrame($page), 'goto', ['url' => site().'/second.html']);
    $navigated = $recording->has($page, 'navigate')[0];
    $page->evaluate('history.pushState({}, "", "/pushed")');
    $pushed = $recording->has($page, 'navigate', 2)[1];
    failure(static fn (): mixed => execute(mainFrame($page), 'goto', ['url' => 'http://'.closedAddress()]));
    $failed = $recording->has($page, 'navigate', 3)[2];

    expect($recording->named('openPage')[0]['page'])->toBe($page->guid())
        ->and($navigated['code'])->toBe(sprintf('page.goto("%s/second.html")', site()))
        ->and($pushed['data'])->toBe(['name' => 'navigate', 'url' => site().'/pushed'])
        ->and($failed['data'])->toBe(['name' => 'navigate', 'url' => 'chrome-error://chromewebdata/']);
});

it('writes the code of an action again when a page, a dialog or a download is its result', function (string $html, string $event, string $code): void {
    [$page, $recording] = recordedPage(sprintf($html, site()));
    messages(mainFrame($page), 'click', ['selector' => '*css=a, button', 'strict' => true], static function (array $message) use ($recording): void {
        $recording->hear($message);

        if (($message['method'] ?? null) === 'dialog') {
            execute(guidOf($message, 'dialog'), 'accept');
        }
    });

    expect($recording->has($page, $event)[0]['code'])->toBe($code);
})->with([
    'a page' => ['<a target="_blank" rel="noopener" href="%s/second.html">Tab</a>', 'popup', "const page1Promise = page.waitForEvent('popup'); await page.getByRole('link', { name: 'Tab' }).click(); const page1 = await page1Promise;"],
    'a dialog' => ['<button onclick="alert(1)">Ask</button>', 'dialog', "page.once('dialog', dialog => { console.log(`Dialog message: \${dialog.message()}`); dialog.dismiss().catch(() => {}); }); await page.getByRole('button', { name: 'Ask' }).click();"],
    'a download' => ['<a download href="%s/download.php">Get</a>', 'download', "const downloadPromise = page.waitForEvent('download'); await page.getByRole('link', { name: 'Get' }).click(); const download = await downloadPromise;"],
]);

it('gives the second dialog a number, and no code to one before an action of its page', function (): void {
    [$page, $recording] = recordedPage('<button>Submit</button>');
    $other = $recording->context->newPage();
    $recording->run(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true]);
    $recording->has($page, 'click');

    $accept = static function (array $message) use ($recording): void {
        $recording->hear($message);

        if (($message['method'] ?? null) === 'dialog') {
            execute(guidOf($message, 'dialog'), 'accept');
        }
    };
    messagesOf($other, 'alert(1)', $accept);
    messagesOf($page, 'alert(2)', $accept);
    [$first, $second] = $recording->has($page, 'dialog', 2);

    expect($first)->toMatchArray(['code' => '', 'page' => $other->guid(), 'data' => ['name' => 'dialog', 'dialogAlias' => '']])
        ->and($second['data'])->toBe(['name' => 'dialog', 'dialogAlias' => '1'])
        ->and($second['code'])->toContain("page1.once('dialog', dialog => {");
});

it('writes a locator through the frames around an element', function (): void {
    [$page, $recording] = recordedPage('<iframe name="a" srcdoc="<button>One</button><iframe name=b srcdoc=\'<button>Two</button>\'></iframe>"></iframe>');
    $enter = ' >> internal:control=enter-frame >> ';
    $recording->run(mainFrame($page), 'click', ['selector' => 'iframe'.$enter.'button', 'strict' => true]);
    $recording->run(mainFrame($page), 'click', ['selector' => 'iframe'.$enter.'iframe'.$enter.'button', 'strict' => true]);

    $clicks = $recording->has($page, 'click', 2);

    expect(array_column(array_column($clicks, 'data'), 'selector'))->toBe([
        'iframe[name="a"]'.$enter.'internal:role=button[name="One"i]',
        'internal:control=any-frame >> internal:role=button[name="Two"i]',
    ]);
});

it('names each frame when no single match below two frames says which one', function (): void {
    [$page, $recording] = recordedPage('<iframe name="a" srcdoc="<iframe name=b srcdoc=\'<button>Two</button>\'></iframe><iframe name=c srcdoc=\'<button>Two</button>\'></iframe>"></iframe>');
    $enter = ' >> internal:control=enter-frame >> ';
    $recording->run(mainFrame($page), 'click', ['selector' => 'iframe'.$enter.'iframe >> nth=1'.$enter.'button', 'strict' => true]);

    expect(data_get($recording->has($page, 'click')[0], 'data.selector'))
        ->toBe('iframe[name="a"]'.$enter.'iframe[name="c"]'.$enter.'internal:role=button[name="Two"i]');
});

it('names a frame by its URL while an open dialog stops the page', function (): void {
    [$page, $recording] = recordedPage(sprintf('<iframe src="%s/index.html"></iframe>', site()));
    $page->evaluate('(() => { const inner = frames[0].document; inner.body.innerHTML = "<button>Ask</button>"; inner.querySelector("button").onclick = () => alert(1); })()');
    $dialog = null;
    messages(mainFrame($page), 'click', ['selector' => 'iframe >> internal:control=enter-frame >> button', 'strict' => true], static function (array $message) use ($recording, &$dialog): void {
        $recording->hear($message);
        $dialog = ($message['method'] ?? null) === 'dialog' ? guidOf($message, 'dialog') : $dialog;

        // The dialog stays open until the recording has told the click.
        if (is_string($dialog) && $recording->named('click') !== []) {
            execute($dialog, 'accept');
            $dialog = null;
        }
    });

    expect(data_get($recording->has($page, 'click')[0], 'data.selector'))
        ->toBe(sprintf('iframe[src="%s/index.html"] >> internal:control=enter-frame >> internal:role=button[name="Ask"i]', site()));
});

it('names a frame that goes with the click by its name', function (): void {
    [$page, $recording] = recordedPage('<iframe name="payment" srcdoc="<button onclick=\'frameElement.remove()\'>Pay</button>"></iframe>');
    $recording->run(mainFrame($page), 'click', ['selector' => 'iframe >> internal:control=enter-frame >> button', 'strict' => true]);

    expect(data_get($recording->has($page, 'click')[0], 'data.selector'))->toBe('iframe[name="payment"] >> internal:control=enter-frame >> internal:role=button[name="Pay"i]');
});

it('tells the last action before the end of a page', function (): void {
    [$page, $recording] = recordedPage('<input type="text">');
    $other = $recording->context->newPage();
    $recording->run(mainFrame($page), 'fill', ['selector' => 'input', 'value' => 'Ada', 'strict' => true]);
    $recording->run($page, 'close');

    expect($recording->has($other, 'fill')[0]['page'])->toBe($page->guid());
});

it('records a page whose dialog was open at the start', function (): void {
    $page = opened(site().'/index.html')->page();
    $recording = new Recording($page->context());
    $page->evaluate('setTimeout(() => { document.body.innerHTML = "<button>Submit</button>"; alert(1); }) && 1');
    $on = static function (array $message) use ($recording): void {
        $recording->hear($message);

        if (($message['method'] ?? null) === 'dialog') {
            $recording->run($recording->context, 'startRecording');
            execute(guidOf($message, 'dialog'), 'accept');
        }
    };
    messagesFor($page, 300, $on);
    $recording->run(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true]);

    expect($recording->has($page, 'click')[0]['code'])->toBe("await page.getByRole('button', { name: 'Submit' }).click();");
});

it('ends a recording with its last action, and starts another one', function (): void {
    [$page, $recording] = recordedPage('<button>Submit</button>');
    $click = static fn () => $recording->run(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true]);
    $click();
    $recording->run($recording->context, 'stopRecording');
    $first = count($recording->named('click'));
    $click();
    messagesFor($page, 700, $recording->hear(...));
    $stopped = count($recording->named('click'));
    $recording->run($recording->context, 'startRecording');
    $click();
    $recording->has($page, 'click', 2);
    $click();
    $recording->run($recording->context, 'close');

    // The last action comes before the context closes.
    expect([$first, $stopped, count($recording->named('click'))])->toBe([1, 1, 3]);
});

it('records only once, and not while the window is open', function (): void {
    [$page, $recording] = recordedPage('<button>Submit</button>');
    $context = $recording->context;
    $twice = failure(static fn (): mixed => execute($context, 'startRecording'));
    $shown = failure(static fn (): mixed => execute($context, 'showRecorder', ['mode' => 'recording']));
    execute($context, 'stopRecording');
    execute($context, 'showRecorder', ['mode' => 'recording']);
    execute($context, 'stopRecording');
    $open = failure(static fn (): mixed => execute($context, 'startRecording'));
    workerChrome()->send('Target.closeTarget', ['targetId' => recorderWindowId()]);
    messagesFor($page, 100);
    execute($context, 'startRecording');
    $recording->run(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true]);

    expect($twice)->toBe('Recording is already in progress.')
        ->and($shown)->toBe('Recording is in progress, stop it before showing the recorder.')
        ->and($open)->toBe('Recorder is shown, close it before starting a recording.')
        ->and($recording->has($page, 'click'))->toHaveCount(1);
});

it('ends a recording whose tab does not answer, and closes the context', function (string $method): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $chrome = workerChrome();
    $before = targetIds();
    execute($context, 'startRecording');
    [$tab] = array_values(array_diff(targetIds(), $before));
    $session = $chrome->connection()->createSession($tab, Call::string($chrome->send('Target.attachToTarget', ['targetId' => $tab, 'flatten' => true]), 'sessionId'));
    $hasCrashed = false;
    $session->on('method:Inspector.targetCrashed', static function () use (&$hasCrashed): void {
        $hasCrashed = true;
    });
    $session->sendMessage(new Message('Page.crash'));
    within(5, static function () use ($chrome, &$hasCrashed): bool {
        $chrome->connection()->readData();

        return $hasCrashed;
    });
    Playwright::setTimeout(500);

    try {
        $message = failure(static fn (): mixed => execute($context, $method));
    } finally {
        Playwright::setTimeout(5_000);
    }

    // After the end of the recording, the context records again.
    if ($method === 'stopRecording') {
        execute($context, 'startRecording');
        execute($context, 'close');
    }

    expect($message)->toContain('did not respond to Runtime.evaluate')
        ->and($context->isClosed())->toBeTrue()
        ->and(within(5, static fn (): bool => array_diff([$tab, substr($page->guid(), 5)], targetIds()) === [$tab, substr($page->guid(), 5)]))->toBeTrue();
})->with(['stopRecording', 'close']);

it('tells why the script of a tab of the package fails', function (): void {
    new HelperTab(workerChrome(), 'throw new Error("No code")');
})->throws(BrowserException::class, 'No code');

it('writes the options of the browser and of the context, also null and an object', function (): void {
    $page = opened(site().'/index.html')->page();
    $file = userDataDirectories().'/recorded-'.uniqid().'.cs';
    execute($page->context(), 'showRecorder', ['language' => 'csharp', 'outputFile' => $file, 'launchOptions' => (object) ['channel' => 'chrome'], 'contextOptions' => ['viewport' => null]]);
    messagesFor($page, 300);

    expect((string) file_get_contents($file))->toContain('Channel = "chrome",')->toContain('ViewportSize = null,');
});

it('gives the selector of the element that the user picks', function (): void {
    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => '<button>Submit</button><script>setInterval(() => console.log("tick"), 100)</script>']);
    subscribe($page, ['console']);
    $ticks = 0;
    $click = static function (array $message) use ($page, &$ticks): void {
        if (($message['method'] ?? null) === 'console' && ++$ticks === 5) {
            ran(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true]);
        }
    };

    $messages = messages($page, 'pickLocator', ['timeout' => 5_000], $click);

    expect($messages[count($messages) - 1]['result'] ?? null)->toBe(['selector' => 'internal:role=button[name="Submit"i]'])
        // The next click is one of the page again.
        ->and($page->evaluate('document.querySelector("button").onclick = () => { document.title = "clicked"; }; 1'))->toBe(1);
    ran(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true]);

    expect($page->title())->toBe('clicked');
});

it('takes the timeout of the pick from the call', function (): void {
    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => '<script>setInterval(() => console.log("tick"), 100)</script>']);
    subscribe($page, ['console']);
    $ticks = 0;
    $cancel = static function (array $message) use ($page, &$ticks): void {
        if (($message['method'] ?? null) === 'console' && ++$ticks === 5) {
            execute($page, 'cancelPickLocator');
        }
    };

    // As everywhere, 0 is no timeout.
    expect(failure(static fn (): array => messages($page, 'pickLocator', ['timeout' => 0], $cancel)))->toBe('Locator picking was cancelled')
        ->and(failure(static fn (): array => iterator_to_array(Client::instance()->execute($page->guid(), 'pickLocator', [], ['timeout' => 300]))))->toContain('did not happen within 300 ms');
});

it('ends the wait for a pick with an error', function (Closure $end, string $error): void {
    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => '<script>setInterval(() => console.log("tick"), 100)</script>']);
    subscribe($page, ['console']);
    $ticks = 0;
    $on = static function (array $message) use ($page, $end, &$ticks): void {
        if (($message['method'] ?? null) === 'console' && ++$ticks === 3) {
            $end($page);
        }
    };

    expect(failure(static fn (): array => messages($page, 'pickLocator', ['timeout' => 1_500], $on)))->toContain($error);
})->with([
    'a cancel' => [static fn (Page $page): mixed => execute($page, 'cancelPickLocator'), 'Locator picking was cancelled'],
    'a pick in another page' => [static fn (Page $page): string => failure(static fn (): mixed => execute($page->context()->newPage(), 'pickLocator', ['timeout' => 200])), 'Locator picking was cancelled'],
    'the end of the page' => [static fn (Page $page): mixed => execute($page, 'close'), 'is closed'],
    'the timeout' => [static fn (Page $page): null => null, 'did not happen within 1500 ms'],
]);

it('shows a window with the code, whose modes and toolbar make the assertions', function (): void {
    $page = opened(site().'/index.html')->page();
    $context = $page->context();
    $file = userDataDirectories().'/recorded-'.uniqid().'.py';
    execute($context, 'showRecorder', ['mode' => 'recording', 'language' => 'python', 'outputFile' => $file, 'testIdAttributeName' => 'data-qa', 'launchOptions' => ['channel' => 'chrome', 'tracesDir' => 'gone']]);
    $code = static function (string $line) use ($page, $file): void {
        for ($wait = 0; $wait < 100 && ! str_contains((string) file_get_contents($file), $line); $wait++) {
            messagesFor($page, 100);
        }

        expect((string) file_get_contents($file))->toContain($line);
    };
    $frame = mainFrame($page);
    execute($frame, 'goto', ['url' => site().'/second.html']);
    execute($frame, 'setContent', ['html' => <<<'HTML'
        <style>body { padding-top: 60px; }</style>
        <button data-qa="go" onclick="document.querySelector('h1').textContent = 'Order placed'">Go</button><h1>Hi</h1><p>Total 42 EUR</p>
        <input aria-label="Name" value="Ada"><input type="checkbox" aria-label="Yes">
        HTML]);
    untilWindow($page, sprintf('document.querySelector("#url").textContent === "%s/second.html"', site()));
    recorderWindow('document.querySelector("#expects").click()');

    execute($frame, 'click', ['selector' => 'button', 'strict' => true]);
    $code('page.get_by_test_id("go").click()');
    $assert = static function (string $tool, string $title, string $selector) use ($page, $frame): void {
        execute($page, 'mouseClick', toolbarPart($page, $tool));
        untilWindow($page, isOn($title));
        execute($frame, 'hover', ['selector' => $selector, 'strict' => true]);
        execute($frame, 'click', ['selector' => $selector, 'strict' => true]);
    };
    $assert('visibility', 'Assert visibility', 'h1');
    $code('expect(page.get_by_role("heading", name="Order placed")).to_be_visible()');
    $assert('text', 'Assert text', 'p');
    execute($page, 'mouseClick', toolbarPart($page, 'accept'));
    $code('expect(page.get_by_role("paragraph")).to_contain_text("Total 42 EUR")');
    $assert('value', 'Assert value', '[aria-label=Name]');
    $code('expect(page.get_by_role("textbox", name="Name")).to_have_value("Ada")');
    $assert('snapshot', 'Assert snapshot', 'p');
    $code('expect(page.get_by_role("paragraph")).to_match_aria_snapshot("- paragraph: /Total \\\\d+ EUR/")');
    execute($frame, 'click', ['selector' => '[type=checkbox]', 'strict' => true]);
    $code('page.get_by_role("checkbox", name="Yes").check()');

    // A click on the element of a pick gives its locator and its snapshot to the window.
    $assert('pick-locator', 'Pick locator', 'p');
    untilWindow($page, 'document.querySelector("#locator").textContent === `get_by_text("Total 42 EUR")` && document.querySelector("#snapshot").textContent === "- paragraph: Total 42 EUR"');
    untilWindow($page, '!('.isOn('Pick locator').') && '.isOn('Record'));
    recorderWindow('(() => { const select = document.querySelector("#language"); select.value = "csharp"; select.dispatchEvent(new Event("change")); })()');

    expect(recorderWindow('document.querySelector("#locator").textContent'))->toBe('GetByText("Total 42 EUR")')
        ->and(recorderWindow('document.querySelector("#code").textContent.includes("await page.GetByTestId(\"go\").ClickAsync();")'))->toBeTrue()
        ->and(file_get_contents($file))->toContain('playwright.chromium.launch(channel="chrome", headless=False)');

    // The code starts again where the page is.
    recorderWindow('[...document.querySelectorAll("button")].find((button) => button.textContent === "Clear").click()');
    untilWindow($page, sprintf('document.querySelector("#code").textContent.includes(`await page.GotoAsync("%s/second.html");`)', site()));

    expect(file_get_contents($file))->not->toContain('get_by_test_id');
    $id = recorderWindowId();
    execute($context, 'close');

    expect($id)->toBeString()
        ->and(within(5, static fn (): bool => recorderWindowId() === null))->toBeTrue();
});

it('makes the click that the user chooses in the menu of a right click', function (): void {
    $page = opened(site().'/index.html')->page();
    $file = userDataDirectories().'/recorded-'.uniqid().'.js';
    execute($page->context(), 'showRecorder', ['mode' => 'recording', 'outputFile' => $file]);
    $frame = mainFrame($page);
    execute($frame, 'setContent', ['html' => <<<'HTML'
        <style>body { padding-top: 80px; }</style>
        <button onclick="document.title = 'clicked'">Go</button><button id="gone">Gone</button>
        HTML]);
    untilWindow($page, isOn('Record'));
    $choose = static function (string $selector, string $script = '1') use ($page, $frame): void {
        execute($frame, 'click', ['selector' => $selector, 'button' => 'right', 'strict' => true]);
        $item = toolbarPart($page, 'x-pw-action-item');
        $page->evaluate($script);
        execute($page, 'mouseClick', $item);

        // No wait may be longer than the timeout.
        for ($wait = 0; $wait < 7; $wait++) {
            messagesFor($page, 100);
        }
    };
    $choose('button >> nth=0');
    // A click that fails lets the recorder go on.
    Playwright::setTimeout(300);
    $choose('#gone', 'document.querySelector("#gone").remove()');
    Playwright::setTimeout(5_000);
    $title = $page->evaluate('document.title');
    execute($frame, 'click', ['selector' => 'button', 'strict' => true]);

    for ($wait = 0; $wait < 100 && substr_count((string) file_get_contents($file), 'click()') < 2; $wait++) {
        messagesFor($page, 100);
    }

    expect($title)->toBe('clicked')
        ->and((string) file_get_contents($file))->toContain("await page.getByRole('button', { name: 'Go' }).click();")->not->toContain('Gone');
});

it('keeps the place of the toolbar for the next document', function (): void {
    $page = opened(site().'/index.html')->page();
    execute($page->context(), 'showRecorder', ['mode' => 'inspecting']);
    $gripper = toolbarPart($page, 'x-pw-tool-gripper');
    execute($page, 'mouseMove', $gripper);
    execute($page, 'mouseDown');
    execute($page, 'mouseMove', ['x' => $gripper['x'] + 100, 'y' => $gripper['y']]);
    execute($page, 'mouseUp');
    $moved = toolbarPart($page, 'x-pw-tool-gripper');
    $page->reload();

    expect($moved)->toBe(['x' => $gripper['x'] + 100, 'y' => $gripper['y']])
        ->and(toolbarPart($page, 'x-pw-tool-gripper'))->toBe($moved);

    // Without a recording from the start, the code has nothing after it is cleared.
    recorderWindow('[...document.querySelectorAll("button")].find((button) => button.textContent === "Clear").click()');
    messagesFor($page, 700);

    expect(recorderWindow('document.querySelector("#code").textContent.includes("goto")'))->toBeFalse();
});

it('ignores what is not a message of the recorder', function (): void {
    [$page, $recording] = recordedPage('<button>Submit</button>');
    $page->evaluate('[__playwright__recorder__("x"), __playwright__recorder__(`{"method":"other"}`), __playwright__recorder__(`{"method":"setMode","params":{"mode":"none of them"}}`), 1]');
    $recording->run(mainFrame($page), 'click', ['selector' => 'button', 'strict' => true]);

    expect($recording->has($page, 'click'))->toHaveCount(1);
});

it('names a wrong parameter of the recorder as the validator of Playwright does', function (string $method, array $params, string $message): void {
    $context = opened(site().'/index.html')->page()->context();

    expect(failure(static fn (): mixed => execute($context, $method, $params)))->toBe($message);
})->with([
    'a language that is a number' => ['startRecording', ['language' => 1], 'language: expected string, got number'],
    'an unknown mode' => ['showRecorder', ['mode' => 'standby'], 'mode: expected one of (inspecting|recording)'],
    'a flag that is a text' => ['showRecorder', ['omitCallTracking' => 'yes'], 'omitCallTracking: expected boolean, got string'],
    'the first of two' => ['showRecorder', ['language' => 1, 'handleSIGINT' => 'no'], 'language: expected string, got number'],
    'a file that is a number' => ['showRecorder', ['outputFile' => 1], 'outputFile: expected string, got number'],
]);
