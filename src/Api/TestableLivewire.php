<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\Failure;
use SorgeIt\PestPluginBrowserCdp\Support\Repeat;
use SorgeIt\PestPluginBrowserCdp\Support\Step;
use Throwable;

/**
 * The page of `Livewire::test()`, as in pest-plugin-browser: each call goes to the page, and a
 * call that gives the page back gives this object, so a chain stays on it.
 *
 * @mixin PendingAwaitablePage
 */
final readonly class TestableLivewire
{
    public function __construct(
        private PendingAwaitablePage $awaitablePage,
        private string $componentId,
    ) {}

    /** @param  array<array-key, mixed>  $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        $result = $this->awaitablePage->{$name}(...$arguments);

        return $result instanceof PendingAwaitablePage || $result instanceof AwaitableWebpage || $result instanceof On
            ? $this
            : $result;
    }

    /** Asserts that the property of the component equals the value, or is the value with `$strict`. */
    public function assertSet(string $property, mixed $value, bool $strict = false): self
    {
        return $this->expectProperty(__FUNCTION__, func_get_args(), $property, $value, $strict, not: false);
    }

    /**
     * Asserts that the property of the component does not equal the value, or is not the value
     * with `$strict`.
     */
    public function assertNotSet(string $property, mixed $value, bool $strict = false): self
    {
        return $this->expectProperty(__FUNCTION__, func_get_args(), $property, $value, $strict, not: true);
    }

    public function assertSetStrict(string $property, mixed $value): self
    {
        return $this->expectProperty(__FUNCTION__, func_get_args(), $property, $value, strict: true, not: false);
    }

    public function assertNotSetStrict(string $property, mixed $value): self
    {
        return $this->expectProperty(__FUNCTION__, func_get_args(), $property, $value, strict: true, not: true);
    }

    /**
     * Reads the property in the world of the page and checks it until the timeout has passed, as
     * pest-plugin-browser does, also at 1000 ms or less. The read skips `AwaitableWebpage`, which
     * would repeat it inside each attempt and save a screenshot at each failure.
     *
     * @param  array<int, mixed>  $arguments  the arguments of the assertion, for its step in the trace
     */
    private function expectProperty(string $method, array $arguments, string $property, mixed $value, bool $strict, bool $not): self
    {
        $script = sprintf(
            'window.Livewire.find(%s).get(%s)',
            json_encode($this->componentId, JSON_THROW_ON_ERROR),
            json_encode($property, JSON_THROW_ON_ERROR),
        );
        $page = $this->awaitablePage->page();
        $server = ServerManager::instance()->http();
        $count = Assert::getCount();

        // As in 5.3.0, an error of the app after a read ends the wait, also after a read that
        // failed. It is thrown from the catch, so it does not carry the error of the read.
        $read = static function () use ($page, $script, $server, $value, $strict, $not): void {
            try {
                $actual = $page->evaluate($script);
            } catch (Throwable $throwable) {
                $server->throwLastThrowableIfNeeded();

                throw $throwable;
            }

            $server->throwLastThrowableIfNeeded();
            $expectation = $not ? expect($actual)->not : expect($actual);
            $strict ? $expectation->toBe($value) : $expectation->toEqual($value);
        };
        $run = static function () use ($read): void {
            Repeat::untilTimeout($read, readOnly: true);
        };
        $tracing = $page->context()->tracing();

        try {
            if ($tracing->path() === null) {
                $run();
            } else {
                // As each call of the page: one step in the trace, at the line of the test.
                $frame = Tracing::frames()[0] ?? null;
                $tracing->group(Step::title($method, $arguments), $frame['file'] ?? null, $frame['line'] ?? null, $run);
            }
        } catch (ExpectationFailedException $exception) {
            // The error of the app wins, and the failure counts one assertion, as in 5.3.0.
            $server->throwLastThrowableIfNeeded();
            Failure::count($count);

            throw $exception;
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            $server->throwLastThrowableIfNeeded();
            Failure::count($count);

            throw Failure::onPage($page, Failure::from($exception));
        }

        return $this;
    }
}
