<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Session;
use Pest\Browser\Support\Screenshot;
use Pest\TestSuite;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Limits;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The size of the saved picture, and the picture removed.
 *
 * @return array{int, int}
 */
function pictureSize(string $name): array
{
    $size = getimagesize(Screenshot::path($name));
    unlink(Screenshot::path($name));

    return $size === false ? [0, 0] : [$size[0], $size[1]];
}

it('saves the viewport with one pixel for each CSS pixel, on each device', function (): void {
    visit(site().'/elements.html')->screenshot(fullPage: false, filename: 'desktop');
    visit(site().'/elements.html')->on()->iPhone15()->screenshot(fullPage: false, filename: 'phone');

    expect(pictureSize('desktop'))->toBe([1728, 1117])
        ->and(pictureSize('phone'))->toBe([390, 844]);
});

it('saves the whole page by default', function (): void {
    // The page grows by a paragraph after 300 ms; the picture and the height take the same page.
    $page = visit(site().'/elements.html')->assertSee('Arrived late');
    // A red end of the page, far below the viewport: the picture holds what was never in view.
    $page->script("document.body.insertAdjacentHTML('beforeend', '<div style=\"height: 100px; background: #ff0000\"></div>')");
    $page->screenshot(filename: 'page');

    $height = $page->script('document.documentElement.scrollHeight');
    assert(is_int($height));
    $image = imagecreatefromstring((string) file_get_contents(Screenshot::path('page')));
    assert($image instanceof GdImage);

    // The body ends 8 pixels below the red block.
    expect($height)->toBeGreaterThan(3_000)
        ->and(pixel($image, 100, $height - 58))->toBe('#ff0000')
        ->and(pictureSize('page'))->toBe([1728, $height]);
});

it('names the picture after the test when no name is given', function (): void {
    visit(site().'/index.html')->screenshot(fullPage: false);
    $name = Screenshot::name();

    expect(Screenshot::path($name))->toBe(realpath(__DIR__.'/../Browser/Screenshots/'.$name.'.png'))
        ->and(pictureSize($name))->toBe([1728, 1117]);
});

it('takes a finite animation at its end and an infinite one at its start, then lets the page go on', function (): void {
    $page = visit(site().'/animated.html')->screenshot(fullPage: false, filename: 'animated');
    $image = imagecreatefromstring((string) file_get_contents(Screenshot::path('animated')));
    unlink(Screenshot::path('animated'));
    assert($image instanceof GdImage);

    expect(pixel($image, 50, 50))->toBe('#0000ff')
        ->and(pixel($image, 50, 150))->toBe('#00ff00')
        ->and($page->script("[document.getElementById('__cdp_screenshot'), document.getAnimations().map(a => a.playState)]"))
        ->toBe([null, ['finished', 'running']]);
});

it('fails with the error of the picture when the cleanup after it fails too', function (): void {
    $page = visit(site().'/animated.html')->page();
    Playwright::setTimeout(1_000);
    // The style that the preparation of the picture adds blocks the page for good, in the task
    // after the preparation answered: the wait for the fonts and the cleanup both get no answer.
    $page->evaluate('new MutationObserver(() => setTimeout(() => { for (;;); }, 0)).observe(document.documentElement, { childList: true })');

    expect(fn (): string => $page->screenshot(true, 'cleanup-fails'))
        ->toThrow(TimeoutException::class, sprintf('The browser did not respond to Runtime.evaluate within 1000 ms on %s/animated.html.', site()));
});

it('fails a picture when the browser gives no layout metrics for it, as a Chromium before 92 does', function (): void {
    $page = visit(site().'/index.html')->page();
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call): array {
        if (($call['method'] ?? null) === 'Page.getLayoutMetrics' && is_array($message['result'] ?? null)) {
            unset($message['result']['cssVisualViewport']);
        }

        return $message;
    });

    try {
        expect(fn (): string => $page->screenshot())->toThrow(BrowserException::class, 'The browser gave no layout metrics for '.site().'/index.html.');
    } finally {
        $restore();
    }
});

it('names a picture whose directory or file it cannot make', function (): void {
    if (! is_dir(Screenshot::dir())) {
        mkdir(Screenshot::dir(), 0o755, true);
    }

    // A file where the directory goes, and a directory where the file goes.
    touch(Screenshot::dir().'/a-file');
    mkdir(Screenshot::path('a-directory'));
    set_error_handler(static fn (): bool => true);

    try {
        expect(fn (): string => Screenshot::save(base64_encode('png'), 'a-file/picture'))
            ->toThrow(BrowserException::class, 'The directory of '.Screenshot::path('a-file/picture').' could not be created.')
            ->and(fn (): string => Screenshot::save(base64_encode('png'), 'a-directory'))
            ->toThrow(BrowserException::class, 'The screenshot '.Screenshot::path('a-directory').' could not be written.');
    } finally {
        restore_error_handler();
        unlink(Screenshot::dir().'/a-file');
        rmdir(Screenshot::path('a-directory'));
    }
});

it('removes the screenshots of the run before, and keeps a directory of the user inside', function (): void {
    $suite = TestSuite::getInstance();
    $root = $suite->rootPath;
    $suite->rootPath = userDataDirectories();

    try {
        mkdir(Screenshot::dir().'/Sliders', 0o755, true);
        mkdir(Screenshot::dir().'/ImageDiffView');
        mkdir(Screenshot::dir().'/mine');
        touch(Screenshot::dir().'/before.png');
        touch(Screenshot::dir().'/Sliders/before.png');
        touch(Screenshot::dir().'/ImageDiffView/before.html');

        Screenshot::cleanup();

        expect(entries(Screenshot::dir()))->toBe(['mine']);
    } finally {
        $directory = $suite->rootPath.'/'.$suite->testPath;
        $suite->rootPath = $root;
        removeTree($directory);
    }
});

it('fails a picture over the message limit at once, names the limit, and leaves the page as it was', function (): void {
    $page = visit(site().'/animated.html');
    // Noise does not compress: the PNG of 1000 × 1000 pixels has some megabytes.
    $page->script("const canvas = document.createElement('canvas'); canvas.width = canvas.height = 1000; const context = canvas.getContext('2d'); const image = context.createImageData(1000, 1000); for (let i = 0; i < image.data.length; i++) image.data[i] = (Math.random() * 256) | 0; context.putImageData(image, 0, 0); document.body.prepend(canvas);");
    Limits::setMessage(1 << 20);
    $start = hrtime(true);

    try {
        $message = failure(fn (): mixed => $page->screenshot(filename: 'noise'));
    } finally {
        Limits::setMessage(16 << 20);
    }

    expect($message)->toStartWith('Page.captureScreenshot failed: ')
        ->toContain('is larger than 1048576 bytes, the limit of '.Limits::class.'::setMessage().')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(3_500)
        ->and(is_file(Screenshot::path('noise')))->toBeFalse()
        ->and($page->script("[document.getElementById('__cdp_screenshot'), document.getAnimations().map(a => a.playState)]"))
        ->toBe([null, ['finished', 'running']]);
});

it('saves a picture of one element in device pixels, and fails at once for a selector without a match', function (): void {
    $picture = static function (string $name): GdImage {
        $image = imagecreatefromstring((string) file_get_contents(Screenshot::path($name)));
        unlink(Screenshot::path($name));
        assert($image instanceof GdImage);

        return $image;
    };
    /** @return array{int, int} */
    $size = static fn (GdImage $image): array => [imagesx($image), imagesy($image)];
    $page = opened(site().'/screenshot.html?show=1000&move=1500');

    // `#late` shows after 1000 ms; `#moving` moves for 1500 ms; `#deep` is in the viewport, below
    // the end of a box that scrolls; `#wide` is wider than the viewport, `#end` far below it. The
    // scale factor is 2.
    $page->screenshotElement('#late', 'late')
        ->screenshotElement('#moving')
        ->screenshotElement('#box', 'box')
        ->screenshotElement('#deep', 'deep')
        ->screenshotElement('#wide', 'wide')
        ->screenshotElement('#end', 'end')
        ->screenshotElement('#animated', 'animated');

    $late = $picture('late');
    $moving = $picture(Screenshot::name());
    $box = $picture('box');
    $wide = $picture('wide');
    $end = $picture('end');
    $deep = $picture('deep');
    $animated = $picture('animated');
    // The animations run: the finite one from red to blue over 60 s is still near its start.
    $red = (imagecolorat($animated, 40, 40) >> 16) & 0xFF;

    expect([$size($late), pixel($late, 0, 0), pixel($late, 99, 59)])->toBe([[100, 60], '#ff0000', '#ff0000'])
        ->and([$size($moving), pixel($moving, 20, 20), $page->script('window.moved')])->toBe([[40, 40], '#000000', true])
        ->and([$size($box), pixel($box, 0, 0), pixel($box, 399, 199)])->toBe([[400, 200], '#0000ff', '#0000ff'])
        ->and([$size($wide), pixel($wide, 5_999, 19)])->toBe([[6_000, 20], '#00ff00'])
        ->and([$size($end), pixel($end, 0, 0), pixel($end, 127, 63)])->toBe([[128, 64], '#ff00ff', '#ff00ff'])
        ->and([$size($deep), pixel($deep, 0, 0), pixel($deep, 95, 47)])->toBe([[96, 48], '#00ffff', '#00ffff'])
        ->and($size($animated))->toBe([80, 80])
        ->and($red)->toBeGreaterThan(200)
        ->and($page->script("document.getElementById('__cdp_screenshot')"))->toBeNull();

    // A smooth scroll of the page would move the element during the picture.
    $smooth = opened(site().'/screenshot.html?smooth');
    $smooth->screenshotElement('#end', 'smooth');

    $scrolled = $picture('smooth');

    expect([$size($scrolled), pixel($scrolled, 0, 0), pixel($scrolled, 127, 63)])->toBe([[128, 64], '#ff00ff', '#ff00ff'])
        ->and($smooth->script('getComputedStyle(document.documentElement).scrollBehavior'))->toBe('smooth');

    // A selector without a match fails at once, not at the timeout; the other failures repeat.
    Playwright::setTimeout(3_000);
    $start = hrtime(true);

    expect(fn (): mixed => $page->screenshotElement('#missing'))
        ->toThrow(RuntimeException::class, sprintf('Element not found: no element matches the selector `#missing` on %s/screenshot.html?show=1000&move=1500.', site()))
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_000);

    Playwright::setTimeout(1_000);

    expect(withoutPicture(failure(fn (): mixed => $page->screenshotElement('.twice'))))
        ->toBe(sprintf('The selector `.twice` matches 2 elements on %s/screenshot.html?show=1000&move=1500; a strict locator needs one.', site()))
        ->and(withoutPicture(failure(fn (): mixed => $page->screenshotElement('#contents'))))
        ->toBe(sprintf('The screenshot of `#contents` on %s/screenshot.html?show=1000&move=1500 failed: Node is either not visible or not an HTMLElement.', site()));
});

it('gives a picture of the element of a locator, whose masks cover a highlight and end it', function (): void {
    $page = opened(site().'/screenshot.html?plain');
    $box = $page->page()->locator('#box');
    $colour = static function (string $picture): string {
        $image = imagecreatefromstring((string) base64_decode($picture, true));
        assert($image instanceof GdImage);

        return pixel($image, 200, 100);
    };
    $plain = $colour($box->screenshot());
    $box->highlight();
    $masked = $colour($box->screenshot(['mask' => [['frame' => ['guid' => $box->page()], 'selector' => '#box']]]));

    expect([$plain, $masked])->toBe(['#0000ff', '#ff00ff'])
        ->and($page->script("document.querySelectorAll('x-pw-glass').length"))->toBe(0)
        ->and(fn (): string => $page->page()->locator('.twice')->screenshot())->toThrow(BrowserException::class, 'The selector `.twice` matches 2 elements');
});

it('shows a box with the selector over each element, also over one that comes or moves later', function (): void {
    $page = opened(site().'/screenshot.html?plain');
    $page->script("document.body.style.background = '#000000'; document.getElementById('box').style.background = '#000000'");
    $page->page()->locator('.fresh')->highlight();
    $page->page()->locator('#box')->highlight();
    $page->page()->locator('#box')->highlight();
    /** @return array{int, int, int} */
    $colour = static function (int $x, int $y) use ($page): array {
        $image = imagecreatefromstring((string) base64_decode($page->page()->picture(false), true));
        assert($image instanceof GdImage);
        $colour = imagecolorat($image, $x, $y);

        return [($colour >> 16) & 0xFF, ($colour >> 8) & 0xFF, $colour & 0xFF];
    };

    // `#6fa8dc7f` over black, and the white tooltip 5 pixels under the box.
    expect($colour(100, 50))->toBe([55, 84, 110])
        ->and($colour(20, 108))->toBe([255, 255, 255])
        ->and($page->script("document.querySelectorAll('x-pw-glass').length"))->toBe(2);

    $page->script("document.getElementById('box').style.marginTop = '300px'; document.body.insertAdjacentHTML('beforeend', '<div class=\"fresh\" style=\"display: block; height: 50px\"></div><div class=\"fresh\" style=\"display: block; height: 50px\"></div>')");

    // Several matches of a selector have another colour, `#f6b26b7f`.
    expect(within(5, fn (): bool => $colour(100, 350) === [55, 84, 110]))->toBeTrue()
        ->and($colour(100, 50))->toBe([0, 0, 0])
        ->and($colour(1_000, 410))->toBe([123, 89, 53]);
});

it('takes an element in a frame of another site and in a frame below the viewport, and skips a frame that fails its preparation', function (): void {
    $page = framesPage();
    $sessions = array_map(static fn (Session $session): string => $session->getSessionId(), $page->page()->frames()->sessions());
    $block = static function (AwaitableWebpage $frame, string $name): void {
        // A block at whole pixels of the frame: the picture has its edges.
        $frame->script("document.body.insertAdjacentHTML('afterbegin', '<div id=\"block\" style=\"width: 60px; height: 30px; background: #33cc33\"></div>')");
        $frame->screenshotElement('#block', $name);
    };
    $page->withinFrame('#cross', static function (AwaitableWebpage $frame) use ($block): void {
        $block($frame, 'target');
    });
    // The frame of the same site far below the viewport: the protocol scrolls the page to it.
    $page->script("document.getElementById('same').style.marginTop = '2000px'");
    $page->withinFrame('#same', static function (AwaitableWebpage $frame) use ($block): void {
        $block($frame, 'below');
    });
    $target = imagecreatefromstring((string) file_get_contents(Screenshot::path('target')));
    $below = imagecreatefromstring((string) file_get_contents(Screenshot::path('below')));
    assert($target instanceof GdImage && $below instanceof GdImage);

    // The frame of the other site fails each call, as one that the page removes.
    $failed = 0;
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use ($sessions, &$failed): array {
        if (! in_array($call['sessionId'] ?? null, $sessions, true)) {
            return $message;
        }

        $failed++;

        return ['id' => $message['id'], 'sessionId' => $message['sessionId'], 'error' => ['code' => -32000, 'message' => 'Frame was detached']];
    });

    try {
        $page->screenshotElement('#plain', 'plain');
    } finally {
        $restore();
    }

    // The scale factor of the page is 1.
    expect([pixel($target, 0, 0), pixel($target, 59, 29)])->toBe(['#33cc33', '#33cc33'])
        ->and(pictureSize('target'))->toBe([60, 30])
        ->and([pixel($below, 0, 0), pixel($below, 59, 29)])->toBe(['#33cc33', '#33cc33'])
        ->and(pictureSize('below'))->toBe([60, 30])
        ->and($page->script('scrollY'))->toBeGreaterThan(1_000)
        ->and($failed)->toBeGreaterThan(0)
        ->and(is_file(Screenshot::path('plain')))->toBeTrue();

    unlink(Screenshot::path('plain'));
});

it('waits for the fonts of the main frame only, as Playwright, not for those of the frames inside it', function (): void {
    $page = framesPage();

    // A font of each frame inside the page loads for 6 s, longer than the timeout of each call.
    foreach (['#same', '#cross'] as $selector) {
        $page->withinFrame($selector, static function (AwaitableWebpage $frame): void {
            $frame->script("const face = new FontFace('late', 'url(/hang.php?ms=6000)'); document.fonts.add(face); face.load(); undefined");
        });
    }

    $start = hrtime(true);
    $page->screenshot(filename: 'fonts');
    $elapsed = (hrtime(true) - $start) / 1e6;

    expect($elapsed)->toBeLessThan(2_000)
        ->and(is_file(Screenshot::path('fonts')))->toBeTrue()
        ->and($page->script("document.getElementById('__cdp_screenshot')"))->toBeNull();

    unlink(Screenshot::path('fonts'));
});

it('makes the world of a frame again when the one it knew is gone, and skips a frame whose preparation throws', function (): void {
    $page = framesPage();
    // The preparation in the frame finds no root element to add its style to.
    $page->withinFrame('#same', static function (AwaitableWebpage $frame): void {
        $frame->script('document.documentElement.remove()');
    });
    $main = (fn (): Frame => $this->frame)->call($page->page());
    // As when a new document came after the world was made.
    (function (): void {
        $this->isolatedWorld = 999_999;
    })->call($main);

    $page->screenshot(filename: 'worlds');

    expect(is_file(Screenshot::path('worlds')))->toBeTrue()
        ->and((fn (): ?int => $this->isolatedWorld)->call($main))->not->toBe(999_999)
        ->and($page->script("document.getElementById('__cdp_screenshot')"))->toBeNull();

    unlink(Screenshot::path('worlds'));
});

it('waits again for an element that is gone or has no box at its scroll, and fails no picture for a failed release or cleanup', function (): void {
    $page = opened(site().'/screenshot.html?plain');
    /** @var array<string, int> $forged */
    $forged = [];
    // Once each: the element is gone at its handle, then at its scroll, then without a box, then
    // with its document and with its frame.
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use (&$forged): array {
        $method = $call['method'] ?? null;
        $expression = data_get($call, 'params.expression');
        $expression = is_string($expression) ? $expression : '';

        $kind = match (true) {
            str_contains($expression, '__cdpFrameOwners?.[0]') && ! isset($forged['handle']) => 'handle',
            $method === 'DOM.scrollIntoViewIfNeeded' && ! isset($forged['detached']) => 'detached',
            $method === 'DOM.scrollIntoViewIfNeeded' && ! isset($forged['layout']) => 'layout',
            $method === 'DOM.scrollIntoViewIfNeeded' && ! isset($forged['left']) => 'left',
            $method === 'DOM.scrollIntoViewIfNeeded' && ! isset($forged['frame']) => 'frame',
            $method === 'Runtime.releaseObjectGroup' => 'release',
            str_contains($expression, '__cdpScreenshotCleanup?.()') => 'cleanup',
            default => null,
        };

        if ($kind === null) {
            return $message;
        }

        $forged[$kind] = ($forged[$kind] ?? 0) + 1;
        $head = array_intersect_key($message, ['id' => true, 'sessionId' => true]);

        return match ($kind) {
            'handle' => [...$head, 'result' => ['result' => ['type' => 'undefined']]],
            'detached' => [...$head, 'error' => ['code' => -32000, 'message' => 'Node is detached from document']],
            'layout' => [...$head, 'error' => ['code' => -32000, 'message' => 'Node does not have a layout object']],
            'left' => [...$head, 'error' => ['code' => -32000, 'message' => 'Could not find object with given id']],
            'frame' => [...$head, 'error' => ['code' => -32000, 'message' => 'Frame with the given id was not found.']],
            default => [...$head, 'error' => ['code' => -32000, 'message' => 'Forged by the test']],
        };
    });

    try {
        $page->screenshotElement('#box', 'retried');
    } finally {
        $restore();
    }

    // Another error of the scroll fails the picture.
    Playwright::setTimeout(1_000);
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'DOM.scrollIntoViewIfNeeded'
        ? [...array_intersect_key($message, ['id' => true, 'sessionId' => true]), 'error' => ['code' => -32000, 'message' => 'Forged by the test']]
        : $message);

    try {
        $failure = withoutPicture(failure(fn (): mixed => $page->screenshotElement('#box', 'failed')));
    } finally {
        $restore();
    }

    expect($forged)->toBe(['handle' => 1, 'release' => 6, 'detached' => 1, 'layout' => 1, 'left' => 1, 'frame' => 1, 'cleanup' => 1])
        ->and(pictureSize('retried'))->toBe([400, 200])
        ->and($failure)->toContain('DOM.scrollIntoViewIfNeeded failed: -32000 - Forged by the test');
});

it('takes the size of the window for a page without a viewport, as Playwright does', function (): void {
    $page = Worker::newContext(['noDefaultViewport' => true])->newPage()->goto(site().'/index.html');
    $size = getimagesizefromstring((string) base64_decode($page->picture(false), true));
    assert($size !== false);

    expect([$size[0], $size[1]])->toBe($page->evaluate('[innerWidth, innerHeight]'));
});
