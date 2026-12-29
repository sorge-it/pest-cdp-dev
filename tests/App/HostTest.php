<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Configuration;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;

/**
 * The port of the running app server, with its colon.
 */
function serverPort(): string
{
    $server = ServerManager::instance()->served();
    assert($server instanceof Server);

    return substr($server->address(), (int) strrpos($server->address(), ':'));
}

/**
 * A route that names the host of its request, the URLs of `route()`, `url()` and `asset()`, and
 * its cookie `probe`.
 */
function hostRoute(string $path): void
{
    Route::name(ltrim($path, '/'))->get($path, static fn (Request $request): string => sprintf('<!DOCTYPE html><title>%s</title><p id="route">%s</p><p id="url">%s</p><p id="asset">%s</p><p id="cookie">%s</p>', $request->getHost(), route(ltrim($path, '/')), url('/x'), asset('a.css'), $request->cookies->getString('probe')));
}

it('opens a path on the host of withHost(), and the app sees that host in the request, in Route::domain() and in route() (A10)', function (): void {
    app()->usePublicPath(__DIR__.'/../Fixtures/public');
    hostRoute('/where');
    Route::domain('{account}.localhost')->get('/account', static fn (string $account): string => '<!DOCTYPE html><title>'.$account.'</title>');
    Route::get('/script', static fn (): string => '<!DOCTYPE html><script src="/app.js"></script>');

    $page = visit('/where?a=1')->withHost('app.localhost');
    $port = serverPort();
    // A full URL keeps its own host, also for a later path of navigate(), and the server does not
    // answer the host of withHost().
    $full = visit('http://127.0.0.1'.$port.'/where')->withHost('full.localhost');
    $full->navigate('/where?b=2');

    expect($page->url())->toBe('http://app.localhost'.$port.'/where?a=1')
        ->and($page->script('document.title'))->toBe('app.localhost')
        ->and($page->text('#route'))->toBe('http://app.localhost'.$port.'/where')
        ->and($page->text('#url'))->toBe('http://app.localhost'.$port.'/x')
        ->and($page->text('#asset'))->toBe('http://app.localhost'.$port.'/a.css')
        // A built script names the host of the page as its asset URL.
        ->and(visit('/script')->withHost('app.localhost')->script('window.base'))->toBe('http://app.localhost'.$port.'/style.css')
        ->and(visit('/account', ['host' => 'acme.localhost'])->script('document.title'))->toBe('acme')
        // The first setting wins, also the option before the chain.
        ->and(visit('/where')->withHost('first.localhost')->withHost('second.localhost')->script('document.title'))->toBe('first.localhost')
        ->and(visit('/where', ['host' => 'option.localhost'])->withHost('chain.localhost')->script('document.title'))->toBe('option.localhost')
        // A full URL stays as it is, and a host that is not a string counts for nothing.
        ->and([$full->url(), $full->script('document.title')])->toBe(['http://127.0.0.1'.$port.'/where?b=2', '127.0.0.1'])
        ->and(askServerAs('full.localhost'.$port, '/where'))->toStartWith('HTTP/1.1 421')
        ->and(visit('/where', ['host' => 42])->script('document.title'))->toBe('127.0.0.1')
        // The browser resolves the name; a name that no DNS knows does not open.
        ->and(withoutPicture(failure(fn (): mixed => visit('/where')->withHost('app.invalid')->url())))->toStartWith('net::ERR_NAME_NOT_RESOLVED at http://app.invalid'.$port.'/where');
});

it('keeps the host of withHost() for a path of navigate()', function (): void {
    hostRoute('/first');
    hostRoute('/second');

    $page = visit('/first')->withHost('app.localhost')->withCookie('probe', 'of the host');
    $page->navigate('/second?b=2');

    expect($page->url())->toBe('http://app.localhost'.serverPort().'/second?b=2')
        ->and($page->script('document.title'))->toBe('app.localhost')
        ->and($page->text('#cookie'))->toBe('of the host');
});

it('writes the URLs of the app as paths into the code of the recorder', function (): void {
    hostRoute('/first');
    hostRoute('/second');
    $code = static function (PendingAwaitablePage $visited): array {
        $visited->url();
        $page = $visited->page();
        $file = recordedFile($page);
        execute(mainFrame($page), 'goto', ['url' => str_replace('/first', '/second?b=2#rows', $page->url())]);
        // The recorder tells only the last one of two navigations in short time.
        recordedLines($page, $file, '/second');
        execute(mainFrame($page), 'goto', ['url' => 'http://127.0.0.1'.serverPort().'/first']);

        return recordedLines($page, $file, '->navigate(');
    };

    expect($code(visit('/first')))->toBe(["\$page = visit('/second?b=2');", "\$page->script('location.hash = \"#rows\"');", '$page->refresh();', "\$page->navigate('/first');"])
        ->and($code(visit('/first')->withHost('app.localhost')))
        ->toBe(["\$page = visit('/second?b=2', ['host' => 'app.localhost']);", "\$page->script('location.hash = \"#rows\"');", '$page->refresh();', sprintf("\$page->navigate('http://127.0.0.1%s/first');", serverPort())]);
});

it('answers the host of withHost() of the test, and each other host still with 421', function (): void {
    hostRoute('/hello');

    visit('/hello')->withHost('app.localhost')->assertTitle('app.localhost');
    // The browser sends the name in lower case.
    visit('/hello', ['host' => 'Option.Localhost'])->assertTitle('option.localhost');
    $port = serverPort();

    expect(askServerAs('app.localhost'.$port, '/hello'))->toStartWith('HTTP/1.1 200')->toContain('<title>app.localhost</title>')
        ->and(askServerAs('option.localhost'.$port, '/hello'))->toStartWith('HTTP/1.1 200')
        ->and(askServerAs('other.localhost'.$port, '/hello'))->toStartWith('HTTP/1.1 421')->not->toContain('<title>')
        ->and(askServerAs('app.localhost:1', '/hello'))->toStartWith('HTTP/1.1 421')
        ->and(askServerAs('app.localhost', '/hello'))->toStartWith('HTTP/1.1 421');
});

it('opens a full URL on the host of Configuration::withHost() as the first page of the test', function (): void {
    hostRoute('/where');

    try {
        pest()->browser()->withHost('run.localhost');
        $title = visit('http://run.localhost'.serverPort().'/where')->script('document.title');
    } finally {
        Playwright::setHost(null);
    }

    expect($title)->toBe('run.localhost');
});

it('opens each path of the run on the host of Configuration::withHost(), unless the page names its own', function (): void {
    hostRoute('/where');

    try {
        // Before the app server runs, as in `tests/Pest.php`.
        $configuration = pest()->browser()->withHost('run.localhost');
        $set = Playwright::host();
        $page = visit('/where');
        $page->assertTitle('run.localhost');
        $port = serverPort();
        $run = [$page->url(), $page->text('#route'), $page->text('#url')];
        $own = [
            visit('/where')->withHost('page.localhost')->script('document.title'),
            visit('/where', ['host' => 'option.localhost'])->script('document.title'),
            visit('http://127.0.0.1'.$port.'/where')->script('document.title'),
        ];
        $answers = [askServerAs('run.localhost'.$port, '/where'), askServerAs('Run.Localhost'.$port, '/where')];

        // The server answers the host of the run before a page of the test opens on it.
        Playwright::setHost('later.localhost');
        $answers[] = askServerAs('later.localhost'.$port, '/where');

        // While the app server runs, the URLs of the app follow at once.
        pest()->browser()->withHost('next.localhost');
        $following = [config('app.url'), url('/x'), asset('a.css')];
        $next = visit('/where')->script('document.title');

        pest()->browser()->withHost(null);
        $back = [Playwright::host(), config('app.url'), visit('/where')->script('document.title'), askServerAs('later.localhost'.$port, '/where')];
    } finally {
        Playwright::setHost(null);
    }

    expect($configuration)->toBeInstanceOf(Configuration::class)
        ->and($set)->toBe('run.localhost')
        ->and($run)->toBe(['http://run.localhost'.$port.'/where', 'http://run.localhost'.$port.'/where', 'http://run.localhost'.$port.'/x'])
        ->and($own)->toBe(['page.localhost', 'option.localhost', '127.0.0.1'])
        ->and($answers[0])->toStartWith('HTTP/1.1 200')->toContain('<title>run.localhost</title>')
        ->and($answers[1])->toStartWith('HTTP/1.1 200')
        ->and($answers[2])->toStartWith('HTTP/1.1 200')->toContain('<title>later.localhost</title>')
        ->and($following)->toBe(['http://next.localhost'.$port, 'http://next.localhost'.$port.'/x', 'http://next.localhost'.$port.'/a.css'])
        ->and($next)->toBe('next.localhost')
        ->and($back[0])->toBeNull()
        ->and($back[1])->toBe('http://127.0.0.1'.$port)
        ->and($back[2])->toBe('127.0.0.1')
        ->and($back[3])->toStartWith('HTTP/1.1 421')
        // Without the host, a page that expects it fails and names the address of the server.
        ->and(withoutPicture(failure(fn (): mixed => visit('/where')->assertTitle('run.localhost'))))
        ->toBe(failure(fn (): mixed => expect('127.0.0.1')->toBe('run.localhost', sprintf("Expected page title to be '[run.localhost]' but found '[127.0.0.1]' on the page initially with the url [http://127.0.0.1%s/where].", $port))));
});
