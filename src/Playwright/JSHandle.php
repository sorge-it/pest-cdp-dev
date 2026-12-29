<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Support\JavaScriptSerializer;

/**
 * A value that stays in the page, as `evaluateHandle()` gives it. Once its document is gone, only
 * `jsonValue()` and `toString()` of a primitive still answer; after `dispose()`, each call fails.
 *
 * Public API are the methods that `JSHandle` of pest-plugin-browser 5.3.0 has.
 */
final class JSHandle implements Handle
{
    /** The number of the handles of a primitive value, which has no id in the browser. */
    private static int $primitives = 0;

    private bool $disposed = false;

    private readonly string $id;

    /** The id of the object in the page; null for a primitive value. */
    private readonly ?string $object;

    /** The document of the value; see `Frame::document()`. */
    private readonly ?string $document;

    /** The id of the handle, private as in 5.3.0, where a test reads it for `Client::execute()`. */
    private string $guid {
        get => $this->disposed ? $this->id : $this->page->keepHandle($this->id, fn (): Handle => $this->isNode() ? $this->page->handle($this->remote) : $this);
    }

    /**
     * @param  Page  $page  with the frame of the value
     * @param  array<array-key, mixed>  $remote  the `RemoteObject` of the value
     */
    public function __construct(private readonly Page $page, private readonly array $remote)
    {
        $this->object = is_string($this->remote['objectId'] ?? null) ? $this->remote['objectId'] : null;
        $this->id = 'handle@'.($this->object ?? 'primitive-'.++self::$primitives);
        $this->document = $this->page->frame()->document();
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function preview(): string
    {
        return PageLog::preview($this->remote);
    }

    public function page(): Page
    {
        return $this->page;
    }

    /** As `evaluate()` of a page: a function gets the value of the handle and the argument. */
    public function evaluate(string $pageFunction, mixed $arg = null): mixed
    {
        $this->held();

        return $this->page->trace('JSHandle', 'evaluateExpression', ['expression' => $pageFunction], fn (): mixed => JavaScriptSerializer::parse(new Evaluation($pageFunction, $arg)->value($this->page, $this)));
    }

    public function jsonValue(): mixed
    {
        $this->held();

        return $this->page->trace('JSHandle', 'jsonValue', [], fn (): mixed => JavaScriptSerializer::parse(Evaluation::json($this)));
    }

    public function dispose(): void
    {
        $this->held();
        $this->disposed = true;
        $this->page->dropHandle($this->id);

        if ($this->object !== null) {
            $this->page->frame()->release($this->object);
        }
    }

    /** The value as a string: a string or a number as it is, an array or an object as JSON. */
    public function toString(): string
    {
        $value = $this->jsonValue();

        return is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The `SerializedValue` of a primitive value, which holds also without its document; null for an
     * object of the page.
     *
     * @return array<string, mixed>|null
     */
    public function primitive(): ?array
    {
        $value = $this->remote['value'] ?? null;
        $special = $this->remote['unserializableValue'] ?? null;

        return match (true) {
            $this->object !== null => null,
            is_string($value) => ['s' => $value],
            is_bool($value) => ['b' => $value],
            is_int($value), is_float($value) => ['n' => $value],
            $this->isBigInt() => ['v' => 'undefined'],
            is_string($special) => ['v' => $special],
            default => ['v' => ($this->remote['type'] ?? null) === 'undefined' ? 'undefined' : 'null'],
        };
    }

    public function argument(Frame|WorkerThread $world, bool $isolated): array
    {
        // As Playwright, a primitive value goes to each world, an object only to its own.
        if ($this->object === null) {
            return $this->isBigInt() ? [] : array_intersect_key($this->remote, ['value' => true, 'unserializableValue' => true]);
        }

        return $isolated || $world !== $this->page->frame() || $this->page->frame()->document() !== $this->document ? throw new BrowserException(Frame::OTHER_WORLD) : ['objectId' => $this->object];
    }

    /** Fails as Playwright once the document of the value is gone. */
    public function assertAlive(): void
    {
        $this->page->frame()->assertDocument($this->document);
    }

    /** The value of a handle that Playwright does not know, so it is `undefined`; see `parseUnserializableValue()`. */
    private function isBigInt(): bool
    {
        return ($this->remote['type'] ?? null) === 'bigint';
    }

    private function isNode(): bool
    {
        return ($this->remote['subtype'] ?? null) === 'node';
    }

    private function held(): void
    {
        if ($this->disposed) {
            throw new BrowserException('JSHandle is disposed!');
        }
    }
}
