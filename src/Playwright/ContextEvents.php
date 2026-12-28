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
 */
final class ContextEvents
{
    /** The most objects, as `maxDispatchersForBucket()`: then the first tenth goes. */
    private const int LIMIT = 10_000;

    /** The events that need the requests of the pages. */
    private const array NETWORK = ['request', 'response', 'requestFinished', 'requestFailed'];

    /**
     * The events by the guid of the context or of the page that asks for them.
     *
     * @var array<string, array<string, true>>
     */
    private array $subscriptions = [];

    /** @var array<string, ProtocolObject> */
    private array $objects = [];

    /**
     * The patterns of the requests that the test answers, by the guid of the context or of the page.
     *
     * @var array<string, list<UrlMatch>>
     */
    private array $routes = [];

    /** @var array<string, PageEvents> by the guid of the page */
    private array $pages = [];

    /**
     * @param  string  $guid  of the context
     * @param  Closure(bool, bool): void  $read  whether the test reads the requests of the pages, and whether it answers some
     */
    public function __construct(private readonly string $guid, private readonly Closure $read) {}

    public function subscribe(string $guid, string $event, bool $enabled = true): void
    {
        if ($enabled) {
            $this->subscriptions[$guid][$event] = true;
        } else {
            unset($this->subscriptions[$guid][$event]);
        }

        if (in_array($event, self::NETWORK, true)) {
            $this->readRequests();
        }
    }

    /**
     * The requests of the patterns wait for the answer of the test from now on.
     *
     * @param  list<UrlMatch>  $patterns  none for no request
     */
    public function route(string $guid, array $patterns): void
    {
        $this->routes[$guid] = $patterns;
        $this->readRequests();
    }

    /** The guid of the page, or else of the context, that has a pattern for the URL; null for none. */
    public function routeOwner(Page $page, string $url): ?string
    {
        return array_find([$page->guid(), $this->guid], fn (string $guid): bool => array_any($this->routes[$guid] ?? [], static fn (UrlMatch $pattern): bool => $pattern->matches($url)));
    }

    /** Whether the test reads the requests of a page, or answers some. */
    public function isListening(): bool
    {
        return $this->isRouting() || array_any($this->subscriptions, static fn (array $events): bool => array_intersect_key($events, array_flip(self::NETWORK)) !== []);
    }

    /** Whether the requests of a page wait for an answer. */
    public function isRouting(): bool
    {
        return array_filter($this->routes) !== [];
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
        return $this->objects[$guid] ?? null;
    }

    /**
     * Keeps the object for the calls of the test, and tells it.
     *
     * @param  string  $parent  the guid of the object that it belongs to
     * @param  array<string, mixed>  $initializer
     */
    public function add(ProtocolObject $object, string $parent, array $initializer): void
    {
        $this->objects[$object->guid()] = $object;

        if (count($this->objects) > self::LIMIT) {
            $this->objects = array_slice($this->objects, intdiv(self::LIMIT, 10));
        }

        Events::create($parent, $object->type(), $object->guid(), $initializer);
    }

    public function drop(ProtocolObject $object): void
    {
        unset($this->objects[$object->guid()]);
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

    private function readRequests(): void
    {
        ($this->read)($this->isListening(), $this->isRouting());
    }
}
