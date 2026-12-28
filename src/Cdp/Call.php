<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use Closure;
use HeadlessChromium\Communication\Connection as ChromePhpConnection;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Response;
use HeadlessChromium\Communication\ResponseReader;
use HeadlessChromium\Communication\Session;
use HeadlessChromium\Exception\CommunicationException;
use HeadlessChromium\Exception\TargetDestroyed;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;

/**
 * One CDP call, or several sent one after the other, and the wait for the answer to each within
 * the timeout; an error throws.
 *
 * @internal
 */
final class Call
{
    /**
     * @param  array<string, mixed>  $params
     * @param  int|null  $timeout  milliseconds; the call timeout of `Playwright` if null
     * @param  (Closure(): ?string)|null  $broken  names why no answer can come, such as a crash
     * @param  string|null  $page  the URL of the page that the call goes to; null for the browser
     * @return array<array-key, mixed> the `result` of the answer
     */
    public static function send(ChromePhpConnection|Session $channel, string $method, array $params = [], ?int $timeout = null, ?Closure $broken = null, ?string $page = null): array
    {
        return self::sendAll($channel, [[$method, $params]], $timeout, $broken, $page)[0];
    }

    /**
     * Sends the calls one after the other, then waits for the answer to each, within one timeout,
     * as Playwright sends the events of a click. The first call that fails throws; the calls after
     * it went out all the same, and their answers are dropped.
     *
     * @param  non-empty-list<array{string, array<string, mixed>}>  $calls  method and params of each call
     * @param  int|null  $timeout  milliseconds; the call timeout of `Playwright` if null
     * @param  (Closure(): ?string)|null  $broken  names why no answer can come, such as a crash
     * @param  string|null  $page  the URL of the page that the calls go to; null for the browser
     * @return non-empty-list<array<array-key, mixed>> the `result` of each answer
     */
    public static function sendAll(ChromePhpConnection|Session $channel, array $calls, ?int $timeout = null, ?Closure $broken = null, ?string $page = null): array
    {
        $timeout ??= Defaults::callTimeout();
        $deadline = hrtime(true) + max($timeout, 1) * 1_000_000;
        $readers = [];
        $results = [];

        try {
            foreach ($calls as [$method, $params]) {
                $readers[] = self::post($channel, $method, $params);
            }

            foreach ($readers as $index => $reader) {
                $results[] = self::answer($reader, $calls[$index][0], $deadline, $timeout, $broken, $page);
            }
        } finally {
            // The answers not read yet may still come after a failure; kept, each would stay for the
            // whole run.
            array_map(self::abandon(...), $readers);
        }

        return $results;
    }

    /** @param  array<string, mixed>  $params */
    public static function notify(Session $session, string $method, array $params): void
    {
        self::abandon(self::post($session, $method, $params));
    }

    /**
     * Sends each call on its own channel, then waits for every answer until one deadline, as
     * Playwright evaluates in each frame in parallel. A failure fails only its own call; a call
     * without an answer by then gets a `TimeoutException`, and its answer is dropped.
     *
     * @param  array<array-key, array{ChromePhpConnection|Session, string, array<string, mixed>, (Closure(): ?string)|null, string|null}>  $calls  channel, method and params of each call, what names why no answer can come for it, and its page
     * @param  int  $deadline  of `hrtime(true)`
     * @param  int  $timeout  milliseconds, the timeout that the deadline ends, for the message
     * @return array<array-key, array<array-key, mixed>|BrowserException|GoneException|LimitException|TimeoutException> the `result` of each answer, or its failure, under the key of its call
     */
    public static function settleAll(array $calls, int $deadline, int $timeout): array
    {
        $readers = [];
        $results = [];

        try {
            foreach ($calls as $key => [$channel, $method, $params]) {
                try {
                    $readers[$key] = self::post($channel, $method, $params);
                } catch (BrowserException|GoneException $exception) {
                    $results[$key] = $exception;
                }
            }

            foreach ($readers as $key => $reader) {
                [, $method, , $broken, $page] = $calls[$key];

                try {
                    $results[$key] = self::answer($reader, $method, $deadline, $timeout, $broken, $page);
                } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
                    $results[$key] = $exception;
                }
            }
        } finally {
            array_map(self::abandon(...), $readers);
        }

        return $results;
    }

    /**
     * Why no answer and no event can come any more, or null while one can.
     *
     * @param  (Closure(): ?string)|null  $broken  names why, such as a crash, while the browser runs
     */
    public static function reason(ChromePhpConnection $connection, ?Closure $broken): ?string
    {
        if (! $connection->isConnected()) {
            return 'the browser ended';
        }

        return $broken instanceof Closure ? $broken() : null;
    }

    /**
     * A message that could not go out or come in: after the end of the browser no later attempt
     * can succeed, so the error is a `GoneException`.
     */
    public static function failure(ChromePhpConnection $connection, string $what, CommunicationException $exception): BrowserException|GoneException
    {
        $gone = $connection->isConnected() ? BrowserException::class : GoneException::class;

        return new $gone(sprintf('%s failed: %s', $what, $exception->getMessage()), $exception->getCode(), $exception);
    }

    /** @param  array<array-key, mixed>  $result */
    public static function string(array $result, string $key): string
    {
        $value = $result[$key] ?? null;

        if (! is_string($value)) {
            throw new BrowserException(sprintf('The response of the browser has no %s.', $key));
        }

        return $value;
    }

    /**
     * Reads what the browser tells until the condition holds, within the timeout.
     *
     * @param  string  $where  the URL or the file, for the message
     * @param  Closure(): bool  $done
     * @param  int|null  $timeout  milliseconds; the call timeout of `Playwright` if null
     */
    public static function waitUntil(ChromePhpConnection $connection, string $what, string $where, Closure $done, ?int $timeout = null): void
    {
        $timeout ??= Defaults::callTimeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;

        self::guarded($connection, $what, static function () use ($connection, $what, $where, $done, $timeout, $deadline): void {
            while (true) {
                $connection->readData();

                if ($done()) {
                    return;
                }

                $left = $deadline - hrtime(true);

                if ($left <= 0) {
                    throw TimeoutException::waiting($what, $where, $timeout);
                }

                $connection->waitForData(min($left / 1e9, 0.05));
            }
        });
    }

    /** @param  array<string, mixed>  $params */
    private static function post(ChromePhpConnection|Session $channel, string $method, array $params): ResponseReader
    {
        return self::guarded($channel, $method, static fn (): ResponseReader => $channel->sendMessage(new Message($method, $params)));
    }

    /**
     * Waits for the answer until the deadline of `hrtime(true)`.
     *
     * @param  int  $timeout  milliseconds, for the message
     * @param  (Closure(): ?string)|null  $broken
     * @return array<array-key, mixed>
     */
    private static function answer(ResponseReader $reader, string $method, int $deadline, int $timeout, ?Closure $broken, ?string $page): array
    {
        $connection = $reader->getConnection();

        self::guarded($connection, $method, static function () use ($reader, $connection, $method, $deadline, $timeout, $broken, $page): void {
            while (! $reader->checkForResponse()) {
                $reason = self::reason($connection, $broken);

                if ($reason !== null) {
                    throw new GoneException(sprintf('%s failed: %s.', $method, $reason));
                }

                $left = $deadline - hrtime(true);

                if ($left <= 0) {
                    throw TimeoutException::unanswered($method, $timeout, $page);
                }

                $connection->waitForData(min($left / 1e9, 0.05));
            }
        });

        return self::result($reader->getResponse(), $method);
    }

    /**
     * Runs the step of the call; a closed page or a broken pipe fails it with the method.
     *
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     */
    private static function guarded(ChromePhpConnection|Session $channel, string $method, Closure $step): mixed
    {
        try {
            return $step();
        } catch (TargetDestroyed) {
            throw new GoneException(sprintf('%s failed: the page is closed.', $method));
        } catch (CommunicationException $exception) {
            throw self::failure($channel instanceof Session ? $channel->getConnection() : $channel, $method, $exception);
        }
    }

    /** Drops the answer to the message when it arrives, unless it is read already. */
    private static function abandon(ResponseReader $reader): void
    {
        $connection = $reader->getConnection();

        if (! $reader->hasResponse() && $connection instanceof Connection) {
            $connection->abandon($reader->getMessage()->getId());
        }
    }

    /**
     * The `result` of an answer, or the error of the browser as an exception.
     *
     * @return array<array-key, mixed>
     */
    private static function result(Response $response, string $method): array
    {
        if (! $response->isSuccessful()) {
            // chrome-php declares the code a string; the JSON gives an integer.
            $error = $response->getData()['error'] ?? null;

            if (is_array($error) && ($error['code'] ?? null) === Pipe::TOO_LONG) {
                throw new LimitException(sprintf('%s failed: %s', $method, $response->getErrorMessage()));
            }

            throw new BrowserException(sprintf('%s failed: %s', $method, $response->getErrorMessage()), answer: $response->getErrorMessage(false));
        }

        $result = $response->getData()['result'] ?? [];

        return is_array($result) ? $result : [];
    }
}
