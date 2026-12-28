<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Playwright\UrlPattern;

/** A pattern that takes each URL. */
const ANY_URL = ['hash' => '*', 'hostname' => '*', 'password' => '*', 'pathname' => '*', 'port' => '*', 'protocol' => '*', 'search' => '*', 'username' => '*'];

it('matches a URL as the URLPattern of Chrome does', function (): void {
    $patterns = [
        'https://example.com/api/*', '/users/:id', 'https://*.example.com/', 'https://{sub.}?example.com/:a/:b?', '/books/:id(\\d+)', '/books{/old}?', '/a{b}c/x', '/a{/:x}*', '/a/:x+', '/a/:x*',
        '*://*:*/x', 'http://h:8080/*?q=*', 'http{s}?://*.co/**', '/foo.:ext(png|jpg)', '/:a-:b', '?a=:x&b=(\\w+)', '#:h', '/über/:n', '/a b', 'https://user:*@h/*', 'data\\:*', 'file:///x/*',
        '/x/(.*)/y', 'ws{s}?://h/*', '/{:a.}?b', 'http://[\\:\\:1]/*', 'https://example.com:443/*', '/a(b|(?:c|e))?d', '/([a-z]{2,3})/x', 'http://localhost/\\:id', 'https://(a|b).x/', '/p/:id{.json}?', '(http|https)://h/',
        '/A/:B', 'about\\:blank', '*://*:*/*',
    ];
    $urls = [
        'https://example.com/api/', 'https://example.com/api/x/y', 'http://example.com/API/x', 'https://a.example.com/', 'https://a.b.example.com/', 'https://sub.example.com/1/2', 'https://example.com/1',
        'http://localhost/users/42', 'http://localhost/users/', 'http://localhost/USERS/a/b', 'http://localhost/books/12', 'http://localhost/books/x', 'http://localhost/books', 'http://localhost/books/old',
        'http://localhost/a', 'http://localhost/a/1/2/3', 'http://localhost/a/', 'http://localhost:81/x', 'http://h/x', 'http://h:8080/z?q=1', 'http://h:8080/z', 'https://q.co/a/b', 'http://localhost/foo.png',
        'http://localhost/foo.PNG', 'http://localhost/foo.gif', 'http://localhost/x-y', 'http://localhost/x-y-z', 'http://localhost/?a=1&b=2', 'http://localhost/?a=1&b=-', 'http://localhost/#top',
        'http://localhost/%C3%BCber/1', 'http://localhost/a%20b', 'https://user:pw@h/1', 'data:text/plain,x', 'file:///x/y', 'http://localhost/x/1/2/y', 'ws://h/s', 'wss://h/s', 'http://localhost/b',
        'http://localhost/q.b', 'http://[::1]/1', 'https://example.com:444/1', 'http://localhost/abd', 'http://localhost/ad', 'http://localhost/abc/x', 'http://localhost/:id', 'https://a.x/', 'https://c.x/',
        'http://localhost/p/1.json', 'http://localhost/p/1', 'http://h/', 'http://localhost/a/q', 'about:blank', 'http://localhost/',
    ];
    /** @var list<array{array<string, string>, list<bool>}> $chrome */
    $chrome = opened(site().'/index.html')->page()->evaluate(<<<'JS'
        ([patterns, urls, names]) => patterns.map((text) => {
            const pattern = /^[\/?#]/.test(text) ? new URLPattern(text, 'http://localhost', { ignoreCase: true }) : new URLPattern(text, { ignoreCase: true });
            const components = Object.fromEntries(names.map((name) => [name, pattern[name]]));

            return [components, urls.map((url) => new URLPattern(components, { ignoreCase: true }).test(url))];
        })
        JS, [$patterns, $urls, UrlPattern::COMPONENTS]);

    foreach ($chrome as $index => [$components, $matches]) {
        $pattern = new UrlPattern($components);

        expect(array_combine($urls, array_map($pattern->matches(...), $urls)))->toBe(array_combine($urls, $matches), $patterns[$index]);
    }

    expect(new UrlPattern(ANY_URL)->matches('no URL'))->toBeFalse();
});

it('refuses a pattern that Chrome refuses', function (string $path): void {
    expect(opened(site().'/index.html')->page()->evaluate('(pathname) => { try { new URLPattern({ pathname }); } catch ({ message }) { return message; } }', $path))
        ->toStartWith($message = sprintf("Failed to construct 'URLPattern': Invalid pathname pattern '%s'.", $path))
        ->and(static fn (): UrlPattern => new UrlPattern([...ANY_URL, 'pathname' => $path]))->toThrow(BrowserException::class, $message);
})->with(['/{a', '/a}', '/(a', '/:', '/:1', '/a+', '/*?+', '/(?<x>a)', '/(a(b))', '/\\', '/()', '/([z-a])', '/{:a', '/?', '/(?a)', '/a(?:b|c)?d']);

it('refuses a set operation of the flag v, which Chrome knows', function (string $path): void {
    expect(static fn (): UrlPattern => new UrlPattern([...ANY_URL, 'pathname' => $path]))
        ->toThrow(BrowserException::class, sprintf("Failed to construct 'URLPattern': Invalid pathname pattern '%s'.", $path));
})->with(['/([[a-z]--[b]])', '/([\\w&&[b]])', '/([[a-c]x])']);

it('matches a group that holds only text', function (): void {
    $pattern = new UrlPattern([...ANY_URL, 'pathname' => '/a{b}c/:id']);

    expect(array_map($pattern->matches(...), ['http://a/abc/1', 'http://a/ac/1']))->toBe([true, false]);
});

it('matches a bracket that is no class', function (): void {
    $pattern = new UrlPattern([...ANY_URL, 'pathname' => '/(\\[a[\\[b]+)']);

    expect(array_map($pattern->matches(...), ['http://a/[a[b', 'http://a/[ac']))->toBe([true, false]);
});

it('refuses a pattern that is no UTF-8', function (): void {
    expect(static fn (): UrlPattern => new UrlPattern([...ANY_URL, 'pathname' => "/\xff"]))->toThrow(BrowserException::class, "Failed to construct 'URLPattern': Invalid pathname pattern");
});

it('takes the requests that a URLPattern matches', function (): void {
    $page = opened(site().'/index.html')->page();
    ran($page, 'setNetworkInterceptionPatterns', ['patterns' => [['urlPattern' => [...ANY_URL, 'pathname' => '/network.:type']]]]);
    $abort = static function (array $event): void {
        if ($event['method'] === 'route') {
            execute(guidOf($event, 'route'), 'abort');
        }
    };
    $fetch = static fn (string $path): mixed => valueOf(messagesOf($page, sprintf("fetch('%s').then(() => 'done', () => 'failed')", $path), $abort));

    expect([$fetch('/network.js'), $fetch('/index.html')])->toBe([['s' => 'failed'], ['s' => 'done']])
        ->and(static fn (): mixed => execute($page, 'setNetworkInterceptionPatterns', ['patterns' => [['urlPattern' => ['pathname' => '/a']]]]))
        ->toThrow(ExpectationFailedException::class, 'patterns[0].urlPattern.hash: expected string, got undefined');
});
