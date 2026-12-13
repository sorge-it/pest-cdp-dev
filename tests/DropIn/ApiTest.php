<?php

declare(strict_types=1);

use Composer\Semver\Semver;
use SorgeIt\PestPluginBrowserCdp\Api\ArrayablePendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Api\From;
use SorgeIt\PestPluginBrowserCdp\Api\Livewire;
use SorgeIt\PestPluginBrowserCdp\Api\TestableLivewire;
use SorgeIt\PestPluginBrowserCdp\Api\Webpage;
use SorgeIt\PestPluginBrowserCdp\Configuration;
use SorgeIt\PestPluginBrowserCdp\Drivers\NullableHttpServer;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;
use SorgeIt\PestPluginBrowserCdp\Support\Url;

/**
 * The methods of pest-plugin-browser that the class of the same name here has.
 *
 * @return list<string>
 */
function built(string $class): array
{
    $ours = 'SorgeIt\\PestPluginBrowserCdp\\'.$class;

    if (! class_exists($ours) && ! trait_exists($ours)) {
        return [];
    }

    $names = array_map(
        static fn (ReflectionMethod $method): string => ($method->isStatic() ? 'static ' : '').$method->getName(),
        new ReflectionClass($ours)->getMethods(ReflectionMethod::IS_PUBLIC),
    );

    return array_values(array_intersect(PestPluginBrowser::METHODS[$class], $names));
}

/**
 * @return list<string>
 */
function notBuilt(string $class): array
{
    return array_values(array_diff(PestPluginBrowser::METHODS[$class], built($class), PestPluginBrowser::OUT_OF_SCOPE[$class] ?? []));
}

it('throws for each method of a page that is not built, and names it', function (): void {
    $page = visit(site().'/index.html');
    $page->url();

    foreach (notBuilt('Api\Webpage') as $method) {
        expect(fn (): mixed => $page->{$method}())
            ->toThrow(NotImplementedException::class, 'Webpage::'.$method.'() of pest-plugin-browser is not built');
    }
});

it('names the table of the README in the message of a method that is not built, the section What it does not do yet for an argument or an option, and the section Scope for one out of scope', function (): void {
    $anchors = headingAnchors((string) file_get_contents(__DIR__.'/../../README.md'));

    expect(NotImplementedException::method('Webpage', 'offline')->getMessage())->toEndWith(NotImplementedException::TABLE)
        ->and(NotImplementedException::usage('The key `@`')->getMessage())->toBe('The key `@` is not built in pest-plugin-browser-cdp yet. What it does not do yet: '.NotImplementedException::OPTIONS)
        ->and(NotImplementedException::option('ignoreHTTPSErrors', 'visit()')->getMessage())->toEndWith(NotImplementedException::OPTIONS)
        ->and(NotImplementedException::method('Configuration', 'httpServer')->getMessage())->toEndWith(NotImplementedException::SCOPE)
        ->and(NotImplementedException::commandOption('--headed')->getMessage())->toEndWith(NotImplementedException::OPTIONS)
        ->and($anchors)->toContain(parse_url(NotImplementedException::TABLE, PHP_URL_FRAGMENT), parse_url(NotImplementedException::SCOPE, PHP_URL_FRAGMENT), parse_url(NotImplementedException::OPTIONS, PHP_URL_FRAGMENT));
});

it('marks each class @internal but the public ones of pest-plugin-browser and the settings of this package', function (): void {
    // As pest-plugin-browser 4.3.1, whose `Api` classes and `Support\Selector` are not internal.
    $public = [
        'Api\ArrayablePendingAwaitablePage', 'Api\AwaitableWebpage', 'Api\From', 'Api\Livewire', 'Api\On',
        'Api\PendingAwaitablePage', 'Api\TestableLivewire', 'Api\Webpage', 'Support\Selector',
        'Chromium', 'Limits', 'Profiles\Flag', 'Profiles\Minimal', 'Profiles\Profile',
    ];
    $unmarked = [];
    $scripts = [];

    // Read, not loaded: a script such as `watchdog.php` would run in the test process.
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src', FilesystemIterator::SKIP_DOTS)) as $file) {
        assert($file instanceof SplFileInfo);

        if (! str_ends_with($file->getPathname(), '.php')) {
            continue;
        }

        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
        $code = array_keys(array_filter($tokens, static fn (PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $declaration = null;

        // A named declaration: not `X::class`, `new class` or an argument named `class:`.
        foreach ($code as $n => $i) {
            if ($tokens[$i]->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])
                && ! ($tokens[$code[$n - 1] ?? -1] ?? null)?->is([T_DOUBLE_COLON, T_NEW])
                && ($tokens[$code[$n + 1] ?? -1] ?? null)?->is(T_STRING)) {
                $declaration = $i;
                break;
            }
        }

        if ($declaration === null) {
            $scripts[] = basename($file->getPathname());

            continue;
        }

        // The doc comment that belongs to the declaration: the one right before its modifiers.
        $comment = '';

        for ($i = $declaration - 1; $i >= 0; $i--) {
            if ($tokens[$i]->is([T_WHITESPACE, T_FINAL, T_ABSTRACT, T_READONLY])) {
                continue;
            }

            $comment = $tokens[$i]->is(T_DOC_COMMENT) ? $tokens[$i]->text : '';
            break;
        }

        if (! str_contains($comment, '@internal')) {
            $unmarked[] = str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen(__DIR__.'/../../src/')));
        }
    }

    sort($unmarked);
    sort($public);
    sort($scripts);

    expect($unmarked)->toBe($public)
        ->and($scripts)->toBe(['Autoload.php', 'install-pair.php', 'install.php', 'watchdog.php']);
});

it('replaces pest-plugin-browser 4.x and 5.x up to the last version whose methods it knows', function (): void {
    $range = data_get(composerJson(), 'replace.pestphp/pest-plugin-browser', '');
    assert(is_string($range));

    expect(array_map(static fn (string $version): bool => Semver::satisfies($version, $range), PestPluginBrowser::VERSIONS))->each->toBeTrue()
        ->and(Semver::satisfies('5.4.0', $range))->toBeFalse()
        ->and(Semver::satisfies('6.0.0', $range))->toBeFalse();
});

it('throws for each setting of a pending page that is not built, before it opens the page', function (string $method): void {
    expect(fn (): mixed => visit('http://'.closedAddress().'/')->{$method}())
        ->toThrow(NotImplementedException::class, 'PendingAwaitablePage::'.$method.'() of pest-plugin-browser is not built');
})->with(notBuilt('Api\PendingAwaitablePage'));

it('throws for each setting of Playwright that is not built', function (string $method): void {
    $name = substr($method, strlen('static '));

    expect(fn (): mixed => Playwright::{$name}())
        ->toThrow(NotImplementedException::class, 'Playwright::'.$name.'() of pest-plugin-browser is not built');
})->with(notBuilt('Playwright\Playwright'));

it('throws for each method of a class of the API that is not built yet, and calls another one undefined', function (string $class): void {
    $ours = 'SorgeIt\\PestPluginBrowserCdp\\Api\\'.$class;
    $original = 'Pest\\Browser\\Api\\'.$class;

    foreach (PestPluginBrowser::METHODS['Api\\'.$class] as $method) {
        $name = str_replace('static ', '', $method);
        $call = str_starts_with($method, 'static ')
            ? static fn (): mixed => $original::{$name}()
            : static fn (): mixed => new $original()->{$name}();

        expect($call)->toThrow(NotImplementedException::class, $class.'::'.$name.'() of pest-plugin-browser is not built');
    }

    // `visit` is a name that pest-plugin-browser does not have on any of these classes.
    $undefined = match ($class) {
        'Livewire' => static fn (): mixed => Livewire::visit(),
        'From' => static fn (): mixed => new From()->visit(),
        'TestableLivewire' => static fn (): mixed => new TestableLivewire()->visit(),
        default => static fn (): mixed => new ArrayablePendingAwaitablePage()->visit(),
    };

    expect(class_exists($original))->toBeTrue()
        ->and(built('Api\\'.$class))->toBe([])
        ->and($undefined)->toThrow(BadMethodCallException::class, 'Call to undefined method '.$ours.'::visit()');
})->with(['ArrayablePendingAwaitablePage', 'From', 'Livewire', 'TestableLivewire']);

it('throws for each setting of pest()->browser() that is not built', function (string $method): void {
    expect(fn (): mixed => pest()->browser()->{$method}())
        ->toThrow(NotImplementedException::class, 'Configuration::'.$method.'() of pest-plugin-browser is not built');
})->with(notBuilt('Configuration'));

it('gives the settings of pest()->browser() to Playwright, as pest-plugin-browser does', function (): void {
    try {
        expect(pest()->browser()->timeout(1_234)->inDarkMode()->inChrome())->toBeInstanceOf(Configuration::class)
            ->and(Playwright::timeout())->toBe(1_234)
            ->and(Playwright::defaultColorScheme())->toBe(ColorScheme::DARK);
    } finally {
        pest()->browser()->inLightMode()->timeout(5_000);
    }
});

it('reports a method that pest-plugin-browser does not have as undefined', function (): void {
    $page = visit(site().'/index.html');

    expect(fn (): mixed => $page->assertSeeEverything())
        ->toThrow(BadMethodCallException::class, 'Call to undefined method '.Webpage::class.'::assertSeeEverything()')
        ->and(fn (): mixed => $page->assertSeeEverything())->not->toThrow(NotImplementedException::class);
});

it('reports a setting that pest-plugin-browser does not have as undefined', function (): void {
    expect(fn (): mixed => pest()->browser()->inFirefoxNightly())
        ->toThrow(BadMethodCallException::class, 'Call to undefined method '.Configuration::class.'::inFirefoxNightly(). pest()->browser() has the settings of pest-plugin-browser; the flags and limits of pest-plugin-browser-cdp are on Chromium and Limits, set in tests/Pest.php.');
});

it('reports a static method of Playwright that pest-plugin-browser does not have as undefined', function (): void {
    expect(fn (): mixed => Playwright::setHeadless(false))
        ->toThrow(BadMethodCallException::class, 'Call to undefined method '.Playwright::class.'::setHeadless()')
        ->and(fn (): mixed => Playwright::setHeadless(false))->not->toThrow(NotImplementedException::class);
});

it('has a timeout of 5000 ms by default, as pest-plugin-browser does', function (): void {
    expect(new ReflectionProperty(Playwright::class, 'timeout')->getDefaultValue())->toBe(5_000)
        ->and(new ReflectionProperty(Defaults::class, 'callTimeout')->getDefaultValue())->toBe(5_000);
});

it('gives the user agent of pest()->browser() to Playwright, as pest-plugin-browser does', function (): void {
    try {
        expect(pest()->browser()->userAgent('probe/2.0'))->toBeInstanceOf(Configuration::class)
            ->and(Defaults::userAgent())->toBe('probe/2.0');
    } finally {
        Defaults::setUserAgent(null);
    }
});

it('runs headless and closes the browser of the worker, as Playwright of pest-plugin-browser does', function (): void {
    visit(site().'/index.html')->assertSee('Hello');

    $before = browsers();
    Playwright::close();

    expect(Playwright::isHeadless())->toBeTrue()
        ->and($before)->toHaveCount(1)
        ->and(browsers())->toBe([]);
});

it('throws for a list of URLs to visit(), which is not built', function (): void {
    expect(fn (): mixed => visit([site().'/index.html', site().'/second.html']))
        ->toThrow(NotImplementedException::class, 'visit() with a list of URLs is not built');
});

it('refuses a path without the app of Laravel and names the fix, and starts and stops its server without an error', function (): void {
    $server = ServerManager::instance()->http();
    $server->start();
    $server->stop();

    expect($server)->toBeInstanceOf(NullableHttpServer::class)
        ->and(fn (): string => Url::from('/index.html'))
        ->toThrow(BrowserException::class, "The path `/index.html` needs the Laravel app of the test, and no app serves this test. With Laravel, let the test extend your TestCase: pest()->extend(Tests\\TestCase::class)->in('Browser') in tests/Pest.php. Without Laravel, give a full URL.");
});

it('opens a full URL as given and a host without a scheme with https, as pest-plugin-browser does', function (): void {
    expect(Url::from('http://example.org/a'))->toBe('http://example.org/a')
        ->and(Url::from('https://example.org/a'))->toBe('https://example.org/a')
        ->and(Url::from('example.org/a'))->toBe('https://example.org/a');
});

it('lists each method of pest-plugin-browser in the README with its state', function (): void {
    $readme = (string) file_get_contents(__DIR__.'/../../README.md');
    preg_match_all('/^\| `([A-Za-z\\\\]+)::([A-Za-z0-9]+)\(\)` \| (built|not yet|out of scope) \|$/m', $readme, $rows, PREG_SET_ORDER);
    $listed = [];

    foreach ($rows as [, $class, $method, $state]) {
        $listed[$class.'::'.$method] = $state;
    }

    $expected = [];

    foreach (PestPluginBrowser::METHODS as $class => $methods) {
        $built = built($class);

        foreach ($methods as $method) {
            $short = substr($class, (int) strrpos('\\'.$class, '\\'));
            $expected[$short.'::'.str_replace('static ', '', $method)] = match (true) {
                in_array($method, $built, true) => 'built',
                in_array($method, PestPluginBrowser::OUT_OF_SCOPE[$class] ?? [], true) => 'out of scope',
                default => 'not yet',
            };
        }
    }

    expect($listed)->toBe($expected);
});
