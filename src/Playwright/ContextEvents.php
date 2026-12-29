<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * The events that the test asked for on a context and on its pages, and the objects that they gave,
 * as the dispatchers of Playwright 1.65.1 keep them.
 *
 * @internal
 *
 * @phpstan-import-type Message from PageLog
 */
final class ContextEvents
{
    /** The most objects of a type, as `maxDispatchersForBucket()`: then the first tenth goes. */
    private const int LIMIT = 10_000;

    /** The events that need the requests of the pages. */
    private const array NETWORK = ['request', 'response', 'requestFinished', 'requestFailed'];

    /**
     * The events by the guid of the context or of the page that asks for them.
     *
     * @var array<string, array<string, true>>
     */
    private array $subscriptions = [];

    /** @var array<string, array<string, ProtocolObject>> by their type, then by their guid */
    private array $objects = [];

    /**
     * The patterns of the requests that the test answers, by the guid of the context or of the page.
     *
     * @var array<string, list<UrlMatch>>
     */
    private array $routes = [];

    /** Whether the test reads the requests of the pages. As Playwright, from the first time on until the context closes. */
    private bool $isListening = false;

    /** @var array<string, PageEvents> by the guid of the page */
    private array $pages = [];

    /**
     * @param  string  $guid  of the context
     * @param  Closure(array<string, bool>): void  $read  the test reads the requests: gets by the guid of each page, and of the context for its service workers, where that changed, whether it answers some
     */
    public function __construct(private readonly string $guid, private readonly Closure $read) {}

    public function subscribe(string $guid, string $event, bool $enabled = true): void
    {
        if ($enabled) {
            $this->subscriptions[$guid][$event] = true;
        } else {
            unset($this->subscriptions[$guid][$event]);
        }

        if ($enabled && in_array($event, self::NETWORK, true)) {
            $this->read([]);
        }
    }

    /**
     * The requests of the patterns wait for the answer of the test from now on. As Playwright: without
     * a pattern, those that wait already go on.
     *
     * @param  list<UrlMatch>  $patterns  none for no request
     */
    public function route(string $guid, array $patterns): void
    {
        $routed = $this->routed();
        $this->routes[$guid] = $patterns;

        foreach ($patterns === [] ? $this->objects['Route'] ?? [] : [] as $route) {
            $route instanceof Route ? $route->release($guid) : null;
        }

        if ($patterns !== [] || $this->isListening) {
            $this->read(array_diff_assoc($this->routed(), $routed));
        }
    }

    /** The guid of the page, if there is one, or else of the context, that has a pattern for the URL; null for none. */
    public function routeOwner(?Page $page, string $url): ?string
    {
        return array_find([$page?->guid() ?? $this->guid, $this->guid], fn (string $guid): bool => array_any($this->routes[$guid] ?? [], static fn (UrlMatch $pattern): bool => $pattern->matches($url)));
    }

    /** Whether the test reads the requests of the pages. */
    public function isListening(): bool
    {
        return $this->isListening;
    }

    /** Whether the requests of the page, or of the service workers without one, wait for an answer. */
    public function isRouting(?Page $page): bool
    {
        return $this->isRouted($page?->guid() ?? $this->guid);
    }

    /** Tells the events of the page from now on, but its requests only once their reader listens. */
    public function listen(Page $page): Requests
    {
        return ($this->pages[$page->guid()] = new PageEvents($page, $this))->requests();
    }

    /** The page has opened. */
    public function open(Page $page): void
    {
        ($this->pages[$page->guid()] ?? null)?->opened();
    }

    /** The page has closed: what the test asked for on it goes. */
    public function forget(Page $page): void
    {
        unset($this->subscriptions[$page->guid()], $this->routes[$page->guid()], $this->pages[$page->guid()]);
    }

    /** The requests of the page; null for the one that sets the storage state. */
    public function requests(Page $page): ?Requests
    {
        return ($this->pages[$page->guid()] ?? null)?->requests();
    }

    /** Whether the page asks for the event, or the context does. */
    public function isSubscribed(?Page $page, string $event): bool
    {
        return isset($this->subscriptions[$this->guid][$event]) || ($page instanceof Page && isset($this->subscriptions[$page->guid()][$event]));
    }

    public function object(string $guid): ?ProtocolObject
    {
        return array_find($this->objects, static fn (array $objects): bool => isset($objects[$guid]))[$guid] ?? null;
    }

    /** The object that stays after the end of the context: a video, or what reads a file. */
    public function lasting(string $guid): ?ProtocolObject
    {
        $object = $this->object($guid);

        return $object instanceof Stream || ($object instanceof FileArtifact && $object->isOfBrowser) ? $object : null;
    }

    /**
     * Tells the message of the console if the context, the page or the worker asks for it.
     *
     * @param  Message  $message
     * @param  Page|null  $page  null for that of a service worker
     */
    public function log(array $message, ?Page $page): void
    {
        if ($this->isSubscribed($page, 'console') || $message['worker']?->isSubscribed() === true) {
            $this->emit('console', [...($page instanceof Page ? ['page' => ['guid' => $page->guid()]] : []), ...PageLog::serialize($message)]);
        }
    }

    /**
     * Keeps the object for the calls of the test, and tells it.
     *
     * @param  string  $parent  the guid of the object that it belongs to
     * @param  array<string, mixed>  $initializer
     */
    public function add(ProtocolObject $object, string $parent, array $initializer): void
    {
        $type = $object->type();
        $this->objects[$type][$object->guid()] = $object;

        if (count($this->objects[$type]) > self::LIMIT) {
            $this->objects[$type] = array_slice($this->objects[$type], intdiv(self::LIMIT, 10));
        }

        Events::create($parent, $type, $object->guid(), $initializer);
    }

    public function drop(ProtocolObject $object): void
    {
        unset($this->objects[$object->type()][$object->guid()]);
    }

    /**
     * Tells the event on the context.
     *
     * @param  array<string, mixed>  $params
     */
    public function emit(string $event, array $params = []): void
    {
        Events::emit($this->guid, $event, $params);
    }

    /** The locator handlers of the page; null for the one that sets the storage state. */
    public function handlers(Page $page): ?LocatorHandlers
    {
        return ($this->pages[$page->guid()] ?? null)?->handlers();
    }

    /** The overlay of the page; null for the one that sets the storage state. */
    public function overlay(Page $page): ?Overlay
    {
        return ($this->pages[$page->guid()] ?? null)?->overlay();
    }

    /** The screencast of the page; null for the one that sets the storage state. */
    public function screencast(Page $page): ?Screencast
    {
        return ($this->pages[$page->guid()] ?? null)?->screencast();
    }

    /** The WebSockets of the page; null for the one that sets the storage state. */
    public function webSockets(Page $page): ?WebSockets
    {
        return ($this->pages[$page->guid()] ?? null)?->webSockets();
    }

    /** The dedicated worker of the page in the session. */
    public function worker(Page $page, string $session): ?WorkerThread
    {
        return ($this->pages[$page->guid()] ?? null)?->worker($session);
    }

    /** @param  array<string, bool>  $routed  by the guid of each page or of the context where that changed, whether the test answers some of its requests */
    private function read(array $routed): void
    {
        $this->isListening = true;
        ($this->read)($routed);
    }

    private function isRouted(string $guid): bool
    {
        return ($this->routes[$guid] ?? []) !== [] || ($this->routes[$this->guid] ?? []) !== [];
    }

    /** @return array<string, bool> by the guid of the context and of each page */
    private function routed(): array
    {
        $guids = [$this->guid, ...array_keys($this->pages)];

        return array_map($this->isRouted(...), array_combine($guids, $guids));
    }
}
