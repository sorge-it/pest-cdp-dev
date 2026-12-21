<?php

declare(strict_types=1);

use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\NullableHttpServer;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Tests\DropIn\OwnProcessServer;
use SorgeIt\PestPluginBrowserCdp\Tests\DropIn\TestProcessServer;

/*
 * The factory holds for the whole run, as in 5.3.0, and comes before the first server. Each test
 * here starts with a server manager without a server, and the next test file gets one without the
 * factory.
 */
$fresh = static function (): void {
    ServerManager::instance()->close();
    new ReflectionProperty(ServerManager::class, 'instance')->setValue(null, null);
};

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

describe('a server in the test process', function (): void {
    beforeEach(function (): void {
        pest()->browser()->httpServer(static fn (): TestProcessServer => new TestProcessServer);
    });

    it('serves a server on sorge-it/http-server in the test process that httpServer() gives', function (): void {
        visit('/welcome')->assertSee('Answered in the test process at /welcome');
    });

    it('gives a server of httpServer() the host of the page while the page loads, also after navigate()', function (): void {
        $page = visit('/welcome', ['host' => 'app.localhost'])->assertSee('Answered in the test process at /welcome for the host app.localhost');
        $page->navigate('/next')->assertSee('Answered in the test process at /next for the host app.localhost');

        expect(Playwright::host())->toBeNull();
    });
});

it('stops a server of httpServer() in the test process after each test, as the app server', function (): void {
    pest()->browser()->httpServer(static fn (): TestProcessServer => new TestProcessServer);
    ServerManager::instance()->http()->bootstrap();
    $running = ServerManager::instance()->served() instanceof Server;
    ServerManager::instance()->stop();

    expect([$running, ServerManager::instance()->served()])->toBe([true, null]);
});

it('keeps a server of httpServer() in a process of its own running until the run ends, as 5.3.0', function (): void {
    $stops = 0;
    $server = new class($stops) implements HttpServer
    {
        public function __construct(private int &$stops) {}

        public function start(): void {}

        public function stop(): void
        {
            $this->stops++;
        }

        public function rewrite(string $url): string
        {
            return $url;
        }

        public function flush(): void {}

        public function bootstrap(): void {}

        public function lastThrowable(): ?Throwable
        {
            return null;
        }

        public function throwLastThrowableIfNeeded(): void {}
    };
    pest()->browser()->httpServer(static fn (): HttpServer => $server);
    ServerManager::instance()->http();
    ServerManager::instance()->stop();
    $afterTest = $stops;
    ServerManager::instance()->close();

    expect([$afterTest, $stops])->toBe([0, 1]);
});

it('makes the server of the factory once, at its first use, as 5.3.0', function (): void {
    $made = 0;
    pest()->browser()->httpServer(static function () use (&$made): HttpServer {
        $made++;

        return new NullableHttpServer;
    });
    $before = $made;
    ServerManager::instance()->http();
    ServerManager::instance()->http();

    expect([$before, $made])->toBe([0, 1]);
});

it('refuses a factory once a server exists, as 5.3.0', function (): void {
    ServerManager::instance()->http();

    expect(static fn (): mixed => pest()->browser()->httpServer(static fn (): NullableHttpServer => new NullableHttpServer))
        ->toThrow(LogicException::class, 'The HTTP server factory must be configured before the browser server is created.');
});
