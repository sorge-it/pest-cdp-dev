<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use Closure;
use HeadlessChromium\Communication\Connection as ChromePhpConnection;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use Override;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;
use SorgeIt\PestPluginBrowserCdp\Playwright\Events;
use SorgeIt\PestPluginBrowserCdp\ServerManager;

/**
 * The connection of chrome-php, with two changes: a read dispatches every message that has
 * arrived, where chrome-php 1.16.2 dispatches only what one receive returned, and an answer
 * nobody waits for is dropped when it arrives, or forgotten after five minutes when it never does.
 *
 * @internal
 */
final class Connection extends ChromePhpConnection
{
    private const int FORGET = 300_000_000_000;

    /** @var array<int, int> the ids of messages whose answer nobody reads, and when they were given up */
    private array $abandoned = [];

    /** @var array<int, Closure(array<array-key, mixed>|null): void> what takes the answer to each message, by its id */
    private array $callbacks = [];

    /** Dispatches every message that has arrived, events and answers. */
    #[Override]
    public function readData(): bool
    {
        $read = false;

        // A part of a message stays in the pipe's buffer; the loop ends when nothing more is there.
        while ($this->receivedData !== [] || parent::waitForData(0)) {
            $this->readLine();
            $read = true;
        }

        return $read;
    }

    /** Dispatches one message, and drops it if it answers a message nobody waits for. */
    #[Override]
    public function readLine(): bool
    {
        $read = (bool) parent::readLine();

        if ($read) {
            // The buffer holds the answers not read yet, mostly none; the abandoned ids may be many.
            foreach (array_keys($this->responseBuffer) as $id) {
                if (isset($this->abandoned[$id])) {
                    $this->getResponseForId((string) $id);
                    unset($this->abandoned[$id]);
                } elseif (isset($this->callbacks[$id])) {
                    $callback = $this->callbacks[$id];
                    unset($this->callbacks[$id]);
                    $answer = $this->getResponseForId((string) $id);
                    $callback(is_array($answer) && is_array($answer['result'] ?? null) ? $answer['result'] : null);
                }
            }
        }

        return $read;
    }

    /**
     * True at once while messages wait to be dispatched; chrome-php waited for the socket then.
     * Each wait loop of chrome-php calls this, so a closed pipe ends them all here, where they
     * would spin until their timeout.
     */
    #[Override]
    public function waitForData(float $maxSeconds): bool
    {
        Events::pause();

        if ($this->receivedData !== []) {
            return true;
        }

        if (! $this->isConnected()) {
            throw new GoneException('The browser ended: its DevTools pipe is closed.');
        }

        $server = ServerManager::instance()->served();
        $pipe = $this->wsClient instanceof Pipe ? $this->wsClient->stream() : null;

        return $server instanceof Server && $pipe !== null ? $this->serveWhileWaiting($server, $pipe, $maxSeconds) : parent::waitForData($maxSeconds);
    }

    /**
     * The calls of chrome-php itself, such as those of `Browser::getPage()`, end at the call
     * timeout of `Playwright`, not at the timeout of the start.
     */
    #[Override]
    public function getSendSyncDefaultTimeout(): int
    {
        return max(Defaults::callTimeout(), 1);
    }

    /** Drops the answer to the message, now or when it arrives. */
    public function abandon(int $id): void
    {
        unset($this->callbacks[$id]);
        $now = (int) hrtime(true);
        $this->abandoned = array_filter($this->abandoned, static fn (int $since): bool => $now - $since < self::FORGET);

        if ($this->getResponseForId((string) $id) === null) {
            $this->abandoned[$id] = $now;
        }
    }

    /**
     * @internal for the tests: the ids of the answers that are given up and still awaited
     *
     * @return list<int>
     */
    public function abandoned(): array
    {
        return array_keys($this->abandoned);
    }

    /**
     * Sends a message whose answer nobody reads, such as one from inside an event listener.
     *
     * @param  Session|null  $session  null for a message to the browser itself
     */
    public function sendWithoutAnswer(?Session $session, Message $message): void
    {
        $this->abandon(($session ?? $this)->sendMessage($message)->getMessage()->getId());
    }

    /**
     * Sends a message and hands its answer to the callback when a read dispatches it: its result,
     * or null for an error. Until then nothing waits for it.
     *
     * @param  Closure(array<array-key, mixed>|null): void  $callback
     * @return int the id of the message, to abandon it
     */
    public function sendWithCallback(Session $session, Message $message, Closure $callback): int
    {
        $id = $session->sendMessage($message)->getMessage()->getId();
        $this->callbacks[$id] = $callback;

        return $id;
    }

    /**
     * Waits for the browser and answers the requests of its pages meanwhile: the page that the
     * test waits for loads from the app of this very process, which nothing else serves.
     *
     * @param  resource  $pipe
     */
    private function serveWhileWaiting(Server $server, mixed $pipe, float $maxSeconds): bool
    {
        $deadline = hrtime(true) + (int) ($maxSeconds * 1e9);

        do {
            [$read, $write] = $server->streams();
            $read[] = $pipe;
            $except = null;
            $left = max(0, $deadline - (int) hrtime(true));
            $left = (int) $left;
            $ready = Quietly::run(static function () use (&$read, &$write, &$except, $left): int|false {
                return stream_select($read, $write, $except, intdiv($left, 1_000_000_000), intdiv($left % 1_000_000_000, 1_000));
            });

            if (in_array($pipe, $read, true)) {
                return true;
            }

            if ($ready !== false && $ready > 0) {
                $server->tick(0.0);
            }
        } while (hrtime(true) < $deadline);

        return false;
    }
}
