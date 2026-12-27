<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;

/**
 * The ARIA snapshot of an element, as `ariaSnapshotJSON()` of a frame in Playwright: `inspect.js`
 * reads one document, and for `ai` this class puts the snapshot of each `iframe` into its node.
 *
 * @internal
 */
final readonly class AriaSnapshot
{
    /** The element of a snapshot without a selector. */
    private const string DOCUMENT = 'body,frameset';

    /**
     * @param  Page  $page  with the frame of the snapshot
     * @param  bool  $ai  the mode `ai`, with the references and the frames, or `default`
     * @param  bool  $boxes  whether each node has its box
     */
    public function __construct(private Page $page, private bool $ai, private bool $boxes) {}

    /**
     * The nodes of the element. As Playwright, a selector in the mode `ai` must match at once.
     *
     * @param  int|null  $depth  the levels of the snapshot; null or 0 for each one
     * @return list<mixed>
     */
    public function nodes(?string $selector, ?int $depth): array
    {
        return $this->read(new Locator($this->page, $selector ?? self::DOCUMENT, $selector !== null), $depth, $selector === null || ! $this->ai);
    }

    /** @param  list<mixed>  $nodes */
    public function yaml(array $nodes): string
    {
        return new Locator($this->page, self::DOCUMENT)->ariaYaml($nodes);
    }

    /** @return list<mixed> */
    private function read(Locator $locator, ?int $depth, bool $wait): array
    {
        [$nodes, $frames] = $locator->ariaSnapshot(['mode' => $this->ai ? 'ai' : 'default', 'depth' => $depth, 'boxes' => $this->boxes], $wait);
        $page = $this->page->inFrame($locator->frame());
        $children = [];

        foreach ($frames as [$ref, $level]) {
            $inside = new Locator($page, sprintf('aria-ref=%s >> internal:control=enter-frame >> %s', $ref, self::DOCUMENT), false);

            try {
                $children[$ref] = $this->read($inside, $depth === null || $depth === 0 ? null : $depth - $level - 1, false);
            } catch (BrowserException|GoneException|TimeoutException) {
                // As Playwright: a frame that gives no snapshot stays empty.
            }
        }

        return array_map(fn (mixed $node): mixed => $this->merge($node, $children), $nodes);
    }

    /**
     * The node with the nodes of each frame in place of the content of its `iframe`.
     *
     * @param  array<string, list<mixed>>  $children  by the reference of the `iframe`
     */
    private function merge(mixed $node, array $children): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        $inside = ($node['role'] ?? null) === 'iframe' && is_string($node['ref'] ?? null) ? $children[$node['ref']] ?? [] : [];

        if ($inside !== []) {
            unset($node['text']);

            return [...$node, 'children' => $inside];
        }

        if (is_array($node['children'] ?? null)) {
            $node['children'] = array_map(fn (mixed $child): mixed => $this->merge($child, $children), $node['children']);
        }

        return $node;
    }
}
