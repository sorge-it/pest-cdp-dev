<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use SorgeIt\HttpServer\Server;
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
