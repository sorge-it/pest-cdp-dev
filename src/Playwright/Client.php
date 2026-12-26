<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Generator;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Failure;

/**
 * The calls to the Node server of 5.3.0 that a test makes for what the API of 5.3.0 does not have:
 * the mouse of a page and the clock of a context. They run in PHP.
 *
 * @internal
 */
final class Client
{
    /** The milliseconds from the epoch to the first and to the last `Date` of JavaScript. */
    private const float MAX_TIME = 8.64e15;

    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    /**
     * Runs the method on the page or the context of the id. As in 5.3.0, it runs once the generator
     * is read.
     *
     * @param  string  $guid  the private `$guid` of a `Page` or a `Context`
     * @param  array<string, mixed>  $params  as the validator of Playwright takes them; `timeout` holds for each message to the browser
     * @param  array<string, mixed>  $meta  `timeout`, which goes before that of `$params`; any other key has no effect
     * @return Generator<int, array<string, mixed>>
     */
    public function execute(string $guid, string $method, array $params = [], array $meta = []): Generator
    {
        try {
            $timeout = Validator::timeout($meta) ?? Validator::timeout($params) ?? Defaults::callTimeout();
            Playwright::usingTimeout($timeout, function () use ($guid, $method, $params): void {
                $this->run($guid, $method, $params);
            });
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            throw Failure::from($exception);
        }

        yield ['id' => uniqid(), 'result' => []];
    }

    /** @param  array<string, mixed>  $params */
    private function run(string $guid, string $method, array $params): void
    {
        match ($method) {
            'mouseMove' => $this->page($guid)->mouse()->move(
                Validator::required($params, 'x', '', 'float', Validator::float(...)),
                Validator::required($params, 'y', '', 'float', Validator::float(...)),
                Validator::optional($params, 'steps', '', Validator::integer(...)) ?? 1,
            ),
            'mouseDown' => $this->page($guid)->mouse()->down(...$this->button($params)),
            'mouseUp' => $this->page($guid)->mouse()->up(...$this->button($params)),
            'clockInstall' => $this->context($guid)->clock()->install($this->time($method, $params)),
            'clockSetSystemTime' => $this->context($guid)->clock()->setSystemTime($this->time($method, $params) ?? 0.0),
            default => throw NotImplementedException::outOfScope(sprintf('`%s` of `Playwright\Client::execute()`', $method)),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{string, int}
     */
    private function button(array $params): array
    {
        return [
            Validator::optional($params, 'button', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['left', 'right', 'middle'])) ?? 'left',
            Validator::optional($params, 'clickCount', '', Validator::integer(...)) ?? 1,
        ];
    }

    /** @param  array<string, mixed>  $params */
    private function time(string $method, array $params): ?float
    {
        if (isset($params['timeString'])) {
            throw NotImplementedException::outOfScope(sprintf('`timeString` of `%s` of `Playwright\Client::execute()`', $method));
        }

        $time = Validator::optional($params, 'timeNumber', '', Validator::float(...));

        if ($time !== null && abs($time) > self::MAX_TIME) {
            throw new BrowserException(sprintf('Invalid date: %.0F', $time));
        }

        return $time;
    }

    private function page(string $guid): Page
    {
        foreach (Worker::contexts() as $context) {
            if (($page = $context->page($guid)) instanceof Page) {
                return $page;
            }
        }

        throw $this->gone();
    }

    private function context(string $guid): Context
    {
        return array_find(Worker::contexts(), static fn (Context $context): bool => $context->guid() === $guid) ?? throw $this->gone();
    }

    /** As the server of Playwright answers a call to an object that it does not have. */
    private function gone(): GoneException
    {
        return new GoneException('Target page, context or browser has been closed');
    }
}
