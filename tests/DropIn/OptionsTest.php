<?php

declare(strict_types=1);

use Pest\Plugins\Parallel;
use SorgeIt\PestPluginBrowserCdp\Configuration;
use SorgeIt\PestPluginBrowserCdp\Enums\BrowserType;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserNotSupportedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\OptionNotSupportedInParallelException;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Playwright\BrowserFactory;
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

it('hands --dark of a run with --parallel to the workers, which take it, and keeps it from a run without', function (): void {
    $global = 'PEST_PARALLEL_GLOBAL_BROWSER_ARGUMENTS';
    $argv = $_SERVER['argv'];

    try {
        $_SERVER['argv'] = ['pest', '--dark'];
        (new Plugin)->handleOriginalArguments(['pest', '--dark']);
        $without = Parallel::getGlobal('BROWSER_ARGUMENTS');

        $_SERVER['argv'] = ['pest', '--parallel', '--dark'];
        (new Plugin)->handleOriginalArguments(['pest', '--parallel', '--dark']);
        $handed = Parallel::getGlobal('BROWSER_ARGUMENTS');

        // A worker gets the arguments of PHPUnit only, and the global of the run.
        $_SERVER['PARATEST'] = '1';
        (new Plugin)->handleArguments(['pest']);

        expect($without)->toBeNull()
            ->and($handed)->toBe('["--dark"]')
            ->and(Playwright::defaultColorScheme())->toBe(ColorScheme::DARK);
    } finally {
        $_SERVER['argv'] = $argv;
        unset($_SERVER['PARATEST'], $_ENV[$global]);
        Playwright::setColorScheme(ColorScheme::LIGHT);
    }
});

it('hands --trace of a run with --parallel to the workers', function (): void {
    $argv = $_SERVER['argv'];

    try {
        $_SERVER['argv'] = ['pest', '--parallel', '--trace', '--dark'];
        (new Plugin)->handleOriginalArguments(['pest', '--parallel', '--trace', '--dark']);
        $handed = Parallel::getGlobal('BROWSER_ARGUMENTS');

        // A worker gets the arguments of PHPUnit only, and the global of the run.
        $_SERVER['PARATEST'] = '1';
        $arguments = (new Plugin)->handleArguments(['pest', '--filter=x']);
        $traces = [Playwright::shouldTrace(), Playwright::shouldOpenTraces()];
    } finally {
        $_SERVER['argv'] = $argv;
        unset($_SERVER['PARATEST'], $_ENV['PEST_PARALLEL_GLOBAL_BROWSER_ARGUMENTS']);
        Playwright::setColorScheme(ColorScheme::LIGHT);
        new ReflectionProperty(Playwright::class, 'shouldTrace')->setValue(null, false);
    }

    // A run of Pest: the worker of the failed test saves its trace and names it in the failure;
    // the run names it once all workers have ended.
    $trace = 'tests/Browser/Traces/it_fails_with_a_trace.zip';
    $run = traceRun(['--parallel', '--processes=2', '--trace']);

    expect($handed)->toBe('["--trace","--dark"]')
        ->and($arguments)->toBe(['pest', '--filter=x'])
        ->and($traces)->toBe([true, true])
        ->and($run['output'])->toContain('Tests:    1 failed, 1 passed')
        ->toContain(' A trace of the test has been saved to ['.$trace.'], view it on https://trace.playwright.dev')
        ->toContain('Opening https://trace.playwright.dev for the trace of the failed test.')
        ->and($run['traces'])->toBe([$trace])
        ->and($run['opened'])->toBe(['https://trace.playwright.dev']);
});

it('takes --browser chrome, and refuses another browser and a missing value with the BrowserNotSupportedException of 5.3.0', function (): void {
    $unsupported = 'The specified browser type is not supported. Supported types are: chrome';
    $refusals = [];

    foreach ([
        static fn (): array => (new Plugin)->handleArguments(['pest', '--browser', 'firefox']),
        static fn (): array => (new Plugin)->handleArguments(['pest', '--browser', 'safari']),
        static fn (): array => (new Plugin)->handleArguments(['pest', '--browser', 'webkit']),
        static fn (): array => (new Plugin)->handleArguments(['pest', '--browser']),
        static function (): void {
            Playwright::setDefaultBrowserType(BrowserType::FIREFOX);
        },
        static fn (): mixed => Playwright::browser(BrowserType::SAFARI),
    ] as $call) {
        try {
            $call();
            $refusals[] = null;
        } catch (BrowserNotSupportedException $browserNotSupportedException) {
            $refusals[] = $browserNotSupportedException->getMessage();
        }
    }

    expect((new Plugin)->handleArguments(['pest', '--browser', 'chrome', '--filter=x']))->toBe(['pest', '--filter=x'])
        ->and(pest()->browser()->inChrome())->toBeInstanceOf(Configuration::class)
        ->and(Playwright::defaultBrowserType())->toBe(BrowserType::CHROME)
        ->and(Playwright::browser(BrowserType::CHROME))->toBeInstanceOf(BrowserFactory::class)
        ->toBe(Playwright::browser(BrowserType::CHROME))
        ->and($refusals)->toBe([
            $unsupported,
            $unsupported,
            $unsupported,
            'The "--browser" argument requires a value. Usage: --browser <browser-type> (e.g., chrome).',
            $unsupported,
            $unsupported,
        ])
        ->and(Playwright::defaultBrowserType())->toBe(BrowserType::CHROME)
        ->and(array_map(static fn (BrowserType $type): string => $type->toPlaywrightName(), BrowserType::cases()))->toBe(['chromium', 'firefox', 'webkit'])
        ->and(new BrowserNotSupportedException('x'))->toBeInstanceOf(RuntimeException::class)
        ->and(new ReflectionClass(BrowserNotSupportedException::class)->isFinal())->toBeTrue();
});

it('refuses --headed, --debug and --slow-mo with --parallel, and hands --browser to the workers, as 5.3.0', function (): void {
    $headed = 'Running tests in headed mode is not supported when running tests in parallel.';
    $debug = 'Debugging assertions is not supported when running tests in parallel.';
    $slow = 'Running tests in slow motion is not supported when running tests in parallel.';
    $argv = $_SERVER['argv'];
    $refused = static function (string ...$arguments): ?string {
        $_SERVER['argv'] = array_values($arguments);

        try {
            (new Plugin)->handleOriginalArguments(array_values($arguments));
        } catch (OptionNotSupportedInParallelException $optionNotSupportedInParallelException) {
            return $optionNotSupportedInParallelException->getMessage();
        }

        return null;
    };

    try {
        $options = [
            $refused('pest', '--parallel', '--headed'),
            $refused('pest', '--parallel', '--debug'),
            $refused('pest', '--parallel', '--slow-mo'),
            $refused('pest', '--parallel', '--slow-mo', '250'),
            $refused('pest', '--parallel', '--slow-mo=250'),
            // 5.3.0 checks them in this order; the first one names the run.
            $refused('pest', '--parallel', '--slow-mo', '--debug', '--headed'),
            // `--slow-mo 0` turns slow motion off, so the run may go on, with `--browser` for the workers.
            $refused('pest', '--parallel', '--slow-mo', '0', '--browser', 'chrome', '--dark'),
        ];
        $handed = Parallel::getGlobal('BROWSER_ARGUMENTS');

        // The settings of `tests/Pest.php` count as the options, as in 5.3.0.
        Playwright::setSlowMo(100);
        $settings = [$refused('pest', '--parallel')];
        Playwright::setShouldDebugAssertions();
        $settings[] = $refused('pest', '--parallel');
        Playwright::headed();
        $settings[] = $refused('pest', '--parallel');
    } finally {
        $_SERVER['argv'] = $argv;
        unset($_ENV['PEST_PARALLEL_GLOBAL_BROWSER_ARGUMENTS']);
        new ReflectionProperty(Playwright::class, 'headless')->setValue(null, true);
        new ReflectionProperty(Playwright::class, 'shouldDebugAssertions')->setValue(null, false);
        Playwright::setSlowMo(0);
    }

    expect($options)->toBe([$headed, $debug, $slow, $slow, $slow, $headed, null])
        ->and($handed)->toBe('["--browser","chrome","--dark"]')
        ->and($settings)->toBe([$slow, $debug, $headed]);

    // Runs of Pest: the workers take `--browser chrome` and refuse `--browser firefox`, which
    // only they read; a run with `--headed` ends before its tests.
    $chrome = pestRun(['--parallel', '--processes=2', '--browser', 'chrome', '--dark', 'tests/Fixtures/workers/scheme']);
    $firefox = pestRun(['--parallel', '--processes=2', '--browser', 'firefox', 'tests/Fixtures/workers/scheme']);
    $window = pestRun(['--parallel', '--processes=2', '--headed', 'tests/Fixtures/workers/scheme']);
    $chrome->start();
    $firefox->start();
    $window->run();
    $chrome->wait();
    $firefox->wait();

    expect(plainOutput($chrome))->toContain('Tests:    2 passed')
        ->and($chrome->getExitCode())->toBe(0, plainOutput($chrome))
        ->and(plainOutput($firefox))->toContain('The specified browser type is not supported. Supported types are: chrome')
        ->and($firefox->getExitCode())->not->toBe(0)
        ->and(plainOutput($window))->toContain($headed)
        ->not->toContain('Tests:')
        ->and($window->getExitCode())->not->toBe(0);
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
