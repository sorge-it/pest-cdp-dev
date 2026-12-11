<?php

declare(strict_types=1);

use HeadlessChromium\Page as CdpPage;
use Illuminate\Support\Arr;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

const DARK = "matchMedia('(prefers-color-scheme: dark)').matches";

enum MotionWithoutValue
{
    case Reduce;
}

it('opens a page as the desktop device of pest-plugin-browser', function (): void {
    $page = visit(site().'/echo.php');

    expect($page->script('[innerWidth, innerHeight, devicePixelRatio]'))->toBe([1728, 1117, 2])
        ->and($page->script('navigator.language'))->toBe('en-US')
        ->and($page->script('Intl.DateTimeFormat().resolvedOptions().timeZone'))->toBe('UTC')
        ->and($page->script(DARK))->toBeFalse()
        ->and($page->script('navigator.webdriver'))->toBeTrue()
        ->and($page->script('headers.acceptLanguage'))->toBe('en-US');
});

it('opens a page of a context without a viewport at 1280 by 720, as Playwright does', function (): void {
    $page = Worker::newContext([])->newPage()->goto(site().'/index.html');

    expect($page->evaluate('[innerWidth, innerHeight]'))->toBe([1280, 720]);
});

it('takes the colour scheme, the locale, the timezone and the user agent of the chain', function (): void {
    $page = visit(site().'/echo.php')->inDarkMode()->withLocale('de-DE')->withTimezone('Europe/Berlin')->withUserAgent('probe/1.0');

    expect($page->script(DARK))->toBeTrue()
        ->and($page->script('navigator.language'))->toBe('de-DE')
        ->and($page->script('headers.acceptLanguage'))->toBe('de-DE')
        ->and($page->script('Intl.DateTimeFormat().resolvedOptions().timeZone'))->toBe('Europe/Berlin')
        ->and($page->script('[navigator.userAgent, headers.userAgent]'))->toBe(['probe/1.0', 'probe/1.0']);
});

it('takes the option reducedMotion of visit() beside the colour scheme, takes a backed enum as the value of an option, and refuses another value of either', function (): void {
    $reduced = "matchMedia('(prefers-reduced-motion: reduce)').matches";

    expect(visit(site().'/index.html', ['reducedMotion' => 'reduce'])->inDarkMode()->script("[{$reduced}, ".DARK.']'))->toBe([true, true])
        ->and(visit(site().'/index.html')->script("matchMedia('(prefers-reduced-motion: no-preference)').matches"))->toBeTrue()
        ->and(visit(site().'/index.html', ['colorScheme' => ColorScheme::DARK])->script(DARK))->toBeTrue()
        ->and(fn (): mixed => visit(site().'/index.html', ['reducedMotion' => 'yes'])->url())
        ->toThrow(ExpectationFailedException::class, 'The option `reducedMotion` of `visit()` takes `reduce`, `no-preference` or `no-override`, not `"yes"`.')
        ->and(fn (): mixed => visit(site().'/index.html', ['reducedMotion' => null])->url())
        ->toThrow(ExpectationFailedException::class, 'not `null`.')
        ->and(fn (): mixed => visit(site().'/index.html', ['reducedMotion' => MotionWithoutValue::Reduce])->url())
        ->toThrow(ExpectationFailedException::class, 'not `MotionWithoutValue`.')
        ->and(fn (): mixed => visit(site().'/index.html', ['reducedMotion' => "\xB1"])->url())
        ->toThrow(ExpectationFailedException::class, "not `\"\u{FFFD}\"`.")
        ->and(fn (): mixed => visit(site().'/index.html', ['colorScheme' => 'purple'])->url())
        ->toThrow(ExpectationFailedException::class, 'The option `colorScheme` of `visit()` takes `light`, `dark`, `no-preference` or `no-override`, not `"purple"`.');
});

it('has no preference for reduced motion without the option, as Playwright, and the reduced motion of the host with no-override', function (): void {
    // The flag stands for a host that reduces motion; only the emulation of the page hides it.
    Chromium::addArguments('--force-prefers-reduced-motion');
    $reduced = "matchMedia('(prefers-reduced-motion: reduce)').matches";

    expect(visit(site().'/index.html')->script($reduced))->toBeFalse()
        ->and(visit(site().'/index.html', ['reducedMotion' => 'no-preference'])->script($reduced))->toBeFalse()
        ->and(visit(site().'/index.html', ['reducedMotion' => 'no-override'])->script($reduced))->toBeTrue();
});

it('keeps the first setting of a kind, as pest-plugin-browser does', function (): void {
    expect(visit(site().'/index.html')->inDarkMode()->inLightMode()->script(DARK))->toBeTrue()
        ->and(visit(site().'/index.html')->inLightMode()->inDarkMode()->script(DARK))->toBeFalse();
});

it('takes the colour scheme and the user agent of the settings', function (): void {
    Playwright::setColorScheme(ColorScheme::DARK);
    Playwright::setUserAgent('settings/1.0');

    try {
        $page = visit(site().'/echo.php');

        expect($page->script(DARK))->toBeTrue()
            ->and($page->script('headers.userAgent'))->toBe('settings/1.0')
            ->and(visit(site().'/index.html')->inLightMode()->script(DARK))->toBeFalse();
    } finally {
        Playwright::setColorScheme(ColorScheme::LIGHT);
        Defaults::setUserAgent(null);
    }
});

it('sends no event of the network to PHP, in each page (P1)', function (): void {
    $events = 0;

    foreach ([visit(site().'/elements.html'), visit(site().'/elements.html')] as $page) {
        $cdpPage = new ReflectionProperty(Page::class, 'page')->getValue($page->page());
        assert($cdpPage instanceof CdpPage);
        $cdpPage->getSession()->on('method:Network.requestWillBeSent', static function () use (&$events): void {
            $events++;
        });

        $page->navigate(site().'/second.html')->assertSee('The second page');
    }

    expect($events)->toBe(0);
});

it('gives each page its own context', function (): void {
    $first = visit(site().'/index.html');
    $first->script("localStorage.setItem('probe', '1')");

    expect(visit(site().'/index.html')->script("localStorage.getItem('probe')"))->toBeNull()
        ->and($first->script("localStorage.getItem('probe')"))->toBe('1');
});

it('runs an init script of the context in each document from then on', function (): void {
    $page = visit(site().'/index.html');
    $page->page()->context()->addInitScript('window.probe = document.readyState');

    expect($page->script('window.probe'))->toBeNull()
        ->and($page->refresh()->script('window.probe'))->toBe('loading');
});

it('names a page that the browser does not set up, and a target that is not a page', function (Closure $forge, string $exception, string $message, int $timeout = 5_000): void {
    $context = Worker::newContext([]);
    // Only the case without an answer waits for the timeout; the others keep the time of a loaded host.
    Playwright::setTimeout($timeout);
    $restore = forgeMessages(workerChrome()->connection(), $forge);

    try {
        expect(fn (): Page => $context->newPage())->toThrow($exception, $message);
    } finally {
        $restore();
    }
})->with([
    'no answer' => [
        static fn (array $message, ?array $call): ?array => ($call['method'] ?? null) === 'Page.getFrameTree' ? null : $message,
        TimeoutException::class,
        'within 500 ms.',
        500,
    ],
    'an error' => [
        static fn (array $message, ?array $call): array => ($call['method'] ?? null) === 'Page.getFrameTree' ? ['id' => $message['id'], 'error' => ['code' => -32000, 'message' => 'No frame']] : $message,
        BrowserException::class,
        'could not be set up: Cannot read frame tree.',
    ],
    'another type of target' => [
        static function (array $message): array {
            if (data_get($message, 'params.targetInfo.type') === 'page') {
                Arr::set($message, 'params.targetInfo.type', 'other');
            }

            return $message;
        },
        BrowserException::class,
        'is not a page.',
    ],
]);

it('closes the pages of a test, and the next test gets a new one', function (string $method, array $arguments): void {
    $page = visit(site().'/index.html');
    $page->url();

    Playwright::reset();
    $start = hrtime(true);

    try {
        $page->{$method}(...$arguments);
        $this->fail('The closed page answered.');
    } catch (ExpectationFailedException $expectationFailedException) {
        // At once: a closed page is not tried again until the timeout of 5000 ms.
        expect($expectationFailedException->getMessage())->toContain('the page '.site().'/index.html is closed')
            ->and($expectationFailedException->getPrevious())->toBeInstanceOf(GoneException::class)
            ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_500);
    }

    expect(visit(site().'/index.html')->script('1'))->toBe(1);
})->with([
    'script' => ['script', ['1']],
    'waitForEvent' => ['waitForEvent', ['load']],
    'refresh' => ['refresh', []],
    'resize' => ['resize', [10, 10]],
]);
