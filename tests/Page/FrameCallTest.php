<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

/**
 * The guid of the main frame, read as a test written for pest-plugin-browser does.
 */
function mainFrame(Page $page): string
{
    return (fn (): string => $this->frameGuid)->call($page);
}

/**
 * The page with the scripts in the frame of the guid.
 */
function pageInFrame(Page $page, string $guid): Page
{
    $frame = $page->frames()->frame(substr($guid, strlen('frame@')));
    assert($frame instanceof Frame);

    return $page->inFrame($frame);
}

/**
 * The value of the result of a call.
 *
 * @param  array<array-key, mixed>  $params
 */
function called(string $guid, string $method, array $params = []): mixed
{
    return data_get(execute($guid, $method, $params), 'value');
}

/**
 * The names, the types and the texts of the files in the field.
 */
function filesIn(Page $page, string $selector): mixed
{
    return $page->evaluate('(selector) => Promise.all([...document.querySelector(selector).files].map(async (file) => [file.webkitRelativePath || file.name, file.type, await file.text()]))', $selector);
}

it('runs the actions of Playwright in a frame of the page and in one of another site', function (bool $otherSite): void {
    $page = framesPage()->page();
    $guid = frameGuid($page, $otherSite);
    $inside = pageInFrame($page, $guid);
    // Chrome sends the mouse into a frame of another site only once it has drawn the frame.
    $page->picture(false);
    $results = [
        execute($guid, 'click', ['selector' => '#button', 'modifiers' => ['Shift']]),
        execute($guid, 'dblclick', ['selector' => '#button']),
        execute($guid, 'hover', ['selector' => '#source', 'position' => ['x' => 3, 'y' => 3]]),
    ];
    $hovered = $inside->evaluate('document.querySelectorAll("#source:hover").length');
    $results = [
        ...$results,
        execute($guid, 'fill', ['selector' => '#field', 'value' => 'a']),
        execute($guid, 'type', ['selector' => '#field', 'text' => 'b']),
        execute($guid, 'press', ['selector' => '#field', 'key' => 'c']),
        execute($guid, 'dragAndDrop', ['source' => '#source', 'target' => '#target', 'targetPosition' => ['x' => 5, 'y' => 5], 'steps' => 2]),
    ];

    expect($results)->each->toBe([])
        ->and($hovered)->toBe(1)
        ->and($inside->evaluate('window.events'))->toBe(['click true', 'click false', 'click false', 'keydown b', 'keydown c', 'drop drag'])
        ->and(called($guid, 'inputValue', ['selector' => '#field']))->toBe('abc')
        ->and(called($guid, 'queryCount', ['selector' => 'iframe']))->toBe(1)
        ->and(called($guid, 'getAttribute', ['selector' => '#name', 'name' => 'data-name']))->toBe($otherSite ? 'cross' : 'same')
        ->and(called($guid, 'textContent', ['selector' => '#button']))->toBe('Press')
        ->and(called($guid, 'title'))->toBe('Frame');
})->with(['same site' => false, 'another site' => true]);

it('sets the fields of a document that it writes into a frame of the page and into one of another site', function (bool $otherSite): void {
    Chromium::addArguments('--site-per-process');
    $page = opened(site().'/frames.html', ['deviceScaleFactor' => 1, 'hasTouch' => true])->page();
    $guid = frameGuid($page, $otherSite);
    $inside = pageInFrame($page, $guid);
    $results = [execute($guid, 'setContent', ['html' => <<<'HTML'
        <input type="checkbox" id="box"><select id="choice"><option>a</option><option>b</option></select>
        <input id="field"><input type="file" id="file"><div id="zone" style="height: 80px">Zone</div>
        HTML])];
    $inside->evaluate(<<<'JS'
        () => {
            window.events = [];
            document.querySelector('#field').addEventListener('blur', () => window.events.push('blur'));
            const zone = document.querySelector('#zone');
            zone.addEventListener('touchstart', () => window.events.push('touch'));
            zone.addEventListener('dragover', (event) => event.preventDefault());
            zone.addEventListener('drop', (event) => window.events.push(event.dataTransfer.getData('text/plain')));
        }
        JS);
    // Chrome moves a touch to a field that is close, so the zone is high.
    // Chrome sends the input into a frame of another site only once it has drawn the frame.
    $page->picture(false);
    $active = static fn (): mixed => $inside->evaluate('document.activeElement.id');
    $checked = static fn (): mixed => called($guid, 'isChecked', ['selector' => '#box']);
    $results[] = execute($guid, 'check', ['selector' => '#box']);
    $states = [$checked()];
    $results[] = execute($guid, 'uncheck', ['selector' => '#box']);
    $states[] = $checked();
    $results[] = execute($guid, 'focus', ['selector' => '#field']);
    $states[] = $active();
    $results[] = execute($guid, 'blur', ['selector' => '#field']);
    $states[] = $active();
    $results[] = execute($guid, 'tap', ['selector' => '#zone']);
    $results[] = execute($guid, 'drop', ['selector' => '#zone', 'data' => [['mimeType' => 'text/plain', 'value' => 'Text']]]);
    $results[] = execute($guid, 'setInputFiles', ['selector' => '#file', 'payloads' => [['name' => 'a.txt', 'buffer' => base64_encode('A')]]]);

    expect($results)->each->toBe([])
        ->and($states)->toBe([true, false, 'field', ''])
        ->and($inside->evaluate('window.events'))->toBe(['blur', 'touch', 'Text'])
        ->and(filesIn($inside, '#file'))->toBe([['a.txt', 'text/plain', 'A']])
        ->and(execute($guid, 'selectOption', ['selector' => '#choice', 'options' => [['valueOrLabel' => 'b']]]))->toBe(['values' => ['b']]);
})->with(['same site' => false, 'another site' => true]);

it('runs an action with the options of the call', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $page->evaluate("document.getElementById('zone').addEventListener('dblclick', (event) => window.events.push(event.detail))");
    $lasted = static function (string $method, array $params) use ($frame): float {
        $start = hrtime(true);
        execute($frame, $method, $params);

        return (hrtime(true) - $start) / 1e6;
    };

    expect(execute($frame, 'click', ['selector' => '#zone', 'clickCount' => 2]))->toBe([])
        ->and($page->evaluate('window.events'))->toBe([2])
        ->and($lasted('click', ['selector' => '#zone', 'delay' => 300]))->toBeGreaterThanOrEqual(300.0)
        ->and($lasted('press', ['selector' => '#name', 'key' => 'a', 'delay' => 300]))->toBeGreaterThanOrEqual(300.0)
        ->and($lasted('type', ['selector' => '#name', 'text' => 'ab', 'delay' => 150]))->toBeGreaterThanOrEqual(300.0)
        ->and(failure(static fn (): mixed => execute($frame, 'click', ['selector' => '#low', 'scroll' => 'none', 'timeout' => 200])))->toContain('The click on `#low`')
        ->and(execute($frame, 'click', ['selector' => '#low', 'timeout' => 5_000]))->toBe([]);
});

it('gives the texts and the states of an element as Playwright does', function (): void {
    $page = opened(site().'/states.html')->page();
    $frame = mainFrame($page);
    $state = static fn (string $method, string $selector): mixed => called($frame, $method, ['selector' => $selector]);

    expect($state('innerText', '#intro'))->toBe('Hello world')
        ->and($state('innerHTML', '#intro'))->toBe('Hello <b>world</b><span hidden="">!</span>')
        ->and($state('textContent', '#intro'))->toBe('Hello world!')
        ->and(execute($frame, 'getAttribute', ['selector' => '#intro', 'name' => 'lang']))->toBe([])
        ->and([$state('isChecked', '#terms'), $state('isChecked', '#news')])->toBe([true, false])
        ->and([$state('isDisabled', '#off'), $state('isDisabled', '#name')])->toBe([true, false])
        ->and([$state('isEnabled', '#off'), $state('isEnabled', '#name')])->toBe([false, true])
        ->and([$state('isVisible', '#name'), $state('isVisible', '#gone')])->toBe([true, false])
        ->and([$state('isHidden', '#name'), $state('isHidden', '#gone')])->toBe([false, true])
        ->and([$state('isEditable', '#name'), $state('isEditable', '#off')])->toBe([true, false])
        ->and(failure(static fn (): mixed => $state('isEditable', '#plain')))->toContain('Element is not an <input>, <textarea>, <select> or [contenteditable]')
        ->and(failure(static fn (): mixed => $state('isChecked', '#plain')))->toContain('Not a checkbox or radio button');
});

it('takes the first of more matches unless the call or the context is strict', function (): void {
    $loose = mainFrame(opened(site().'/states.html')->page());
    $strict = mainFrame(opened(site().'/states.html', ['strictSelectors' => true])->page());
    $id = static fn (string $frame, array $params = []): mixed => called($frame, 'getAttribute', ['selector' => '.field', 'name' => 'id', ...$params]);

    expect($id($loose))->toBe('first')
        ->and($id($strict, ['strict' => false]))->toBe('first')
        ->and(failure(static fn (): mixed => $id($loose, ['strict' => true])))->toContain('matches 2 elements')
        ->and(failure(static fn (): mixed => $id($strict)))->toContain('matches 2 elements');
});

it('checks and unchecks a box, and changes nothing with trial', function (): void {
    $frame = mainFrame(opened(site().'/states.html')->page());
    $checked = static function (string $method, array $params = []) use ($frame): mixed {
        execute($frame, $method, ['selector' => '#news', ...$params]);

        return called($frame, 'isChecked', ['selector' => '#news']);
    };

    expect([$checked('check', ['trial' => true]), $checked('check', ['force' => true, 'position' => ['x' => 2, 'y' => 2]]), $checked('uncheck', ['trial' => true]), $checked('uncheck')])
        ->toBe([false, true, true, false]);
});

it('selects the options that have each key of a choice, and gives their values', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $select = static fn (array $options, array $params = []): mixed => execute($frame, 'selectOption', ['selector' => '#many', 'options' => $options, ...$params]);

    expect($select([['valueOrLabel' => 'A'], ['index' => 2]]))->toBe(['values' => ['a', 'c']])
        ->and($select([['value' => 'b', 'label' => 'B', 'index' => 1]]))->toBe(['values' => ['b']])
        ->and($select([]))->toBe(['values' => []])
        ->and(execute($frame, 'selectOption', ['selector' => '#many']))->toBe(['values' => []]);

    $page->evaluate("document.getElementById('many').disabled = true");

    expect($select([['value' => 'a']], ['force' => true]))->toBe(['values' => ['a']])
        ->and(failure(static fn (): mixed => $select([['value' => 'a']], ['timeout' => 200])))->toContain('the element is not enabled')
        ->and(failure(static fn (): mixed => $select([['value' => 'a', 'label' => 'B']], ['force' => true, 'timeout' => 200])))->toContain('The select of `#many`');
});

it('focuses an element, takes the focus from it and presses a key on it', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $active = static fn (): mixed => $page->evaluate('document.activeElement.id');
    $results = [execute($frame, 'focus', ['selector' => '#name']), $active(), execute($frame, 'blur', ['selector' => '#name']), $active()];

    expect($results)->toBe([[], 'name', [], ''])
        ->and($page->evaluate('window.events'))->toBe(['blur'])
        ->and(failure(static fn (): mixed => execute($frame, 'press', ['selector' => '#name', 'key' => 'Nope'])))->toBe('Unknown key: "Nope"');
});

it('taps an element in a context with hasTouch only', function (): void {
    $page = opened(site().'/matchers.html', ['hasTouch' => true])->page();
    $page->evaluate("document.getElementById('zone').addEventListener('touchstart', (event) => window.events.push(event.shiftKey))");

    $tapped = execute(mainFrame($page), 'tap', ['selector' => '#zone', 'modifiers' => ['Shift']]);
    $without = mainFrame(opened(site().'/matchers.html')->page());

    expect($tapped)->toBe([])
        ->and($page->evaluate('window.events'))->toBe([true])
        ->and(failure(static fn (): mixed => execute($without, 'tap', ['selector' => '#zone'])))->toBe('The page does not support tap. Use hasTouch context option to enable touch support.');
});

it('opens a URL and writes a document, each up to the load state of the call', function (): void {
    $page = opened(site().'/index.html', ['baseURL' => site()])->page();
    $frame = mainFrame($page);
    $opened = execute($frame, 'goto', ['url' => '/second.html', 'waitUntil' => 'commit', 'referer' => site().'/form.html']);
    $page->waitForLoadState();
    $state = [$page->url(), $page->evaluate('document.referrer')];

    foreach (['load', 'domcontentloaded', 'networkidle', 'commit'] as $waitUntil) {
        execute($frame, 'setContent', ['html' => "<!DOCTYPE html><p>{$waitUntil}</p>", 'waitUntil' => $waitUntil]);
        $state[] = called($frame, 'textContent', ['selector' => 'p']);
    }

    expect($opened)->toBe([])
        ->and($state)->toBe([site().'/second.html', site().'/form.html', 'load', 'domcontentloaded', 'networkidle', 'commit'])
        ->and(called($frame, 'content'))->toBe('<!DOCTYPE html><html><head></head><body><p>commit</p></body></html>');
});

it('gives the document with its open shadow roots if the call asks for them', function (): void {
    $frame = mainFrame(opened(site().'/matchers.html')->page());
    $shadow = '<div id="host"><template shadowrootmode="open"><p>Shadow text</p></template></div>';

    expect(called($frame, 'content', ['includeShadow' => true]))->toStartWith('<!DOCTYPE html><html lang="en">')->toContain($shadow)->toEndWith('</html>')
        ->and(called($frame, 'content'))->toContain('<div id="host"></div>')->not->toContain($shadow);
});

it('waits for the state of a selector and gives the element, or nothing where Playwright gives none', function (): void {
    $page = opened(site().'/elements.html')->page();
    $frame = mainFrame($page);
    $wait = static fn (array $params): mixed => execute($frame, 'waitForSelector', $params);

    expect(data_get($wait(['selector' => 'text=Arrived late']), 'element.guid'))->toBeString()->toStartWith('handle@')
        ->and(data_get($wait(['selector' => 'text=Hidden text', 'state' => 'attached']), 'element.guid'))->toBeString()
        ->and($wait(['selector' => 'h1', 'omitReturnValue' => true]))->toBe([])
        ->and($wait(['selector' => 'text=Hidden text', 'state' => 'hidden']))->toBe([])
        ->and($wait(['selector' => '#gone', 'state' => 'detached']))->toBe([])
        ->and(failure(static fn (): mixed => $wait(['selector' => '#gone', 'timeout' => 200])))->toContain('The state `visible` of `#gone` did not happen within 200 ms');
});

it('waits the time of waitForTimeout, but not longer than the timeout of the call', function (): void {
    $frame = mainFrame(opened(site().'/index.html')->page());
    $start = hrtime(true);

    expect(execute($frame, 'waitForTimeout', ['waitTimeout' => 150]))->toBe([])
        ->and((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(150.0)
        ->and(failure(static fn (): mixed => execute($frame, 'waitForTimeout', ['waitTimeout' => 60_000, 'timeout' => 100])))->toContain('The end of the wait did not happen within 100 ms');
});

it('gives a field the bytes of files, or files and a directory that the browser reads', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $directory = sys_get_temp_dir().'/'.uniqid('upload-', true);
    mkdir($directory);
    file_put_contents($directory.'/a.txt', 'A');
    file_put_contents($directory.'/b.txt', 'B');
    $upload = static fn (string $selector, array $params): mixed => execute($frame, 'setInputFiles', ['selector' => $selector, 'timeout' => 5_000, ...$params]);
    $payload = static fn (string $name, string $text, array $more = []): array => ['name' => $name, 'buffer' => base64_encode($text), ...$more];

    try {
        $upload('#one', ['payloads' => [$payload('one.csv', '1', ['mimeType' => 'text/x-own'])]]);
        $upload('#several', ['payloads' => [$payload('c.txt', 'C'), $payload('d.unknown', 'D'), $payload('e.MP4', 'E'), $payload('f.xlsx', 'F'), $payload('g.js', 'G')]]);
        $bytes = [filesIn($page, '#one'), filesIn($page, '#several')];
        $upload('#several', ['localPaths' => [$directory.'/a.txt', $directory.'/b.txt']]);
        $upload('#folder', ['localDirectory' => $directory]);
        $folder = filesIn($page, '#folder');
        assert(is_array($folder));
        sort($folder);
        $name = basename($directory);

        expect($bytes)->toBe([[['one.csv', 'text/x-own', '1']], [['c.txt', 'text/plain', 'C'], ['d.unknown', 'application/octet-stream', 'D'], ['e.MP4', 'video/mp4', 'E'], ['f.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'F'], ['g.js', 'text/javascript', 'G']]])
            ->and(filesIn($page, '#several'))->toBe([['a.txt', 'text/plain', 'A'], ['b.txt', 'text/plain', 'B']])
            ->and($folder)->toBe([[$name.'/a.txt', 'text/plain', 'A'], [$name.'/b.txt', 'text/plain', 'B']])
            ->and(failure(static fn (): mixed => $upload('#one', ['localPaths' => [$directory.'/a.txt', $directory.'/b.txt']])))->toContain('Non-multiple file input can only accept single file')
            ->and(failure(static fn (): mixed => $upload('#one', ['payloads' => [$payload('a', 'a'), $payload('b', 'b')]])))->toContain('Non-multiple file input can only accept single file')
            ->and(failure(static fn (): mixed => $upload('#one', ['localDirectory' => $directory])))->toContain('File input does not support directories, pass individual files instead')
            ->and(failure(static fn (): mixed => $upload('#folder', ['localPaths' => [$directory.'/a.txt']])))->toContain('[webkitdirectory] input requires passing a path to a directory')
            ->and(failure(static fn (): mixed => $upload('#one', ['localPaths' => [$directory.'/gone.txt']])))->toContain("ENOENT: no such file or directory, access '{$directory}/gone.txt'")
            ->and(failure(static fn (): mixed => $upload('#one', ['localPaths' => [$directory.'/../a.txt']])))->toBe('Paths provided to localPaths must be absolute and fully resolved.')
            ->and(failure(static fn (): mixed => $upload('#one', [])))->toBe('Exactly one of payloads, localPaths and streams must be provided')
            ->and(failure(static fn (): mixed => $upload('#one', ['payloads' => [], 'localPaths' => []])))->toBe('Exactly one of payloads, localPaths and streams must be provided');
    } finally {
        removeTree($directory);
    }
});

it('gives a field files and a directory that the test writes', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $context = $page->context();
    $frame = mainFrame($page);
    $upload = static fn (string $selector, array $params): mixed => execute($frame, 'setInputFiles', ['selector' => $selector, 'timeout' => 5_000, ...$params]);
    $write = static fn (mixed $stream, string $bytes): mixed => execute(guidIn(['stream' => $stream], 'stream'), 'write', ['binary' => base64_encode($bytes)]);
    $files = execute($context, 'createTempFiles', ['items' => [['name' => 'a.txt', 'lastModifiedMs' => 1_700_000_000_000], ['name' => 'inner/b.txt']]]);
    [$first, $second] = [data_get($files, 'writableStreams.0'), data_get($files, 'writableStreams.1')];
    $write($first, 'Ada ');
    $write($first, 'Lovelace');
    $write($second, 'B');
    $closed = execute(guidIn(['stream' => $first], 'stream'), 'close');
    $upload('#several', ['streams' => [$first, $second]]);
    $several = filesIn($page, '#several');
    $time = $page->evaluate("document.querySelector('#several').files[0].lastModified");
    $tree = execute($context, 'createTempFiles', ['rootDirName' => 'photos', 'items' => [['name' => 'c.txt'], ['name' => '2026/d.txt']]]);
    $write(data_get($tree, 'writableStreams.0'), 'C');
    $upload('#folder', ['directoryStream' => data_get($tree, 'rootDir')]);
    $folder = filesIn($page, '#folder');
    assert(is_array($folder));
    sort($folder);
    execute($frame, 'drop', ['selector' => '#zone', 'streams' => [$first]]);
    execute($frame, 'waitForTimeout', ['waitTimeout' => 50]);

    expect($files)->toHaveKeys(['writableStreams'])->not->toHaveKey('rootDir')
        ->and($closed)->toBe([])
        ->and($several)->toBe([['a.txt', 'text/plain', 'Ada Lovelace'], ['b.txt', 'text/plain', 'B']])
        ->and($time)->toBe(1_700_000_000_000)
        ->and($folder)->toBe([['photos/2026/d.txt', 'text/plain', ''], ['photos/c.txt', 'text/plain', 'C']])
        ->and(data_get($page->evaluate('window.events'), '0.2'))->toBe([['a.txt', 'text/plain', 'Ada Lovelace']])
        ->and(failure(static fn (): mixed => $upload('#several', ['streams' => [$first], 'localPaths' => []])))->toBe('Exactly one of payloads, localPaths and streams must be provided')
        ->and(failure(static fn (): mixed => $upload('#several', ['streams' => [['guid' => $page->guid()]]])))->toContain('has type Page, expected WritableStream');
});

it('gives a field a directory also when its event ends the document', function (): void {
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);
    $directory = sys_get_temp_dir().'/'.uniqid('upload-', true);
    mkdir($directory);
    file_put_contents($directory.'/a.txt', 'A');
    execute($frame, 'setContent', ['html' => '<iframe srcdoc="<input type=file webkitdirectory oninput=parent.taken=this.files.length;frameElement.remove()>"></iframe>']);

    try {
        expect(execute($frame, 'setInputFiles', ['selector' => 'iframe >> internal:control=enter-frame >> input', 'localDirectory' => $directory, 'timeout' => 5_000]))->toBe([])
            ->and($page->evaluate('window.taken'))->toBe(1);
    } finally {
        removeTree($directory);
    }
});

it('drops files and data onto an element that takes them', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $file = (string) tempnam(sys_get_temp_dir(), 'drop');
    file_put_contents($file, 'From a path');
    $drop = static fn (array $params): mixed => execute($frame, 'drop', ['selector' => '#zone', ...$params]);

    try {
        $drop(['payloads' => [['name' => 'a.txt', 'buffer' => base64_encode('A')]], 'data' => [['mimeType' => 'text/plain', 'value' => 'Text']], 'position' => ['x' => 4, 'y' => 6]]);
        $drop(['localPaths' => [$file]]);
        $box = $page->locator('#zone')->boundingBox();
        assert($box !== null);
        execute($frame, 'waitForTimeout', ['waitTimeout' => 50]);
        $events = $page->evaluate('window.events');

        expect(data_get($events, '0'))->toEqual(['drop', 'Text', [['a.txt', 'text/plain', 'A']], [$box['x'] + 4, $box['y'] + 6]])
            ->and(data_get($events, '1.2'))->toBe([[basename($file), 'application/octet-stream', 'From a path']])
            ->and(failure(static fn (): mixed => $drop(['payloads' => []])))->toBe('At least one of "files" or "data" must be provided.')
            ->and(failure(static fn (): mixed => $drop(['localPaths' => ['/gone/file.txt']])))->toBe("ENOENT: no such file or directory, open '/gone/file.txt'")
            ->and(failure(static fn (): mixed => $drop(['selector' => '#closed', 'data' => [['mimeType' => 'text/plain', 'value' => 'x']]])))->toContain('Drop target did not accept the drop');
    } finally {
        unlink($file);
    }
});

it('shows and hides the highlight of a selector, with a style of the call', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $panes = static fn (): mixed => $page->evaluate("document.querySelectorAll('x-pw-glass').length");
    $counts = [];

    foreach ([['highlight', ['selector' => 'li', 'style' => 'background-color: rgb(0, 0, 255)']], ['highlight', ['selector' => 'li']], ['highlight', ['selector' => '#name']], ['hideHighlight', ['selector' => 'li']], ['hideHighlight', ['selector' => '#none']]] as [$method, $params]) {
        execute($frame, $method, $params);
        $counts[] = $panes();
    }

    $page->evaluate("document.getElementById('zone').scrollIntoView()");
    execute($frame, 'highlight', ['selector' => '#zone', 'style' => 'background-color: rgb(0, 0, 255)']);
    $picture = imagecreatefromstring((string) base64_decode($page->picture(false), true));
    assert($picture instanceof GdImage);

    expect($counts)->toBe([1, 1, 2, 1, 1])
        ->and(pixel($picture, 150, 80))->toBe('#0000ff');
});

it('writes the selector that Playwright writes for an element, through the frames around it', function (): void {
    $page = framesPage()->page();
    $resolve = static fn (string $frame, string $selector): mixed => execute($frame, 'resolveSelector', ['selector' => $selector]);
    $main = mainFrame($page);
    $button = 'internal:role=button[name="Press"i]';
    $other = mainFrame(opened(site().'/options.html', ['testIdAttributeName' => 'data-qa'])->page());

    expect($resolve($other, '[data-qa=two]'))->toBe(['resolvedSelector' => 'internal:testid=[data-qa="two"s]'])
        ->and($resolve(frameGuid($page, false), '#button'))->toBe(['resolvedSelector' => '#same >> internal:control=enter-frame >> '.$button])
        ->and($resolve(frameGuid($page, true), 'button'))->toBe(['resolvedSelector' => 'iframe[title="cross"] >> internal:control=enter-frame >> '.$button])
        ->and($resolve($main, 'iframe#same >> internal:control=enter-frame >> iframe >> internal:control=enter-frame >> button'))
        ->toBe(['resolvedSelector' => '#same >> internal:control=enter-frame >> #inner >> internal:control=enter-frame >> '.$button])
        ->and(failure(static fn (): mixed => $resolve($main, '#gone')))->toBe('No element matching #gone');
});

it('writes the locator of a selector in the language of the test', function (string $language, string $code): void {
    $page = framesPage()->page();

    expect(execute(frameGuid($page, false), 'resolveSelector', ['selector' => '#button', 'sdkLanguage' => $language]))
        ->toBe(['resolvedSelector' => '#same >> internal:control=enter-frame >> internal:role=button[name="Press"i]', 'locatorCode' => $code]);
})->with([
    ['javascript', "locator('#same').contentFrame().getByRole('button', { name: 'Press' })"],
    ['python', 'locator("#same").content_frame.get_by_role("button", name="Press")'],
    ['java', 'locator("#same").contentFrame().getByRole(AriaRole.BUTTON, new FrameLocator.GetByRoleOptions().setName("Press"))'],
    ['csharp', 'Locator("#same").ContentFrame.GetByRole(AriaRole.Button, new() { Name = "Press" })'],
]);

it('writes the best selector for an element, as the generator of Playwright scores them', function (string $html, string $expected): void {
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);
    execute($frame, 'setContent', ['html' => $html]);

    expect(execute($frame, 'resolveSelector', ['selector' => '[target], [target] *']))->toBe(['resolvedSelector' => $expected])
        ->and(called($frame, 'queryCount', ['selector' => $expected]))->toBe(1)
        ->and($page->evaluate('() => document.querySelectorAll("[target]").length'))->toBe(1);
})->with([
    'the document' => ['<html target><body>x</body></html>', 'html'],
    'a test id' => ['<button target data-testid="go">Go</button>', 'internal:testid=[data-testid="go"s]'],
    'another test id' => ['<p target data-test="go">Go</p>', '[data-test="go"]'],
    'a placeholder' => ['<input target placeholder="City">', 'internal:role=textbox[name="City"i]'],
    'a label' => ['<div target aria-label="Mail"></div>', 'internal:label="Mail"i'],
    'a text' => ['<p target>Hello</p>', 'internal:text="Hello"i'],
    'a title' => ['<p target title="Tip"></p>', 'internal:attr=[title="Tip"i]'],
    'an image' => ['<img target alt="Cat">', 'internal:role=img[name="Cat"i]'],
    'an exact text' => ['<p>Hello you</p><p target>Hello</p>', 'internal:text="Hello"s'],
    'an id' => ['<div target id="main"></div>', '#main'],
    'an id with a colon' => ['<div target id="main:part"></div>', '[id="main:part"]'],
    'a random id' => ['<div target id="a1b2c3d4"></div>', 'div'],
    'the name of a field' => ['<input type="password" name="old"><input target type="password" name="new">', 'input[name="new"]'],
    'the type of a field' => ['<input type="text"><input target type="password">', 'input[type="password"]'],
    'the second of two' => ['<button>Go</button><button target>Go</button>', 'internal:role=button[name="Go"i] >> nth=1'],
    'a parent' => ['<ul><li>Red <button>Buy</button></li><li>Blue <button target>Buy</button></li></ul>', 'internal:role=listitem >> internal:has-text="Blue Buy"i >> internal:role=button'],
    'an icon in a button' => ['<button>Save <svg target width="9" height="9"></svg></button>', 'internal:role=button[name="Save"i]'],
    'a class far down a list' => ['<i></i><i></i><i></i><i></i><i></i><i></i><i></i><i target class="seven"></i>', '.seven'],
    'a place far down a list' => ['<i></i><i></i><i></i><i></i><i></i><i></i><i></i><i target></i>', 'i:nth-child(8)'],
    'a long text' => ['<p target>12 A text that is longer than the thirty characters of a short one</p>', 'internal:text="12 A text that is longer than"i'],
]);

it('gives the ARIA snapshot of the document as YAML and as JSON', function (): void {
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);
    execute($frame, 'setContent', ['html' => <<<'HTML'
        <h1>Orders</h1>
        <ul><li>One</li><li><a href="/x">Two</a></li></ul>
        <button disabled>Go</button> <input aria-label="City" placeholder="Where" value="Rome">
        <input type="checkbox" checked aria-label="Terms: all"> <p>true</p> <p hidden>Hidden</p>
        <button aria-expanded="true" aria-pressed="mixed">Menu</button>
        HTML]);

    expect(execute($frame, 'ariaSnapshot'))->toBe(['snapshot' => <<<'YAML'
        - heading "Orders" [level=1]
        - list:
          - listitem: One
          - listitem:
            - link "Two":
              - /url: /x
        - button "Go" [disabled]
        - textbox "City":
          - /placeholder: Where
          - text: Rome
        - 'checkbox "Terms: all" [checked]'
        - paragraph: "true"
        - button "Menu" [expanded] [pressed=mixed]
        YAML])
        ->and(execute($frame, 'ariaSnapshot', ['selector' => 'ul', 'depth' => 1]))->toBe(['snapshot' => "- list:\n  - listitem: One\n  - listitem"])
        ->and(execute($frame, 'ariaSnapshotJSON', ['selector' => 'h1', 'mode' => 'default']))->toBe(['snapshot' => [['role' => 'heading', 'name' => 'Orders', 'level' => 1]]])
        ->and(execute($frame, 'ariaSnapshot', ['selector' => 'h1', 'boxes' => true]))->toBe(['snapshot' => sprintf('- heading "Orders" [level=1] [box=%s]', implode(',', array_map(static fn (float $value): int => (int) round($value), $page->locator('h1')->boundingBox() ?? [])))]);
});

it('gives each element of the ARIA snapshot for `ai` a reference, also in a frame, which a selector takes', function (): void {
    $page = framesPage()->page();
    $main = mainFrame($page);
    $read = static function () use ($main): string {
        $snapshot = data_get(execute($main, 'ariaSnapshot', ['mode' => 'ai']), 'snapshot');
        assert(is_string($snapshot));

        // A click moves the focus.
        return str_replace(' [active]', '', $snapshot);
    };
    // Chrome sends the mouse into a frame of another site only once it has drawn the frame.
    $page->picture(false);
    $snapshot = $read();
    preg_match_all('/button "Press" \[ref=(f\d+e\d+)\]/', $snapshot, $buttons);
    preg_match('/heading "Frames" \[level=1\] \[ref=(e\d+)\]/', $snapshot, $heading);
    [$first, , $third] = $buttons[1];
    execute($main, 'click', ['selector' => 'aria-ref='.$first]);
    execute($main, 'click', ['selector' => 'aria-ref='.$third]);

    // The frame of the site, that of another site, and the one in each of them.
    expect($buttons[1])->toHaveCount(4)
        ->and(pageInFrame($page, frameGuid($page, false))->evaluate('window.events'))->toBe(['click false'])
        ->and(pageInFrame($page, frameGuid($page, true))->evaluate('window.events'))->toBe(['click false'])
        ->and(called($main, 'textContent', ['selector' => 'aria-ref='.($heading[1] ?? '')]))->toBe('Frames')
        ->and($read())->toBe($snapshot)
        ->and(called($main, 'queryCount', ['selector' => 'aria-ref='.preg_replace('/e\d+/', 'e9999', $first)]))->toBe(0)
        ->and(failure(static fn (): mixed => called($main, 'queryCount', ['selector' => 'aria-ref=f99e1'])))->toContain('Invalid frame in aria-ref selector "aria-ref=f99e1"');
});

it('leaves a frame without a snapshot, or below the depth, empty in the ARIA snapshot for `ai`', function (): void {
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);
    execute($frame, 'setContent', ['html' => '<iframe src="data:image/svg+xml,<svg xmlns=\'http://www.w3.org/2000/svg\'/>"></iframe><div><iframe srcdoc="<p>In</p><ul><li>Deep</li></ul>"></iframe></div>']);
    $roles = static function (array $params) use ($frame): string {
        $snapshot = data_get(execute($frame, 'ariaSnapshot', ['mode' => 'ai', ...$params]), 'snapshot');
        assert(is_string($snapshot));

        return (string) preg_replace('/ \[(ref|cursor)=[^]]+]| \[active]/', '', $snapshot);
    };

    expect($roles([]))->toBe("- generic:\n  - iframe\n  - iframe:\n    - generic:\n      - paragraph: In\n      - list:\n        - listitem: Deep")
        ->and($roles(['depth' => 3]))->toBe("- generic:\n  - iframe\n  - iframe:\n    - generic:\n      - paragraph: In\n      - list")
        ->and($roles(['selector' => 'div']))->toContain('paragraph: In')
        ->and(failure(static fn (): mixed => $roles(['selector' => '#gone'])))->toBe('Selector "#gone" does not match any element');

    execute($frame, 'setContent', ['html' => '<p>Read <a href="/x">more</a></p><iframe srcdoc="<p>In</p>"></iframe>']);

    expect($roles([]))->toContain("- paragraph:\n    - text: Read\n    - link \"more\":\n      - /url: /x");
});

/** The part of a `SerializedArgument` that names no handle. */
const HANDLES = ['handles' => []];

it('holds a matcher of expect(), and fails the opposite at the timeout', function (?string $selector, string $expression, array $params = []): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $page->locator('#name')->focus();
    $call = ['expression' => $expression, ...($selector === null ? [] : ['selector' => $selector]), ...$params];

    expect(execute($frame, 'expect', [...$call, 'isNot' => false]))->toBe([])
        ->and(failure(static fn (): mixed => execute($frame, 'expect', [...$call, 'isNot' => true, 'timeout' => 150])))->toStartWith('Expect failed: The expectation of');
})->with([
    ['li', 'to.have.count', ['expectedNumber' => 2]],
    ['.none', 'to.have.count', ['expectedNumber' => 0]],
    ['li', 'to.have.text.array', ['expectedText' => [['string' => 'One'], ['string' => 'Two']]]],
    ['.none', 'to.have.text.array', ['expectedText' => []]],
    ['li', 'to.contain.text.array', ['expectedText' => [['string' => 'W', 'matchSubstring' => true, 'ignoreCase' => true]], 'useInnerText' => true]],
    ['li', 'to.have.class.array', ['expectedText' => [['string' => 'a b'], ['string' => 'c']]]],
    ['li', 'to.contain.class.array', ['expectedText' => [['string' => 'b'], ['string' => 'c']]]],
    ['.a', 'to.have.class', ['expectedText' => [['string' => 'a b']]]],
    ['.a', 'to.contain.class', ['expectedText' => [['string' => 'b']]]],
    ['#name', 'to.have.attribute', ['expressionArg' => 'required']],
    ['#name', 'to.have.attribute.value', ['expressionArg' => 'value', 'expectedText' => [['string' => 'Ada']]]],
    ['#styled', 'to.have.css', ['expressionArg' => 'color', 'expectedText' => [['string' => 'rgb(1, 2, 3)']]]],
    ['#styled', 'to.have.css', ['expressionArg' => 'color', 'pseudo' => 'before', 'expectedText' => [['string' => 'rgb(4, 5, 6)']]]],
    ['input >> nth=0', 'to.have.id', ['expectedText' => [['string' => 'name']]]],
    ['#name', 'to.have.role', ['expectedText' => [['string' => 'textbox']]]],
    ['#name', 'to.have.accessible.name', ['expectedText' => [['string' => 'Name']]]],
    ['#name', 'to.have.accessible.description', ['expectedText' => [['string' => 'Your name']]]],
    ['#bad', 'to.have.accessible.error.message', ['expectedText' => [['string' => 'Too short']]]],
    ['#name', 'to.have.value', ['expectedText' => [['string' => 'Ada']]]],
    ['#many', 'to.have.values', ['expectedText' => [['string' => 'a'], ['string' => 'b']]]],
    [null, 'to.have.title', ['expectedText' => [['string' => '  Shop ', 'normalizeWhiteSpace' => true]]]],
    [null, 'to.have.url', ['expectedText' => [['regexSource' => 'MATCHERS\.html$', 'regexFlags' => '', 'ignoreCase' => true]]]],
    ['#styled', 'to.have.text', ['expectedText' => [['string' => 'Styled text']]]],
    ['#styled', 'to.have.text', ['expectedText' => [['string' => 'Styled']], 'useInnerText' => true]],
    ['#terms', 'to.be.checked', ['expectedValue' => ['value' => ['o' => [['k' => 'checked', 'v' => ['b' => true]]], 'id' => 1], ...HANDLES]]],
    ['#half', 'to.be.checked', ['expectedValue' => ['value' => ['o' => [['k' => 'indeterminate', 'v' => ['b' => true]]], 'id' => 1], ...HANDLES]]],
    ['#off', 'to.be.disabled'],
    ['#name', 'to.be.enabled'],
    ['#name', 'to.be.editable'],
    ['#locked', 'to.be.readonly'],
    ['#bad', 'to.be.empty'],
    ['#name', 'to.be.focused'],
    ['#name', 'to.be.visible'],
    ['#hidden', 'to.be.hidden'],
    ['.none', 'to.be.hidden'],
    ['#hidden', 'to.be.attached'],
    ['.none', 'to.be.detached'],
    ['#name', 'to.be.in.viewport', ['expectedNumber' => 1]],
    ['#name', 'to.have.property', ['expressionArg' => 'data.list', 'expectedValue' => ['value' => ['a' => [['s' => 'x'], ['n' => 1], ['v' => 'null']], 'id' => 1], ...HANDLES]]],
    ['#name', 'to.have.property', ['expressionArg' => 'data.values', 'expectedValue' => ['value' => ['id' => 1, 'o' => [
        ['k' => 'date', 'v' => ['d' => '2030-01-02T03:04:05.000Z']],
        ['k' => 'pattern', 'v' => ['r' => ['p' => 'a+', 'f' => 'gi']]],
        ['k' => 'big', 'v' => ['bi' => '12']],
        ['k' => 'address', 'v' => ['u' => 'https://example.com/a']],
        ['k' => 'none', 'v' => ['v' => 'undefined']],
        ['k' => 'nan', 'v' => ['v' => 'NaN']],
        ['k' => 'bytes', 'v' => ['ta' => ['b' => 'AQI=', 'k' => 'ui8']]],
        ['k' => 'error', 'v' => ['e' => ['m' => 'no', 'n' => 'Late', 's' => '']]],
        ['k' => 'again', 'v' => ['id' => 2, 'a' => [['b' => true], ['v' => '-0'], ['v' => 'Infinity'], ['v' => '-Infinity']]]],
    ]], ...HANDLES]]],
]);

it('waits until a matcher of expect() holds, and fails one that cannot hold at once', function (): void {
    $page = opened(site().'/matchers.html')->page();
    $frame = mainFrame($page);
    $expect = static fn (array $params): mixed => execute($frame, 'expect', ['selector' => '#name', 'isNot' => false, ...$params]);
    $page->evaluate("setTimeout(() => { document.title = 'Later'; }, 300)");
    $state = static fn (array $keys): array => ['expectedValue' => ['value' => ['o' => array_map(static fn (mixed $key): array => ['k' => $key, 'v' => ['b' => true]], $keys), 'id' => 1], ...HANDLES]];
    $text = ['expectedText' => [['string' => 'x']]];

    expect($expect(['expression' => 'to.have.title', 'expectedText' => [['string' => 'Later']]]))->toBe([])
        ->and($expect(['selector' => '.none', 'expression' => 'to.be.visible', 'isNot' => true]))->toBe([])
        ->and($expect(['selector' => '#low', 'expression' => 'to.be.in.viewport', 'isNot' => true]))->toBe([])
        ->and($expect(['expression' => 'to.have.property', 'expressionArg' => 'data.none.deep', 'isNot' => true]))->toBe([])
        ->and(failure(static fn (): mixed => $expect(['selector' => '.none', 'expression' => 'to.have.id', ...$text, 'timeout' => 150])))->toContain('no element matches')
        ->and(failure(static fn (): mixed => $expect(['expression' => 'to.have.id', ...$text, 'timeout' => 150])))->toContain('received "name"')
        ->and(failure(static fn (): mixed => $expect(['selector' => 'li', 'expression' => 'to.have.id', ...$text])))->toContain('matches 2 elements')
        ->and(failure(static fn (): mixed => $expect(['expression' => 'to.be.checked', ...$state(['checked'])])))->toContain('Not a checkbox or radio button')
        ->and(failure(static fn (): mixed => $expect(['selector' => '#half', 'expression' => 'to.be.checked', ...$state(['checked', 'indeterminate'])])))->toContain("Can't assert indeterminate and checked at the same time")
        ->and(failure(static fn (): mixed => $expect(['selector' => '#why', 'expression' => 'to.be.editable'])))->toContain('Element is not an <input>')
        ->and(failure(static fn (): mixed => $expect(['selector' => '#why', 'expression' => 'to.have.value', ...$text])))->toContain('Not an input element')
        ->and(failure(static fn (): mixed => $expect(['selector' => '#name', 'expression' => 'to.have.values', ...$text])))->toContain('Not a select element with a multiple attribute')
        ->and(failure(static fn (): mixed => $expect(['selector' => '.a', 'expression' => 'to.contain.class', 'expectedText' => [['regexSource' => 'a']]])))->toContain('Partial matching does not support regular expressions')
        ->and(failure(static fn (): mixed => $expect(['selector' => '.a', 'expression' => 'to.have.class'])))->toContain('Expected text is not provided for to.have.class')
        ->and(failure(static fn (): mixed => $expect(['selector' => 'li', 'expression' => 'to.have.text.array'])))->toContain('Expected text is not provided for to.have.text.array')
        ->and(failure(static fn (): mixed => $expect(['selector' => 'li', 'expression' => 'to.have.nothing.array', ...$text])))->toContain('Unknown expect matcher: to.have.nothing.array')
        ->and(failure(static fn (): mixed => $expect(['expression' => 'to.be.nothing'])))->toContain('Unknown expect matcher: to.be.nothing')
        // An object without a prototype has no text of its own.
        ->and(failure(static fn (): mixed => $expect(['expression' => 'to.have.property', 'expressionArg' => 'data.bare', 'expectedValue' => ['value' => ['n' => 1], ...HANDLES], 'timeout' => 100])))->toContain('received "[object Object]"');
});

/**
 * Compares a page with the ARIA template.
 *
 * @param  array<string, mixed>  $params
 */
function matchesAria(string $template, array $params = []): mixed
{
    $frame = mainFrame(opened(site().'/index.html')->page());
    execute($frame, 'setContent', ['html' => <<<'HTML'
        <h1>Tea &amp; "Cake"</h1>
        <ul><li>One</li><li>Two</li><li>Three</li></ul>
        <a href="/shop?page=2">Shop</a>
        <label><input type="checkbox" checked>News</label>
        <button disabled aria-expanded="true">Send</button>
        <input placeholder="Name" value="Ada">
        <p>First: 12</p>
        HTML]);

    return execute($frame, 'expect', ['expression' => 'to.match.aria', 'isNot' => false, 'expectedValue' => ['value' => ['s' => $template], ...HANDLES], 'timeout' => 300, ...$params]);
}

it('matches a page with an ARIA template', function (string $template, array $params = []): void {
    /** @var array<string, mixed> $params */
    expect(matchesAria($template, $params))->toBe([]);
})->with([
    'a role' => ['- heading'],
    'a name and a level' => ['- heading "Tea & \"Cake\"" [level=1]'],
    'a pattern as the name' => ['- heading /^tea/ [level=1]', ['isNot' => true]],
    'a part of the children' => ["- list:\n  - listitem: One\n  - listitem: Three"],
    'all children' => ["- list:\n  - /children: equal\n  - listitem: One\n  - listitem\n  - listitem: /T.*e/"],
    'other children' => ["- list:\n  - /children: equal\n  - listitem: One", ['isNot' => true]],
    'another order' => ["- list:\n  - listitem: Two\n  - listitem: One", ['isNot' => true]],
    'a property' => ["- link \"Shop\":\n  - /url: /page=\\d/"],
    'states' => ["- checkbox \"News\" [checked]\n- button \"Send\" [disabled] [expanded]\n- textbox \"Name\": Ada"],
    'another state' => ['- checkbox [checked=false]', ['isNot' => true]],
    'a list in brackets' => ['- list: [listitem: One, "listitem", {listitem: Three}]'],
    'a quoted text and a comment' => ["# The page\n- heading # the first\n- paragraph: \"First: \\x312\""],
    'a text in a block' => ["- paragraph: >-\n    First:\n    12"],
    'an element' => ["- listitem: One\n- listitem: Two", ['selector' => 'ul']],
    'an empty one, which matches nothing' => ['', ['isNot' => true]],
    'an element without the role' => ['- heading', ['selector' => 'ul', 'isNot' => true]],
]);

it('tells the difference from an ARIA template, or what is wrong in it', function (string $template, string $message, array $params = []): void {
    /** @var array<string, mixed> $params */
    expect(failure(static fn (): mixed => matchesAria($template, $params)))->toStartWith('Expect failed: ')->toContain($message);
})->with([
    'another text' => ['- listitem: Four', '- list:\\n  - listitem: One\\n'],
    'no element' => ['- listitem', '`.none` did not happen within 300 ms', ['selector' => '.none']],
    'no list' => ['heading', 'Aria snapshot must be a YAML sequence, elements starting with " -"'],
    'no text' => ['', 'Aria snapshot must be a YAML sequence, elements starting with " -"', ['expectedValue' => ['value' => ['v' => 'undefined'], ...HANDLES]]],
    'a pair in a pair' => ['- heading: a: b', "Nested mappings are not allowed in compact mappings at line 1, column 12:\n\n- heading: a: b\n           ^\n"],
    'an open quote' => ['- heading: "a', 'Missing closing "quote at line 1, column 14:'],
    'an unknown attribute' => ['- heading [size=1]', "Unsupported attribute [size]:\n\nheading [size=1]\n              ^\n"],
    'a level that is no number' => ['- heading [level=a]', 'Value of "level" attribute must be a number:'],
    'an open pattern' => ['- heading /Tea', "Unterminated regex:\n\nheading /Tea\n"],
    'an unknown mode' => ["- list:\n  - /children: some", 'Strict value should be "contain", "equal" or "deep-equal"'],
    'an alias' => ['- *heading', 'Anchors, aliases, tags and complex keys are not supported in an ARIA template'],
]);

it('waits until a page matches an ARIA template', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->evaluate("setTimeout(() => { document.querySelector('h1').textContent = 'Later'; }, 300)");

    expect(execute(mainFrame($page), 'expect', ['expression' => 'to.match.aria', 'isNot' => false, 'expectedValue' => ['value' => ['s' => '- heading "Later"'], ...HANDLES]]))->toBe([]);
});

it('gives the tools of WebMCP that a page registers, and runs one', function (): void {
    Chromium::addArguments('--enable-features=WebMCP');
    $page = opened(site().'/index.html')->page();
    $frame = mainFrame($page);
    $none = [execute($frame, 'webmcpTools'), failure(static fn (): mixed => execute($frame, 'webmcpCallTool', ['name' => 'add', 'input' => ['value' => ['v' => 'undefined'], ...HANDLES]]))];
    $page->evaluate(<<<'JS'
        () => {
            document.modelContext.registerTool({
                name: 'add',
                description: 'Adds two numbers',
                inputSchema: { type: 'object', properties: { a: { type: 'number' } } },
                annotations: { readOnlyHint: true },
                execute: async (input) => ({ sum: input.a + 1 }),
            });
            document.modelContext.registerTool({ name: 'note', description: 'Gives a text', execute: async () => 'Two words' });
        }
        JS);
    $tools = data_get(execute($frame, 'webmcpTools'), 'tools');
    assert(is_array($tools));
    $run = static fn (string $name, array $value): mixed => data_get(execute($frame, 'webmcpCallTool', ['name' => $name, 'input' => ['value' => $value, ...HANDLES]]), 'result');

    expect($none)->toBe([['tools' => []], 'No WebMCP tool named "add". The frame does not register any WebMCP tools.'])
        ->and($tools)->toEqualCanonicalizing([
            ['name' => 'add', 'description' => 'Adds two numbers', 'inputSchema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'number']]], 'annotations' => ['readOnly' => true]],
            ['name' => 'note', 'description' => 'Gives a text'],
        ])
        ->and($run('add', ['o' => [['k' => 'a', 'v' => ['n' => 41]]], 'id' => 1]))->toEqual(['o' => [['k' => 'sum', 'v' => ['n' => 42]]], 'id' => 1])
        ->and($run('note', ['v' => 'undefined']))->toBe(['s' => 'Two words'])
        ->and(failure(static fn (): mixed => $run('gone', ['v' => 'undefined'])))->toStartWith('No WebMCP tool named "gone". Available tools: ');
});

it('has no tools of WebMCP, as Playwright without the feature of the browser', function (): void {
    $frame = mainFrame(opened(site().'/index.html')->page());
    $message = 'WebMCP is not enabled. Launch the browser with the "--enable-features=WebMCP" argument.';

    expect(failure(static fn (): mixed => execute($frame, 'webmcpTools')))->toBe($message)
        ->and(failure(static fn (): mixed => execute($frame, 'webmcpCallTool', ['name' => 'search', 'input' => ['value' => ['s' => 'x'], ...HANDLES]])))->toBe($message);
});

it('names a wrong parameter of a call to a frame as the validator of Playwright does', function (string $method, array $params, string $message): void {
    $frame = mainFrame(opened(site().'/index.html')->page());

    expect(static fn (): mixed => execute($frame, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    ['click', [], 'selector: expected string, got undefined'],
    ['click', ['selector' => 1], 'selector: expected string, got number'],
    ['click', ['selector' => 'a', 'strict' => 'yes'], 'strict: expected boolean, got string'],
    ['click', ['selector' => 'a', 'button' => 'other'], 'button: expected one of (left|right|middle)'],
    ['dragAndDrop', ['source' => 'a'], 'target: expected string, got undefined'],
    ['fill', ['selector' => 'a'], 'value: expected string, got undefined'],
    ['getAttribute', ['selector' => 'a'], 'name: expected string, got undefined'],
    ['goto', [], 'url: expected string, got undefined'],
    ['setContent', ['html' => 'x', 'waitUntil' => 'later'], 'waitUntil: expected one of (load|domcontentloaded|networkidle|commit)'],
    ['ariaSnapshot', ['mode' => 'other'], 'mode: expected one of (ai|default)'],
    ['ariaSnapshot', ['depth' => 1.5], 'depth: expected integer, got float 1.5'],
    ['waitForSelector', ['selector' => 'a', 'state' => 'other'], 'state: expected one of (attached|detached|visible|hidden)'],
    ['waitForTimeout', [], 'waitTimeout: expected float, got undefined'],
    ['selectOption', ['selector' => 'a', 'options' => [['index' => '1']]], 'options[0].index: expected integer, got string'],
    ['selectOption', ['selector' => 'a', 'elements' => [['guid' => 'handle@1']]], 'elements[0]: no object with guid handle@1'],
    ['setInputFiles', ['selector' => 'a', 'payloads' => [['name' => 'a.txt']]], 'payloads[0].buffer: expected base64-encoded buffer, got undefined'],
    ['setInputFiles', ['selector' => 'a', 'streams' => [['guid' => 'stream']]], 'streams[0]: no object with guid stream'],
    ['setInputFiles', ['selector' => 'a', 'directoryStream' => 'stream'], 'directoryStream: expected guid for WritableStream'],
    ['drop', ['selector' => 'a', 'data' => [['value' => 'x']]], 'data[0].mimeType: expected string, got undefined'],
    ['expect', ['expression' => 'to.be.visible'], 'isNot: expected boolean, got undefined'],
    ['expect', ['expression' => 'to.have.text', 'expectedText' => [['string' => 1]], 'isNot' => false], 'expectedText[0].string: expected string, got number'],
    ['expect', ['expression' => 'to.have.property', 'expectedValue' => ['value' => ['ta' => ['b' => 'AQ==']], ...HANDLES], 'isNot' => false], 'expectedValue.value.ta.k: expected one of (i8|ui8|ui8c|i16|ui16|i32|ui32|f32|f64|bi64|bui64)'],
    ['expect', ['expression' => 'to.have.property', 'expectedValue' => ['value' => ['h' => 0], 'handles' => [['guid' => 'handle@1']]], 'isNot' => false], 'expectedValue.handles[0]: no object with guid handle@1'],
    ['dragAndDrop', ['source' => 'a', 'target' => 'b', 'targetPosition' => ['x' => 1], 'strict' => 1, 'steps' => 'a'], 'targetPosition.y: expected float, got undefined'],
    ['webmcpCallTool', ['name' => 'a'], 'input: expected object, got undefined'],
]);
