<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use BackedEnum;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Enums\Device;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\InitScript;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\Failure;
use SorgeIt\PestPluginBrowserCdp\Support\Url;

/**
 * What `visit()` gives: the page opens at the first call that is no setting, in a new context
 * with the settings of the chain. As in pest-plugin-browser, the first setting of a kind wins.
 *
 * @mixin AwaitableWebpage
 */
final class PendingAwaitablePage
{
    private ?AwaitableWebpage $page = null;

    /**
     * @param  array<string, mixed>  $options
     * @param  Device  $device  the desktop by default, as in pest-plugin-browser
     * @param  array<array-key, array<string, mixed>>  $cookies  of `withCookie()` and `withCookies()`, in the order of the calls
     */
    public function __construct(
        private readonly string $url,
        private readonly array $options = [],
        private readonly Device $device = Device::DESKTOP,
        private readonly array $cookies = [],
    ) {}

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        $count = Assert::getCount();

        try {
            $this->page ??= $this->open();
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            Failure::count($count);

            throw Failure::from($exception);
        }

        return $this->page->{$name}(...$arguments);
    }

    public function on(): On
    {
        return new On($this->url, $this->options, $this->device, $this->cookies);
    }

    /**
     * The city of the page: its position, timezone and locale.
     */
    public function from(): From
    {
        return new From($this->url, $this->options, $this->device, $this->cookies);
    }

    public function inDarkMode(): self
    {
        return $this->with(['colorScheme' => 'dark']);
    }

    public function inLightMode(): self
    {
        return $this->with(['colorScheme' => 'light']);
    }

    public function withLocale(string $locale): self
    {
        return $this->with(['locale' => $locale]);
    }

    public function withTimezone(string $timezone): self
    {
        return $this->with(['timezoneId' => $timezone]);
    }

    public function withUserAgent(string $userAgent): self
    {
        return $this->with(['userAgent' => $userAgent]);
    }

    /**
     * The host of a path: the page opens it on this host and the port of the app server, and so
     * does a path of `navigate()`. The browser resolves the name: Chrome gives each name below
     * `.localhost` the loopback address.
     */
    public function withHost(string $host): self
    {
        return $this->with(['host' => $host]);
    }

    /**
     * The position of the page, with the permission `geolocation`.
     */
    public function geolocation(float $latitude, float $longitude): self
    {
        return $this->with(['geolocation' => ['latitude' => $latitude, 'longitude' => $longitude], 'permissions' => ['geolocation']]);
    }

    /**
     * A cookie of the context, set before the page opens. Without `url` and `domain`, it gets the
     * URL of the page.
     *
     * @param  array<string, mixed>  $options  the other fields of a cookie of Playwright, such as `path`, `expires` or `sameSite`
     */
    public function withCookie(string $name, string $value, array $options = []): self
    {
        return $this->withCookies([['name' => $name, 'value' => $value] + $options]);
    }

    /**
     * The cookies of the context, after those of the chain before.
     *
     * @param  array<int, array<string, mixed>>  $cookies  each with `name` and `value`, and the other fields of a cookie of Playwright
     */
    public function withCookies(array $cookies): self
    {
        return new self($this->url, $this->options, $this->device, [...$this->cookies, ...$cookies]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function with(array $options): self
    {
        return new self($this->url, [...$options, ...$this->options], $this->device, $this->cookies);
    }

    /**
     * As pest-plugin-browser, the options of `visit()` go to the context and to `goto()`, and the
     * option `host` to the URL. A `host` that is not a string counts for nothing, and so does a
     * `host` for a full URL: the page and its later paths stay on the host of that URL.
     */
    private function open(): AwaitableWebpage
    {
        $options = $this->options;
        $host = is_string($options['host'] ?? null) && str_starts_with($this->url, '/') ? $options['host'] : null;
        unset($options['host']);

        foreach (array_keys($options) as $option) {
            if (! in_array($option, [...Context::OPTIONS, ...Frame::GOTO_OPTIONS], true)) {
                throw NotImplementedException::option($option, 'visit()');
            }
        }

        // As pest-plugin-browser, which sends the options as JSON: a backed enum is its value.
        $options = array_map(static fn (mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value, $options);

        // As in the protocol of Playwright, which refuses any other value for the context, null too.
        foreach (['colorScheme' => ['light', 'dark', 'no-preference', 'no-override'], 'reducedMotion' => ['reduce', 'no-preference', 'no-override']] as $option => $values) {
            if (array_key_exists($option, $options) && ! in_array($options[$option], $values, true)) {
                $value = $options[$option];
                // Only a string or null is shown as JSON, with a broken byte replaced; any other value,
                // such as an enum without a value, is named by its type.
                $shown = is_string($value) || $value === null ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : get_debug_type($value);

                throw new ExpectationFailedException(sprintf('The option `%s` of `visit()` takes `%s` or `%s`, not `%s`.', $option, implode('`, `', array_slice($values, 0, -1)), end($values), $shown));
            }
        }

        $goto = array_flip(Frame::GOTO_OPTIONS);
        $userAgent = Defaults::userAgent();
        $context = Worker::newContext(array_diff_key([
            'locale' => 'en-US',
            'timezoneId' => 'UTC',
            'colorScheme' => Playwright::defaultColorScheme()->value,
            ...($userAgent === null ? [] : ['userAgent' => $userAgent]),
            ...$this->device->context(),
            ...$options,
        ], $goto));
        $context->addInitScript(InitScript::get());

        if ($host !== null) {
            ServerManager::instance()->http()->allowHost($host);
        }

        $url = Url::from($this->url, $host);

        if ($this->cookies !== []) {
            $context->addCookies($this->cookieUrls($this->cookies, $url));
        }

        return new AwaitableWebpage($context->newPage($host)->goto($url, array_intersect_key($options, $goto)), $url);
    }

    /**
     * As `resolveCookieUrls()` of 5.3.0: a cookie without `url` and without `domain` gets the URL
     * of the page, as Playwright needs one of them.
     *
     * @param  array<array-key, array<string, mixed>>  $cookies
     * @return array<array-key, array<string, mixed>>
     */
    private function cookieUrls(array $cookies, string $url): array
    {
        return array_map(static function (array $cookie) use ($url): array {
            if (! isset($cookie['url']) && ! isset($cookie['domain'])) {
                $cookie['url'] = $url;
            }

            return $cookie;
        }, $cookies);
    }
}
