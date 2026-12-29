<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Pdf;
use SorgeIt\PestPluginBrowserCdp\Playwright\ScreenshotExpectation;
use SorgeIt\PestPluginBrowserCdp\Support\ImageComparator;
use SorgeIt\PestPluginBrowserCdp\Support\Png;

/**
 * The message of the call while the browser refuses each call of the method of CDP.
 */
function refused(string $method, Closure $call): string
{
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $sent): array => ($sent['method'] ?? null) === $method
        ? ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32000, 'message' => 'Refused']]
        : $message);

    try {
        return failure($call);
    } finally {
        $restore();
    }
}

/**
 * Runs the method, whose answer is empty.
 *
 * @param  array<string, mixed>  $params
 */
function ran(Page|string $target, string $method, array $params = []): void
{
    expect(execute($target, $method, $params))->toBe([], $method);
}

/**
 * The calls of the methods of CDP that go out during the call, each with its parameters.
 *
 * @param  list<string>  $methods
 * @return list<mixed>
 */
function sentDuring(array $methods, Closure $call): array
{
    /** @var ArrayObject<int, mixed> $sent */
    $sent = new ArrayObject;
    $restore = interceptSocket(workerChrome()->connection(), static function (string $data) use ($sent, $methods): void {
        $message = json_decode($data, true);

        if (in_array(data_get($message, 'method'), $methods, true)) {
            $sent[] = [data_get($message, 'method'), data_get($message, 'params')];
        }
    }, static fn (array $received): array => $received);

    try {
        $call();
    } finally {
        $restore();
    }

    return array_values($sent->getArrayCopy());
}

/**
 * The entries of the coverage that the method stops.
 *
 * @return list<array<array-key, mixed>>
 */
function coverageOf(mixed $result): array
{
    $entries = data_get($result, 'entries');
    assert(is_array($entries));

    /** @var list<array<array-key, mixed>> $entries */
    return $entries;
}

it('types, presses and inserts with the keyboard of a page', function (): void {
    $visit = opened(site().'/keyboard.html');
    $page = $visit->page();
    $page->evaluate("document.querySelector('#second').focus()");
    ran($page, 'keyboardDown', ['key' => 'Shift']);
    ran($page, 'keyboardPress', ['key' => 'KeyA']);
    ran($page, 'keyboardUp', ['key' => 'Shift']);
    $events = keyEvents($visit);
    ran($page, 'keyboardType', ['text' => 'bc', 'delay' => 1]);
    ran($page, 'keyboardInsertText', ['text' => ' é']);
    ran($page, 'keyboardPress', ['key' => 'Backspace', 'delay' => 1]);

    expect($events)->toBe(['keydown Shift at 1 with Shift', 'keydown A with Shift', 'keyup A with Shift', 'keyup Shift at 1'])
        ->and($page->evaluate("document.querySelector('#second').value"))->toBe('Abc ')
        ->and(failure(static fn (): mixed => execute($page, 'keyboardPress', ['key' => 'Nothing'])))->toContain('Unknown key: "Nothing"')
        ->and(failure(static fn (): mixed => execute($page, 'keyboardType', ['text' => 'abcdef', 'delay' => 100, 'timeout' => 250])))->toContain('The end of the typing');
});

it('turns the wheel, and touches a point only with touch in the options', function (): void {
    $touch = opened(site().'/index.html', ['hasTouch' => true])->page();
    $plain = opened(site().'/index.html')->page();
    $touch->evaluate("(() => { document.body.style.height = '5000px'; document.addEventListener('touchstart', (event) => { window.touched = [event.touches[0].clientX, event.touches[0].clientY]; }); })()");
    ran($touch, 'touchscreenTap', ['x' => 30, 'y' => 40]);
    execute($touch, 'mouseMove', ['x' => 50, 'y' => 50]);
    ran($touch, 'mouseWheel', ['deltaX' => 0, 'deltaY' => 200]);
    execute(mainFrame($touch), 'waitForFunction', ['expression' => '() => window.scrollY === 200', 'arg' => NO_ARGUMENT]);

    expect($touch->evaluate('window.touched'))->toBe([30, 40])
        ->and(failure(static fn (): mixed => execute($plain, 'touchscreenTap', ['x' => 1, 'y' => 1])))->toContain('hasTouch must be enabled on the browser context before using the touchscreen.');
});

it('reloads a page and goes through its history until the load state', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->goto(site().'/second.html');

    $urls = [];

    foreach ([['goBack', ['waitUntil' => 'commit']], ['goForward', ['waitUntil' => 'domcontentloaded']], ['goForward', []], ['goBack', []]] as [$method, $params]) {
        ran($page, $method, $params);
        $urls[] = basename($page->url());
    }

    $marks = [];

    foreach (['commit', 'networkidle', 'load'] as $state) {
        $page->evaluate('window.mark = 1');
        ran($page, 'reload', ['waitUntil' => $state]);
        $marks[] = $page->evaluate('window.mark === undefined');
    }

    expect($urls)->toBe(['index.html', 'second.html', 'second.html', 'index.html'])
        ->and($marks)->toBe([true, true, true]);
});

it('sends the headers of a page after those of its context, also from a frame of another site', function (): void {
    Chromium::addArguments('--site-per-process');
    $page = opened(site().'/frames.html', ['extraHTTPHeaders' => [['name' => 'X-Context', 'value' => 'context'], ['name' => 'X-Both', 'value' => 'context']]])->page();
    $read = "fetch('/headers.php').then((response) => response.json()).then((headers) => [headers['x-context'], headers['x-both'], headers['x-page']])";
    ran($page, 'setExtraHTTPHeaders', ['headers' => [['name' => 'x-both', 'value' => 'page'], ['name' => 'X-Page', 'value' => 'page']]]);
    $own = $page->evaluate($read);
    $framed = pageInFrame($page, frameGuid($page, true))->evaluate($read);
    // The headers of the page stay when the context is offline and online again.
    execute($page->context(), 'setOffline', ['offline' => true]);
    execute($page->context(), 'setOffline', ['offline' => false]);
    $after = $page->evaluate($read);
    $other = $page->context()->newPage()->goto(site().'/index.html')->evaluate($read);
    $message = refused('Network.setExtraHTTPHeaders', static fn (): mixed => execute($page, 'setExtraHTTPHeaders', ['headers' => []]));

    expect($own)->toBe(['context', 'page', 'page'])
        ->and($framed)->toBe($own)
        ->and($after)->toBe($own)
        ->and($other)->toBe(['context', 'context', null])
        ->and($message)->toContain('Refused')
        ->and($page->extraHttpHeaders())->toBe([['name' => 'x-both', 'value' => 'page'], ['name' => 'X-Page', 'value' => 'page']])
        ->and($page->evaluate($read))->toBe($own);
});

it('sends the header referer of a page with its navigation, and no other one', function (): void {
    $page = opened(site().'/index.html')->page();
    $from = site().'/from.html';
    ran($page, 'setExtraHTTPHeaders', ['headers' => [['name' => 'Referer', 'value' => $from]]]);
    $page->goto(site().'/headers.php');

    expect(json_decode((string) $page->locator('body')->textContent(), true))->toMatchArray(['referer' => $from])
        ->and(failure(static fn (): mixed => execute(mainFrame($page), 'goto', ['url' => site().'/headers.php', 'referer' => site().'/other.html'])))
        ->toContain('"referer" is already specified as extra HTTP header');
});

it('runs a script in each new document of a page and of its frames until the script is disposed', function (): void {
    $page = framesPage()->page();
    $runs = static fn (): array => [
        $page->evaluate('window.runs'),
        pageInFrame($page, frameGuid($page, false))->evaluate('window.runs'),
        pageInFrame($page, frameGuid($page, true))->evaluate('window.runs'),
    ];
    $script = guidIn(execute($page, 'addInitScript', ['source' => 'window.runs = (window.runs ?? 0) + 1; return;']), 'disposable');
    $counts = [$runs()];
    $cross = frameGuid($page, true);
    execute($cross, 'goto', ['url' => str_replace('127.0.0.1', 'localhost', site()).'/second.html']);
    $counts[] = $runs();
    $page->reload();
    $counts[] = $runs();
    ran($script, 'dispose');
    $page->reload();
    $counts[] = $runs();

    expect($counts)->toBe([[null, null, null], [null, null, 1], [1, 1, 1], [null, null, null]])
        ->and(failure(static fn (): mixed => execute($script, 'dispose')))->toContain('has been closed')
        ->and(refused('Page.addScriptToEvaluateOnNewDocument', static fn (): mixed => execute($page, 'addInitScript', ['source' => '1'])))->toContain('Refused');

    $script = guidIn(execute($page, 'addInitScript', ['source' => '1']), 'disposable');

    expect(static fn (): mixed => execute($script, 'click'))->toThrow(NotImplementedException::class, '`Disposable.click`');
});

it('takes a script from a frame whose answer comes after the end of the script, and from none that is gone', function (): void {
    $page = framesPage()->page();
    [$session] = $page->frames()->sessions();
    $script = $page->addInitScript('1');
    $script->dispose();

    $sent = sentDuring(['Page.removeScriptToEvaluateOnNewDocument'], static function () use ($script, $session): void {
        $script->keep($session, null);
        $script->keep($session, ['identifier' => '99']);
    });
    $gone = $page->addInitScript('1');
    $answers = [];
    $page->close();
    $gone->dispose();
    $page->notify('Page.enable', []);
    $page->ask('Page.enable', [], static function (?array $answer) use (&$answers): void {
        $answers[] = $answer;
    });

    expect($sent)->toBe([['Page.removeScriptToEvaluateOnNewDocument', ['identifier' => '99']]])
        ->and($answers)->toBe([]);
});

it('takes a picture of a page with its options', function (): void {
    $page = opened(site().'/screenshot.html?plain&tall', ['viewport' => ['width' => 400, 'height' => 300], 'deviceScaleFactor' => 2])->page();
    $picture = static function (array $params) use ($page): string {
        $picture = data_get(execute($page, 'screenshot', $params), 'binary');
        assert(is_string($picture));

        return $picture;
    };
    $clip = static fn (int $x, int $y, int $width, int $height): array => ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height];
    $page->evaluate('window.scrollTo(0, 50)');
    $clipped = $picture(['clip' => $clip(190, 0, 1000, 100), 'scale' => 'css']);

    expect(pictureOf($picture([])))->toBe([800, 600, 'image/png'])
        ->and(pictureOf($picture(['scale' => 'css', 'type' => 'jpeg', 'quality' => 50])))->toBe([400, 300, 'image/jpeg'])
        ->and(pictureOf($picture(['fullPage' => true, 'scale' => 'css'])))->toBe([400, 3000, 'image/png'])
        ->and(pictureOf($picture(['fullPage' => true, 'clip' => $clip(-10, 2900, 30, 500)])))->toBe([40, 200, 'image/png'])
        ->and(pictureOf($clipped))->toBe([210, 100, 'image/png'])
        ->and(pixel(imageOf($clipped), 5, 45))->toBe('#0000ff')
        ->and(pixel(imageOf($clipped), 5, 55))->toBe('#ffffff')
        ->and(pixel(imageOf($picture(['mask' => [['frame' => ['guid' => mainFrame($page)], 'selector' => '#box']]])), 10, 10))->toBe('#ff00ff')
        ->and($page->evaluate('window.scrollY'))->toBe(50)
        ->and(failure(static fn (): string => $picture(['clip' => $clip(500, 0, 10, 10)])))->toContain('Clipped area is either empty or outside the resulting image')
        ->and(failure(static fn (): string => $picture(['clip' => $clip(0, 0, 0, 10)])))->toContain('Expected options.clip.width to be greater than 0.')
        ->and(failure(static fn (): string => $picture(['mask' => [['frame' => ['guid' => 'frame@none'], 'selector' => 'p']]])))->toContain('mask[0].frame: no object with guid frame@none');
});

it('expects a picture of a page or of an element, or another one', function (): void {
    $page = smallPage('plain')->page();
    $expect = static fn (array $params, bool $isNot = false): mixed => execute($page, 'expectScreenshot', ['isNot' => $isNot, 'scale' => 'css', ...$params]);
    $whole = data_get($expect([]), 'actual');
    $box = data_get($expect(['locator' => ['frame' => ['guid' => mainFrame($page)], 'selector' => '#box']]), 'actual');
    assert(is_string($whole) && is_string($box));
    $same = [$expect(['expected' => $whole]), failure(static fn (): mixed => $expect(['expected' => $whole, 'timeout' => 500], true))];
    $page->evaluate("document.querySelector('#box').style.background = '#ff0000'");

    expect(pictureOf($whole))->toBe([400, 300, 'image/png'])
        ->and(pictureOf($box))->toBe([200, 100, 'image/png'])
        ->and($same[0])->toBe([])
        ->and($same[1])->toContain('Expect failed: ')->toContain('A difference from the snapshot')
        ->and($expect(['expected' => $whole], true))->toBe([])
        ->and($expect(['expected' => $whole, 'maxDiffPixelRatio' => 0.5]))->toBe([])
        ->and($expect(['expected' => $whole, 'maxDiffPixels' => 20_000]))->toBe([])
        ->and(failure(static fn (): mixed => $expect(['expected' => $whole])))->toContain('Expect failed: 20000 pixels (ratio 0.17 of all image pixels) are different.')
        ->and(failure(static fn (): mixed => $expect(['expected' => base64_encode('text')])))->toContain('Expect failed: ')
        ->and(failure(static fn (): mixed => $expect(['clip' => ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 1]])))->toContain('Expect failed: Expected options.clip.width to be greater than 0.')
        ->and(failure(static fn (): mixed => $expect([], true)))->toContain('Expect failed: "not" matcher requires expected result')
        ->and(failure(static fn (): mixed => $expect(['clip' => ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 1]], true)))->toContain('Expect failed: "not" matcher requires expected result')
        ->and(failure(static fn (): mixed => $expect(['comparator' => 'other'])))->toContain('Expect failed: Configuration specifies unknown comparator "other"');

    // The box grows for 10 s, so no two pictures are equal.
    $page->evaluate("(() => { let width = 0; setInterval(() => { document.querySelector('#box').style.width = (width += 2) + 'px'; }, 50); })()");

    expect(failure(static fn (): mixed => $expect(['timeout' => 1_500])))->toContain('Expect failed: Failed to take two consecutive stable screenshots.');
});

it('compares pictures of each type with each comparator', function (string $type, string $mime): void {
    $page = smallPage('plain')->page();
    $tabs = targetIds();
    $expect = static fn (array $params, bool $isNot = false): mixed => execute($page, 'expectScreenshot', ['isNot' => $isNot, 'scale' => 'css', 'type' => $type, ...$params]);
    $page->evaluate("document.querySelector('#box').style.background = '#00aa00'");
    $picture = data_get($expect([]), 'actual');
    assert(is_string($picture));
    $perceived = ['expected' => $picture, 'comparator' => 'ssim-cie94'];
    $same = [$expect(['expected' => $picture]), $expect($perceived)];
    // A green that is near enough for pixelmatch only.
    $page->evaluate("document.querySelector('#box').style.background = '#00cc00'");

    expect(pictureOf($picture))->toBe([400, 300, $mime])
        ->and($same)->toBe([[], []])
        ->and($expect(['expected' => $picture]))->toBe([])
        ->and($expect($perceived, true))->toBe([])
        ->and($expect([...$perceived, 'maxDiffPixelRatio' => 0.5]))->toBe([])
        ->and(failure(static fn (): mixed => $expect($perceived)))->toMatch('/^Expect failed: \d{5} pixels \(ratio 0\.1\d of all image pixels\) are different\./')
        ->and(failure(static fn (): mixed => $expect([...$perceived, 'clip' => ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 100]])))->toContain('Expected an image 400px by 300px, received 100px by 100px. ')
        // The tab of the comparison closes with the call.
        ->and(within(5, static fn (): bool => array_diff(targetIds(), $tabs) === []))->toBeTrue();
})->with([
    'png' => ['png', 'image/png'],
    'webp' => ['webp', 'image/webp'],
]);

it('refuses an expected picture that is no WebP', function (): void {
    $page = smallPage('plain')->page();
    $expect = static fn (string $picture): string => failure(static fn (): mixed => execute($page, 'expectScreenshot', ['isNot' => false, 'type' => 'webp', 'expected' => base64_encode($picture)]));

    expect($expect('text'))->toContain('Expect failed: Could not decode expected image as WEBP.')
        ->and($expect('RIFF____WEBPtext'))->toContain('The source image could not be decoded.');
});

/**
 * A colour for each point, with noise.
 *
 * @return array{int, int, int}
 */
function noise(int $x, int $y): array
{
    return [($x * 37 + $y * 11) % 256, ($x * 5 + $y * 23) % 256, ($x * $y) % 256];
}

/**
 * A PNG file of 48 × 40 pixels.
 *
 * @param  Closure(int, int): array{int, int, int}  $colour  of a point
 */
function painted(Closure $colour): string
{
    $data = '';

    foreach (range(0, 39) as $y) {
        foreach (range(0, 47) as $x) {
            $data .= pack('C4', ...[...$colour($x, $y), 255]);
        }
    }

    return Png::write(['width' => 48, 'height' => 40, 'data' => $data]);
}

it('counts the different pixels as ssim-cie94 of Playwright, until its tab closes', function (): void {
    $base = painted(noise(...));
    $tab = smallPage('plain')->page()->context()->pictureTab();
    $before = targetIds();
    $isIn = static fn (int $value, int $from, int $to): bool => $value > $from && $value < $to;
    // The counts are those of the comparator of Playwright for the same pictures.
    $counts = array_map(static fn (string $actual): int => $tab->count($actual, $base), [
        'shade' => painted(static fn (int $x, int $y): array => [noise($x, $y)[0], noise($x, $y)[1], max(0, noise($x, $y)[2] - 9)]),
        'darker' => painted(static fn (int $x, int $y): array => $isIn($x, 10, 20) && $isIn($y, 8, 18) ? [noise($x, $y)[0] >> 1, noise($x, $y)[1] >> 1, noise($x, $y)[2] >> 1] : noise($x, $y)),
        'square' => painted(static fn (int $x, int $y): array => $isIn($x, 20, 27) && $isIn($y, 20, 29) ? [200, 0, 0] : noise($x, $y)),
    ]);
    $target = array_values(array_diff(targetIds(), $before))[0] ?? '';
    workerChrome()->send('Target.closeTarget', ['targetId' => $target]);

    expect($counts)->toBe(['shade' => 0, 'darker' => 81, 'square' => 48])
        ->and(within(5, static fn (): bool => ! in_array($target, targetIds(), true)))->toBeTrue()
        ->and(static fn (): int => $tab->count($base, $base))->toThrow(UnexpectedValueException::class, 'The tab that compares the pictures has closed.')
        ->and(static fn (): string => $tab->png('text'))->toThrow(UnexpectedValueException::class, 'The tab that compares the pictures has closed.');
});

it('takes a picture that changes to the expected one', function (): void {
    $picture = static fn (string $pixel): string => Png::write(['width' => 1, 'height' => 1, 'data' => $pixel]);
    [$red, $expected] = [$picture("\xFF\x00\x00\xFF"), $picture("\x00\x00\xFF\xFF")];
    $pictures = [$red, $expected, $expected];
    $capture = static function () use (&$pictures): string {
        return (string) array_shift($pictures);
    };

    expect(new ScreenshotExpectation($capture, new ImageComparator, $expected)->settle(5_000, 'https://example.test'))->toBeNull()
        ->and($pictures)->toBe([]);
});

it('prints a page as a PDF of the size', function (): void {
    $page = opened(site().'/index.html')->page();
    $box = static function (array $params) use ($page): array {
        $pdf = data_get(execute($page, 'pdf', $params), 'pdf');
        assert(is_string($pdf));
        preg_match('/^%PDF.*?\/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]/s', (string) base64_decode($pdf, true), $match);

        return array_map(static fn (string $side): int => (int) round((float) $side / 72), array_slice($match, 1));
    };

    expect($box([]))->toBe([9, 11])
        ->and($box(['format' => 'Tabloid', 'landscape' => true]))->toBe([17, 11])
        ->and($box(['width' => '3in', 'height' => '384px', 'margin' => ['top' => '0']]))->toBe([3, 4])
        ->and(failure(static fn (): mixed => execute($page, 'pdf', ['format' => 'B5'])))->toContain('Unknown paper format: B5');
});

it('reads the options of a PDF as Playwright does', function (array $params, array $expected): void {
    /** @var array<string, mixed> $params */
    expect(Pdf::options(Pdf::params($params)))->toMatchArray($expected);
})->with([
    'none' => [[], ['landscape' => false, 'scale' => 1.0, 'paperWidth' => 8.5, 'paperHeight' => 11.0, 'marginTop' => 0.0, 'pageRanges' => '', 'generateTaggedPDF' => false]],
    'a size of zero' => [['width' => '0'], ['paperWidth' => 8.5]],
    'a format before a size' => [['format' => 'A4', 'width' => '1in'], ['paperWidth' => 8.27, 'paperHeight' => 11.7]],
    'each unit' => [['margin' => ['top' => '10cm', 'bottom' => '100MM', 'left' => '96', 'right' => ' 192 px']], ['marginTop' => 3.9375, 'marginBottom' => 3.9375, 'marginLeft' => 1.0, 'marginRight' => 2.0]],
    'the rest' => [
        ['scale' => 0.5, 'displayHeaderFooter' => true, 'headerTemplate' => 'a', 'footerTemplate' => 'b', 'printBackground' => true, 'pageRanges' => '1-2', 'preferCSSPageSize' => true, 'tagged' => true, 'outline' => true],
        ['scale' => 0.5, 'displayHeaderFooter' => true, 'headerTemplate' => 'a', 'footerTemplate' => 'b', 'printBackground' => true, 'pageRanges' => '1-2', 'preferCSSPageSize' => true, 'generateTaggedPDF' => true, 'generateDocumentOutline' => true],
    ],
]);

it('refuses a size of a PDF that is no number', function (): void {
    expect(static fn (): array => Pdf::options(Pdf::params(['width' => 'widecm'])))->toThrow(BrowserException::class, 'Failed to parse parameter value: widecm')
        ->and(static fn (): array => Pdf::options(Pdf::params(['margin' => ['bottom' => 'lowcm', 'left' => 'nearcm']])))->toThrow(BrowserException::class, 'Failed to parse parameter value: nearcm');
});

it('reads and writes the storage of a page', function (string $kind): void {
    $page = opened(site().'/index.html')->page();
    $storage = static fn (string $method, array $params = []): mixed => execute($page, 'webStorage'.$method, ['kind' => $kind, ...$params]);
    $answers = [$storage('SetItem', ['name' => 'a', 'value' => '1'])];
    $storage('SetItem', ['name' => 'b', 'value' => '2']);
    $items = $storage('Items');
    $a = [$storage('GetItem', ['name' => 'a']), $page->evaluate(sprintf("%sStorage.getItem('a')", $kind))];
    $answers[] = $storage('RemoveItem', ['name' => 'a']);
    $a[] = $storage('GetItem', ['name' => 'a']);
    $answers[] = $storage('Clear');

    expect($items)->toEqualCanonicalizing(['items' => [['name' => 'a', 'value' => '1'], ['name' => 'b', 'value' => '2']]])
        ->and($a)->toBe([['value' => '1'], '1', []])
        ->and($answers)->toBe([[], [], []])
        ->and($storage('Items'))->toBe(['items' => []]);
})->with(['local', 'session']);

it('gives the functions that a page runs, with the source of each script', function (): void {
    $page = opened(site().'/index.html')->page();
    $before = execute($page, 'stopJSCoverage');
    ran($page, 'startJSCoverage');
    $twice = failure(static fn (): mixed => execute($page, 'startJSCoverage'));
    $page->goto(site().'/log.html');
    // The page has a `debugger` statement, which does not stop it.
    $page->goto(site().'/coverage.html');
    $page->evaluate('1 + 1');

    $title = $page->title();
    $entries = coverageOf(execute($page, 'stopJSCoverage'));
    ran($page, 'startJSCoverage', ['resetOnNavigation' => false, 'reportAnonymousScripts' => true]);
    $page->goto(site().'/coverage.html?again');
    $page->evaluate("(() => { window.made = new Function('return 3'); window.made(); })()");

    $all = coverageOf(execute($page, 'stopJSCoverage'));
    $counts = [];

    foreach ((array) data_get($entries, '0.functions') as $function) {
        $name = data_get($function, 'functionName');
        assert(is_string($name));
        $counts[$name] = data_get($function, 'ranges.0.count');
    }

    $message = refused('Debugger.enable', static fn (): mixed => execute($page, 'startJSCoverage'));
    ran($page, 'startJSCoverage');
    $failed = refused('Profiler.takePreciseCoverage', static fn (): mixed => execute($page, 'stopJSCoverage'));

    expect($before)->toBe(['entries' => []])
        ->and($twice)->toContain('JSCoverage is already enabled')
        ->and($title)->toBe('Covered')
        ->and(array_column($entries, 'url'))->toBe([site().'/coverage.html'])
        ->and(data_get($entries, '0.source'))->toContain('function unused() { return 2; }')
        ->and($counts)->toMatchArray(['used' => 1, 'unused' => 0])
        // Chrome itself drops the scripts of a document that has gone.
        ->and(array_values(array_filter(array_column($all, 'url'))))->toBe([site().'/coverage.html?again'])
        ->and(implode(' ', array_filter(array_column($all, 'source'), is_string(...))))->toContain('return 3')
        ->and($message)->toContain('Refused')
        ->and($failed)->toContain('Refused')
        ->and(execute($page, 'startJSCoverage'))->toBe([]);
});

it('gives the anonymous scripts that a page has before the start', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->evaluate("(() => { window.made = new Function('return 3'); })()");
    ran($page, 'startJSCoverage', ['reportAnonymousScripts' => true]);
    $twice = failure(static fn (): mixed => execute($page, 'startJSCoverage'));
    $page->evaluate('window.made()');
    $sources = array_filter(array_column(coverageOf(execute($page, 'stopJSCoverage')), 'source'), is_string(...));

    expect($twice)->toContain('JSCoverage is already enabled')
        ->and(array_filter($sources, static fn (string $source): bool => str_starts_with($source, '(function anonymous(') && str_contains($source, 'return 3')))->toHaveCount(1);
});

it('gives the parts of the style sheets that a page uses', function (): void {
    $page = opened(site().'/index.html')->page();
    ran($page, 'startCSSCoverage');
    $twice = failure(static fn (): mixed => execute($page, 'startCSSCoverage'));
    $page->goto(site().'/coverage.html');
    // A sheet without a URL does not count.
    $page->evaluate("(() => { document.head.append(Object.assign(document.createElement('style'), { textContent: 'p { color: red; }' })); })()");

    $entries = coverageOf(execute($page, 'stopCSSCoverage'));
    ran($page, 'startCSSCoverage', ['resetOnNavigation' => false]);
    // Each document stays until a frame of it, so its sheets are read before the next one.
    $frame = 'new Promise((resolve) => requestAnimationFrame(() => setTimeout(() => resolve(true))))';
    $page->evaluate($frame);

    foreach (['/screenshot.html', '/coverage.html'] as $path) {
        $page->goto(site().$path);
        $page->evaluate($frame);
    }

    $all = coverageOf(execute($page, 'stopCSSCoverage'));
    $text = data_get($entries, '0.text');
    [$start, $end] = [data_get($entries, '0.ranges.0.start'), data_get($entries, '0.ranges.0.end')];
    assert(is_string($text) && is_int($start) && is_int($end));

    expect($twice)->toContain('CSSCoverage is already enabled')
        ->and(array_column($entries, 'url'))->toBe([site().'/coverage.html'])
        ->and(data_get($entries, '0.ranges'))->toHaveCount(1)
        ->and(substr($text, $start, $end - $start))->toBe('h1{color:red}h2{color:blue}')
        ->and(array_column($all, 'url'))->toBe([site().'/coverage.html', site().'/screenshot.html', site().'/coverage.html'])
        ->and(execute($page, 'stopCSSCoverage'))->toBe(['entries' => []]);
});

it('clears the messages and the errors of a page', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->evaluate("(() => { console.log('Before'); setTimeout(() => { throw new Error('Before'); }, 0); })()");

    $before = within(5, static fn (): bool => data_get(execute($page, 'pageErrors'), 'errors') !== []);
    ran($page, 'clearConsoleMessages');
    ran($page, 'clearPageErrors');
    $cleared = [execute($page, 'consoleMessages', ['filter' => 'all']), execute($page, 'pageErrors', ['filter' => 'all'])];
    $page->evaluate("console.log('After')");

    expect($before)->toBeTrue()
        ->and($cleared)->toBe([['messages' => []], ['errors' => []]])
        ->and(data_get(execute($page, 'consoleMessages'), 'messages.*.text'))->toBe(['After']);
});

it('reads what a frame of another site sends late, but not longer than a second', function (): void {
    $page = framesPage()->page();
    $frame = pageInFrame($page, frameGuid($page, true));
    // The frame is busy, so the answer of the page comes before its message.
    $late = static function (int $milliseconds, string $code) use ($frame): void {
        $frame->evaluate(sprintf('(() => { setTimeout(() => { const end = Date.now() + %d; while (Date.now() < end); %s }, 0); })()', $milliseconds, $code));
        usleep(100_000);
    };

    $late(600, "throw new Error('Cross');");
    $errors = data_get(execute($page, 'pageErrors'), 'errors');
    $late(600, "console.log('Cross');");
    ran($page, 'clearConsoleMessages');
    $messages = execute($page, 'consoleMessages', ['filter' => 'all']);
    $late(4_000, '');
    $start = hrtime(true);
    execute($page, 'pageErrors');

    expect($errors)->toHaveCount(1)
        ->and($messages)->toBe(['messages' => []])
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(3_000);
});

it('sets the size, removes the highlights, collects the garbage and comes to the front', function (): void {
    $page = opened(site().'/matchers.html')->page();
    execute(mainFrame($page), 'highlight', ['selector' => 'li']);
    $page->evaluate('(() => { window.garbage = new WeakRef(new Array(1000)); })()');
    ran($page, 'hideHighlight');
    ran($page, 'requestGC');
    ran($page, 'setViewportSize', ['viewportSize' => ['width' => 320, 'height' => 240]]);

    expect(sentDuring(['Page.bringToFront'], static fn () => ran($page, 'bringToFront')))->toBe([['Page.bringToFront', []]])
        ->and($page->evaluate("document.querySelectorAll('x-pw-glass').length"))->toBe(0)
        ->and($page->evaluate('window.garbage.deref() === undefined'))->toBeTrue()
        ->and($page->evaluate('[innerWidth, innerHeight]'))->toBe([320, 240]);
});

it('sets the image of the browser in the Dock of macOS', function (): void {
    $page = opened(site().'/index.html')->page();

    $image = base64_encode('image');

    expect(sentDuring(['Browser.setDockTile'], static fn () => ran($page, 'setDockTile', ['image' => $image])))->toBe([['Browser.setDockTile', ['image' => $image]]]);
});

it('closes a page, at once or after its beforeunload', function (): void {
    $context = opened(site().'/index.html')->page()->context();
    [$first, $second, $third] = array_map(static fn (string $name): Page => $context->newPage()->goto(site().'/index.html?'.$name), ['first', 'second', 'third']);

    foreach ([$first, $second] as $page) {
        $page->evaluate("(() => { window.addEventListener('beforeunload', () => localStorage.setItem(location.search, 'left')); })()");
    }

    ran($first, 'close', ['reason' => 'Done']);
    ran($second, 'runBeforeUnload');

    expect($first->isClosed())->toBeTrue()
        ->and(within(5, $second->isClosed(...)))->toBeTrue()
        ->and(within(5, static fn (): bool => $third->evaluate("localStorage.getItem('?second')") === 'left'))->toBeTrue()
        ->and($third->evaluate("localStorage.getItem('?first')"))->toBeNull()
        ->and(failure(static fn (): mixed => execute($first, 'bringToFront')))->toContain('Target page, context or browser has been closed');
});

it('names a wrong parameter of a call to a page as the validator of Playwright does', function (string $method, array $params, string $message): void {
    $page = opened(site().'/index.html')->page();

    /** @var array<string, mixed> $params */
    expect(static fn (): mixed => execute($page, $method, $params))->toThrow(ExpectationFailedException::class, $message);
})->with([
    'no source' => ['addInitScript', [], 'source: expected string, got undefined'],
    'no key, before the delay' => ['keyboardPress', ['delay' => '1'], 'key: expected string, got undefined'],
    'a header without a value' => ['setExtraHTTPHeaders', ['headers' => [['name' => 'a']]], 'headers[0].value: expected string, got undefined'],
    'a size without a height' => ['setViewportSize', ['viewportSize' => ['width' => 1]], 'viewportSize.height: expected integer, got undefined'],
    'an unknown load state' => ['reload', ['waitUntil' => 'ready'], 'waitUntil: expected one of (load|domcontentloaded|networkidle|commit)'],
    'a clip without a width' => ['screenshot', ['clip' => ['x' => 0, 'y' => 0]], 'clip.width: expected float, got undefined'],
    'no isNot' => ['expectScreenshot', [], 'isNot: expected boolean, got undefined'],
    'a locator without a frame' => ['expectScreenshot', ['isNot' => false, 'locator' => ['selector' => 'p']], 'locator.frame: expected guid for Frame'],
    'a clip before a type' => ['expectScreenshot', ['isNot' => false, 'clip' => [], 'type' => 'gif'], 'clip.x: expected float, got undefined'],
    'no image' => ['setDockTile', [], 'image: expected base64-encoded buffer, got undefined'],
    'an unknown storage' => ['webStorageItems', ['kind' => 'cookie'], 'kind: expected one of (local|session)'],
    'a margin that is a number' => ['pdf', ['margin' => ['top' => 1]], 'margin.top: expected string, got number'],
]);
