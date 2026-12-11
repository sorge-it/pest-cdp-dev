<?php

declare(strict_types=1);

use Pest\Plugins\Parallel;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Plugin;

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
})->with(['--browser', '--debug', '--diff', '--headed', '--slow-mo', '--trace']);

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
