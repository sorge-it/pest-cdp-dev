<?php

declare(strict_types=1);

use HeadlessChromium\Page as CdpPage;
use Illuminate\Support\Arr;
use Pest\Browser\Playwright\Browser as OriginalBrowser;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Enums\BrowserType;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserAlreadyClosedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;
use SorgeIt\PestPluginBrowserCdp\Playwright\InitScript;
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
        ->and(array_map(static fn (mixed $value): string => failure(fn (): mixed => visit(site().'/index.html', ['reducedMotion' => $value])->url()), ['yes', null, MotionWithoutValue::Reduce, "\xB1"]))
        ->toBe(array_fill(0, 4, 'reducedMotion: expected one of (reduce|no-preference|no-override)'))
        ->and(failure(fn (): mixed => visit(site().'/index.html', ['colorScheme' => 'purple'])->url()))
        ->toBe('colorScheme: expected one of (dark|light|no-preference|no-override)');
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

it('tells with hasContexts() whether the test opened a page, and starts a new browser after forget()', function (): void {
    $before = Playwright::hasContexts();
    $pending = visit(site().'/index.html');
    $unopened = Playwright::hasContexts();
    $pending->assertSee('Hello');
    $opened = Playwright::hasContexts();
    Playwright::reset();
    $reset = Playwright::hasContexts();

    visit(site().'/index.html')->assertSee('Hello');
    $first = browsers();
    Playwright::forget();
    $forgotten = [browsers(), Playwright::hasContexts()];

    visit(site().'/index.html')->assertSee('Hello');
    $second = browsers();

    expect([$before, $unopened, $opened, $reset])->toBe([false, false, true, false])
        ->and($first)->toHaveCount(1)
        ->and($forgotten)->toBe([[], false])
        ->and($second)->toHaveCount(1)
        ->and($second)->not->toBe($first)
        ->and(Playwright::hasContexts())->toBeTrue();
});

it('runs an init script of the context in each document from then on', function (): void {
    $page = visit(site().'/index.html');
    $page->page()->context()->addInitScript('window.probe = document.readyState');

    expect($page->script('window.probe'))->toBeNull()
        ->and($page->refresh()->script('window.probe'))->toBe('loading');
});

it('runs an init script and a binding in the empty document that a page opens with, as Playwright does', function (): void {
    $page = Worker::newContext([])->addInitScript('window.probe = 1')->exposeBinding('answer')->newPage();
    $probe = '[window.probe, typeof window.answer, window.seen]';

    expect($page->evaluate($probe))->toBe([1, 'function', null]);

    $page->setContent('<script>window.seen = window.probe</script>');

    expect($page->evaluate($probe))->toBe([1, 'function', 1]);
});

it('takes the options and the cookies as 5.3.0 sends them in JSON: an object, a JsonSerializable and a backed enum', function (): void {
    $viewport = new ArrayObject(['width' => 500, 'height' => 400]);
    $cookie = new class implements JsonSerializable
    {
        /** @return array<string, mixed> */
        public function jsonSerialize(): array
        {
            return ['name' => 'theme', 'value' => ColorScheme::DARK, 'url' => site()];
        }
    };
    $state = json_decode(json_encode(['cookies' => [['name' => 'first', 'value' => '1', 'url' => site()]], 'origins' => []], JSON_THROW_ON_ERROR));
    $context = Worker::newContext(['viewport' => $viewport, 'storageState' => $state])->addCookies([$cookie]);

    expect($context->newPage()->goto(site().'/index.html')->evaluate('[innerWidth, document.cookie]'))->toBe([500, 'first=1; theme=dark']);
});

it('gives the context back from addInitScript(), addCookies() and setOffline(), as 5.3.0 does for a chain', function (): void {
    $context = Worker::newContext([]);
    $chained = $context->addInitScript('window.probe = 1')->addCookies([['name' => 'probe', 'value' => '1', 'url' => site()]])->setOffline(true)->setOffline(true);

    expect($chained)->toBe($context);
});

it('fails a call on a closed context with the message of Playwright', function (Closure $call): void {
    $context = Worker::newContext([]);
    $context->close();

    expect(fn (): mixed => $call($context))->toThrow(GoneException::class, 'Target page, context or browser has been closed')
        ->and($context->tracing()->path())->toBeNull();
})->with([
    'addCookies()' => [static fn (Context $context): Context => $context->addCookies([['name' => 'a', 'value' => 'b', 'url' => site()]])],
    'newPage()' => [static fn (Context $context): Page => $context->newPage()],
    'addInitScript()' => [static fn (Context $context): Context => $context->addInitScript('1')],
    'exposeBinding()' => [static fn (Context $context): Context => $context->exposeBinding('answer')],
    'setOffline()' => [static fn (Context $context): Context => $context->setOffline(true)],
    'tracing()->start()' => [static function (Context $context): void {
        $context->tracing()->start('closed');
    }],
]);

it('gives one browser with launch(), which is also that of the context of a page', function (): void {
    $browser = Playwright::browser(BrowserType::CHROME)->launch();
    $started = browsers();
    $page = visit(site().'/index.html')->page();

    expect($started)->toHaveCount(1)
        ->and($browser)->toBeInstanceOf(OriginalBrowser::class)
        ->and($page->context()->browser())->toBe($browser)
        ->and(Playwright::browser(BrowserType::CHROME)->launch())->toBe($browser)
        ->and(browsers())->toBe($started);
});

it('opens a context with the options of newContext() only, and names a wrong one', function (): void {
    $browser = Playwright::browser(BrowserType::CHROME)->launch();
    $sized = $browser->newContext(['viewport' => ['width' => 400, 'height' => 300], 'locale' => 'de-DE'])->newPage()->goto(site().'/index.html');
    $plain = $browser->newContext()->newPage()->goto(site().'/index.html');

    expect($sized->evaluate('[innerWidth, innerHeight, navigator.language]'))->toBe([400, 300, 'de-DE'])
        ->and($plain->evaluate('[innerWidth, innerHeight]'))->toBe([1280, 720])
        ->and(fn (): Context => $browser->newContext(['locale' => 1]))->toThrow(BrowserException::class, 'locale: expected string, got number');
});

it('closes a context once, and each context with reset(), while the browser stays', function (): void {
    $browser = Playwright::browser(BrowserType::CHROME)->launch();
    $before = $browser->hasContexts();
    [$first, $second] = [$browser->newContext(), $browser->newContext()];
    $first->close();
    $first->close();

    $closed = [$browser->hasContexts(), $first->isClosed(), $second->isClosed()];
    $browser->reset();

    expect($before)->toBeFalse()
        ->and($closed)->toBe([true, true, false])
        ->and([$browser->hasContexts(), $second->isClosed(), $browser->isClosed()])->toBe([false, true, false])
        ->and($browser->newContext()->isClosed())->toBeFalse();
});

it('refuses a context after close() of the browser, and launches another one', function (): void {
    $browser = Playwright::browser(BrowserType::CHROME)->launch();
    $context = $browser->newContext();
    $open = $browser->isClosed();
    $browser->close();
    $ended = [browsers(), $browser->isClosed(), $context->isClosed()];

    $page = visit(site().'/index.html');
    $next = $page->page()->context()->browser();
    // The closed browser leaves the one that runs alone.
    $browser->close();
    $browser->reset();

    expect($open)->toBeFalse()
        ->and($ended)->toBe([[], true, true])
        ->and(fn (): Context => $browser->newContext())->toThrow(BrowserAlreadyClosedException::class, 'The browser is already closed.')
        ->and($next)->not->toBe($browser)
        ->and(Playwright::browser(BrowserType::CHROME)->launch())->toBe($next)
        ->and([$browser->hasContexts(), $next->hasContexts()])->toBe([false, true])
        ->and($page->script('1'))->toBe(1);
});

it('exposes a binding in each frame of the open pages and in later documents, whose call stays pending', function (): void {
    $page = framesPage();
    $context = $page->page()->context();
    $context->addInitScript('window.atStart = typeof window.answer');
    // A page that has closed takes no binding, and does not fail the call.
    $closing = $context->newPage();
    $closing->evaluate('setTimeout(() => window.close(), 50)');

    expect(fn () => $closing->wait(5))->toThrow(GoneException::class, 'is closed');

    $call = "Promise.race([window.answer('?'), Promise.resolve('pending')])";
    $calls = [];
    $callEach = static function () use ($page, $call, &$calls): void {
        $calls[] = $page->script($call);

        foreach (['same', 'cross'] as $name) {
            $page->withinFrame('#'.$name, static function (AwaitableWebpage $frame) use ($name, $call, &$calls): void {
                $calls[] = $frame->assertSee($name)->script($call);
            });
        }
    };

    $exposed = $context->exposeBinding('answer');
    $callEach();
    $page->refresh();
    $callEach();

    expect($exposed)->toBe($context)
        ->and($calls)->toBe(array_fill(0, 6, 'pending'))
        // A page opened later has the binding before its init scripts.
        ->and($context->newPage()->goto(site().'/index.html')->evaluate('window.atStart'))->toBe('function')
        ->and(fn (): Context => $context->exposeBinding('answer'))->toThrow(BrowserException::class, 'Function "answer" has been already registered');
});

it('takes the reports of a context of newContext() with the binding and the script of visit()', function (): void {
    $context = Playwright::browser(BrowserType::CHROME)->launch()->newContext()->exposeBinding(InitScript::BINDING_NAME);
    $context->addInitScript(InitScript::get());

    $visited = visit(site().'/index.html')->page()->context();

    expect($context->newPage()->goto(site().'/error.html')->javaScriptErrors())->toBe([['message' => 'Uncaught Error: broken by the page']])
        ->and(fn (): Context => $visited->exposeBinding(InitScript::BINDING_NAME))->toThrow(BrowserException::class, 'Function "__pestBrowserReport" has been already registered');
});

it('takes the reports of a new page before its first navigation', function (): void {
    $context = Worker::newContext([])->exposeBinding(InitScript::BINDING_NAME);
    $context->addInitScript(InitScript::get());

    $page = $context->newPage();
    $page->evaluate("console.log('on the empty page')");

    expect($page->url())->toBe('about:blank')
        ->and($page->consoleLogs())->toBe([['message' => 'on the empty page']]);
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

it('closes one page with close(), and its context and the other page of it go on', function (): void {
    $page = opened(site().'/index.html');
    $tab = $page->page();
    $other = $tab->context()->newPage();
    $before = [$tab->isClosed(), $other->isClosed()];
    $tab->close();
    // A second call does nothing, as in 5.3.0.
    $tab->close();
    $tab->context()->setOffline(true);
    $tab->context()->addInitScript('window.probe = 1');

    expect($before)->toBe([false, false])
        ->and([$tab->isClosed(), $other->isClosed()])->toBe([true, false])
        ->and($other->evaluate('navigator.onLine'))->toBeFalse()
        ->and(Worker::lastPage())->toBe($other)
        ->and(failure(fn (): mixed => $page->script('1')))
        ->toBe('Runtime.evaluate failed: the page '.site().'/index.html is closed. A page closes by `close()`, at the end of its test, at a restart of the browser with other flags, or by itself.')
        // The failure of a closed page has no picture.
        ->and(failureScreenshot())->toBeNull();

    Playwright::close();
    $other->close();

    expect($other->isClosed())->toBeTrue()
        ->and(visit(site().'/index.html')->script('1'))->toBe(1);
});

it('tells with isClosed() alone that a page closed itself', function (): void {
    // A page with one entry in its history may close itself.
    $page = opened(site().'/index.html')->page()->context()->newPage();
    $page->evaluate('setTimeout(() => window.close(), 100)');

    expect(within(5, $page->isClosed(...)))->toBeTrue();
});

it('closes a crashed page with close()', function (): void {
    $page = opened(site().'/index.html')->page();

    expect(fn (): array => $page->send('Page.crash'))->toThrow(GoneException::class, 'crashed')
        ->and($page->isClosed())->toBeFalse();

    $page->close();

    expect($page->isClosed())->toBeTrue();
});

it('names a page that the browser does not close in time', function (): void {
    $page = opened(site().'/index.html')->page();
    Playwright::setTimeout(500);
    $restore = forgeMessages(workerChrome()->connection(), static fn (array $message, ?array $call): ?array => ($call['method'] ?? null) === 'Target.closeTarget' ? null : $message);

    try {
        expect(fn () => $page->close())
            ->toThrow(TimeoutException::class, sprintf('The end of the page did not happen within 500 ms on %s/index.html.', site()));
    } finally {
        $restore();
    }
});
