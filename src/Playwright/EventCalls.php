<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;

/**
 * One call of a method of `Page` or of `BrowserContext` that asks for events, for `Client::execute()`.
 *
 * @internal
 */
final readonly class EventCalls
{
    private const array EVENTS = ['console', 'dialog', 'dialogClosed', 'request', 'response', 'requestFinished', 'requestFailed'];

    /** The events that only a page has, in the order of the scheme. */
    private const array PAGE_EVENTS = ['console', 'dialog', 'dialogClosed', 'fileChooser', 'request', 'response', 'requestFinished', 'requestFailed'];

    private Context $context;

    /** @param  array<string, mixed>  $params */
    public function __construct(private Page|Context $target, private string $method, private array $params)
    {
        $this->context = $target instanceof Page ? $target->context() : $target;
    }

    /** @return array<string, mixed>|null the result of the protocol; null for a method that is not one of them */
    public function result(): ?array
    {
        return match ($this->method) {
            'updateSubscription' => $this->updateSubscription(),
            'setNetworkInterceptionPatterns' => $this->run($this->setNetworkInterceptionPatterns(...)),
            'setWebSocketInterceptionPatterns' => $this->run($this->setWebSocketInterceptionPatterns(...)),
            'exposeBinding' => $this->exposeBinding(),
            'registerLocatorHandler', 'resolveLocatorHandlerNoReply', 'unregisterLocatorHandler' => $this->target instanceof Page ? $this->locatorHandler($this->target) : null,
            'screencastFrameAck', 'screencastStart', 'screencastStop' => $this->target instanceof Page ? $this->screencast($this->target) : null,
            'screencastChapter', 'screencastHideActions', 'screencastRemoveOverlay', 'screencastSetOverlayVisible', 'screencastShowActions', 'screencastShowOverlay' => $this->target instanceof Page ? $this->overlay($this->target) : null,
            'requests' => $this->target instanceof Page ? $this->run($this->requests(...)) : null,
            default => null,
        };
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function run(Closure $call): mixed
    {
        return $this->context->tracing()->call(null, $this->target instanceof Page ? 'Page' : 'BrowserContext', $this->method, $this->params, fn (): mixed => $this->context->callOfTest($call));
    }

    /** @return array<string, mixed> */
    private function exposeBinding(): array
    {
        $name = Validator::required($this->params, 'name', '', 'string', Validator::string(...));
        $noGlobal = Validator::optional($this->params, 'noGlobal', '', Validator::boolean(...)) ?? false;

        return $this->run(function () use ($name, $noGlobal): array {
            $binding = $this->context->functions()->expose($this->target, $name, $noGlobal);
            $this->context->events()->add($binding, $this->target->guid(), []);

            return ['disposable' => ['guid' => $binding->guid()]];
        });
    }

    /** @return array<string, mixed> */
    private function locatorHandler(Page $page): array
    {
        $handlers = $this->context->events()->handlers($page);
        assert($handlers instanceof LocatorHandlers);

        if ($this->method === 'registerLocatorHandler') {
            $selector = Validator::required($this->params, 'selector', '', 'string', Validator::string(...));
            $noWaitAfter = Validator::optional($this->params, 'noWaitAfter', '', Validator::boolean(...)) ?? false;

            return $this->run(static fn (): array => ['uid' => $handlers->register($selector, $noWaitAfter)]);
        }

        $number = Validator::required($this->params, 'uid', '', 'integer', Validator::integer(...));

        if ($this->method === 'unregisterLocatorHandler') {
            $this->run(static fn () => $handlers->unregister($number));

            return [];
        }

        // As Playwright, not an action of the trace.
        $handlers->resolve($number, Validator::optional($this->params, 'remove', '', Validator::boolean(...)) ?? false);

        return [];
    }

    /** @return array<string, mixed> */
    private function screencast(Page $page): array
    {
        $screencast = $this->context->events()->screencast($page);
        assert($screencast instanceof Screencast);

        if ($this->method === 'screencastFrameAck') {
            // As Playwright, not an action of the trace.
            $screencast->acknowledge(Validator::required($this->params, 'frameId', '', 'integer', Validator::integer(...)));

            return [];
        }

        if ($this->method === 'screencastStop') {
            $this->run($screencast->stop(...));

            return [];
        }

        $size = Validator::optional($this->params, 'size', '', ContextOptions::size(...));
        $quality = Validator::optional($this->params, 'quality', '', Validator::integer(...)) ?? 90;
        $sendFrames = Validator::optional($this->params, 'sendFrames', '', Validator::boolean(...)) ?? false;
        $framesPerSecond = Validator::optional($this->params, 'fps', '', Validator::integer(...));

        if (Validator::optional($this->params, 'record', '', Validator::boolean(...)) === true) {
            throw NotImplementedException::outOfScope('`record` of `Page.screencastStart` of `Playwright\Client::execute()`');
        }

        $this->run(static fn () => $screencast->start($size, $quality, $framesPerSecond, $sendFrames));

        return [];
    }

    /** @return array<string, mixed> */
    private function overlay(Page $page): array
    {
        $overlay = $this->context->events()->overlay($page);
        assert($overlay instanceof Overlay);
        $text = fn (string $key): string => Validator::required($this->params, $key, '', 'string', Validator::string(...));
        $duration = fn (): ?float => Validator::optional($this->params, 'duration', '', Validator::float(...));

        if ($this->method === 'screencastShowOverlay') {
            [$html, $milliseconds] = [$text('html'), $duration() ?? 0.0];

            return $this->run(static fn (): array => ['id' => $overlay->show($html, $milliseconds)]);
        }

        [$call, $arguments] = match ($this->method) {
            'screencastChapter' => [$overlay->showChapter(...), [$text('title'), Validator::optional($this->params, 'description', '', Validator::string(...)) ?? '', $duration() ?? 2_000.0]],
            'screencastRemoveOverlay' => [$overlay->remove(...), [$text('id')]],
            'screencastSetOverlayVisible' => [$overlay->setVisible(...), [Validator::required($this->params, 'visible', '', 'boolean', Validator::boolean(...))]],
            'screencastShowActions' => [$overlay->showActions(...), [ContextOptions::showActions($this->params, '')]],
            default => [$overlay->hideActions(...), []],
        };
        $this->run(static function () use ($call, $arguments): void {
            $call(...$arguments);
        });

        return [];
    }

    /** @return array<string, mixed> */
    private function setNetworkInterceptionPatterns(): array
    {
        $this->context->events()->route($this->target->guid(), $this->patterns(false));

        return [];
    }

    /** @return array<string, mixed> */
    private function setWebSocketInterceptionPatterns(): array
    {
        $this->context->webSocketRoutes()->route($this->target, $this->patterns(true));

        return [];
    }

    /** @return list<UrlMatch> */
    private function patterns(bool $ofWebSocket): array
    {
        $base = $this->context->options()['baseURL'] ?? null;

        return Validator::required($this->params, 'patterns', '', 'array', static fn (mixed $value, string $path): array => Validator::array($value, $path, static fn (mixed $value, string $path): UrlMatch => UrlMatch::from($value, $path, is_string($base) ? $base : '', $ofWebSocket)));
    }

    /** @return array<string, mixed> */
    private function requests(): array
    {
        $events = $this->context->events();
        // As Playwright: the test gets the end of each of them.
        $events->subscribe($this->target->guid(), 'request');

        $requests = $this->target instanceof Page ? $events->requests($this->target)?->last() : null;

        return ['requests' => array_map(static fn (Request $request): array => ['guid' => $request->guid()], $requests ?? [])];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function updateSubscription(): array
    {
        $event = Validator::enum($this->params['event'] ?? null, 'event', $this->target instanceof Page ? self::PAGE_EVENTS : self::EVENTS);
        $enabled = Validator::required($this->params, 'enabled', '', 'boolean', Validator::boolean(...));

        if ($event === 'fileChooser' && $this->target instanceof Page) {
            $this->target->interceptFileChooser($enabled);
        }

        $this->context->events()->subscribe($this->target->guid(), $event, $enabled);

        return [];
    }
}
