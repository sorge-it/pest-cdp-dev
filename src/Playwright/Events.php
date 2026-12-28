<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Fiber;
use Generator;
use Throwable;

/**
 * The messages of the protocol of Playwright without a call, which `Client::execute()` gives while
 * a call runs. Each call runs in a fiber, and a wait for the browser suspends it for the messages:
 * a navigation can wait for the answer of the test to a message, such as a route.
 *
 * @internal
 */
final class Events
{
    /**
     * The messages that no call has given yet.
     *
     * @var list<array{guid: string, method: string, params: array<string, mixed>}>
     */
    private static array $messages = [];

    /**
     * The calls whose messages the test reads, the innermost last.
     *
     * @var list<Fiber<null, null, array<string, mixed>, null>>
     */
    private static array $calls = [];

    /**
     * Gives each message until the call ends, then its answer.
     *
     * @param  callable(): array<string, mixed>  $call
     * @return Generator<int, array<string, mixed>>
     */
    public static function read(callable $call): Generator
    {
        /** @var Fiber<null, null, array<string, mixed>, null> $fiber */
        $fiber = new Fiber($call);
        self::$calls[] = $fiber;
        $failure = null;
        // The timeout that the call has set must not hold for the test between two messages.
        $timeout = Defaults::exchangeCallTimeout();

        try {
            do {
                $outside = Defaults::exchangeCallTimeout($timeout);

                try {
                    $fiber->isStarted() ? $fiber->resume() : $fiber->start();
                } catch (Throwable $throwable) {
                    $failure = $throwable;
                } finally {
                    $timeout = Defaults::exchangeCallTimeout($outside);
                }

                while (self::$messages !== []) {
                    yield array_shift(self::$messages);
                }
            } while (! $fiber->isTerminated());

            yield $failure instanceof Throwable ? throw $failure : $fiber->getReturn();
        } finally {
            self::$calls = array_values(array_filter(self::$calls, static fn (Fiber $other): bool => $other !== $fiber));

            if (self::$calls === []) {
                self::$messages = [];
            }

            // A call that the test leaves ends here, and puts back the timeout from before it.
            $outside = Defaults::exchangeCallTimeout();
            unset($fiber);
            Defaults::exchangeCallTimeout($outside);
        }
    }

    /** Whether the test reads the messages of a call now. */
    public static function areRead(): bool
    {
        return self::$calls !== [];
    }

    /**
     * Adds the message. Without a call it goes: the next call of 5.3.0 would drop it too.
     *
     * @param  array<string, mixed>  $params
     */
    public static function emit(string $guid, string $method, array $params): void
    {
        if (self::$calls !== []) {
            self::$messages[] = ['guid' => $guid, 'method' => $method, 'params' => $params];
        }
    }

    /**
     * Adds the message about a new object, as `sendCreate()`.
     *
     * @param  array<string, mixed>  $initializer
     */
    public static function create(string $parent, string $type, string $guid, array $initializer): void
    {
        self::emit($parent, '__create__', ['type' => $type, 'initializer' => $initializer, 'guid' => $guid]);
    }

    /** Lets the test read the messages before the call that runs waits on. */
    public static function pause(): void
    {
        if (self::$messages !== [] && self::isPausable()) {
            Fiber::suspend();
        }
    }

    /** Whether the code runs in the call whose messages the test reads now, so it can wait for an answer to one. */
    public static function isPausable(): bool
    {
        $fiber = Fiber::getCurrent();

        return $fiber instanceof Fiber && $fiber === (self::$calls[count(self::$calls) - 1] ?? null);
    }
}
