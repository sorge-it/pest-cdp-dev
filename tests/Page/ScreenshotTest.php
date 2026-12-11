<?php

declare(strict_types=1);

use Pest\Browser\Support\Screenshot;
use Pest\TestSuite;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Limits;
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

/**
 * The colour of a pixel as `#rrggbb`.
 */
function pixel(GdImage $image, int $x, int $y): string
{
    return sprintf('#%06x', imagecolorat($image, $x, $y) & 0xFFFFFF);
}

it('saves the viewport with one pixel for each CSS pixel, on each device', function (): void {
    visit(site().'/elements.html')->screenshot(fullPage: false, filename: 'desktop');
    visit(site().'/elements.html')->on()->iPhone15()->screenshot(fullPage: false, filename: 'phone');

    expect(pictureSize('desktop'))->toBe([1728, 1117])
        ->and(pictureSize('phone'))->toBe([390, 844]);
});

it('saves the whole page by default', function (): void {
    // The page grows by a paragraph after 300 ms; the picture and the height take the same page.
    $page = visit(site().'/elements.html')->waitForText('Arrived late');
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
    // after the preparation answered: the picture and the cleanup after it both get no answer.
    $page->evaluate('new MutationObserver(() => setTimeout(() => { for (;;); }, 0)).observe(document.documentElement, { childList: true })');

    expect(fn (): string => $page->screenshot(true, 'cleanup-fails'))->toThrow(TimeoutException::class, 'Page.');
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
        mkdir(Screenshot::dir().'/mine');
        touch(Screenshot::dir().'/before.png');
        touch(Screenshot::dir().'/Sliders/before.png');

        Screenshot::cleanup();

        // There is no directory ImageDiffView, which leaves nothing to remove.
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
