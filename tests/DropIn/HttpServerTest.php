<?php

declare(strict_types=1);

use Pest\Browser\Contracts\HttpServer;
use SorgeIt\HttpServer\Request;
use SorgeIt\HttpServer\Response;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\NullableHttpServer;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\Url;
use Symfony\Component\Process\Process;

/*
 * The factory holds for the whole run, as in 5.3.0, and comes before the first server. Each test
 * here starts with a server manager without a server, and the next test file gets one without the
 * factory.
 */
$fresh = static function (): void {
    ServerManager::instance()->close();
    new ReflectionProperty(ServerManager::class, 'instance')->setValue(null, null);
};

/**
 * A server written for 5.3.0, with its signatures: `php -S` for the pages of tests/Fixtures/site,
 * in a process of its own.
 */
final class OwnProcessServer implements HttpServer
{
    public ?string $host = null;

    private ?Process $process = null;

    private string $address = '';

    public function start(): void
    {
        if ($this->process?->isRunning() === true) {
            return;
        }

        $this->address = closedAddress();
        $this->process = new Process([PHP_BINARY, '-S', $this->address, '-t', __DIR__.'/../Fixtures/site'], timeout: null);
        $this->process->disableOutput();
        $this->process->start();
        // A refused connection is the expected answer until the server listens.
        set_error_handler(static fn (): bool => true);

        try {
            within(10, fn (): bool => stream_socket_client('tcp://'.$this->address) !== false);
        } finally {
            restore_error_handler();
        }
    }

    public function stop(): void
    {
        $this->process?->stop(1);
        $this->process = null;
    }

    public function rewrite(string $url): string
    {
        $this->host = Playwright::host();

        return 'http://'.$this->address.$url;
    }

    public function flush(): void {}

    public function bootstrap(): void
    {
        $this->start();
    }

    public function lastThrowable(): ?Throwable
    {
        return null;
    }

    public function throwLastThrowableIfNeeded(): void {}
}

/**
 * A server in the Pest process on sorge-it/http-server, which the package serves while a test
 * waits for the browser.
 */
final class SameProcessServer implements HttpServer, InProcessServer
{
    private ?Server $server = null;

    public function start(): void
    {
        $this->running();
    }

    public function stop(): void
    {
        $this->server?->close();
        $this->server = null;
    }

    public function rewrite(string $url): string
    {
        $address = $this->running()->address();

        return 'http://'.(Playwright::host() ?? substr($address, 0, (int) strrpos($address, ':'))).substr($address, (int) strrpos($address, ':')).$url;
    }

    public function flush(): void {}

    public function bootstrap(): void
    {
        $this->start();
    }

    public function lastThrowable(): ?Throwable
    {
        return null;
    }

    public function throwLastThrowableIfNeeded(): void {}

    public function server(): ?Server
    {
        return $this->server;
    }

    private function running(): Server
    {
        return $this->server ??= new Server(static fn (Request $request): Response => new Response(200, ['Content-Type' => 'text/html'], '<p>Answered in the Pest process at '.$request->path().' for the host '.(Playwright::host() ?? 'of the server').'</p>'));
    }
}

beforeEach(function () use ($fresh): void {
    $fresh();
});

afterEach(function () use ($fresh): void {
    $fresh();
});

// The factory comes before the start of the browser test, as from tests/Pest.php.
describe('a server in a process of its own', function (): void {
    beforeEach(function (): void {
        pest()->browser()->httpServer(static fn (): OwnProcessServer => new OwnProcessServer);
    });

    it('opens the pages of a server in a process of its own that httpServer() gives', function (): void {
        visit('/content.html')->assertSee('First card');
    });
});

describe('a server in the Pest process', function (): void {
    beforeEach(function (): void {
        pest()->browser()->httpServer(static fn (): SameProcessServer => new SameProcessServer);
    });

    it('serves a server on sorge-it/http-server in the Pest process that httpServer() gives', function (): void {
        visit('/welcome')->assertSee('Answered in the Pest process at /welcome');
    });

    it('gives a server of httpServer() the host of the option host while the page loads, as 5.3.0', function (): void {
        visit('/welcome', ['host' => 'app.localhost'])->assertSee('Answered in the Pest process at /welcome for the host app.localhost');

        expect(Playwright::host())->toBeNull();
    });
});

it('gives a server of httpServer() the host of the option host in Playwright::host(), as 5.3.0', function (): void {
    $server = new OwnProcessServer;
    pest()->browser()->httpServer(static fn (): OwnProcessServer => $server);

    Url::from('/content.html', 'app.test');

    expect($server->host)->toBe('app.test')
        ->and(Playwright::host())->toBeNull();
});

it('refuses a factory once a server exists, as 5.3.0', function (): void {
    ServerManager::instance()->http();

    expect(static fn (): mixed => pest()->browser()->httpServer(static fn (): NullableHttpServer => new NullableHttpServer))
        ->toThrow(LogicException::class, 'The HTTP server factory must be configured before the browser server is created.');
});
