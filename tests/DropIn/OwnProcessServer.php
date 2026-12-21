<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\DropIn;

use Pest\Browser\Contracts\HttpServer;
use RuntimeException;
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

        // Your document root.
        $root = __DIR__.'/../Fixtures/site';

        if (! is_dir($root)) {
            throw new RuntimeException('The document root '.$root.' is no directory');
        }

        $this->address = $this->freeAddress();
        $this->process = new Process([PHP_BINARY, '-S', $this->address, '-t', $root], timeout: null);
        $this->process->disableOutput();
        $this->process->start();

        $deadline = microtime(true) + 10;
        // A refused connection is the expected answer until the server listens.
        set_error_handler(static fn (): bool => true);

        try {
            while (stream_socket_client('tcp://'.$this->address, timeout: 1) === false) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('php -S does not listen on '.$this->address);
                }

                usleep(50_000);
            }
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
        // A test without bootstrap(), such as one outside tests/Browser, comes here first.
        $this->start();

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

    /**
     * A port that the system gave out and took back, so each worker of `--parallel` has its own.
     */
    private function freeAddress(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            throw new RuntimeException('No free port on 127.0.0.1');
        }

        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return $address;
    }
}
