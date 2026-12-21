<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\DropIn;

use Pest\Browser\Contracts\HttpServer;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * A server of `httpServer()` written for 5.3.0, with its signatures: `php -S` for the pages of
 * tests/Fixtures/site, in a process of its own.
 */
final class OwnProcessServer implements HttpServer
{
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
