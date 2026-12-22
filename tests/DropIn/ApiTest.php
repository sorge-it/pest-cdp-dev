<?php

declare(strict_types=1);

use Composer\Semver\Semver;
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
 * The methods of the objects that `page()` and `browser()` of pest-plugin-browser 5.x return and
 * that the class of the same name here does not have.
 */
const MISSING_PAGE_METHODS = [
    // Queries and chaining.
    'Playwright\Locator::all',
    'Playwright\Locator::and',
    'Playwright\Locator::filter',
    'Playwright\Locator::filterBySelector',
    'Playwright\Locator::first',
    'Playwright\Locator::frameLocator',
    'Playwright\Locator::getByAltText',
    'Playwright\Locator::getByLabel',
    'Playwright\Locator::getByPlaceholder',
    'Playwright\Locator::getByRole',
    'Playwright\Locator::getByTestId',
    'Playwright\Locator::getByTitle',
    'Playwright\Locator::last',
    'Playwright\Locator::locator',
    'Playwright\Locator::nth',
    'Playwright\Locator::or',
    'Playwright\Page::getByAltText',
    'Playwright\Page::getByLabel',
    'Playwright\Page::getByPlaceholder',
    'Playwright\Page::getByRole',
    'Playwright\Page::getByTestId',
    'Playwright\Page::getByTitle',

    // Reads, actions and waits of a locator.
    'Playwright\Locator::allInnerTexts',
    'Playwright\Locator::allTextContents',
    'Playwright\Locator::boundingBox',
    'Playwright\Locator::dblclick',
    'Playwright\Locator::elementHandle',
    'Playwright\Locator::evaluateAll',
    'Playwright\Locator::focus',
    'Playwright\Locator::highlight',
    'Playwright\Locator::innerText',
    'Playwright\Locator::isEditable',
    'Playwright\Locator::isHidden',
    'Playwright\Locator::ownerFrame',
    'Playwright\Locator::page',
    'Playwright\Locator::screenshot',
    'Playwright\Locator::scrollIntoViewIfNeeded',
    'Playwright\Locator::selectText',
    'Playwright\Locator::selector',
    'Playwright\Locator::tap',
    'Playwright\Locator::waitFor',
    'Playwright\Locator::waitForElementState',
    'Playwright\Locator::waitForState',

    // Handles.
    'Playwright\Element::boundingBox',
    'Playwright\Element::contentFrame',
    'Playwright\Element::innerText',
    'Playwright\Element::ownerFrame',
    'Playwright\Element::screenshot',
    'Playwright\Element::scrollIntoViewIfNeeded',
    'Playwright\Element::selectText',
    'Playwright\Element::tap',
    'Playwright\Element::textContent',
    'Playwright\Element::waitForElementState',
    'Playwright\JSHandle::dispose',
    'Playwright\JSHandle::evaluate',
    'Playwright\JSHandle::guid',
    'Playwright\JSHandle::jsonValue',
    'Playwright\JSHandle::toString',

    // Content, keys, waits and the end of a page.
    'Playwright\Page::close',
    'Playwright\Page::evaluateHandle',
    'Playwright\Page::isClosed',
    'Playwright\Page::keyDown',
    'Playwright\Page::keyUp',
    'Playwright\Page::querySelector',
    'Playwright\Page::querySelectorAll',
    'Playwright\Page::setContent',
    'Playwright\Page::textContent',
    'Playwright\Page::viewportSize',
    'Playwright\Page::waitForFunction',
    'Playwright\Page::waitForSelector',
    'Playwright\Page::waitForURL',

    // The browser, its contexts and the trace.
    'Playwright\Artifact::contents',
    'Playwright\Browser::close',
    'Playwright\Browser::hasContexts',
    'Playwright\Browser::isClosed',
    'Playwright\Browser::newContext',
    'Playwright\Browser::reset',
    'Playwright\BrowserFactory::launch',
    'Playwright\BrowserFactory::prelaunch',
    'Playwright\Context::browser',
    'Playwright\Context::exposeBinding',
    'Playwright\Context::isClosed',
    'Playwright\Tracing::start',
    'Playwright\Tracing::static isRecording',
];

/**
 * The public methods of the class of this name here, static ones as `static name`, as the API
 * locks of pest-plugin-browser write them.
 *
 * @return list<string>
 */
function publicMethods(string $class): array
{
    $ours = 'SorgeIt\\PestPluginBrowserCdp\\'.$class;

    if (! class_exists($ours) && ! trait_exists($ours)) {
        return [];
    }

    return array_map(
        static fn (ReflectionMethod $method): string => ($method->isStatic() ? 'static ' : '').$method->getName(),
        new ReflectionClass($ours)->getMethods(ReflectionMethod::IS_PUBLIC),
    );
}

it('names the section Scope of the README in the message of a usage out of scope', function (): void {
    expect(NotImplementedException::outOfScope('`foo()`')->getMessage())->toBe('`foo()` is out of scope for pest-plugin-browser-cdp. Scope: '.NotImplementedException::SCOPE)
        ->and(headingAnchors((string) file_get_contents(__DIR__.'/../../README.md')))->toContain(parse_url(NotImplementedException::SCOPE, PHP_URL_FRAGMENT));
});

it('marks each class @internal but the public ones of pest-plugin-browser and the settings and the contract of this package', function (): void {
    // As pest-plugin-browser 4.3.1, whose `Api` classes, `Enums\City` and `Support\Selector` are
    // not internal, and 5.3.0, whose `Contracts\HttpServer` is not.
    $public = [
        'Api\ArrayablePendingAwaitablePage', 'Api\AwaitableWebpage', 'Api\From', 'Api\Livewire', 'Api\On',
        'Api\PendingAwaitablePage', 'Api\TestableLivewire', 'Api\Webpage', 'Enums\City', 'Support\Selector',
        'Contracts\HttpServer', 'Chromium', 'Limits', 'Profiles\Flag', 'Profiles\Minimal', 'Profiles\Profile',
        'Contracts\InProcessServer',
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
    $headless = Playwright::isHeadless();

    try {
        Playwright::headed();
        $headed = Playwright::isHeadless();
    } finally {
        new ReflectionProperty(Playwright::class, 'headless')->setValue(null, true);
    }

    expect($headless)->toBeTrue()
        ->and($headed)->toBeFalse()
        ->and($before)->toHaveCount(1)
        ->and(browsers())->toBe([]);
});

it('refuses a path without the app of Laravel and names the fix, and starts and stops its server without an error', function (): void {
    $server = ServerManager::instance()->http();
    $server->start();
    $server->stop();

    expect($server)->toBeInstanceOf(NullableHttpServer::class)
        ->and(fn (): string => Url::from('/index.html'))
        ->toThrow(BrowserException::class, "The path `/index.html` needs the Laravel app of the test, and no app serves this test. With Laravel, let the test extend your TestCase: pest()->extend(Tests\\TestCase::class)->in('Browser') in tests/Pest.php. Without Laravel, give a full URL, or a server of your own with pest()->browser()->httpServer() in tests/Pest.php.")
        // A host of withHost() changes nothing without the app.
        ->and(fn (): mixed => visit('/index.html')->withHost('app.localhost')->url())
        ->toThrow('The path `/index.html` needs the Laravel app of the test, and no app serves this test.');
});

it('opens a full URL as given and a host without a scheme with https, as pest-plugin-browser does', function (): void {
    expect(Url::from('http://example.org/a'))->toBe('http://example.org/a')
        ->and(Url::from('https://example.org/a'))->toBe('https://example.org/a')
        ->and(Url::from('example.org/a'))->toBe('https://example.org/a');
});

it('has each method that the API lock of 5.x holds for the objects of page() and browser(), but the ones listed as missing', function (): void {
    $locked = apiLock(5)[3];
    $missing = [];

    foreach (['Artifact', 'Browser', 'BrowserFactory', 'Context', 'Element', 'InitScript', 'JSHandle', 'Locator', 'Page', 'Tracing'] as $name) {
        $class = 'Playwright\\'.$name;
        // Each of these classes takes the keys from one trait, but the protocol of Playwright has
        // them only on a page: a call on another object fails in the original.
        $methods = array_diff($locked[$class] ?? [], $name === 'Page' ? [] : ['keyDown', 'keyUp']);

        expect($methods)->not->toBe([], $class);

        foreach (array_diff($methods, publicMethods($class)) as $method) {
            $missing[] = $class.'::'.$method;
        }
    }

    $listed = MISSING_PAGE_METHODS;
    sort($missing);
    sort($listed);

    expect($missing)->toBe($listed);
});

it('has each method that the API locks hold for the classes of the API, but those out of scope, as the README says', function (): void {
    $missing = [];

    foreach ([4, 5] as $major) {
        foreach (array_intersect_key(apiLock($major)[3], PestPluginBrowser::METHODS) as $class => $methods) {
            foreach (array_diff($methods, publicMethods($class)) as $method) {
                $missing[] = $class.'::'.$method;
            }
        }
    }

    $outOfScope = [];

    foreach (PestPluginBrowser::OUT_OF_SCOPE as $class => $methods) {
        foreach ($methods as $method) {
            $outOfScope[] = $class.'::'.$method;
        }
    }

    preg_match('/^## pest-plugin-browser API\n(.*?)^#/ms', (string) file_get_contents(__DIR__.'/../../README.md'), $section);
    $text = (string) preg_replace('/\s+/', ' ', $section[1] ?? '');

    $missing = array_values(array_unique($missing));
    sort($missing);
    sort($outOfScope);

    expect($missing)->toBe($outOfScope)
        ->and($text)->toContain(
            '[`pest-plugin-browser-4.lock`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/pest-plugin-browser-4.lock)',
            '[`pest-plugin-browser-5.lock`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/pest-plugin-browser-5.lock)',
            'except `Configuration::inFirefox()` and `inSafari()`, which are out of [scope](#scope)',
            ...array_map(static fn (string $class): string => '`'.$class.'`', array_keys(PestPluginBrowser::METHODS)),
        )
        ->and(PestPluginBrowser::OUT_OF_SCOPE)->toBe(['Configuration' => ['inFirefox', 'inSafari']]);
});
