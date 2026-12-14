<?php

declare(strict_types=1);

use Pest\Plugins\Parallel;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\OptionNotSupportedInParallelException;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Plugin;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;

it('takes --dark and --light of pest-plugin-browser', function (string $option, ColorScheme $scheme): void {
    try {
        expect((new Plugin)->handleArguments(['pest', $option, '--filter=x']))->toBe(['pest', '--filter=x'])
            ->and(Playwright::defaultColorScheme())->toBe($scheme);
    } finally {
        Playwright::setColorScheme(ColorScheme::LIGHT);
    }
})->with([
    'dark' => ['--dark', ColorScheme::DARK],
    'light' => ['--light', ColorScheme::LIGHT],
]);

it('names each other option of pest-plugin-browser as not built', function (string $option): void {
    expect(fn (): array => (new Plugin)->handleArguments(['pest', $option]))
        ->toThrow(NotImplementedException::class, 'The option `'.$option.'` is not built');
})->with(['--browser', '--debug', '--headed', '--slow-mo', '--trace']);

it('hands --dark of a run with --parallel to the workers, which take it, and keeps it from a run without', function (): void {
    $global = 'PEST_PARALLEL_GLOBAL_BROWSER_COLOR_SCHEME';
    $argv = $_SERVER['argv'];

    try {
        $_SERVER['argv'] = ['pest', '--dark'];
        (new Plugin)->handleOriginalArguments(['pest', '--dark']);
        $without = Parallel::getGlobal('BROWSER_COLOR_SCHEME');

        $_SERVER['argv'] = ['pest', '--parallel', '--dark'];
        (new Plugin)->handleOriginalArguments(['pest', '--parallel', '--dark']);
        $handed = Parallel::getGlobal('BROWSER_COLOR_SCHEME');

        // A worker gets the arguments of PHPUnit only, and the global of the run.
        $_SERVER['PARATEST'] = '1';
        (new Plugin)->handleArguments(['pest']);

        expect($without)->toBeNull()
            ->and($handed)->toBe('dark')
            ->and(Playwright::defaultColorScheme())->toBe(ColorScheme::DARK);
    } finally {
        $_SERVER['argv'] = $argv;
        unset($_SERVER['PARATEST'], $_ENV[$global]);
        Playwright::setColorScheme(ColorScheme::LIGHT);
    }
});

it('adds the filter of browser tests and closes the pages of each test at its boot', function (): void {
    [$output] = php(<<<'CODE'
        $suite = Pest\TestSuite::getInstance(getcwd(), 'tests');
        (new SorgeIt\PestPluginBrowserCdp\Plugin)->boot();
        $filters = new ReflectionProperty(Pest\Repositories\TestRepository::class, 'testCaseMethodFilters')->getValue($suite->tests);
        $uses = new ReflectionProperty(Pest\Repositories\TestRepository::class, 'uses')->getValue($suite->tests);
        // The hooks of the directory of the tests: before all, before each, after each, after all.
        [$afterEach] = $uses[$suite->rootPath.DIRECTORY_SEPARATOR.$suite->testPath][2][2];
        $contexts = new ReflectionProperty(SorgeIt\PestPluginBrowserCdp\Cdp\Worker::class, 'contexts');
        SorgeIt\PestPluginBrowserCdp\Cdp\Worker::newContext([]);
        $before = count($contexts->getValue());
        $afterEach();
        echo json_encode([array_map(get_class(...), $filters), $before, count($contexts->getValue())]);
        CODE);

    expect($output)->toBe(json_encode([[UsesBrowserTestCaseMethodFilter::class], 1, 0]));
});

it('opens the diff view with --diff, diff() or openDiff, as 5.3.0 does', function (): void {
    // `open` and `xdg-open` that note the file they get, first in the PATH.
    $bin = sys_get_temp_dir().'/cdp-open-'.bin2hex(random_bytes(6));
    $calls = $bin.'/calls';
    mkdir($bin);

    foreach (['open', 'xdg-open'] as $program) {
        file_put_contents($bin.'/'.$program, "#!/bin/sh\nprintf '%s\\n' \"\$1\" >> '".$calls."'\n");
        chmod($bin.'/'.$program, 0o755);
    }

    // Each snapshot is white; the page has a blue box.
    $white = imagecreatetruecolor(400, 300);
    imagefill($white, 0, 0, (int) imagecolorallocate($white, 255, 255, 255));
    ob_start();
    imagepng($white);
    $png = base64_encode((string) ob_get_clean());

    foreach (range(1, 6) as $call) {
        writeSnapshot($call, $png);
    }

    $page = opened(site().'/screenshot.html?plain', ['viewport' => ['width' => 400, 'height' => 300]]);
    $view = static fn (int $call): string => Screenshot::dir().'/ImageDiffView/'.basename(snapshotFile($call), '.snap').'.html';
    $setting = new ReflectionProperty(Playwright::class, 'shouldDiffOnScreenshotAssertions');
    $path = (string) getenv('PATH');
    $argv = $_SERVER['argv'];
    $states = [];

    try {
        putenv('PATH='.$bin.':'.$path);
        $states[] = Playwright::shouldShowDiffOnScreenshotAssertions();
        failure(fn (): mixed => $page->assertScreenshotMatches());

        $_SERVER['argv'] = ['pest', '--diff'];
        $arguments = (new Plugin)->handleArguments(['pest', '--diff']);
        $states[] = Playwright::shouldShowDiffOnScreenshotAssertions();
        failure(fn (): mixed => $page->assertScreenshotMatches());
        failure(fn (): mixed => $page->assertScreenshotMatches(true, false));

        $setting->setValue(null, false);
        pest()->browser()->diff();
        $states[] = Playwright::shouldShowDiffOnScreenshotAssertions();
        failure(fn (): mixed => $page->assertScreenshotMatches());

        $setting->setValue(null, false);
        failure(fn (): mixed => $page->assertScreenshotMatches(true, true));

        // Without a program to open it, the failure stays the one of the comparison.
        putenv('PATH='.$bin.'/none');
        $alone = withoutPicture(failure(fn (): mixed => $page->assertScreenshotMatches(true, true)));
    } finally {
        putenv('PATH='.$path);
        $_SERVER['argv'] = $argv;
        $setting->setValue(null, false);
        $opened = file($calls, FILE_IGNORE_NEW_LINES);
        removeTree($bin);
    }

    expect($arguments)->toBe(['pest'])
        ->and($states)->toBe([false, true, true])
        ->and($opened)->toBe([$view(2), $view(4), $view(5)])
        ->and($alone)->toBe('20000 pixels (ratio 0.17 of all image pixels) are different. The diff has been saved to [Tests/Browser/Screenshots/ImageDiffView/'.basename(snapshotFile(6), '.snap').'.html].');
});

it('refuses --diff with --parallel with the exception of 5.3.0', function (): void {
    $message = 'Showing the diff on screenshot assertions is not supported when running tests in parallel.';
    $argv = $_SERVER['argv'];

    try {
        $_SERVER['argv'] = ['pest', '--parallel', '--diff'];

        expect(static function (): void {
            (new Plugin)->handleOriginalArguments(['pest', '--parallel', '--diff']);
        })->toThrow(OptionNotSupportedInParallelException::class, $message);

        // `diff()` counts as `--diff`, as in 5.3.0.
        $_SERVER['argv'] = ['pest', '--parallel'];
        pest()->browser()->diff();

        expect(static function (): void {
            (new Plugin)->handleOriginalArguments(['pest', '--parallel']);
        })->toThrow(OptionNotSupportedInParallelException::class, $message);
    } finally {
        $_SERVER['argv'] = $argv;
        new ReflectionProperty(Playwright::class, 'shouldDiffOnScreenshotAssertions')->setValue(null, false);
    }

    // Runs of Pest, whose plugin of `--parallel` hands the run to ParaTest in `handleArguments()`:
    // one with `--diff`, one with `diff()` in `tests/Pest.php`.
    $option = pestRun(['--parallel', '--processes=2', '--diff', 'tests/Fixtures/workers/scheme']);
    $setting = pestRun(['--parallel', '--processes=2', 'tests/Fixtures/workers/scheme'], ['CDP_DIFF' => '1']);
    $option->start();
    $setting->run();
    $option->wait();

    foreach ([$option, $setting] as $run) {
        expect(plainOutput($run))->toContain($message)
            ->not->toContain('Tests:')
            ->and($run->getExitCode())->not->toBe(0);
    }
});
