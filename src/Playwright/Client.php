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
 * The calls to the Node server of 5.3.0 that a test makes for what the API of 5.3.0 does not have,
 * such as those of the clock of a context, with the results of its protocol. They run in PHP.
 *
 * @internal
 *
 * @phpstan-import-type Message from PageLog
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
     * Runs the method on the page, the context or the CDP session of the id. As in 5.3.0, it runs once the generator
     * is read.
     *
     * @param  string  $guid  the private `$guid` of a `Page` or a `Context`, or the one in a result
     * @param  array<string, mixed>  $params  as the validator of Playwright takes them; `timeout` holds for each message to the browser
     * @param  array<string, mixed>  $meta  `timeout`, which goes before that of `$params`; any other key has no effect
     * @return Generator<int, array<string, mixed>>
     */
    public function execute(string $guid, string $method, array $params = [], array $meta = []): Generator
    {
        try {
            $timeout = Validator::timeout($meta) ?? Validator::timeout($params) ?? Defaults::callTimeout();
            $result = Playwright::usingTimeout($timeout, fn (): array => $this->run($guid, $method, $params));
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            throw Failure::from($exception);
        }

        yield ['id' => uniqid(), 'result' => $result];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the result of the protocol
     */
    private function run(string $guid, string $method, array $params): array
    {
        $result = $this->ask($guid, $method, $params);

        if ($result === null) {
            $this->change($guid, $method, $params);
        }

        return $result ?? [];
    }

    /**
     * Runs a method that has a result; null for any other.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function ask(string $guid, string $method, array $params): ?array
    {
        return match ($method) {
            'consoleMessages' => ['messages' => array_map($this->message(...), $this->log($guid)->messages($this->all($params)))],
            'pageErrors' => ['errors' => array_map(static fn (array $error): array => ['error' => $error['error']], $this->log($guid)->errors($this->all($params)))],
            'newCDPSession' => ['session' => ['guid' => $this->newCdpSession($guid, $params)->guid()]],
            'send' => ['result' => $this->cdpSession($guid)->send(Validator::required($params, 'method', '', 'string', Validator::string(...)), $this->object($params, 'params') ?? [])],
            'credentialsGet' => ['credentials' => $this->context($guid)->credentials()->get(Validator::optional($params, 'rpId', '', Validator::string(...)), Validator::optional($params, 'id', '', Validator::string(...)))],
            default => null,
        };
    }

    /** @param  array<string, mixed>  $params */
    private function change(string $guid, string $method, array $params): void
    {
        match ($method) {
            'mouseMove' => $this->page($guid)->mouse()->move(
                Validator::required($params, 'x', '', 'float', Validator::float(...)),
                Validator::required($params, 'y', '', 'float', Validator::float(...)),
                Validator::optional($params, 'steps', '', Validator::integer(...)) ?? 1,
            ),
            'mouseDown' => $this->page($guid)->mouse()->down(...$this->button($params)),
            'mouseUp' => $this->page($guid)->mouse()->up(...$this->button($params)),
            'mouseClick' => $this->page($guid)->mouse()->click(
                Validator::required($params, 'x', '', 'float', Validator::float(...)),
                Validator::required($params, 'y', '', 'float', Validator::float(...)),
                ...[...$this->button($params), Validator::optional($params, 'delay', '', Validator::float(...)) ?? 0.0],
            ),
            'emulateMedia' => $this->page($guid)->emulateMedia(ContextOptions::media($params)),
            'setOffline' => $this->context($guid)->setOffline(Validator::required($params, 'offline', '', 'boolean', Validator::boolean(...))),
            'grantPermissions' => $this->context($guid)->grantPermissions(
                Validator::required($params, 'permissions', '', 'array', static fn (mixed $value, string $path): array => Validator::array($value, $path, Validator::string(...))),
                Validator::optional($params, 'origin', '', Validator::string(...)),
            ),
            'setGeolocation' => $this->context($guid)->setGeolocation(Validator::optional($params, 'geolocation', '', ContextOptions::geolocation(...))),
            'credentialsInstall' => $this->context($guid)->credentials()->inject(),
            'detach' => $this->cdpSession($guid)->detach(),
            'clockInstall' => $this->context($guid)->clock()->install($this->time($method, $params)),
            'clockSetSystemTime' => $this->context($guid)->clock()->setSystemTime($this->time($method, $params) ?? 0.0),
            default => throw NotImplementedException::outOfScope(sprintf('`%s` of `Playwright\Client::execute()`', $method)),
        };
    }

    /** What the page has logged until now. */
    private function log(string $guid): PageLog
    {
        $page = $this->page($guid);
        $page->readReports();

        return $page->pageLog();
    }

    /**
     * Whether the parameter `filter` asks also for what came before the current document.
     *
     * @param  array<string, mixed>  $params
     */
    private function all(array $params): bool
    {
        return Validator::optional($params, 'filter', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['all', 'since-navigation'])) === 'all';
    }

    /**
     * As `serializeConsoleMessage()`: an argument is the id of its handle.
     *
     * @param  Message  $message
     * @return array<string, mixed>
     */
    private function message(array $message): array
    {
        return [...$message, 'args' => array_map(static fn (array $argument): array => ['guid' => 'handle@'.($argument['objectId'] ?? $argument['preview'])], $message['args'])];
    }

    /** @param  array<string, mixed>  $params */
    private function newCdpSession(string $guid, array $params): CdpSession
    {
        $context = $this->context($guid);
        $page = $this->channel($params, 'page', 'Page');
        $frame = $this->channel($params, 'frame', 'Frame');

        if (($page === null) === ($frame === null)) {
            throw new BrowserException('CDP session must be initiated with either Page or Frame, not none or both');
        }

        if ($page !== null) {
            return $context->newCdpSession($this->openPage($page) ?? throw new BrowserException('page: no object with guid '.$page));
        }

        $id = str_starts_with((string) $frame, 'frame@') ? substr((string) $frame, strlen('frame@')) : '';

        foreach (Worker::contexts() as $each) {
            $page = $each->pageOfFrame($id);

            if ($page instanceof Page) {
                return $context->newCdpSession($page, $id);
            }
        }

        throw new BrowserException('frame: no object with guid '.$frame);
    }

    /**
     * The id of the object in the parameter, as `tChannelImplFromWire()` reads it.
     *
     * @param  array<string, mixed>  $params
     */
    private function channel(array $params, string $key, string $type): ?string
    {
        return Validator::optional($params, $key, '', static function (mixed $value, string $path) use ($type): string {
            $guid = is_array($value) ? $value['guid'] ?? null : null;

            return is_string($guid) ? $guid : throw new BrowserException(sprintf('%s: expected guid for %s', $path, $type));
        });
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function object(array $params, string $key): ?array
    {
        /** @var array<string, mixed>|null $object */
        $object = Validator::optional($params, $key, '', Validator::object(...));

        return $object;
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
        return $this->openPage($guid) ?? throw $this->gone();
    }

    private function openPage(string $guid): ?Page
    {
        foreach (Worker::contexts() as $context) {
            if (($page = $context->page($guid)) instanceof Page) {
                return $page;
            }
        }

        return null;
    }

    private function cdpSession(string $guid): CdpSession
    {
        foreach (Worker::contexts() as $context) {
            if (($session = $context->cdpSession($guid)) instanceof CdpSession) {
                return $session;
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
