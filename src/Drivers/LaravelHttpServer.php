<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Drivers;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\CookieJar;
use Illuminate\Foundation\Testing\Concerns\WithoutExceptionHandlingHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Uri;
use Override;
use Pest\TestSuite;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SorgeIt\HttpServer\Limits as HttpLimits;
use SorgeIt\HttpServer\Request as HttpRequest;
use SorgeIt\HttpServer\Response;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer;
use SorgeIt\PestPluginBrowserCdp\GlobalState;
use SorgeIt\PestPluginBrowserCdp\Limits;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Serves the app of the test to the browser, in the test process, as pest-plugin-browser 4.3.1
 * does with amphp: the same app, its database transaction, its user and its fakes. Ported from
 * its `Drivers\LaravelHttpServer` (MIT, Pest and contributors) onto `SorgeIt\HttpServer`; the
 * flush of queued cookies from v5.1.2, the flush of scoped instances from v5.2.0. `FormBody`
 * reads the fields and files of a body.
 *
 * @internal
 */
final class LaravelHttpServer implements HttpServer, InProcessServer
{
    private const string ICON = '/favicon.ico';

    private ?Server $server = null;

    private ?string $originalAssetUrl = null;

    private ?Throwable $lastThrowable = null;

    /**
     * The hosts of `withHost()` in the running test, in lower case, as the browser sends them.
     *
     * @var array<string, true>
     */
    private array $hosts = [];

    public function __construct(public readonly string $host = '127.0.0.1') {}

    #[Override]
    public function rewrite(string $url): string
    {
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            $url = '/'.ltrim($url, '/');
        }

        $parts = parse_url($url);
        $query = [];
        parse_str(is_array($parts) ? ($parts['query'] ?? '') : '', $query);

        // As 5.3.0: the host of `Playwright::host()`, with the port of the server.
        return (string) Uri::of($this->origin())->withPath(is_array($parts) ? ($parts['path'] ?? '/') : '/')->withQuery($query);
    }

    /**
     * Answers requests for the host, with the port of the server, until the server stops: a page
     * keeps the host it opened with, also once `Playwright::host()` has another.
     */
    public function allowHost(string $host): void
    {
        $this->hosts[strtolower($host)] = true;
    }

    #[Override]
    public function start(): void
    {
        // An error after the answer, such as one of a streamed body, is dropped, as the server of
        // the original drops it; without onError, close() would throw it.
        $this->server ??= new Server($this->handle(...), $this->host, limits: new HttpLimits(maxBody: Limits::requestBody()), onError: static function (): void {});
    }

    #[Override]
    public function stop(): void
    {
        $this->server?->close();
        $this->server = null;
        $this->hosts = [];
    }

    #[Override]
    public function flush(): void
    {
        $this->lastThrowable = null;
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->start();
        $this->flush();

        config(['cors.paths' => ['*']]);

        if (app()->bound('url')) {
            $generator = app('url');

            if ($generator instanceof UrlGenerator) {
                $this->originalAssetUrl = rtrim($generator->asset(''), '/');
                $generator->forceScheme('http');
            }
        }

        $this->useOrigin($this->origin());
    }

    /**
     * Points `app.url` and the URL generator at the host of `Playwright::host()`, or back at the
     * address of the server, while the server runs, as `syncGeneratedUrls()` of 5.3.0.
     */
    public function syncGeneratedUrls(): void
    {
        if ($this->server instanceof Server) {
            $this->useOrigin($this->origin());
        }
    }

    #[Override]
    public function lastThrowable(): ?Throwable
    {
        return $this->lastThrowable;
    }

    #[Override]
    public function throwLastThrowableIfNeeded(): void
    {
        if ($this->lastThrowable instanceof Throwable && app(ExceptionHandler::class) instanceof WithoutExceptionHandlingHandler) {
            $throwable = $this->lastThrowable;
            // Thrown once: else each later call on the page throws it again (pestphp/pest#2009).
            $this->lastThrowable = null;

            throw $throwable;
        }
    }

    /**
     * The server, while it runs; the wait loops of the browser serve it.
     */
    #[Override]
    public function server(): ?Server
    {
        return $this->server;
    }

    private function url(): string
    {
        $this->start();

        return $this->server instanceof Server ? $this->server->url() : '';
    }

    /**
     * The address of the server, or the host of `Playwright::host()` with the port of the server.
     */
    private function origin(): string
    {
        $host = Playwright::host();

        return $host === null ? $this->url() : 'http://'.$host.$this->port();
    }

    /**
     * The port of the server, after its colon.
     */
    private function port(): string
    {
        $url = $this->url();

        return substr($url, (int) strrpos($url, ':'));
    }

    /**
     * Points `app.url` and the URL generator at the origin, so `route()`, `url()` and `asset()`
     * name the host the browser is on, as `syncGeneratedUrls()` of 5.3.0.
     */
    private function useOrigin(string $origin): void
    {
        config(['app.url' => $origin]);

        if (app()->bound('url')) {
            $generator = app('url');

            if ($generator instanceof UrlGenerator) {
                $generator->useOrigin($origin);
                $generator->useAssetOrigin($origin);
            }
        }
    }

    /**
     * Whether the `Host` of a request names the address of the server, or, with the port of the
     * server, a host of `withHost()` in the running test or the host of `Playwright::host()`.
     */
    private function serves(string $host): bool
    {
        $colon = strrpos($host, ':');
        $hosts = Playwright::host() === null ? $this->hosts : [...$this->hosts, strtolower(Playwright::host()) => true];

        return 'http://'.$host === $this->url()
            || ($colon !== false && substr($host, $colon) === $this->port() && isset($hosts[strtolower(substr($host, 0, $colon))]));
    }

    private function handle(HttpRequest $request): Response
    {
        // Each URL of the test names the address of the server or a host of `withHost()`. A page of
        // another site that reaches the server through DNS rebinding sends the name of its own site.
        $host = (string) $request->header('Host');

        if (! $this->serves($host)) {
            return new Response(421, ['Content-Type' => 'text/plain; charset=utf-8'], 'Misdirected Request');
        }

        GlobalState::flush();
        // As 5.3.0 for each request: the app sees the host of the request (A10).
        $origin = 'http://'.$host;
        $this->useOrigin($origin);

        $path = $request->path();
        $query = $request->query();
        $file = $this->publicFile($path);

        if ($file !== null) {
            return $this->asset($file, $origin);
        }

        $method = strtoupper($request->method);
        $body = (string) $request->body;
        [$parameters, $files, $uploads] = $method === 'GET' ? [[], [], []] : new FormBody()->read($request->method, (string) $request->header('Content-Type'), $body);

        $symfonyRequest = Request::create(
            $origin.$path.($query === '' ? '' : '?'.$query),
            $method,
            $parameters,
            [...$this->cookies($request), ...$this->fromTest('prepareCookiesForRequest')],
            $files,
            // As PHP does; Laravel's `ValidatePostSize` reads it.
            [...$this->fromTest('serverVariables'), ...($request->header('Content-Length') === null ? [] : ['CONTENT_LENGTH' => $request->header('Content-Length')])],
            $body,
        );
        $symfonyRequest->headers->add($request->headers);

        // FrankenPHP starts each request with a new app. Here one container serves the test and
        // every request, so a request forgets the queued cookies and the scoped instances that the
        // one before left, and keeps what the test holds.
        app()->make(CookieJar::class)->flushQueuedCookies();
        $scoped = $this->scopedInstances();

        $response = null;
        $sent = false;

        try {
            $response = $this->answer($symfonyRequest, $path);
        } finally {
            $this->forgetScopedInstancesSince($scoped);

            // As PHP does after a request, each upload is deleted; one that the response sends is
            // deleted after the send.
            foreach ($uploads as $upload) {
                if ($response?->file === $upload->getPathname()) {
                    $sent = true;
                } elseif (is_file($upload->getPathname())) {
                    unlink($upload->getPathname());
                }
            }
        }

        return $sent ? new Response($response->status, $response->headers, file: $response->file, deleteFile: true) : $response;
    }

    private function answer(Request $symfonyRequest, string $path): Response
    {
        $kernel = app()->make(HttpKernel::class);
        $debug = config('app.debug');

        try {
            config(['app.debug' => false]);
            $response = $kernel->handle($laravelRequest = Request::createFromBase($symfonyRequest));
        } catch (Throwable $throwable) {
            // Chromium asks for the icon itself, chrome-headless-shell does not. No page asked for it.
            if ($path === self::ICON) {
                $status = $throwable instanceof HttpExceptionInterface ? $throwable->getStatusCode() : 500;

                return new Response($status, ['Content-Type' => 'text/plain; charset=utf-8'], SymfonyResponse::$statusTexts[$status] ?? '');
            }

            $this->lastThrowable = $throwable;

            // The server would answer as PHP does: a 200 with the trace while `display_errors` is on.
            return new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Internal Server Error');
        } finally {
            config(['app.debug' => $debug]);
        }

        $kernel->terminate($laravelRequest, $response);

        if ($path !== self::ICON && property_exists($response, 'exception') && $response->exception instanceof Throwable) {
            $this->lastThrowable = $response->exception;
        }

        $headers = [];

        // Symfony 8.2 types the keys of `all()` as `array-key`, `keys()` as strings.
        foreach ($response->headers->keys() as $name) {
            $headers[$name] = array_values(array_filter($response->headers->all($name), is_string(...)));
        }

        // `response()->file()` and `download()`: the server reads the file in pieces.
        if ($response instanceof BinaryFileResponse
            && $response->getStatusCode() === 200
            && is_file($response->getFile()->getPathname())
            && ! (fn (): bool => $this->deleteFileAfterSend)->call($response)) {
            return new Response($response->getStatusCode(), $headers, file: $response->getFile()->getPathname());
        }

        $content = $response->getContent();

        // A range (206), a file to delete after the send, a stream: Symfony writes the body, into a
        // file made for it, which the server sends and removes.
        if ($content === false) {
            return new Response($response->getStatusCode(), $headers, file: $this->spool($response), deleteFile: true);
        }

        return new Response($response->getStatusCode(), $headers, $content);
    }

    /**
     * Laravel has no getter for the abstracts of its scoped bindings, so a closure reads them.
     *
     * @return array<string, mixed>
     */
    private function scopedInstances(): array
    {
        return (function (): array {
            $abstracts = [];

            foreach ($this->scopedInstances as $scoped) {
                array_push($abstracts, ...($scoped instanceof Closure ? $this->closureReturnTypes($scoped) : [$scoped]));
            }

            return array_intersect_key($this->instances, array_flip(array_filter($abstracts, is_string(...))));
        })->call(app());
    }

    /**
     * One that the test bound or resolved before the request, such as a mock, stays, as with
     * `$this->get()`.
     *
     * @param  array<string, mixed>  $before
     */
    private function forgetScopedInstancesSince(array $before): void
    {
        $forgotten = false;

        foreach ($this->scopedInstances() as $abstract => $instance) {
            if (! array_key_exists($abstract, $before) || $before[$abstract] !== $instance) {
                app()->forgetInstance($abstract);
                $forgotten = true;
            }
        }

        // A facade keeps what it resolved.
        if ($forgotten) {
            Facade::clearResolvedInstances();
        }
    }

    /**
     * The body that the response writes, in a temporary file, in pieces of 64 KB: a video of 70 MB
     * kept in an output buffer exhausted the memory of the test.
     */
    private function spool(SymfonyResponse $response): string
    {
        $file = tempnam(sys_get_temp_dir(), 'cdp-body-');
        $handle = $file === false ? false : fopen($file, 'wb');

        if ($file === false || $handle === false) {
            throw new RuntimeException('The body of the response could not be written to a temporary file.');
        }

        $level = ob_get_level();
        ob_start(static function (string $buffer) use ($handle): string {
            if (is_resource($handle)) {
                fwrite($handle, $buffer);
            }

            return '';
        }, 1 << 16);
        $written = false;

        try {
            $response->sendContent();
            $written = true;
        } finally {
            // A buffer the response left open holds part of its body; each goes into the file, and
            // a buffer below this one, of the test or of Laravel, stays as it was.
            while (ob_get_level() > $level) {
                ob_end_flush();
            }

            fclose($handle);

            if (! $written) {
                unlink($file);
            }
        }

        return $file;
    }

    /**
     * The file of `public/` the path names, or null. A path with a `..` segment names none:
     * `/../.env` would else serve the secrets of the app to every local process. Checked on the
     * path, not on `realpath()`, so a link inside `public/` such as `storage` still serves.
     */
    private function publicFile(string $path): ?string
    {
        $decoded = rawurldecode($path);

        if (in_array('..', preg_split('#[/\\\\]#', $decoded) ?: [], true)) {
            return null;
        }

        $file = public_path(ltrim($decoded, '/'));

        return $decoded !== '/' && is_file($file) ? $file : null;
    }

    /**
     * @param  string  $origin  the origin of the request, which a built script names
     */
    private function asset(string $file, string $origin): Response
    {
        $types = class_exists(MimeTypes::class) ? (new MimeTypes)->getMimeTypes(pathinfo($file, PATHINFO_EXTENSION)) : [];
        $headers = ['Content-Type' => $types[0] ?? 'application/octet-stream'];

        // A built script names the asset URL of the app; the browser fetches it from the origin it is on.
        if (str_ends_with($file, '.js') && $this->originalAssetUrl !== null && $this->originalAssetUrl !== '') {
            $script = str_replace($this->originalAssetUrl, $origin, (string) file_get_contents($file));

            // Without a length a body over 2 KB goes in chunks, and the browser does not know how
            // much of the script is still to come (pest-plugin-browser #293).
            return new Response(200, [...$headers, 'Content-Length' => (string) strlen($script)], $script);
        }

        return new Response(200, $headers, file: $file);
    }

    /**
     * @return array<string, string>
     */
    private function cookies(HttpRequest $request): array
    {
        $cookies = [];

        foreach (explode(';', (string) $request->header('Cookie')) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');

            if ($name !== '') {
                $cookies[$name] = urldecode($value);
            }
        }

        return $cookies;
    }

    /**
     * What a protected method of the running test case gives, such as its cookies; nothing when
     * no test runs or the test case has no such method.
     *
     * @return array<array-key, mixed>
     */
    private function fromTest(string $method): array
    {
        $test = TestSuite::getInstance()->test;

        if (! $test instanceof TestCase || ! method_exists($test, $method)) {
            return [];
        }

        $value = (fn (): mixed => $this->{$method}())->call($test);

        return is_array($value) ? $value : [];
    }
}
