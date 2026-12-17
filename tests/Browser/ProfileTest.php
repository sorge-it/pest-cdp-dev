<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Plugin;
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
    preg_match('/^### Browser flags\n(.*?)^### /ms', (string) file_get_contents(__DIR__.'/../../README.md'), $section);

    return $section[1] ?? '';
}

/**
 * The rows of the README table of the differences from Playwright, each as its three cells.
 *
 * @return list<list<string>>
 */
function differences(): array
{
    return readmeTable('| Difference | Why | Cost with Playwright |', flagsSection());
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

it('starts the browser with a window for headed(), as Playwright does, and names a browser or a system without one', function (): void {
    $headless = Chromium::arguments();
    $directory = userDataDirectories();
    $bin = sys_get_temp_dir().'/cdp-headed-'.bin2hex(random_bytes(6));
    mkdir($bin);
    // A browser without a window, and one that ends as Chrome does on Linux without an X server.
    $shell = $bin.'/chrome-headless-shell';
    $noDisplay = $bin.'/chrome';
    file_put_contents($shell, "#!/bin/sh\nexit 0\n");
    // After the line of the X server, more output than the package keeps: the line stays.
    file_put_contents($noDisplay, "#!/bin/sh\necho 'Missing X server or \$DISPLAY' >&2\necho 'The platform failed to initialize.  Exiting.' >&2\ni=1\nwhile [ \$i -le 400 ]; do echo \"noise \$i of the start\" >&2; i=\$((i + 1)); done\nexit 1\n");
    // A browser that writes to its error output until a write fails: after its start, the output
    // goes nowhere and cannot grow. PHP writes, as a shell may keep the line of a failed write and
    // write it with the next one.
    mkdir($bin.'/late');
    $late = $bin.'/late/chrome';
    $closed = $bin.'/closed';
    file_put_contents($late, "#!/bin/sh\n".escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../Fixtures/stderr-writer.php').' '.escapeshellarg($closed)." &\nexec ".escapeshellarg(Worker::binary())." --headless \"\$@\"\n");
    // A browser that ends with more error output than the message shows, and one that ends
    // without any.
    mkdir($bin.'/chatty');
    mkdir($bin.'/silent');
    $chatty = $bin.'/chatty/chrome';
    $silent = $bin.'/silent/chrome';
    file_put_contents($chatty, "#!/bin/sh\ni=1\nwhile [ \$i -le 300 ]; do echo \"line \$i of the error output\" >&2; i=\$((i + 1)); done\nexit 1\n");
    file_put_contents($silent, "#!/bin/sh\nexit 3\n");
    // An end that starts at a line, and a line longer than the message shows, of characters of
    // two bytes: the end starts at a character.
    $outputs = ['aligned' => str_repeat('X', 99)."\n".str_repeat('Y', 2_000)."\n".str_repeat('Z', 2_095), 'wide' => str_repeat('é', 2_100).'a'];

    foreach ($outputs as $name => $text) {
        mkdir($bin.'/'.$name);
        file_put_contents($bin.'/'.$name.'.txt', $text);
        file_put_contents($bin.'/'.$name.'/chrome', "#!/bin/sh\ncat '".$bin.'/'.$name.".txt' >&2\nexit 1\n");
        chmod($bin.'/'.$name.'/chrome', 0o755);
    }

    $lines = array_map(static fn (int $line): string => sprintf('line %d of the error output', $line), range(1, 300));
    $shown = [];

    foreach (array_reverse($lines) as $line) {
        if (strlen(implode("\n", [$line, ...$shown])) > 4_096) {
            break;
        }

        array_unshift($shown, $line);
    }

    chmod($shell, 0o755);
    chmod($noDisplay, 0o755);
    chmod($late, 0o755);
    chmod($chatty, 0o755);
    chmod($silent, 0o755);
    $started = static function (string $binary) use ($directory): string {
        try {
            Chrome::start($binary, 30_000, $directory)->close();
        } catch (BrowserException $browserException) {
            return $browserException->getMessage();
        }

        return 'started';
    };
    $window = null;
    // The browser of the run, which the part with a window replaces for its start.
    $pair = ['CDP_BROWSER_CHROME' => getenv('CDP_BROWSER_CHROME'), 'CDP_BROWSER_CHROMEDRIVER' => getenv('CDP_BROWSER_CHROMEDRIVER')];

    try {
        $parsed = [(new Plugin)->handleArguments(['pest', '--headed', '--filter=x']), Playwright::isHeadless()];
        new ReflectionProperty(Playwright::class, 'headless')->setValue(null, true);
        pest()->browser()->headed();
        $headed = [Playwright::isHeadless(), Chromium::arguments()];
        $failures = [$started($shell), $started($noDisplay), $started($late), $started($chatty), $started($silent), $started($bin.'/aligned/chrome'), $started($bin.'/wide/chrome')];
        // The writer tries each 200 ms; the deadline leaves seconds for a slow machine.
        $deadline = hrtime(true) + 5_000_000_000;

        while (! is_file($closed) && hrtime(true) < $deadline) {
            usleep(50_000);
        }

        $output = is_file($closed) ? (string) file_get_contents($closed) : 'held';

        // A Chrome with a window, where the job of the CI names one, as on macOS.
        $chrome = getenv('CDP_HEADED_CHROME');
        $driver = getenv('CDP_HEADED_CHROMEDRIVER');

        if (is_string($chrome) && $chrome !== '' && is_string($driver) && $driver !== '') {
            putenv('CDP_BROWSER_CHROME='.$chrome);
            putenv('CDP_BROWSER_CHROMEDRIVER='.$driver);
            Playwright::close();
            $window = [visit(site().'/index.html')->script('document.title'), workerChrome()->arguments()];
        }
    } finally {
        Playwright::close();

        foreach ($pair as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }

        new ReflectionProperty(Playwright::class, 'headless')->setValue(null, true);
        removeTree($bin);
    }

    $box = implode("\n", [
        '╔════════════════════════════════════════════════════════════════════════════════════════════════╗',
        '║ Looks like you launched a headed browser without having a XServer running.                     ║',
        "║ Set either 'headless: true' or use 'xvfb-run <your-playwright-app>' before running Playwright. ║",
        '║                                                                                                ║',
        '║ <3 Playwright Team                                                                             ║',
        '╚════════════════════════════════════════════════════════════════════════════════════════════════╝',
    ]);
    // The flags that `_innerDefaultArgs()` of Playwright 1.65.1 sets only for `headless: true`.
    $windowless = ['--headless', '--hide-scrollbars', '--mute-audio', Switches::POINTER];

    expect($headless)->toContain(...$windowless)
        ->and($parsed)->toBe([['pest', '--filter=x'], false])
        ->and($headed)->toBe([false, array_values(array_diff($headless, $windowless))])
        ->and(Playwright::isHeadless())->toBeTrue()
        ->and($failures)->toBe([
            $shell.' has no window: chrome-headless-shell runs only headless. For headed(), --headed and --debug, set CDP_BROWSER_CHROME to a Chrome with a window, such as /usr/bin/google-chrome, and CDP_BROWSER_CHROMEDRIVER to a ChromeDriver, such as the one that vendor/bin/cdp-browser install prints.',
            $noDisplay." ended with exit code 1 before it responded on its DevTools pipe.\nBrowser logs:\n\n".$box,
            'started',
            // The end of the output, from a whole line, as the recent logs of Playwright.
            $chatty." ended with exit code 1 before it responded on its DevTools pipe.\nBrowser logs:\n\n".implode("\n", $shown),
            $silent.' ended with exit code 3 before it responded on its DevTools pipe.',
            $bin."/aligned/chrome ended with exit code 1 before it responded on its DevTools pipe.\nBrowser logs:\n\n".str_repeat('Y', 2_000)."\n".str_repeat('Z', 2_095),
            $bin."/wide/chrome ended with exit code 1 before it responded on its DevTools pipe.\nBrowser logs:\n\n".str_repeat('é', 2_048).'a',
        ])
        ->and(count($shown))->toBeGreaterThan(100)->toBeLessThan(300)
        ->and($output)->toBe('closed')
        ->and($window === null || ($window[0] === 'Fixture' && array_intersect($window[1], $windowless) === []))->toBeTrue(json_encode($window, JSON_THROW_ON_ERROR));
});

it('ships only the profile Minimal, which gives only flags to the driver, and the README gives each difference from Playwright an id, a reason, a measured cost and a test with that id', function (): void {
    $src = __DIR__.'/../../src';
    $profiles = array_values(array_filter(sourceClasses(), static fn (string $class): bool => is_subclass_of($class, Profile::class)));
    $tests = testIds('P');
    preg_match_all('/^#### The flags of the `([^`]+)` profile$/m', flagsSection(), $tables);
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
        // The script of Playwright that the row names is 300 KB, and the locator less than half of it.
        ->and($rows[(int) array_search('P2', $ids, true)][0])->toContain('its own smaller code')
        ->and(filesize($src.'/Playwright/locator.js'))->toBeLessThan(150 * 1024);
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
