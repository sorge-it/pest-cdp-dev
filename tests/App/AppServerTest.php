<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\ResponseFactory;
use Livewire\LivewireManager;
use Pest\Browser\Execution;
use Pest\TestSuite;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Drivers\FormBody;
use SorgeIt\PestPluginBrowserCdp\Drivers\LaravelHttpServer;
use SorgeIt\PestPluginBrowserCdp\Limits;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;
use SorgeIt\PestPluginBrowserCdp\Plugin;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;
use Tighten\Ziggy\BladeRouteGenerator;

/**
 * The body of an answer of the HTTP client of Laravel, which gives a promise only in a pool.
 */
function clientBody(mixed $response): string
{
    assert($response instanceof Response);

    return $response->body();
}

/**
 * The instance `probe` that the app binds scoped in a test.
 *
 * @return ArrayObject<array-key, mixed>
 */
function scopedProbe(): ArrayObject
{
    $probe = app('probe');
    assert($probe instanceof ArrayObject);

    return $probe;
}

/**
 * The address the server of an earlier test listened on, kept for a later one.
 */
function previousAddress(?string $address = null): string
{
    /** @var string $kept */
    static $kept = '';

    return $kept = $address ?? $kept;
}

it('serves a route of the test, and the page sees config() set at run time', function (): void {
    Route::get('/hello', static fn (): string => '<!DOCTYPE html><title>'.config()->string('probe.name').'</title>');
    config(['probe.name' => 'set in the test']);

    $page = visit('/hello');

    expect($page->script('document.title'))->toBe('set in the test')
        ->and($page->url())->toStartWith('http://127.0.0.1:')->toEndWith('/hello');
});

it('runs no process besides the browser, its child processes and its watchdog while the browser runs: the app server runs in the test process, without Node (B5)', function (): void {
    Route::get('/alone', static fn (): string => '<!DOCTYPE html><title>alone</title><p>Alone</p>');
    visit('/alone')->assertSee('Alone');

    $ps = new Process(['ps', '-A', '-o', 'pid=,ppid=,stat=,command=']);
    $ps->run();

    $commands = [];

    foreach (explode("\n", trim($ps->getOutput())) as $line) {
        [$pid, $ppid, $stat, $command] = (preg_split('/\s+/', trim($line), 4) ?: []) + ['', '', '', ''];

        // The server of the pages in tests/Fixtures/site, `ps` itself and a process that has
        // ended, which waits to be reaped, belong to the test or to no one.
        if ((int) $ppid === getmypid() && ! str_contains($command, ' -S ') && ! str_starts_with($command, 'ps ') && ! str_starts_with($stat, 'Z')) {
            $commands[(int) $pid] = $command;
        }
    }

    expect($commands)->toHaveCount(2, implode("\n", $commands))
        ->and(array_filter($commands, static fn (string $command): bool => str_contains($command, 'watchdog.php')))->toHaveCount(1);
});

it('shows the user of actingAs() without a login', function (): void {
    $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Ada']));
    Route::get('/me', static fn (): string => (string) Auth::id());

    expect(visit('/me')->script('document.body.innerText'))->toBe('7');
});

it('shows rows of an open transaction of the test', function (): void {
    Schema::create('probes', static function (Blueprint $table): void {
        $table->string('name');
    });
    DB::beginTransaction();
    DB::table('probes')->insert(['name' => 'not committed']);
    Route::get('/rows', static function (): string {
        $name = DB::table('probes')->value('name');
        assert(is_string($name));

        return $name;
    });

    expect(visit('/rows')->script('document.body.innerText'))->toBe('not committed');

    DB::rollBack();
});

it('answers requests of the app with the fakes of the test', function (): void {
    Http::fake(['example.test/*' => Http::response('faked by the test')]);
    Route::get('/out', static fn (): string => clientBody(Http::get('https://example.test/a')));

    expect(visit('/out')->script('document.body.innerText'))->toBe('faked by the test');
});

it('repeats an expectation of the test with Execution::waitForExpectation() until it passes, while the app answers the page', function (): void {
    Http::fake();
    Route::get('/later', static fn (): string => '<script>setTimeout(() => fetch("/sent"), 200)</script>');
    Route::get('/sent', static fn (): string => clientBody(Http::get('https://example.test/a')));
    visit('/later')->url();
    $attempts = 0;
    $count = Assert::getCount();

    $value = Execution::instance()->waitForExpectation(static function () use (&$attempts): string {
        $attempts++;
        Http::assertSentCount(1);

        return 'sent';
    });

    // Only the assertion of the attempt that passed counts.
    expect(Assert::getCount() - $count)->toBe(1)
        ->and($value)->toBe('sent')
        ->and($attempts)->toBeGreaterThan(1);
});

it('fails with the last failure of the expectation when the timeout of Execution::waitForExpectation() has passed, also without a page', function (): void {
    Playwright::setTimeout(100);
    $started = hrtime(true);
    $count = Assert::getCount();

    $message = failure(static fn (): mixed => Execution::instance()->waitForExpectation(static function (): void {
        Assert::assertSame('sent', 'waiting');
    }));

    // The assertion of the last attempt counts, so Pest does not call the test risky.
    expect(Assert::getCount() - $count)->toBe(1)
        ->and($message)->toContain('Failed asserting that two strings are identical.')
        ->and((hrtime(true) - $started) / 1e6)->toBeGreaterThanOrEqual(100);
});

it('repeats an expectation of Execution::waitForExpectation() in which a call of page() runs out of time', function (): void {
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title><p id="late" hidden>Late</p>');
    $page = opened('/page')->page();
    $attempts = 0;

    Execution::instance()->waitForExpectation(static function () use ($page, &$attempts): void {
        if ($attempts++ === 1) {
            $page->evaluate('document.getElementById("late").hidden = false');
        }

        $page->locator('#late')->waitFor(['timeout' => 200]);
    });

    expect($attempts)->toBeGreaterThan(1);
});

it('gives no attempt of Execution::waitForExpectation() more than the timeout, as 5.3.0', function (): void {
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');
    $page = opened('/page')->page();
    Playwright::setTimeout(300);

    expect(failure(static fn (): mixed => Execution::instance()->waitForExpectation(static fn () => $page->locator('#never')->waitFor())))
        ->toContain('did not happen within 300 ms');
});

it('keeps the failure of the expectation of Execution::waitForExpectation() when the page crashes during the wait', function (): void {
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');
    $page = opened('/page')->page();
    Playwright::setTimeout(2_000);
    $attempts = 0;

    $message = failure(static fn (): mixed => Execution::instance()->waitForExpectation(static function () use ($page, &$attempts): void {
        if ($attempts++ === 0) {
            $page->notify('Page.crash', []);
        }

        Assert::assertSame('sent', 'waiting');
    }));

    expect($message)->toContain('Failed asserting that two strings are identical.')
        ->and($page->isOpen())->toBeFalse();
});

it('throws an error of the app into the test under withoutExceptionHandling()', function (): void {
    $this->withoutExceptionHandling();
    Http::preventStrayRequests();
    Route::get('/stray', static fn (): string => clientBody(Http::get('https://example.org/')));

    expect(fn (): mixed => visit('/stray')->url())->toThrow(StrayRequestException::class);
});

it('throws an error of the app after the page loaded before a failure of the browser', function (): void {
    $this->withoutExceptionHandling();
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');
    Route::get('/boom', static fn (): never => throw new RuntimeException('broken by the app'));

    $page = opened('/page');
    Playwright::setTimeout(1_000);
    // The app fails after the page loaded, as for a request of a script.
    expect(askServer('/boom'))->toStartWith('HTTP/1.1 500')
        ->and(fn (): mixed => $page->waitForEvent('idle'))->toThrow(RuntimeException::class, 'broken by the app');
});

it('throws an error of the app after the page loaded before a failed assertion, and counts no assertion for it', function (): void {
    $this->withoutExceptionHandling();
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title><p>On the page</p>');
    Route::get('/boom', static fn (): never => throw new RuntimeException('broken by the app'));

    $page = visit('/page')->assertSee('On the page');
    Playwright::setTimeout(1_000);
    $answer = askServer('/boom');
    $count = Assert::getCount();
    $thrown = null;

    try {
        $page->assertSee('Not on the page');
    } catch (RuntimeException $runtimeException) {
        $thrown = $runtimeException->getMessage();
    }

    // The test ends with the error of the app, which PHPUnit never calls risky.
    expect(Assert::getCount())->toBe($count)
        ->and($answer)->toStartWith('HTTP/1.1 500')
        ->and($thrown)->toBe('broken by the app');
});

it('keeps the error of the app for the icon out of the test, as Chromium asks for it without the page', function (bool $handled): void {
    if (! $handled) {
        $this->withoutExceptionHandling();
    }

    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title><p>On the page</p>');

    $page = visit('/page');

    expect(askServer('/favicon.ico'))->toStartWith('HTTP/1.1 404 Not Found')
        ->and(ServerManager::instance()->http()->lastThrowable())->toBeNull()
        ->and(fn (): mixed => $page->assertSee('On the page'))->not->toThrow(Throwable::class);
})->with(['without exception handling' => [false], 'with exception handling' => [true]]);

it('shows the error page of the app without its debug output, as pest-plugin-browser does, and keeps app.debug of the test', function (): void {
    config(['app.debug' => true]);
    Route::get('/boom', static fn (): never => throw new RuntimeException('broken by the app'));

    $page = visit('/boom');

    expect($page->script('document.title'))->toBe('Server Error')
        ->and($page->script('document.documentElement.textContent'))->not->toContain('broken by the app')
        ->and(config('app.debug'))->toBeTrue();
});

it('names the last error of the app in the message of a failed assertion, as pest-plugin-browser does', function (): void {
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title><p>On the page</p>');
    Route::get('/boom', static fn (): never => throw new RuntimeException('broken by the app'));

    $page = visit('/page')->assertSee('On the page');
    // The picture has the timeout of the page; 2000 ms leave it room on a loaded host.
    Playwright::setTimeout(2_000);
    expect(askServer('/boom'))->toStartWith('HTTP/1.1 500');

    $message = failure(fn (): mixed => $page->assertSee('Not on the page'));

    expect(failureScreenshot())->not->toBeNull()
        ->and($message)->toContain("].\n\nThe following exception was thrown by the HTTP server:\nRuntimeException: broken by the app\n\nStack trace:\n#0 ");
});

it('names the server in every URL the app makes, although the app forces https', function (): void {
    Route::get('/link', static fn (): string => url('/target').' '.asset('a.css'));

    $page = visit('/link');
    $base = substr($page->url(), 0, -strlen('/link'));

    expect($page->script('document.body.innerText'))->toBe($base.'/target '.$base.'/a.css');
});

it('serves files of public/, and points a script at the server', function (): void {
    app()->usePublicPath(__DIR__.'/../Fixtures/public');
    Route::get('/script', static fn (): string => '<!DOCTYPE html><script src="/app.js"></script>');

    $page = visit('/script');
    $base = substr($page->url(), 0, -strlen('/script'));

    expect($page->script('window.base'))->toBe($base.'/style.css');
});

it('passes a form post and the cookies of the page and of the test to the app', function (): void {
    $this->withUnencryptedCookie('given', 'by the test');
    Route::get('/form', static fn (): string => '<!DOCTYPE html><title>form</title>');
    Route::post('/form', static fn (Request $request): string => $request->string('name').' / '.$request->cookies->getString('probe').' / '.$request->cookies->getString('given'));

    $page = visit('/form');
    $page->script("document.cookie = 'probe=from the page'");

    expect($page->script("fetch('/form', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'name=Ada' }).then((r) => r.text())"))
        ->toBe('Ada / from the page / by the test');
});

it('serves no file outside public/ and no path with a NUL byte, but a file behind a link inside it', function (): void {
    // A temporary public/ with a link, as `php artisan storage:link` makes one.
    $root = __DIR__.'/../../.tmp/tests/public-'.bin2hex(random_bytes(4));
    mkdir($root.'/public', 0o755, true);
    mkdir($root.'/storage');
    file_put_contents($root.'/storage/kept.txt', 'kept');
    symlink($root.'/storage', $root.'/public/storage');
    file_put_contents($root.'/secret.txt', 'secret');
    app()->usePublicPath($root.'/public');
    $this->beforeApplicationDestroyed(static function () use ($root): void {
        (new Filesystem)->deleteDirectory($root);
    });

    ServerManager::instance()->http()->bootstrap();

    expect(askServer('/../secret.txt'))->toStartWith('HTTP/1.1 404')->not->toContain('secret')
        ->and(askServer('/%2e%2e/secret.txt'))->toStartWith('HTTP/1.1 404')->not->toContain('secret')
        // `is_file()` is false for a path with a NUL byte, so the cut-off name serves nothing. The
        // app answers 404, or 403 in the lowest versions of Laravel.
        ->and(askServer('/storage/kept.txt%00.png'))->toMatch('#^HTTP/1\.1 40[34] #')->not->toEndWith('kept')
        ->and(askServer('/storage/kept.txt'))->toStartWith('HTTP/1.1 200')->toEndWith('kept');
});

it('answers a request for another host with 421 and without the app, so DNS rebinding reaches no route and no file', function (): void {
    app()->usePublicPath(__DIR__.'/../Fixtures/public');
    $calls = 0;
    Route::get('/secret', static function () use (&$calls): string {
        $calls++;

        return 'secret';
    });
    ServerManager::instance()->http()->bootstrap();
    $server = ServerManager::instance()->served();
    assert($server instanceof Server);
    [, $port] = explode(':', $server->address());

    expect(askServerAs('attacker.example:'.$port, '/secret'))->toStartWith('HTTP/1.1 421')->not->toContain('secret')
        ->and(askServerAs('localhost:'.$port, '/app.js'))->toStartWith('HTTP/1.1 421')->not->toContain('window.base')
        ->and(askServerAs('', '/secret'))->toStartWith('HTTP/1.1 4')->not->toContain('secret')
        ->and($calls)->toBe(0)
        ->and(askServer('/secret'))->toStartWith('HTTP/1.1 200')->toEndWith('secret')
        ->and($calls)->toBe(1);
});

it('collects cycles after a test that only started the server of the app', function (): void {
    ServerManager::instance()->http()->bootstrap();
    $runs = gc_status()['runs'];
    Plugin::afterEach();

    expect(gc_status()['runs'] - $runs)->toBe(1)
        ->and(ServerManager::instance()->served())->toBeNull();
});

it('passes a post of 6 MB from the page to the app, and answers one of 9 MB with 413 (A8)', function (): void {
    Route::get('/upload', static fn (): string => '<!DOCTYPE html><title>upload</title>');
    Route::post('/upload', static fn (Request $request): string => (string) strlen($request->getContent()));
    $page = visit('/upload');

    expect($page->script("fetch('/upload', { method: 'POST', body: new Uint8Array(6 << 20) }).then((r) => r.text())"))->toBe((string) (6 << 20))
        ->and($page->script("fetch('/upload', { method: 'POST', body: new Uint8Array(9 << 20) }).then((r) => r.status)"))->toBe(413);
});

it('passes a URL-encoded or multipart form to the app as PHP and the installed Symfony read it, within the limits of PHP, and deletes its uploads (A9)', function (): void {
    Route::get('/form', static fn (): string => '<!DOCTYPE html><title>form</title>');
    $paths = [];
    Route::match(['POST', 'PUT', 'PATCH', 'OPTIONS'], '/form', static function (Request $request) use (&$paths): array {
        $files = [];

        foreach (Arr::dot($request->allFiles()) as $name => $file) {
            assert($file instanceof UploadedFile);
            $paths[] = $file->getPathname();
            $files[$name] = [$file->getClientOriginalName(), $file->getClientMimeType(), $file->get()];
        }

        return ['fields' => $request->post(), 'files' => $files, 'empty' => $request->hasFile('none')];
    });
    $page = visit('/form');
    $symfony = str_contains((string) file_get_contents((string) new ReflectionMethod(SymfonyRequest::class, 'createFromGlobals')->getFileName()), 'request_parse_body(');

    $answer = $page->script(<<<'JS'
        const data = new FormData();
        data.append('name', 'Ada');
        data.append('tags[]', 'a');
        data.append('tags[]', 'b');
        data.append('address[city]', 'Leipzig\r\n--not a boundary');
        data.append('cv', new File(['line one\r\nline two'], 'cv.txt', { type: 'text/plain' }));
        data.append('list[]', new File(['1'], 'one.txt'));
        data.append('list[]', new File(['2'], 'two.txt'));
        data.append('none', new File([], ''));
        fetch('/form', { method: 'POST', body: data }).then((r) => r.json())
        JS);

    expect($answer)->toBe([
        'fields' => ['name' => 'Ada', 'tags' => ['a', 'b'], 'address' => ['city' => "Leipzig\r\n--not a boundary"]],
        'files' => [
            'cv' => ['cv.txt', 'text/plain', "line one\r\nline two"],
            'list.0' => ['one.txt', 'application/octet-stream', '1'],
            'list.1' => ['two.txt', 'application/octet-stream', '2'],
        ],
        'empty' => false,
    ])->and($paths)->toHaveCount(3)->each->not->toBeFile()
        ->and($page->script("fetch('/form', { method: 'POST', body: new URLSearchParams({ name: 'Ada' }) }).then((r) => r.json())"))->toMatchArray(['fields' => ['name' => 'Ada'], 'files' => []]);

    // A response may send an upload, which is deleted after the send; a file that a later file of
    // the same name replaced is deleted too. A file keeps the bytes of each invalid UTF-8 sequence.
    Route::post('/echo', static function (Request $request): BinaryFileResponse {
        $file = $request->file('cv');
        assert($file instanceof UploadedFile);

        return response()->file($file->getPathname(), ['X-Type' => $file->getClientMimeType()]);
    });
    $left = static fn (): array => glob(sys_get_temp_dir().'/cdp-upload-*') ?: [];
    $before = $left();

    expect($page->script(<<<'JS'
        const data = new FormData();
        data.append('cv', new File(['first'], 'a.csv', { type: 'text/csv; charset=utf-8' }));
        data.append('cv', new File([new Uint8Array([0x89, 0x50, 0xff, 0xfe, 0x0d, 0x0a, 0x2d, 0x2d])], 'b.csv', { type: 'text/csv; charset=utf-8' }));
        fetch('/echo', { method: 'POST', body: data }).then(async (r) => [r.headers.get('X-Type'), [...new Uint8Array(await r.arrayBuffer())]])
        JS))->toBe(['text/csv', [0x89, 0x50, 0xFF, 0xFE, 0x0D, 0x0A, 0x2D, 0x2D]])
        ->and($left())->toBe($before)
        ->and($page->script("fetch('/form', { method: 'POST', headers: { 'Content-Type': 'multipart/form-data; boundary=x' }, body: 'no part' }).then((r) => r.json())"))->toMatchArray(['fields' => [], 'files' => []])
        // As in Symfony 7.4 and later, a PUT gets the fields and files of its body; before 7.4, it
        // gets them only from a URL-encoded body. An OPTIONS gets neither.
        ->and($page->script("const data = new FormData(); data.append('name', 'Ada'); data.append('cv', new File(['x'], 'x.txt')); fetch('/form', { method: 'PUT', body: data }).then((r) => r.json())"))
        ->toMatchArray($symfony ? ['fields' => ['name' => 'Ada'], 'files' => ['cv' => ['x.txt', 'application/octet-stream', 'x']]] : ['fields' => [], 'files' => []])
        ->and($page->script("fetch('/form', { method: 'PUT', body: new URLSearchParams({ name: 'Ada' }) }).then((r) => r.json())"))->toMatchArray(['fields' => ['name' => 'Ada']])
        ->and($page->script("const data = new FormData(); data.append('name', 'Ada'); data.append('cv', new File(['x'], 'x.txt')); fetch('/form', { method: 'OPTIONS', body: data }).then((r) => r.json())"))
        ->toMatchArray(['fields' => [], 'files' => []]);

    // As in PHP, a file over `upload_max_filesize` gets `UPLOAD_ERR_INI_SIZE` and no type, and the
    // files after `max_file_uploads` are left out, an empty one too. As with `request_parse_body()`,
    // a multipart PUT past a limit gets nothing.
    Route::match(['POST', 'PUT'], '/limits', static fn (Request $request): array => [
        count($request->request->all()),
        count(Arr::wrap($request->file('many'))),
        $request->file('big') instanceof UploadedFile ? [$request->file('big')->getError(), $request->hasFile('big'), $request->file('big')->getClientMimeType()] : null,
        $request->file('last'),
    ]);
    $most = (int) ini_get('max_file_uploads');
    $limit = ini_parse_quantity((string) ini_get('upload_max_filesize'));
    $vars = (int) ini_get('max_input_vars');
    $send = static fn (string $method, int $fields): mixed => $page->script(sprintf("const data = new FormData(); for (let i = 0; i < %d; i++) { data.append('f' + i, 'x'); } data.append('big', new File([new Uint8Array(%d)], 'big.png', { type: 'image/png' })); data.append('none', new File([], '')); for (let i = 0; i < %d; i++) { data.append('many[]', new File(['x'], 'x.txt')); } data.append('last', new File([], '')); fetch('/limits', { method: '%s', body: data }).then((r) => r.json())", $fields, $limit + 1, $most, $method));

    expect($send('POST', 1))->toBe([1, $most - 1, [UPLOAD_ERR_INI_SIZE, false, 'application/octet-stream'], null])
        ->and($send('PUT', 1))->toBe([0, 0, null, null])
        // A POST keeps the fields up to `max_input_vars`, and the parts up to `max_input_vars` and
        // `max_file_uploads` together; the app answers, and no file stays.
        ->and($send('POST', $vars + 1))->toBe([$vars, $most - 3, [UPLOAD_ERR_INI_SIZE, false, 'application/octet-stream'], null])
        ->and($left())->toBe($before);

    // A URL-encoded body keeps one field more, as PHP and `request_parse_body()` do.
    $encoded = static fn (string $method): mixed => $page->script(sprintf("fetch('/limits', { method: '%s', body: new URLSearchParams(Array.from({ length: %d }, (_, i) => ['f' + i, 'x'])) }).then((r) => r.json())", $method, $vars + 5));

    expect($encoded('POST'))->toBe([$vars + 1, 0, null, null])
        ->and($encoded('PUT'))->toBe([$symfony ? $vars + 1 : $vars, 0, null, null]);

    // A file over a `MAX_FILE_SIZE` field before it gets `UPLOAD_ERR_FORM_SIZE`.
    Route::post('/size', static fn (Request $request): array => array_map(static fn (mixed $file): ?int => $file instanceof UploadedFile ? $file->getError() : null, $request->allFiles()));

    expect($page->script("const data = new FormData(); data.append('early', new File(['x'.repeat(20)], 'a.txt')); data.append('MAX_FILE_SIZE', '10'); data.append('late', new File(['x'.repeat(20)], 'b.txt')); data.append('small', new File(['x'], 'c.txt')); data.append('MAX_FILE_SIZE', '-1'); data.append('any', new File(['x'], 'd.txt')); fetch('/size', { method: 'POST', body: data }).then((r) => r.json())"))
        ->toBe(['early' => UPLOAD_ERR_OK, 'late' => UPLOAD_ERR_FORM_SIZE, 'small' => UPLOAD_ERR_OK, 'any' => UPLOAD_ERR_FORM_SIZE]);

    // As in PHP: an empty pair counts against `max_input_vars`, a last part without its closing
    // delimiter counts, and a method that the browser does not write in capitals, such as `patch`,
    // gets nothing from Symfony 7.4 and later, which compare it with `PATCH`. The app sees the
    // `CONTENT_LENGTH`, which Laravel's `ValidatePostSize` reads.
    Route::post('/length', static fn (Request $request): string => $request->server->getString('CONTENT_LENGTH'));
    expect($page->script(sprintf("fetch('/limits', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'f=1&&' + Array.from({ length: %d }, (_, i) => 'g' + i + '=x').join('&') }).then((r) => r.json())", $vars + 5)))->toBe([$vars, 0, null, null])
        ->and($page->script("fetch('/form', { method: 'POST', headers: { 'Content-Type': 'multipart/form-data; boundary=x' }, body: '--x\\r\\nContent-Disposition: form-data; name=\"name\"\\r\\n\\r\\nAda' }).then((r) => r.json())"))->toMatchArray(['fields' => ['name' => 'Ada']])
        ->and($page->script("fetch('/form', { method: 'patch', body: new URLSearchParams({ name: 'Ada' }) }).then((r) => r.json())"))->toMatchArray(['fields' => $symfony ? [] : ['name' => 'Ada']])
        ->and($page->script("fetch('/length', { method: 'POST', body: 'abc' }).then((r) => r.text())"))->toBe('3');
});

it('gives the app no field of a body over post_max_size, as PHP does', function (): void {
    // The page could only send it with a raised limit of the request body.
    $post = ini_parse_quantity((string) ini_get('post_max_size'));
    $form = static fn (string $body): array => new FormBody()->read('POST', 'application/x-www-form-urlencoded', $body);

    expect($form('name='.str_repeat('x', $post - 5)))->toBe([['name' => str_repeat('x', $post - 5)], [], []])
        ->and($form('name='.str_repeat('x', $post - 4)))->toBe([[], [], []]);
});

it('reads a hand-written body as PHP does, and as Symfony before 7.4 does', function (): void {
    $form = static fn (string $method, string $type, string $body): array => new FormBody()->read($method, $type, $body);
    $parses = static fn (?bool $parses): mixed => Closure::bind(static fn (): ?bool => FormBody::$parsesBody = $parses, null, FormBody::class)();

    // The name comes from `Content-Disposition` only, also without quotes; a delimiter counts after
    // the headers only; a file of a name with text after a `]` is left out; the type keeps the
    // space before its `;`; a file in a last part without its closing delimiter is partial.
    [$fields, $files, $uploads] = $form('POST', 'multipart/form-data; boundary=x', implode("\r\n", [
        '--x', 'Content-Type: text/plain; name="evil"', 'Content-Disposition: form-data; name=good', 'Content-Type: text/plain; name="evil"', '', '1',
        '--x', 'Content-Disposition: form-data; name="a"', '', '--x not',
        '--x', 'Content-Disposition: form-data; name="f[a]b"; filename="b.txt"', '', 'b',
        '--x', 'Content-Disposition: form-data; name="t"; filename="t.txt"', 'Content-Type: image/png ; q=1', '', 't',
        '--x', 'Content-Disposition: form-data; name="p"; filename="p.txt"', '', 'abc', '',
    ]));
    array_map(static fn (UploadedFile $upload): bool => unlink($upload->getPathname()), $uploads);

    expect($fields)->toBe(['good' => '1', 'a' => '--x not'])
        ->and(array_keys($files))->toBe(['t', 'p'])
        ->and($files['t'] instanceof UploadedFile ? $files['t']->getClientMimeType() : null)->toBe('image/png ')
        ->and($files['p'])->toMatchArray(['error' => UPLOAD_ERR_PARTIAL])
        // A field in such a part loses its last line break.
        ->and($form('POST', 'multipart/form-data; boundary=x', "--x\r\nContent-Disposition: form-data; name=\"n\"\r\n\r\nB\r\n"))->toBe([['n' => 'B'], [], []]);

    // A line may end at an LF alone; a `;` in quotes is part of the name, as Chrome sends it; of
    // two names the last counts; a quoted value takes `\"`; a part without a name ends the body.
    [$fields, $files, $uploads] = $form('POST', 'multipart/form-data; boundary=x', implode("\n", [
        '--x', 'Content-Disposition: form-data; name="x; filename=y.txt"', '', 'v',
        '--x', 'Content-Disposition: form-data; name="a"; name="b"', '', '2',
        '--x', 'Content-Disposition: form-data; name="f"; filename="a\"b.txt"', '', 'c',
        '--x', 'Content-Disposition: form-data', '', 'd',
        '--x', 'Content-Disposition: form-data; name="e"', '', 'e',
        '--x--', '',
    ]));
    $file = $files['f'] instanceof UploadedFile ? [$files['f']->getClientOriginalName(), $files['f']->getContent()] : null;
    array_map(static fn (UploadedFile $upload): bool => unlink($upload->getPathname()), $uploads);

    expect($fields)->toBe(['x;_filename=y_txt' => 'v', 'b' => '2'])
        ->and($file)->toBe(['a"b.txt', 'c']);

    // A part with text after its delimiter is left out; a file without a name gets the next number
    // as its name; the headers of a part without a blank line after them take the rest of the body.
    [$fields, $files, $uploads] = $form('POST', 'multipart/form-data; boundary=x', implode("\r\n", [
        '--xjunk', 'Content-Disposition: form-data; name="j"', '', 'j',
        '--x', 'Content-Disposition: form-data; filename="a.txt"', '', 'a',
        '--x', 'Content-Disposition: form-data; filename="b.txt"', '', 'b',
        '--x', 'Content-Disposition: form-data; name="g"', '', '1',
        '--x', 'Content-Disposition: form-data; name="f"; filename="f.txt"',
        '--x', 'Content-Disposition: form-data; name="h"',
        '--x--', '',
    ]));
    $file = $files[1] instanceof UploadedFile ? [$files[1]->getClientOriginalName(), $files[1]->getContent()] : null;
    array_map(static fn (UploadedFile $upload): bool => unlink($upload->getPathname()), $uploads);

    expect($fields)->toBe(['g' => '1'])
        ->and(array_keys($files))->toBe([0, 1, 'f'])
        ->and($file)->toBe(['b.txt', 'b'])
        ->and($files['f'])->toMatchArray(['error' => UPLOAD_ERR_PARTIAL]);

    // A header line that starts with a space or a tab, also with a `:`, or has no `:`, continues the
    // value before it; such a line before the first header is left out.
    [$fields, $files, $uploads] = $form('POST', 'multipart/form-data; boundary=x', implode("\r\n", [
        '--x', 'Content-Disposition: form-data;', ' name="a"', '', '1',
        '--x', 'Content-Disposition: form-data;', ' name="e:1"', '', '5',
        '--x', 'Content-Disposition: form-data;', "\tname=\"b\"", '', '2',
        '--x', 'Content-Disposition: form-data;', 'name="c"', '', '3',
        '--x', ' junk', 'Content-Disposition: form-data; name="d"', '', '4',
        '--x', 'Content-Disposition: form-data; name="f";', ' filename="f.txt"', 'Content-Type: image/', ' png', '', 'f',
        '--x--', '',
    ]));
    $file = $files['f'] instanceof UploadedFile ? [$files['f']->getClientOriginalName(), $files['f']->getClientMimeType()] : null;
    array_map(static fn (UploadedFile $upload): bool => unlink($upload->getPathname()), $uploads);

    expect($fields)->toBe(['a' => '1', 'e:1' => '5', 'b' => '2', 'c' => '3', 'd' => '4'])
        ->and($file)->toBe(['f.txt', 'image/ png']);

    // As with `request_parse_body()`, a multipart PUT with a part without a name, or with more
    // fields than `max_input_vars`, gets nothing; a POST keeps the fields before.
    $nameless = "--x\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--x\r\nContent-Disposition: form-data\r\n\r\n2\r\n--x--";
    $vars = (int) ini_get('max_input_vars');
    $many = implode('', array_map(static fn (int $i): string => "--x\r\nContent-Disposition: form-data; name=\"f{$i}\"\r\n\r\nx\r\n", range(0, $vars))).'--x--';

    expect($form('POST', 'multipart/form-data; boundary=x', $nameless))->toBe([['a' => '1'], [], []])
        ->and($form('PUT', 'multipart/form-data; boundary=x', $nameless))->toBe([[], [], []])
        ->and($form('POST', 'multipart/form-data; boundary=x', $many)[0])->toHaveCount($vars)
        ->and($form('PUT', 'multipart/form-data; boundary=x', $many))->toBe([[], [], []]);

    // Symfony before 7.4 reads a URL-encoded PUT, PATCH or DELETE itself, with the method in any
    // case and the type as sent, and nothing else.
    $parses(false);

    try {
        expect($form('patch', 'application/x-www-form-urlencoded', 'a=1&&b=2'))->toBe([['a' => '1', 'b' => '2'], [], []])
            ->and($form('PUT', 'Application/X-WWW-Form-Urlencoded', 'a=1'))->toBe([[], [], []])
            ->and($form('PUT', 'multipart/form-data; boundary=x', "--x\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--x--"))->toBe([[], [], []])
            ->and($form('QUERY', 'application/x-www-form-urlencoded', 'a=1'))->toBe([[], [], []]);
    } finally {
        $parses(null);
    }
});

it('answers a form post over the limit with 413, and keeps it from the memory of the test', function (): void {
    Route::get('/form', static fn (): string => '<!DOCTYPE html><form method="post" action="/form"><textarea name="t"></textarea></form>');
    Route::post('/form', static fn (): string => 'reached the app');
    // Chrome on Linux takes seconds to fill and send a form of this size.
    Playwright::setTimeout(15_000);
    // The page opens at its first call; the start of the browser and the server is not part of the post.
    $page = visit('/form');
    $page->url();

    $before = memory_get_usage();
    memory_reset_peak_usage();

    $page->script("document.querySelector('textarea').value = 'x'.repeat(9 << 20); document.forms[0].submit()");
    $text = '';

    // Each call serves the server while it waits; the answer comes as the next document.
    for ($start = microtime(true); microtime(true) - $start < 15 && ! str_contains($text, 'Request Entity Too Large'); usleep(10_000)) {
        $text = $page->script('document.body ? document.body.innerText : ""');
        assert(is_string($text));
    }

    expect($text)->toContain('Request Entity Too Large')->not->toContain('reached the app')
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(16 << 20);
});

it('takes a body larger than the default limit under a limit of 0', function (): void {
    Route::get('/form', static fn (): string => '<!DOCTYPE html><title>form</title>');
    Route::post('/form', static fn (): string => 'reached the app');
    // The app answers a body over `post_max_size` with 413, as in production; here only the limit
    // of the server applies.
    $this->withoutMiddleware(ValidatePostSize::class);
    Limits::setRequestBody(0);
    // The server takes the limit at its start, which came before the test.
    ServerManager::instance()->stop();
    ServerManager::instance()->http()->bootstrap();

    try {
        $answer = visit('/form')->script("fetch('/form', { method: 'POST', body: 'x'.repeat(9 << 20) }).then(async (r) => r.status + ' ' + await r.text())");
    } finally {
        Limits::setRequestBody(8 << 20);
        ServerManager::instance()->stop();
    }

    expect($answer)->toBe('200 reached the app');
});

it('refuses a request body limit below 0 and a message limit below 1 MB, names the value and the bound, and keeps the limit', function (Closure $set, string $message): void {
    expect($set)->toThrow(InvalidArgumentException::class, $message)
        ->and([Limits::requestBody(), Limits::message()])->toBe([8 << 20, 16 << 20]);
})->with([
    'a body below 0' => [fn () => Limits::setRequestBody(-1), 'The request body limit -1 is negative.'],
    'a message below 1 MB' => [fn () => Limits::setMessage((1 << 20) - 1), 'The message limit 1048575 is below the minimum of 1048576 bytes.'],
    'a message below 0' => [fn () => Limits::setMessage(-1), 'The message limit -1 is below the minimum of 1048576 bytes.'],
]);

it('clears what Livewire, Inertia and Ziggy keep from one request for the next, as pest-plugin-browser does', function (): void {
    // Inertia and Ziggy are not installed: each class as small as the clear needs it.
    if (! class_exists(ResponseFactory::class, false)) {
        eval('namespace Inertia; final class ResponseFactory { public int $flushes = 0; public function flushShared(): void { $this->flushes++; } }');
        eval('namespace Tighten\Ziggy; final class BladeRouteGenerator { public static bool $generated = false; }');
    }

    $livewire = new class extends LivewireManager
    {
        public int $flushes = 0;

        public function flushState(): void
        {
            $this->flushes++;
        }
    };
    $inertia = new ResponseFactory;
    app()->instance(LivewireManager::class, $livewire);
    app()->instance(ResponseFactory::class, $inertia);

    BladeRouteGenerator::$generated = true;
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');

    expect(visit('/page')->script('document.title'))->toBe('page')
        ->and($livewire->flushes)->toBeGreaterThan(0)
        ->and($inertia->flushes)->toBeGreaterThan(0)
        ->and(BladeRouteGenerator::$generated)->toBeFalse();
});

it('removes the file of a body whose stream throws, and names a directory for temporary files that takes none', function (string $displayErrors, int $answered): void {
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');
    Route::get('/broken', static fn (): StreamedResponse => new StreamedResponse(static function (): never {
        echo 'a part';

        throw new RuntimeException('The stream broke.');
    }));
    $page = visit('/page');
    $spooled = count(glob(sys_get_temp_dir().'/cdp-body-*') ?: []);
    $level = ob_get_level();
    $before = ini_get('display_errors');
    // As PHP answers: the status of the response while it shows errors, else 500.
    ini_set('display_errors', $displayErrors);

    try {
        $status = $page->script("fetch('/broken').then((r) => r.status)");
    } finally {
        ini_set('display_errors', (string) $before);
    }

    expect($status)->toBe($answered)
        ->and(count(glob(sys_get_temp_dir().'/cdp-body-*') ?: []))->toBe($spooled)
        ->and(ob_get_level())->toBe($level)
        ->and($page->script("fetch('/page').then((r) => r.status)"))->toBe(200)
        ->and(ServerManager::instance()->http()->lastThrowable())->toBeNull();

    // The error of the stream does not leave close().
    ServerManager::instance()->http()->stop();

    // php-src gives no temporary file when its directory is missing; only a new process takes another one.
    // With log_errors on and no error_log, PHP writes the notice of tempnam() to stderr, which php() reads.
    [$output] = php(<<<'CODE'
        try {
            (fn (): string => $this->spool(new Symfony\Component\HttpFoundation\Response('body')))->call(new SorgeIt\PestPluginBrowserCdp\Drivers\LaravelHttpServer);
        } catch (RuntimeException $exception) {
            echo $exception->getMessage();
        }
        CODE, settings: ['-d', 'sys_temp_dir=/nonexistent-'.bin2hex(random_bytes(4)), '-d', 'display_errors=0', '-d', 'log_errors=0']);

    expect($output)->toBe('The body of the response could not be written to a temporary file.');
})->with([
    'errors shown' => ['1', 200],
    'errors hidden' => ['0', 500],
]);

it('closes the browser and stops the server of the app at the end of the run', function (): void {
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');

    expect(visit('/page')->script('document.title'))->toBe('page');

    $browsers = browsers();
    $served = ServerManager::instance()->served();

    (new Plugin)->terminate();

    expect($browsers)->toHaveCount(1)
        ->and($served)->toBeInstanceOf(Server::class)
        ->and(browsers())->toBe([])
        ->and(ServerManager::instance()->served())->toBeNull();
});

it('closes the browser and stops the server of the app at the end of the run, also when a trace fails to stop', function (): void {
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');

    expect(visit('/page')->script('document.title'))->toBe('page');

    new Tracing([], onStop: static function (): never {
        throw new RuntimeException('The network did not turn off.');
    })->start('failing');
    $thrown = '';

    try {
        (new Plugin)->terminate();
    } catch (RuntimeException $runtimeException) {
        $thrown = $runtimeException->getMessage();
    }

    expect($thrown)->toBe('The network did not turn off.')
        ->and(browsers())->toBe([])
        ->and(ServerManager::instance()->served())->toBeNull();
});

it('gives the app nothing of a test case without the method, or when no test runs', function (): void {
    $fromTest = static fn (string $method): array => (fn (): array => $this->fromTest($method))->call(new LaravelHttpServer);
    $suite = TestSuite::getInstance();
    $test = $suite->test;

    try {
        $missing = $fromTest('noSuchMethod');
        $suite->test = null;
        $none = $fromTest('serverVariables');
    } finally {
        $suite->test = $test;
    }

    expect($missing)->toBe([])
        ->and($none)->toBe([]);
});

it('sends a large body in pieces, also a range, a stream and a file deleted after it', function (string $route, string $headers, int $status, int $length): void {
    $file = __DIR__.'/../../.tmp/tests/large-'.bin2hex(random_bytes(4));
    $handle = fopen($file, 'wb');
    assert(is_resource($handle));

    for ($i = 0; $i < 40; $i++) {
        fwrite($handle, str_repeat('v', 1 << 20));
    }

    fclose($handle);
    // With a type: Symfony guesses a missing one with libmagic, whose buffer of 7 MB costs about
    // 15 MB of the test process for any file, whatever its size.
    $type = ['Content-Type' => 'video/mp4'];
    Route::get('/range', static fn (): mixed => response()->file($file, $type));
    Route::get('/stream', static fn (): mixed => response()->streamDownload(static function (): void {
        for ($i = 0; $i < 40; $i++) {
            echo str_repeat('s', 1 << 20);
        }
    }, 'large.txt'));
    Route::get('/deleted', static fn (): mixed => response()->download($file, null, $type)->deleteFileAfterSend());
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title>');
    // The page opens at its first call; the start of the browser and the server is not part of the body.
    $page = visit('/page');
    $page->url();

    $spooled = count(glob(sys_get_temp_dir().'/cdp-body-*') ?: []);
    $before = memory_get_usage();
    memory_reset_peak_usage();

    try {
        expect($page->script("fetch('".$route."', { headers: ".$headers." }).then(async (r) => r.status + ' ' + (await r.arrayBuffer()).byteLength)"))->toBe($status.' '.$length)
            ->and(memory_get_peak_usage() - $before)->toBeLessThan(16 << 20)
            ->and(count(glob(sys_get_temp_dir().'/cdp-body-*') ?: []))->toBe($spooled)
            ->and($route !== '/deleted' || ! is_file($file))->toBeTrue();
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
    }
})->with([
    'a range of a video' => ['/range', "{ Range: 'bytes=0-' }", 206, 40 << 20],
    // Only the bytes of the range, not the whole file with the status of a range.
    'a range of a video from its second megabyte' => ['/range', "{ Range: 'bytes=1048576-' }", 206, 39 << 20],
    'a stream' => ['/stream', '{}', 200, 40 << 20],
    'a file deleted after it' => ['/deleted', '{}', 200, 40 << 20],
]);

it('serves a file of response()->file()', function (): void {
    Route::get('/file', static fn (): mixed => response()->file(__DIR__.'/../Fixtures/public/app.js'));
    Route::get('/fetch', static fn (): string => '<!DOCTYPE html><title>fetch</title>');

    expect(visit('/fetch')->script("fetch('/file').then((r) => r.text())"))->toBe(file_get_contents(__DIR__.'/../Fixtures/public/app.js'));
});

it('ends with a page that keeps asking for a route that is missing', function (): void {
    // Six requests at a time, as many as Chrome sends to one host: some wait in a socket at the end.
    Route::get('/asking', static fn (): string => "<!DOCTYPE html><script>for (let i = 0; i < 6; i++) (function ask() { fetch('/missing?' + Math.random()).then(ask, ask); })();</script>");

    $page = visit('/asking');

    // Work without the browser: its requests wait for the server until the end of the test.
    usleep(100_000);

    expect($page->url())->toEndWith('/asking');
    previousAddress(ServerManager::instance()->served()?->address());
});

it('neither throws an error nor answers a request of the page of the test before', function (): void {
    $this->withoutExceptionHandling();
    Route::get('/clean', static fn (): string => '<!DOCTYPE html><title>clean</title>');

    // A request of the closed page that comes late: no app answers it, not even this one.
    set_error_handler(static fn (): bool => true);

    try {
        $late = stream_socket_client('tcp://'.previousAddress(), $code, $message, 1);
    } finally {
        restore_error_handler();
    }

    if (is_resource($late)) {
        fwrite($late, "GET /missing HTTP/1.1\r\nHost: a\r\n\r\n");
    }

    expect($late)->toBeFalse()
        ->and(visit('/clean')->url())->toEndWith('/clean');
})->depends('it ends with a page that keeps asking for a route that is missing');

it('sets cors.paths to each path of the app while it serves the browser, as pest-plugin-browser does', function (): void {
    ServerManager::instance()->http()->bootstrap();

    expect(config('cors.paths'))->toBe(['*']);
});

it('leaves the app of a test that opens no page as it is', function (): void {
    expect(config('app.url'))->toBe('http://localhost')
        ->and(url('/x'))->toBe('https://localhost/x');
});

it('sends a cookie that a request queued with that answer only (A1)', function (Closure $before, string $first, bool $sent): void {
    Route::middleware(AddQueuedCookiesToResponse::class)->group(static function (): void {
        Route::get('/queue', static function (): string {
            Cookie::queue('queued', 'by a request');

            return 'queued';
        });
        Route::get('/other', static fn (): string => 'other');
    });
    ServerManager::instance()->http()->bootstrap();
    $before();

    $answer = askServer($first);

    expect(preg_match('/^set-cookie: queued=/mi', $answer))->toBe((int) $sent)
        ->and(askServer('/other'))->toStartWith('HTTP/1.1 200')->not->toMatch('/^set-cookie: queued=/mi');
})->with([
    'queued by a request' => [static function (): void {}, '/queue', true],
    'queued by the test before the request' => [static function (): void {
        Cookie::queue('queued', 'by the test');
    }, '/other', false],
]);

it('forgets a scoped instance that a request resolved, and keeps one that the test bound or resolved before (A2)', function (Closure $before, Closure $first, string $left): void {
    // A request that throws reaches the test past the handler of the app.
    $this->withoutExceptionHandling();
    app()->scoped('probe', static fn (): ArrayObject => new ArrayObject);
    Route::get('/first', $first);
    Route::get('/second', static fn (): string => count(scopedProbe()).' '.count(Context::all()));
    ServerManager::instance()->http()->bootstrap();
    $before();

    askServer('/first');

    expect(askServer('/second'))->toEndWith("\r\n\r\n".$left);
})->with([
    'resolved by a request' => [static function (): void {}, static function (): string {
        scopedProbe()->append('request');

        return 'first';
    }, '0 0'],
    'bound by the test' => [static fn (): mixed => app()->instance('probe', new ArrayObject(['test'])), static function (): string {
        scopedProbe()->append('request');

        return 'first';
    }, '2 0'],
    // The instance of the test is gone: the next request gets a new one, not that of the request.
    'replaced by a request' => [static fn (): mixed => app()->instance('probe', new ArrayObject(['test'])), static function (): string {
        app()->instance('probe', new ArrayObject(['request']));

        return 'first';
    }, '0 0'],
    'resolved by the test' => [static function (): void {
        scopedProbe()->append('test');
    }, static function (): string {
        scopedProbe()->append('request');

        return 'first';
    }, '2 0'],
    'resolved through a facade' => [static function (): void {}, static function (): string {
        Context::add('probe', 'request');

        return 'first';
    }, '0 0'],
    'resolved by a request that throws' => [static function (): void {}, static function (): never {
        scopedProbe()->append('request');

        throw new RuntimeException('Thrown by /first.');
    }, '0 0'],
    'resolved by a stream' => [static function (): void {}, static fn (): mixed => response()->streamDownload(static function (): void {
        scopedProbe()->append('request');
        echo 'first';
    }, 'first.txt'), '0 0'],
    'resolved after the answer' => [static function (): void {}, static function (): string {
        app()->terminating(static function (): void {
            scopedProbe()->append('request');
        });

        return 'first';
    }, '0 0'],
]);

it('throws an error of the app once, and a new document drops the one of the document before (A3)', function (bool $handled, Closure $steps): void {
    if (! $handled) {
        $this->withoutExceptionHandling();
    }

    Playwright::setTimeout(1_000);
    Route::get('/fail', static fn (): never => throw new RuntimeException('Thrown by /fail.'));
    Route::get('/page', static fn (): string => '<!DOCTYPE html><title>page</title><p>Hello</p>');

    $steps();
})->with([
    'thrown, then the next visit()' => [false, static function (): void {
        expect(fn (): mixed => visit('/fail')->assertSee('Server Error'))->toThrow(RuntimeException::class, 'Thrown by /fail.')
            ->and(visit('/page')->assertSee('Hello')->url())->toEndWith('/page');
    }],
    'thrown, then the same page' => [false, static function (): void {
        $page = visit('/page')->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(fn (): mixed => $page->assertSee('Hello'))->toThrow(RuntimeException::class, 'Thrown by /fail.')
            ->and($page->assertSee('Hello')->url())->toEndWith('/page');
    }],
    'thrown, then navigate()' => [false, static function (): void {
        $page = visit('/page')->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(fn (): mixed => $page->assertSee('Hello'))->toThrow(RuntimeException::class, 'Thrown by /fail.')
            ->and($page->navigate('/page')->assertSee('Hello')->url())->toEndWith('/page');
    }],
    'thrown, then navigate() in a frame, which keeps the document of the tab' => [false, static function (): void {
        Route::get('/framed', static fn (): string => '<!DOCTYPE html><title>framed</title><iframe id="inner" src="/page"></iframe>');
        $page = visit('/framed')->assertTitle('framed');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(fn (): mixed => $page->withinFrame('#inner', static fn (AwaitableWebpage $frame): mixed => $frame->navigate('/page')))->toThrow(RuntimeException::class, 'Thrown by /fail.')
            ->and($page->assertTitle('framed')->url())->toEndWith('/framed');
    }],
    'not thrown, then the next visit()' => [true, static function (): void {
        expect(visit('/fail')->url())->toEndWith('/fail')
            ->and(failure(static fn (): mixed => visit('/page')->assertSee('Missing')))->not->toContain('Thrown by /fail.');
    }],
    'not thrown, then navigate()' => [true, static function (): void {
        $page = visit('/page')->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(failure(static fn (): mixed => $page->navigate('/page')->assertSee('Missing')))->not->toContain('Thrown by /fail.');
    }],
    'not thrown, then refresh()' => [true, static function (): void {
        $page = visit('/page')->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(failure(static fn (): mixed => $page->refresh()->assertSee('Missing')))->not->toContain('Thrown by /fail.');
    }],
    'not thrown, then back()' => [true, static function (): void {
        $page = visit('/page')->navigate('/page?next')->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(failure(static fn (): mixed => $page->back()->assertSee('Missing')))->toStartWith('Expected to see text [Missing]')->not->toContain('Thrown by /fail.')
            ->and($page->url())->toEndWith('/page');
    }],
    'not thrown, then forward()' => [true, static function (): void {
        $page = visit('/page')->navigate('/page?next')->back()->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(failure(static fn (): mixed => $page->forward()->assertSee('Missing')))->toStartWith('Expected to see text [Missing]')->not->toContain('Thrown by /fail.')
            ->and($page->url())->toContain('/page?next');
    }],
    'thrown, and a back() to another document that runs out of time names the timeout' => [false, static function (): void {
        // The app answers the page slowly from its second request on, and the browser keeps no copy.
        $requests = 0;
        Route::get('/slow', static function () use (&$requests): HttpResponse {
            if ($requests++ > 0) {
                usleep(1_500_000);
            }

            return response('<!DOCTYPE html><title>slow</title><p>Slow</p>')->header('Cache-Control', 'no-store');
        });
        $page = visit('/slow')->navigate('/page')->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(fn (): mixed => $page->back())->toThrow(ExpectationFailedException::class, 'The event `load` after back() did not happen within 1000 ms on ');
    }],
    'not thrown, and forward() at the end of the history keeps it' => [true, static function (): void {
        $page = visit('/page')->assertSee('Hello');

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(failure(static fn (): mixed => $page->forward()->assertSee('Missing')))->toContain('Thrown by /fail.');
    }],
    'not thrown, and back() to a fragment keeps it' => [true, static function (): void {
        // The URL of `navigate()` keeps no fragment, as in the original: the page sets it.
        $page = visit('/page')->assertSee('Hello');
        $page->script("location.hash = 'part'");

        expect(askServer('/fail'))->toStartWith('HTTP/1.1 500')
            ->and(failure(static fn (): mixed => $page->back()->assertSee('Missing')))->toContain('Thrown by /fail.')
            ->and($page->url())->toEndWith('/page');
    }],
    'not thrown, and navigate() keeps the error of its own document' => [true, static function (): void {
        $page = visit('/page')->assertSee('Hello');

        expect(failure(static fn (): mixed => $page->navigate('/fail')->assertSee('Missing')))->toContain('Thrown by /fail.');
    }],
]);

it('sends a file of public/ with its Content-Length, also a script that it rewrites (A4)', function (): void {
    $root = __DIR__.'/../../.tmp/tests/public-'.bin2hex(random_bytes(4));
    mkdir($root, 0o755, true);
    // Longer than the 2 KB that the server buffers before it sends an answer without a length in chunks.
    file_put_contents($root.'/large.js', str_repeat("window.style = 'https://localhost/style.css';\n", 100));
    file_put_contents($root.'/large.css', str_repeat("body { background: url('https://localhost/a.png'); }\n", 100));
    app()->usePublicPath($root);
    $this->beforeApplicationDestroyed(static function () use ($root): void {
        (new Filesystem)->deleteDirectory($root);
    });

    ServerManager::instance()->http()->bootstrap();
    $answer = askServer('/large.js');
    [$head, $body] = explode("\r\n\r\n", $answer, 2);
    [$cssHead, $cssBody] = explode("\r\n\r\n", askServer('/large.css'), 2);

    expect($head)->toStartWith('HTTP/1.1 200')
        ->toMatch('/^content-length: '.strlen($body).'\r$/mi')
        ->not->toMatch('/^transfer-encoding:/mi')
        ->and($body)->not->toContain('https://localhost')
        ->and($cssHead)->toStartWith('HTTP/1.1 200')
        ->toMatch('/^content-length: '.strlen($cssBody).'\r$/mi')
        ->not->toMatch('/^transfer-encoding:/mi')
        ->and($cssBody)->toBe((string) file_get_contents($root.'/large.css'));
});

it('sends a streamed body byte for byte (A5)', function (): void {
    // White space at an end and bytes that are not valid UTF-8, which a trim of the body changes.
    $bytes = "\n \xff\xd8 streamed \xff\n ";
    Route::get('/stream', static fn (): mixed => response()->streamDownload(static function () use ($bytes): void {
        echo $bytes;
    }, 'stream.bin'));
    ServerManager::instance()->http()->bootstrap();

    [$head, $body] = explode("\r\n\r\n", askServer('/stream'), 2);

    expect($head)->toStartWith('HTTP/1.1 200')
        ->and(bin2hex($body))->toBe(bin2hex($bytes));
});

it('sends a file of public/ over 8 KB whole (A6)', function (string $name): void {
    $root = __DIR__.'/../../.tmp/tests/public-'.bin2hex(random_bytes(4));
    mkdir($root, 0o755, true);
    $content = str_repeat("window.part = 'a line';\n", 2_000);
    file_put_contents($root.'/'.$name, $content);
    app()->usePublicPath($root);
    $this->beforeApplicationDestroyed(static function () use ($root): void {
        (new Filesystem)->deleteDirectory($root);
    });
    ServerManager::instance()->http()->bootstrap();

    [$head, $body] = explode("\r\n\r\n", askServer('/'.$name), 2);

    expect($head)->toStartWith('HTTP/1.1 200')
        ->and($body)->toBe($content);
})->with(['a script' => ['large.js'], 'a style sheet' => ['large.css']]);

it('sends a 204 and a 304 without a body, so the next answer on the connection stays whole (A7)', function (): void {
    Route::get('/no-content', static fn (): mixed => response()->noContent());
    Route::get('/not-modified', static fn (): mixed => response('', 304));
    Route::get('/after', static fn (): string => 'after');
    ServerManager::instance()->http()->bootstrap();

    expect(askServer('/no-content', '/not-modified', '/after'))
        ->toMatch('/\AHTTP\/1\.1 204 No Content\r\n(?:[^\r\n]+\r\n)*\r\nHTTP\/1\.1 304 Not Modified\r\n(?:[^\r\n]+\r\n)*\r\nHTTP\/1\.1 200 OK\r\n(?:[^\r\n]+\r\n)*\r\nafter\z/')
        ->not->toMatch('/^transfer-encoding:/mi');
});

it('names each rule of the app server in the README with its peer, its source and one test that carries its id', function (): void {
    expectRules('App server', 'A', [3, 4]);
});
