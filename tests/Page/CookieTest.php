<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Playwright\Context;

it('sends the cookies of withCookie() and withCookies() with the first request, and names a cookie that Playwright refuses', function (): void {
    $page = visit(site().'/echo.php')
        ->withCookie('first', 'one')
        ->withCookies([
            ['name' => 'second', 'value' => 'two'],
            ['name' => 'third', 'value' => '3', 'domain' => '127.0.0.1', 'path' => '/', 'expires' => time() + 3_600, 'httpOnly' => true, 'sameSite' => 'Lax', 'unknown' => 'dropped'],
        ])
        // A URL gives the path of its directory: this cookie goes only below `/elsewhere/`.
        ->withCookie('elsewhere', 'x', ['url' => site().'/elsewhere/page'])
        ->withCookie('partitioned', 'p', ['domain' => '127.0.0.1', 'path' => '/', 'secure' => true, 'sameSite' => 'None', 'partitionKey' => 'https://example.com']);
    $header = $page->script('headers.cookie');
    assert(is_string($header));
    $sent = explode('; ', $header);
    sort($sent);
    $context = new ReflectionProperty(Context::class, 'id')->getValue($page->page()->context());
    $answer = workerChrome()->send('Storage.getCookies', ['browserContextId' => $context]);
    $stored = array_column(is_array($answer['cookies'] ?? null) ? $answer['cookies'] : [], null, 'name');

    expect($sent)->toBe(['first=one', 'second=two', 'third=3'])
        ->and($page->script('document.cookie'))->toBe('first=one; second=two')
        ->and(data_get($stored, 'elsewhere.path'))->toBe('/elsewhere/')
        ->and(data_get($stored, 'partitioned.partitionKey'))->toBe(['topLevelSite' => 'https://example.com', 'hasCrossSiteAncestor' => true]);

    expect(failure(fn (): mixed => visit(site().'/echo.php')->withCookie('a', 'b', ['path' => '/x'])->url()))->toBe('Cookie should have either url or path')
        // An array with keys of its own goes to Playwright as an object.
        // @phpstan-ignore argument.type
        ->and(failure(fn (): mixed => visit(site().'/echo.php')->withCookies(['first' => ['name' => 'a', 'value' => 'b']])->url()))->toBe('cookies: expected array, got object');

    foreach ([
        [['name' => 'a', 'value' => 'b', 'sameSite' => 'lax'], 'cookies[0].sameSite: expected one of (Strict|Lax|None)'],
        [['value' => 'b'], 'cookies[0].name: expected string, got undefined'],
        [['name' => 'a', 'value' => 'b', 'expires' => 'soon'], 'cookies[0].expires: expected float, got string'],
        [['name' => 'a', 'value' => 'b', 'httpOnly' => 1], 'cookies[0].httpOnly: expected boolean, got number'],
        [['name' => 'a', 'value' => 'b', 'domain' => '127.0.0.1'], 'Cookie should have a url or a domain/path pair'],
        [['name' => 'a', 'value' => 'b', 'url' => site().'/', 'domain' => '127.0.0.1'], 'Cookie should have either url or domain'],
        [['name' => 'a', 'value' => 'b', 'expires' => -2], 'Cookie should have a valid expires, only -1 or a positive number for the unix timestamp in seconds is allowed'],
        [['name' => 'a', 'value' => 'b', 'url' => 'about:blank'], 'Blank page can not have cookie "a"'],
        [['name' => 'a', 'value' => 'b', 'url' => 'data:text/plain,x'], 'Data URL page can not have cookie "a"'],
        [['name' => 'a', 'value' => 'b', 'url' => 'example.org/a'], 'Invalid URL'],
    ] as [$cookie, $message]) {
        expect(failure(fn (): mixed => visit(site().'/echo.php')->withCookies([$cookie])->url()))->toBe($message);
    }
});
