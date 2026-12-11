<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Limits;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

it('shows each example of the README as the file that the suite runs, in the order of a public README, with its contents, Support and the sources of the comparison', function (): void {
    $readme = (string) file_get_contents(__DIR__.'/../../README.md');
    preg_match_all('/^## (.+)$/m', $readme, $headings);
    preg_match('/^## Contents\n\n((?:.+\n)+)/m', $readme, $contents);
    // Each item starts with the link to its section; an indented line goes on with the item.
    preg_match_all('/^\d+\. \[([^]]+)\]\(#[^)]+\)/m', $contents[1] ?? '', $items);
    preg_match('/^## Support\n(.*?)^## /ms', $readme, $support);
    $head = '| | pest-plugin-browser 5.3.0 with Playwright | Laravel Dusk 8.9.0 | pest-plugin-browser-cdp | Source |';
    $comparison = readmeTable($head);
    // The other packages of the head, each with the version the comparison holds; this package
    // names none, as its version changes with each release. trim() drops the empty first cell.
    $packages = array_slice(explode(' | ', trim($head, '| ')), 0, -2);
    $unsourced = array_filter($comparison, static fn (array $row): bool => preg_match('/\]\((https:\/\/|#)/', (string) end($row)) !== 1);
    // Each PHP block of Quick start and Examples, with the test file that holds the same code. The
    // only other block there is the route of the Laravel example, which the next test checks.
    preg_match('/^## Quick start\n(.*?)^## Rules for tests\n/ms', $readme, $examples);
    preg_match_all('/^```php\n(.*?)^```$/ms', $examples[1] ?? '', $blocks);
    $route = (string) file_get_contents(__DIR__.'/routes/web.php');
    $blocks[1] = array_values(array_diff($blocks[1], [substr($route, (int) strpos($route, "\nuse ") + 1)]));
    $files = [];

    foreach (phpFilesBelow(__DIR__) as $file) {
        $files[(string) file_get_contents($file)] = $file;
    }

    // The order of public-repos.mdc: problem and benefit, installation, quick start, example, rules,
    // when to use it, comparison, reference, behavior, compatibility, support, license, author.
    expect($headings[1])->toBe([
        'Contents', 'Why this exists', 'Installation', 'Quick start', 'Examples', 'Rules for tests',
        'When to use it and when not to', 'Comparison with pest-plugin-browser and Laravel Dusk', 'Measurements',
        'Configuration', 'The API of pest-plugin-browser', 'How it works', 'Security', 'Requirements',
        'Support', 'License', 'About the author',
    ])
        ->and($items[1])->toBe(array_values(array_diff($headings[1], ['Contents'])))
        ->and($support[1] ?? '')->toContain('Found a bug? Open a pull request with a failing test; a fix is welcome but not required.')
        ->and($comparison)->not->toBeEmpty()
        ->and($unsourced)->toBe([])
        ->and($packages)->toHaveCount(2)->each->toMatch('/ \d+\.\d+\.\d+( |$)/')
        ->and((string) file_get_contents(__DIR__.'/../../phpunit.xml'))->toContain('<directory>tests/Example</directory>');

    expect($blocks[1])->toHaveCount(3);

    foreach ($blocks[1] as $block) {
        expect($block)->toStartWith("<?php\n")->toContain("\nit(")
            ->and($files)->toHaveKey($block)
            ->and($files[$block] ?? '')->toEndWith('Test.php');
    }
});

it('shows the route of the Laravel example as the lines to add to routes/web.php', function (): void {
    $route = (string) file_get_contents(__DIR__.'/routes/web.php');

    expect(readmeBlock('`use` line once: a new app already imports `Route`.'))
        ->toBe(substr($route, (int) strpos($route, "\nuse ") + 1));
});

it('stops the app of the example without Laravel and keeps the exit code of Pest, in sh, bash and zsh', function (): void {
    $directory = sys_get_temp_dir().'/cdp-readme-'.bin2hex(random_bytes(4));
    mkdir($directory.'/public', 0700, true);
    // The app writes the id of its process, so the test sees whether the block stops it.
    file_put_contents($directory.'/public/index.php', '<?php file_put_contents(__DIR__."/../pid", (string) getmypid());');
    // In place of Pest: ask the app at APP_URL until it answers, then end with the code of a run.
    $pest = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('for ($i = 0; $i < 500 && @file_get_contents(getenv("APP_URL")."/index.php") === false; $i++) { usleep(10_000); } exit(%d);');
    $results = [];
    $expected = [];

    try {
        foreach (['sh', 'bash', 'zsh'] as $shell) {
            $binary = new ExecutableFinder()->find($shell);

            if ($binary === null) {
                continue;
            }

            foreach ([0, 1] as $code) {
                if (is_file($directory.'/pid')) {
                    unlink($directory.'/pid');
                }

                $script = str_replace(['php -S', '127.0.0.1:8000', 'vendor/bin/pest'], [escapeshellarg(PHP_BINARY).' -S', closedAddress(), sprintf($pest, $code)], readmeBlock('### A test without Laravel', 'sh'));
                // With -c, sh and bash read no startup file; -f keeps zsh from reading one.
                $process = new Process([$binary, ...($shell === 'zsh' ? ['-f'] : []), '-c', $script], $directory, timeout: 30);
                $process->run();
                $pid = is_file($directory.'/pid') ? (int) file_get_contents($directory.'/pid') : 0;
                $end = microtime(true) + 5;

                while ($pid > 0 && posix_kill($pid, 0) && microtime(true) < $end) {
                    usleep(10_000);
                }

                $results[] = [$shell, $code, $process->getExitCode(), $pid > 0 && ! posix_kill($pid, 0)];
                $expected[] = [$shell, $code, $code, true];

                if ($pid > 0) {
                    posix_kill($pid, 15);
                }
            }
        }
    } finally {
        removeTree($directory);
    }

    expect($expected)->not->toBeEmpty()
        ->and($results)->toBe($expected);
});

it('shows the message of a failed assertion as the example without Laravel gets it', function (): void {
    $page = visit(site().'/products.html');
    // The picture has the timeout of the page; 2000 ms leave it room on a loaded host.
    Playwright::setTimeout(2_000);

    // The page as the example sees it when the click loads nothing.
    $message = failure(fn (): mixed => $page->assertSee('Product 6'));
    $name = (string) failureScreenshot();

    expect($message)->toBe(str_replace(
        ['http://127.0.0.1:8000', 'it_shows_more_products_after_a_click_on_Load_more'],
        [site(), $name],
        rtrim(readmeBlock('### A failed assertion', 'text')),
    ));
});

it('sets the timeout of the configuration in the README, and the flags and limits of its lines for a special case once they are uncommented', function (): void {
    $message = Limits::message();
    $requestBody = Limits::requestBody();
    $block = readmeBlock('## Configuration');

    try {
        eval($block);

        expect(Playwright::timeout())->toBe(10_000)
            ->and(Chromium::arguments())->not->toContain('--enable-unsafe-swiftshader')
            ->and(Limits::requestBody())->toBe($requestBody)
            ->and(Limits::message())->toBe($message);

        eval((string) preg_replace('/^\/\/ /m', '', $block));

        expect(Chromium::arguments())->toContain('--enable-unsafe-swiftshader', '--proxy-server=http://proxy:3128')
            ->and(Limits::requestBody())->toBe(32 * 1024 * 1024)
            ->and(Limits::message())->toBe(64 * 1024 * 1024);
    } finally {
        Limits::setMessage($message);
        Limits::setRequestBody($requestBody);
    }
});

it('quotes each error message of the README as the code writes it', function (): void {
    $sources = implode("\n", array_map(
        static fn (string $file): string => (string) file_get_contents($file),
        [...phpFilesBelow(__DIR__.'/../../src'), ...phpFilesBelow(__DIR__.'/../../vendor/sorge-it/cdp-browser-installer/src')],
    ));
    $missing = [];

    foreach (readmeTable('| Message, in part | Cause | Fix |') as [$message]) {
        foreach (explode('…', trim($message, '`')) as $part) {
            if (trim($part) !== '' && ! str_contains($sources, trim($part))) {
                $missing[] = trim($part);
            }
        }
    }

    expect($missing)->toBe([]);
});

it('fails a visit of a path without an app with the message of the README', function (): void {
    $page = opened(site().'/index.html');
    Playwright::setTimeout(1_000);

    expect(failure(fn (): mixed => visit('/dashboard')->url()))
        ->toStartWith('The path `/dashboard` needs the Laravel app of the test, and no app serves this test.')
        ->and(failure(fn (): mixed => $page->navigate('/dashboard')))
        ->toStartWith('The path `/dashboard` needs the Laravel app of the test, and no app serves this test.');
});

it('lists the built methods of the page in the text as the table of the API does, and counts none', function (): void {
    $built = array_column(array_filter(readmeTable('| Method | State |'), static fn (array $row): bool => $row[1] === 'built'), 0);
    $pageBuilt = array_map(static fn (string $method): string => '`'.substr($method, 10), array_values(array_filter($built, static fn (string $method): bool => str_starts_with($method, '`Webpage::'))));
    $readme = (string) file_get_contents(__DIR__.'/../../README.md');
    preg_match('/On `Webpage`, which takes each call on the page, these are built: (.*?)\. Every other/s', $readme, $list);

    expect(preg_split('/,\s+(?:and\s+)?|\s+and\s+/', $list[1] ?? ''))->toBe($pageBuilt)
        ->and($readme)->not->toMatch('/\b\d+ of (its|pest-plugin-browser\'s) \d+ methods/');
});
