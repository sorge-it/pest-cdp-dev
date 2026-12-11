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
    private const array NOT_BUILT = ['from', 'geolocation', 'withCookie', 'withCookies', 'withHost'];

    private ?AwaitableWebpage $page = null;

    /**
     * @param  array<string, mixed>  $options
     * @param  Device  $device  the desktop by default, as in pest-plugin-browser
     */
    public function __construct(
        private readonly string $url,
        private readonly array $options = [],
        private readonly Device $device = Device::DESKTOP,
    ) {}

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        if (in_array($name, self::NOT_BUILT, true)) {
            throw NotImplementedException::method('PendingAwaitablePage', $name);
        }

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
        return new On($this->url, $this->options, $this->device);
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
     * @param  array<string, mixed>  $options
     */
    private function with(array $options): self
    {
        return new self($this->url, [...$options, ...$this->options], $this->device);
    }

    /**
     * As pest-plugin-browser, the options of `visit()` go to the context and to `goto()`.
     */
    private function open(): AwaitableWebpage
    {
        foreach (array_keys($this->options) as $option) {
            if (! in_array($option, [...Context::OPTIONS, ...Frame::GOTO_OPTIONS], true)) {
                throw NotImplementedException::option($option, 'visit()');
            }
        }

        // As pest-plugin-browser, which sends the options as JSON: a backed enum is its value.
        $options = array_map(static fn (mixed $value): mixed => $value instanceof BackedEnum ? $value->value : $value, $this->options);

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

        $url = Url::from($this->url);

        return new AwaitableWebpage($context->newPage()->goto($url, array_intersect_key($options, $goto)), $url);
    }
}
