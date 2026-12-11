<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use Closure;
use HeadlessChromium\Communication\Connection as ChromePhpConnection;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Response;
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
        $answered = 0;
        $results = [];
        $method = $calls[0][0];

        try {
            foreach ($calls as [$method, $params]) {
                $readers[] = $channel->sendMessage(new Message($method, $params));
            }

            foreach ($readers as $index => $reader) {
                $method = $calls[$index][0];
                $connection = $reader->getConnection();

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

                $answered++;
                $results[] = self::result($reader->getResponse(), $method);
            }
        } catch (TargetDestroyed) {
            throw new GoneException(sprintf('%s failed: the page is closed.', $method));
        } catch (CommunicationException $exception) {
            throw self::failure($channel instanceof Session ? $channel->getConnection() : $channel, $method, $exception);
        } finally {
            // The answers not read yet may still come after a failure; kept, each would stay for the
            // whole run.
            foreach (array_slice($readers, $answered) as $reader) {
                $connection = $reader->getConnection();

                if ($connection instanceof Connection) {
                    $connection->abandon($reader->getMessage()->getId());
                }
            }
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

    /**
     * @param  array<array-key, mixed>  $result
     */
    public static function string(array $result, string $key): string
    {
        $value = $result[$key] ?? null;

        if (! is_string($value)) {
            throw new BrowserException(sprintf('The response of the browser has no %s.', $key));
        }

        return $value;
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

            throw new BrowserException(sprintf('%s failed: %s', $method, $response->getErrorMessage()));
        }

        $result = $response->getData()['result'] ?? [];

        return is_array($result) ? $result : [];
    }
}
