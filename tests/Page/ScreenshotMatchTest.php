<?php

declare(strict_types=1);

use Pest\Plugins\Environment;
use Pest\TestSuite;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\ImageComparator;
use SorgeIt\PestPluginBrowserCdp\Support\Pixelmatch;
use SorgeIt\PestPluginBrowserCdp\Support\Png;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;

/**
 * The snapshot file as Pest names it in a message: below the root of the project.
 */
function snapshotName(int $call): string
{
    return substr(snapshotFile($call), strlen(TestSuite::getInstance()->rootPath) + 1);
}

/**
 * The fixture page in a viewport of 400 × 300 pixels, open: its pictures decode fast.
 */
function smallPage(string $query): PendingAwaitablePage
{
    return opened(site().'/screenshot.html?'.$query, ['viewport' => ['width' => 400, 'height' => 300]]);
}

/**
 * A PNG of the chunks, each as its type and data, with their CRCs.
 *
 * @param  list<array{string, string}>  $chunks
 */
function pngOf(array $chunks): string
{
    return Png::SIGNATURE.implode('', array_map(static fn (array $chunk): string => pack('N', strlen($chunk[1])).$chunk[0].$chunk[1].pack('N', crc32($chunk[0].$chunk[1])), $chunks));
}

it('stores the first picture as a snapshot of Pest, and passes for the same pixels, of the whole page or of the viewport', function (): void {
    $page = smallPage('plain&tall');

    $created = creatingSnapshots(fn (): mixed => $page->assertScreenshotMatches()->assertScreenshotMatches(false));
    $whole = (string) base64_decode((string) file_get_contents(snapshotFile(1)), true);
    $viewport = (string) base64_decode((string) file_get_contents(snapshotFile(2)), true);

    // Pest compares the bytes; the same pixels in other bytes pass the comparison of Playwright.
    $text = substr($viewport, 0, 33).pack('N', 7).'tEXtComment'.pack('N', crc32('tEXtComment')).substr($viewport, 33);
    writeSnapshot(3, base64_encode($whole));
    writeSnapshot(4, base64_encode($text));
    $page->assertScreenshotMatches()->assertScreenshotMatches(false);

    expect($created)->toBe([sprintf('Snapshot created at [%s]', snapshotName(1)), sprintf('Snapshot created at [%s]', snapshotName(2))])
        ->and(getimagesizefromstring($whole))->toMatchArray([400, 3_000])
        ->and(getimagesizefromstring($viewport))->toMatchArray([400, 300])
        ->and(Png::read($text))->toBe(Png::read($viewport))
        ->and(snapshotChanges())->toBe([])
        ->and((string) file_get_contents(snapshotFile(4)))->toBe(base64_encode($text));
});

it('compares each pair of the fixture as Playwright 1.65.1 does with the options of 5.3.0', function (): void {
    $directory = __DIR__.'/../Fixtures/screenshots';
    /** @var array{playwright: string, options: array<string, float|int>, strict: array<string, float|int>, pairs: list<array{name: string, expected: string, actual: string, options: mixed, strict: mixed}>, decoded: array<string, mixed>} $fixture */
    $fixture = json_decode((string) file_get_contents($directory.'/pairs.json'), true, flags: JSON_THROW_ON_ERROR);
    $file = static fn (string $name): string => (string) file_get_contents($directory.'/'.$name);
    $defaults = new ImageComparator;
    $strict = new ImageComparator(0.3, 0, 0.0);

    /** @return array<string, string|null> */
    $result = static function (ImageComparator $comparator, string $actual, string $expected): array {
        try {
            $failure = $comparator->compare($actual, $expected);
        } catch (UnexpectedValueException $unexpectedValueException) {
            return ['error' => $unexpectedValueException->getMessage()];
        }

        return ['message' => $failure['message'] ?? null, 'diff' => $failure === null ? null : hash('sha256', $failure['diff'])];
    };
    $results = [];
    $expected = [];

    foreach ($fixture['pairs'] as $pair) {
        $results[$pair['name']] = [
            'options' => $result($defaults, $file($pair['actual']), $file($pair['expected'])),
            'strict' => $result($strict, $file($pair['actual']), $file($pair['expected'])),
        ];
        $expected[$pair['name']] = ['options' => $pair['options'], 'strict' => $pair['strict']];
    }

    $decoded = [];

    foreach (array_keys($fixture['decoded']) as $name) {
        try {
            $image = Png::read($file($name));
            $decoded[$name] = ['width' => $image['width'], 'height' => $image['height'], 'data' => hash('sha256', $image['data'])];
        } catch (UnexpectedValueException $unexpectedValueException) {
            $decoded[$name] = ['error' => $unexpectedValueException->getMessage()];
        }
    }

    // The options of 5.3.0 that the validator of Playwright keeps, and none of the pixels.
    expect($fixture['playwright'])->toBe('1.65.1')
        ->and($fixture['options'])->toEqual(['threshold' => 0.3, 'maxDiffPixels' => 300, 'maxDiffPixelRatio' => 0.01])
        ->and($fixture['strict'])->toEqual(['threshold' => 0.3, 'maxDiffPixels' => 0, 'maxDiffPixelRatio' => 0])
        ->and(count($fixture['pairs']))->toBeGreaterThan(90)
        ->and($results)->toBe($expected)
        ->and($decoded)->toBe($fixture['decoded']);
});

it('draws the diff of a picture with more colours than it keeps greys for', function (): void {
    // 90 000 colours, one for each pixel; the last row is black in the second picture.
    $first = '';

    for ($index = 0; $index < 90_000; $index++) {
        $first .= pack('N', $index << 8 | 0xFF);
    }

    $same = substr($first, 0, -1_200);
    [$count, $diff] = Pixelmatch::compare($first, $same.str_repeat("\x00\x00\x00\xFF", 300), 300, 300, 0.3);
    $rows = implode('', array_map(static fn (string $row): string => Pixelmatch::compare($row, $row, 300, 1, 0.3)[1], str_split($same, 1_200)));

    expect(substr($diff, 0, -1_200))->toBe($rows)
        ->and(strlen($diff))->toBe(360_000)
        ->and($count)->toBeGreaterThan(0);
});

it('fails a PNG whose image data is not a zlib stream, or a comparison that does not fit into the memory_limit', function (): void {
    $small = pack('NNC5', 1, 1, 8, 6, 0, 0, 0);
    $huge = pack('NNC5', 50_000, 50_000, 8, 6, 0, 0, 0);
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', '512M');

    // The comparison checks the memory before either picture decodes.
    try {
        new ImageComparator()->compare(pngOf([['IHDR', $huge], ['IDAT', 'actual'], ['IEND', '']]), pngOf([['IHDR', $small], ['IEND', '']]));
        $memory = '';
    } catch (UnexpectedValueException $unexpectedValueException) {
        $memory = $unexpectedValueException->getMessage();
    } finally {
        ini_set('memory_limit', $limit);
    }

    expect(fn (): array => Png::read(pngOf([['IHDR', $small], ['IDAT', 'no zlib'], ['IEND', '']])))
        ->toThrow(UnexpectedValueException::class, 'The image data of the PNG is not a whole zlib stream.')
        ->and($memory)->toBe('Two PNG files of up to 50000 × 50000 pixels would take about 104920 MB of memory to compare, more than the memory_limit of 512 MB leaves.')
        ->and(Png::size('no PNG'))->toBe([0, 0, 0.0]);
});

it('fails a changed page with the message of Playwright, once two pictures in a row are equal', function (): void {
    $page = smallPage('plain');
    creatingSnapshots(fn (): mixed => $page->assertScreenshotMatches());
    $snapshot = (string) file_get_contents(snapshotFile(1));

    // The box grows, green, at each frame for 1500 ms after `load`, then turns red at 300 × 100:
    // each picture before has 20 000 pixels other than the snapshot, the stable one 30 000.
    writeSnapshot(2, $snapshot);
    $settling = smallPage('plain&settle=1500');
    $changed = failure(fn (): mixed => $settling->assertScreenshotMatches());
    $picture = failureScreenshot();

    // A snapshot that is not a PNG, as Playwright checks it first.
    writeSnapshot(3, base64_encode('GIF89a'));
    $notPng = withoutPicture(failure(fn (): mixed => $page->assertScreenshotMatches()));
    failureScreenshot();

    // A page that never stops changing, with a short timeout.
    $restless = smallPage('plain&settle');
    $start = hrtime(true);
    $unstable = failure(static function () use ($restless, $snapshot): void {
        $restless->page()->matchScreenshot(true, (string) base64_decode($snapshot, true), basename(snapshotFile(4), '.snap'), timeout: 2_000);
    });
    $elapsed = (hrtime(true) - $start) / 1e6;

    // The failure saves a picture of the page, as each failed assertion.
    expect($changed)->toBe('30000 pixels (ratio 0.25 of all image pixels) are different. The diff has been saved to [Tests/Browser/Screenshots/ImageDiffView/'.basename(snapshotFile(2), '.snap').'.html]. A screenshot of the page has been saved to [Tests/Browser/Screenshots/'.Screenshot::name().'].')
        ->and($picture)->toBe(Screenshot::name())
        ->and($settling->script('window.settled'))->toBeTrue()
        ->and($notPng)->toBe('Could not decode expected image as PNG.')
        ->and($unstable)->toBe('Failed to take two consecutive stable screenshots. The diff has been saved to [Tests/Browser/Screenshots/ImageDiffView/'.basename(snapshotFile(4), '.snap').'.html].')
        ->and($elapsed)->toBeGreaterThan(1_900)->toBeLessThan(6_000);
});

it('compares the page with the snapshot through expectScreenshot() of page(), as 5.3.0', function (): void {
    $blue = smallPage('plain')->page();
    creatingSnapshots(static function () use ($blue): void {
        $blue->expectScreenshot(true, false);
    });
    writeSnapshot(2, (string) file_get_contents(snapshotFile(1)));
    $red = smallPage('plain&color=%23ff0000')->page();

    expect(static function () use ($red): void {
        $red->expectScreenshot(true, false);
    })->toThrow(ExpectationFailedException::class, '20000 pixels (ratio 0.17 of all image pixels) are different. The diff has been saved to [Tests/Browser/Screenshots/ImageDiffView/'.basename(snapshotFile(2), '.snap').'.html].');
});

it('writes the diff view of a failed comparison and names it in the message', function (): void {
    creatingSnapshots(fn (): mixed => smallPage('plain')->assertScreenshotMatches());
    $blue = (string) file_get_contents(snapshotFile(1));
    writeSnapshot(2, $blue);
    $name = basename(snapshotFile(2), '.snap');

    $message = withoutPicture(failure(fn (): mixed => smallPage('plain&color=%23ff0000')->assertScreenshotMatches()));
    $html = (string) file_get_contents(Screenshot::dir().'/ImageDiffView/'.$name.'.html');
    preg_match_all('/<img (?:class="actual" )?alt="(\w+)" src="data:image\/png;base64,([^"]+)">/', $html, $images, PREG_SET_ORDER);
    $pictures = [];

    foreach ($images as [, $alt, $base64]) {
        $pictures[$alt] = (string) base64_decode($base64, true);
    }

    $actual = imagecreatefromstring($pictures['Actual']);
    $diff = imagecreatefromstring($pictures['Diff']);
    assert($actual instanceof GdImage && $diff instanceof GdImage);

    // The red box against the blue one: pixelmatch marks each of its pixels red, and greys the rest.
    expect($message)->toBe('20000 pixels (ratio 0.17 of all image pixels) are different. The diff has been saved to [Tests/Browser/Screenshots/ImageDiffView/'.$name.'.html].')
        ->and(array_keys($pictures))->toBe(['Diff', 'Expected', 'Actual'])
        ->and(base64_encode($pictures['Expected']))->toBe($blue)
        ->and(pixel($actual, 10, 10))->toBe('#ff0000')
        ->and([pixel($diff, 10, 10), pixel($diff, 300, 200), imagesx($diff), imagesy($diff)])->toBe(['#ff0000', '#ffffff', 400, 300])
        ->and($html)->toContain('<title>'.htmlspecialchars(Screenshot::name()).'</title>')
        ->toContain('<label for="diff">Diff</label><label for="slider">Slider</label>')
        ->toContain('<input type="range"')
        ->not->toContain('<script');
});

it('keeps the failure of the comparison when its diff view cannot be saved', function (): void {
    creatingSnapshots(fn (): mixed => smallPage('plain')->assertScreenshotMatches());
    writeSnapshot(2, (string) file_get_contents(snapshotFile(1)));
    $name = basename(snapshotFile(2), '.snap');
    $red = smallPage('plain&color=%23ff0000');
    $suite = TestSuite::getInstance();
    $root = $suite->rootPath;
    // Pest keeps the path of its snapshots; the screenshots go below the new root.
    $suite->rootPath = userDataDirectories();

    try {
        // An error handler that throws for a warning, as that of Laravel, and a directory where the
        // diff view goes.
        set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level), E_WARNING);
        mkdir(Screenshot::dir().'/ImageDiffView/'.$name.'.html', 0o755, true);
        $message = withoutPicture(failure(fn (): mixed => $red->assertScreenshotMatches(true, true)));
    } finally {
        restore_error_handler();
        $directory = $suite->rootPath.'/'.$suite->testPath;
        $suite->rootPath = $root;
        removeTree($directory);
    }

    expect($message)->toBe('20000 pixels (ratio 0.17 of all image pixels) are different. The diff view [Tests/Browser/Screenshots/ImageDiffView/'.$name.'.html] could not be written: Failed to open stream: Is a directory.');
});

it('prepares the page as 5.3.0 before the picture, and names the wait at the timeout', function (): void {
    // The box turns red when a request of 1000 ms after `load` ends: only the wait for
    // `networkidle` sees it.
    $page = smallPage('plain&fetch=1000');
    creatingSnapshots(fn (): mixed => $page->assertScreenshotMatches());
    $red = (string) base64_decode((string) file_get_contents(snapshotFile(1)), true);
    $picture = imagecreatefromstring($red);
    assert($picture instanceof GdImage);

    $animated = opened(site().'/screenshot.html');
    $animations = $animated->script('document.getAnimations().length');
    creatingSnapshots(fn (): mixed => $animated->assertScreenshotMatches(false));

    // The style of 5.3.0 stays in the page.
    expect(pixel($picture, 10, 10))->toBe('#ff0000')
        ->and($animations)->toBe(1)
        ->and($animated->script("[document.getAnimations().length, getComputedStyle(document.getElementById('box')).fontFamily, getComputedStyle(document.body).transitionProperty, document.head.lastElementChild.textContent.includes('font-family: Arial, sans-serif !important;')]"))
        ->toBe([0, 'Arial, sans-serif', 'none', true]);

    // The document stays `loading`.
    $pending = smallPage('plain&open');
    Playwright::setTimeout(2_000);

    expect(withoutPicture(failure(fn (): mixed => $pending->assertScreenshotMatches())))
        ->toBe(sprintf('The ready state `complete` did not happen within 2000 ms on %s/screenshot.html?plain&open. %s', site(), TimeoutException::RAISE));

    // The first picture fails against the snapshot after the timeout: there is no picture before.
    $blue = smallPage('plain');

    expect(static function () use ($blue, $red): void {
        $blue->page()->matchScreenshot(true, $red, 'red', timeout: 1);
    })->toThrow(TimeoutException::class, sprintf('A match with the snapshot did not happen within 1 ms on %s/screenshot.html?plain. %s', site(), TimeoutException::RAISE));
});

it('treats a missing snapshot under CI as Pest itself does', function (): void {
    $page = smallPage('plain');
    $before = Environment::name();
    /** @return array{?string, string, bool} the class and message of the failure, and whether the snapshot exists */
    $outcome = static function (int $call, Closure $match): array {
        try {
            $match();
            $failure = null;
        } catch (AssertionFailedError $assertionFailedError) {
            $failure = $assertionFailedError;
        }

        // The message of Pest names the file of the call.
        return [$failure instanceof Throwable ? $failure::class : null, str_replace(snapshotName($call), '<file>', (string) $failure?->getMessage()), is_file(snapshotFile($call))];
    };
    Environment::name(Environment::CI);

    try {
        $ours = $outcome(1, fn (): mixed => $page->assertScreenshotMatches());
        $pest = $outcome(2, static fn (): mixed => expect(base64_encode('picture'))->toMatchSnapshot());
    } finally {
        Environment::name($before);
    }

    // Each version of Pest has its own way: to fail it, or to create it.
    $created = static fn (int $call): array => $pest[2] ? [sprintf('Snapshot created at [%s]', snapshotName($call))] : [];

    expect($ours)->toBe($pest)
        ->and(snapshotChanges())->toBe([...$created(1), ...$created(2)]);
});
