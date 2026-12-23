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
final class JSHandle
{
    private bool $disposed = false;

    /**
     * @param  Page  $page  with the frame of the value
     * @param  string  $guid  the id of an object in the page whose `value` is the value, so a primitive has a handle too
     * @param  string|null  $primitive  a primitive value, as `Script::SERIALIZE` gives it; null for an object
     */
    public function __construct(
        private readonly Page $page,
        private readonly string $guid,
        private readonly ?string $primitive,
    ) {}

    public function guid(): string
    {
        return $this->guid;
    }

    /** As `evaluate()` of a page: a function gets the value of the handle and the argument. */
    public function evaluate(string $pageFunction, mixed $arg = null): mixed
    {
        return $this->page->trace('JSHandle', 'evaluateExpression', ['expression' => $pageFunction], fn (): mixed => $this->read(
            Script::evaluation($pageFunction, 'this.value, '.JavaScriptSerializer::literal($arg), sprintf(Script::SERIALIZE, 'value')),
        ));
    }

    public function jsonValue(): mixed
    {
        return $this->page->trace('JSHandle', 'jsonValue', [], fn (): mixed => $this->read(sprintf(Script::SERIALIZE, 'this.value'), $this->primitive));
    }

    public function dispose(): void
    {
        $this->held();
        $this->disposed = true;
        $this->page->frame()->release($this->guid);
    }

    /** The value as a string: a string or a number as it is, an array or an object as JSON. */
    public function toString(): string
    {
        $value = $this->jsonValue();

        return is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  string  $expression  gives the value through `Script::SERIALIZE`; `this` is the object of the handle
     * @param  string|null  $known  what the expression gives, when the handle has it already
     */
    private function read(string $expression, ?string $known = null): mixed
    {
        $this->held();
        $frame = $this->page->frame();

        return Script::value($known ?? $frame->callOn($this->guid, sprintf('function () { return %s; }', $expression)), $frame->url());
    }

    private function held(): void
    {
        if ($this->disposed) {
            throw new BrowserException('JSHandle is disposed!');
        }
    }
}
