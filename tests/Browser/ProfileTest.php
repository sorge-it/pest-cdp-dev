<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Profiles\Flag;
use SorgeIt\PestPluginBrowserCdp\Profiles\Minimal;
use SorgeIt\PestPluginBrowserCdp\Profiles\Profile;
use SorgeIt\PestPluginBrowserCdp\Profiles\Switches;
use Symfony\Component\Process\Process;

/**
 * The arguments of the browser process of the profile. `ps`, not `Browser.getBrowserCommandLine`:
 * Chrome answers that only with `--enable-automation`.
 *
 * @return list<string>
 */
function commandLine(): array
{
    $chrome = Chrome::start(Worker::binary(), 30_000, userDataDirectories());

    try {
        $ps = new Process(['ps', '-ww', '-o', 'args=', '-p', (string) $chrome->pid()]);
        $ps->mustRun();

        return explode(' ', trim($ps->getOutput()));
    } finally {
        $chrome->close();
    }
}

/**
 * @param  list<Flag>  $flags
 */
function profileOf(array $flags): Profile
{
    return new readonly class($flags) implements Profile
    {
        /**
         * @param  list<Flag>  $flags
         */
        public function __construct(private array $flags) {}

        public function flags(): array
        {
            return $this->flags;
        }
    };
}

/**
 * The table of a profile in the README: one row for each flag.
 */
function profileTable(Profile $profile): string
{
    $rows = array_map(static fn (Flag $flag): string => sprintf('| `%s` | %s | %s | %s |', $flag->argument, $flag->does, $flag->why, $flag->source), $profile->flags());

    return implode("\n", ['| Flag | Does | Why | Source |', '|---|---|---|---|', ...$rows]);
}

/**
 * The README section of the flags, up to the next section.
 */
function flagsSection(): string
{
    preg_match('/^### The flags of the browser\n(.*?)^### /ms', (string) file_get_contents(__DIR__.'/../../README.md'), $section);

    return $section[1] ?? '';
}

/**
 * The rows of the README table of the differences from Playwright, each as its three cells.
 *
 * @return list<list<string>>
 */
function differences(): array
{
    return readmeTable("| Difference | Why | Playwright's way costs |", flagsSection());
}

it('starts the browser with each flag of Minimal', function (): void {
    $profile = new Minimal;
    Chromium::useProfile($profile);
    $flags = array_map(static fn (Flag $flag): string => $flag->argument, $profile->flags());

    expect(Chromium::arguments())->toBe($flags)
        ->and(commandLine())->toContain(...$flags);
});

it('gives each flag of Minimal what it does, why it is there and its source, once', function (): void {
    $profile = new Minimal;
    $names = array_map(static fn (Flag $flag): string => $flag->name(), $profile->flags());

    expect($names)->toBe(array_values(array_unique($names)));

    foreach ($profile->flags() as $flag) {
        expect([$flag->does, $flag->why, $flag->source])->each->not->toBe('');
    }
});

it('names a flag that has no entry of what it does', function (): void {
    expect(fn (): Flag => Switches::flag('--no-such-switch', 'A test.'))
        ->toThrow(InvalidArgumentException::class, 'The flag `--no-such-switch` has no entry.');
});

it('starts the browser with a profile of the user, whose flags need no context', function (): void {
    Chromium::useProfile(profileOf([new Flag('--headless'), new Flag('--lang=de-DE'), new Flag('--no-sandbox')]));

    expect(commandLine())->toContain('--lang=de-DE')
        ->not->toContain('--hide-scrollbars');
});

it('adds a flag after the profile, and one of the same name takes the place of the flag there', function (): void {
    Chromium::addArguments('--lang=de-DE', '--force-color-profile=display-p3-d65');

    $arguments = Chromium::arguments();

    expect(array_slice($arguments, -2))->toBe(['--lang=de-DE', '--force-color-profile=display-p3-d65'])
        ->and($arguments)->not->toContain('--force-color-profile=srgb')
        ->and(commandLine())->toContain('--lang=de-DE', '--force-color-profile=display-p3-d65');
});

it('removes a flag by its name, or with its value only that one', function (): void {
    Chromium::removeArguments('--no-sandbox', '--force-color-profile=display-p3-d65', '--hide-scrollbars=no');
    Chromium::removeArguments('--password-store=basic');

    $arguments = Chromium::arguments();

    // One check each: `not->toContain()` of two passes when only one of them is missing.
    expect($arguments)->not->toContain('--no-sandbox')
        ->and($arguments)->not->toContain('--password-store=basic')
        ->and($arguments)->toContain('--force-color-profile=srgb', '--hide-scrollbars');
});

it('takes the last call when a flag is added and removed', function (): void {
    Chromium::addArguments('--lang=de-DE');
    Chromium::removeArguments('--lang');

    expect(Chromium::arguments())->not->toContain('--lang=de-DE');

    Chromium::removeArguments('--hide-scrollbars');
    Chromium::addArguments('--hide-scrollbars');

    expect(Chromium::arguments())->toContain('--hide-scrollbars');

    Chromium::addArguments('--lang=fr-FR');
    Chromium::removeArguments('--lang=de-DE');

    expect(Chromium::arguments())->toContain('--lang=fr-FR');
});

it('keeps what was added and removed when the profile changes', function (): void {
    Chromium::addArguments('--lang=de-DE');
    Chromium::removeArguments('--no-sandbox');
    Chromium::useProfile(profileOf([new Flag('--headless'), new Flag('--enable-unsafe-swiftshader'), new Flag('--no-sandbox')]));

    expect(Chromium::arguments())->toContain('--lang=de-DE', '--enable-unsafe-swiftshader')
        ->not->toContain('--no-sandbox');
});

it('refuses an argument that is not a flag, or a flag the package sets, and names it and why', function (string $argument, string $message): void {
    expect(fn () => Chromium::addArguments($argument))->toThrow(InvalidArgumentException::class, $message)
        ->and(fn () => Chromium::removeArguments($argument))->toThrow(InvalidArgumentException::class, $message)
        ->and(fn () => Chromium::useProfile(profileOf([new Flag('--headless'), new Flag($argument)])))->toThrow(InvalidArgumentException::class, $message)
        ->and(Chromium::profile())->toBeInstanceOf(Minimal::class)
        ->and(Chromium::arguments())->toBe(array_map(static fn (Flag $flag): string => $flag->argument, new Minimal()->flags()));
})->with([
    'a page' => ['about:blank', 'The argument `about:blank` is not a flag: a flag starts with --, and the package opens the first page itself.'],
    'one dash' => ['-v', 'The argument `-v` is not a flag'],
    'the pipe' => ['--remote-debugging-pipe', 'The package reserves the flag `--remote-debugging-pipe`: the package speaks CDP over it.'],
    'a port' => ['--remote-debugging-port=9222', 'The package reserves the flag `--remote-debugging-port`: a port lets another process drive the browser.'],
    'the user data directory' => ['--user-data-dir=/tmp/profile', 'The package reserves the flag `--user-data-dir`: the package creates the directory and removes it.'],
]);

it('starts the browser again at the next visit when the flags changed, and closes the pages of the old one', function (): void {
    $page = visit(site().'/elements.html')->assertSee('Go on');
    $first = workerChrome();

    visit(site().'/elements.html')->assertSee('Go on');

    expect(workerChrome())->toBe($first);

    Chromium::addArguments('--lang=de-DE');
    visit(site().'/elements.html')->assertSee('Go on');
    $second = workerChrome();

    expect($second)->not->toBe($first)
        ->and($first->isRunning())->toBeFalse()
        ->and($second->arguments())->toContain('--lang=de-DE')
        ->and(failure(fn (): mixed => $page->url()))->toContain('/elements.html is closed. A page closes at the end of its test, at a restart of the browser with other flags, or by itself.');
});

it('ships only the profile Minimal, which gives only flags to the driver, and the README gives each difference from Playwright an id, a reason, a measured cost and a test with that id', function (): void {
    $src = __DIR__.'/../../src';
    $profiles = array_values(array_filter(sourceClasses(), static fn (string $class): bool => is_subclass_of($class, Profile::class)));
    $tests = testIds('P');
    preg_match_all('/^#### `([^`]+)`$/m', flagsSection(), $tables);
    $rows = differences();
    $ids = array_map(static fn (array $cells): string => preg_match('/\((P\d+)\)$/', $cells[0], $id) === 1 ? $id[1] : '', $rows);
    // Chromium asks a profile for its flags and nothing else, so no profile can change the driver.
    $chromium = (string) file_get_contents($src.'/Chromium.php');
    preg_match_all('/(?:\$profile|profile\(\))->(\w+)\(/', $chromium, $calls);

    expect($profiles)->toBe([Minimal::class])
        ->and(array_map(static fn (ReflectionMethod $method): string => $method->name, new ReflectionClass(Profile::class)->getMethods()))->toBe(['flags'])
        ->and(array_map(static fn (ReflectionMethod $method): string => $method->name, new ReflectionClass(Minimal::class)->getMethods(ReflectionMethod::IS_PUBLIC)))->toBe(['flags'])
        ->and(array_values(array_unique($calls[1])))->toBe(['flags'])
        ->and($chromium)->not->toContain('instanceof')
        ->and($tables[1])->toBe(['Minimal'])
        ->and($rows)->each->toHaveCount(3)
        ->and(array_merge(...$rows))->each->not->toBe('')
        ->and(array_column($rows, 2))->each->toMatch('/\d/')
        ->and($ids)->toBe(array_map(static fn (int $n): string => 'P'.$n, range(1, count($rows))))
        ->and($tests)->toBe($ids)
        // The script of Playwright that the row names is 300 KB.
        ->and($rows[(int) array_search('P2', $ids, true)][0])->toContain('its own smaller code')
        ->and(filesize($src.'/Playwright/locator.js'))->toBeLessThan(300 * 1024);
    expect(Minimal::class)->toOnlyBeUsedIn(Chromium::class);
    expect(Profile::class)->toOnlyBeUsedIn([Chromium::class, 'SorgeIt\PestPluginBrowserCdp\Profiles']);
});

it('leaves out the flags of Playwright that the README names, each once and none of them a flag of Minimal (P4)', function (): void {
    $omitted = array_values(array_filter(differences(), static fn (array $cells): bool => str_starts_with($cells[0], '`Minimal` leaves out ')));
    preg_match('/leaves out (\d+) flags/', $omitted[0][0] ?? '', $count);
    preg_match_all('/`(--[^`]+)`/', $omitted[0][0] ?? '', $switches);
    $names = array_map(static fn (string $switch): string => new Flag($switch)->name(), $switches[1]);
    $minimal = array_map(static fn (Flag $flag): string => $flag->name(), new Minimal()->flags());

    expect($omitted)->toHaveCount(1)
        ->and($switches[1])->toHaveCount((int) ($count[1] ?? 0))->not->toBeEmpty()
        ->and(array_unique($names))->toHaveCount(count($names))
        ->and(array_intersect($names, $minimal))->toBe([]);
});

it('lists each flag of Minimal with its context in the README, with the flags of Linux', function (): void {
    $sandbox = new ReflectionClassConstant(Minimal::class, 'SANDBOX')->getValue();
    assert(is_string($sandbox));
    $flags = [...new Minimal()->flags(), ...(PHP_OS_FAMILY === 'Linux' ? [] : [Switches::flag('--no-sandbox', $sandbox)])];
    $readme = (string) file_get_contents(__DIR__.'/../../README.md');

    expect($readme)->toContain(profileTable(profileOf($flags)));
});
