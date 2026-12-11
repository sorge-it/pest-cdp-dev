<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A wait that did not end within the timeout of `Playwright`.
 *
 * @internal
 */
final class TimeoutException extends RuntimeException
{
    /**
     * The end of the message of each wait that timed out: the setting that gives a slow page more
     * time.
     */
    public const string RAISE = 'For a slow page, raise the timeout with pest()->browser()->timeout().';

    private bool $unanswered = false;

    /**
     * What did not happen, without the advice; empty for a call the browser did not answer.
     */
    private string $wait = '';

    public static function waiting(string $what, string $url, int $timeout, ?Throwable $previous = null): self
    {
        return self::wait(sprintf('%s did not happen within %d ms on %s', $what, $timeout, $url), $previous);
    }

    /**
     * The browser did not respond to a call: the page may be busy, and the next call may wait as
     * long.
     *
     * @param  string|null  $page  the URL of the page that the call went to; null for the browser
     */
    public static function unanswered(string $method, int $timeout, ?string $page = null): self
    {
        $exception = new self(sprintf('The browser did not respond to %s within %d ms%s.', $method, $timeout, $page === null ? '' : ' on '.$page));
        $exception->unanswered = true;

        return $exception;
    }

    /**
     * Whether the exception or one of its causes is a call the browser did not answer.
     */
    public static function isUnanswered(?Throwable $exception): bool
    {
        for (; $exception instanceof Throwable; $exception = $exception->getPrevious()) {
            if ($exception instanceof self && $exception->unanswered) {
                return true;
            }
        }

        return false;
    }

    /**
     * The same wait, with the reason why it did not end, such as that no element matches.
     */
    public function because(string $reason): self
    {
        return self::wait($this->wait.': '.$reason, $this);
    }

    private static function wait(string $wait, ?Throwable $previous): self
    {
        $exception = new self($wait.'. '.self::RAISE, previous: $previous);
        $exception->wait = $wait;

        return $exception;
    }
}
