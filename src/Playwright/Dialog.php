<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * A dialog of a page, as `Dialog` of Playwright 1.65.1.
 *
 * @internal
 */
final class Dialog implements ProtocolObject
{
    private static int $last = 0;

    private readonly string $guid;

    private bool $handled = false;

    private bool $closed = false;

    /** @param  Closure(self): void  $onClose  runs once the dialog has closed */
    public function __construct(private readonly Page $page, private readonly string $type, private readonly string $message, private readonly string $default, private readonly Closure $onClose)
    {
        $this->guid = 'dialog@'.++self::$last;
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'Dialog';
    }

    /** @return array<string, mixed> */
    public function initializer(): array
    {
        return ['page' => ['guid' => $this->page->guid()], 'type' => $this->type, 'message' => $this->message, 'defaultValue' => $this->default];
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        if (! in_array($method, ['accept', 'dismiss'], true)) {
            return null;
        }

        $text = $method === 'accept' ? Validator::optional($params, 'promptText', '', Validator::string(...)) : null;

        $this->page->context()->tracing()->call(null, 'Dialog', $method, $params, function () use ($method, $text): void {
            if ($this->handled) {
                throw new BrowserException(sprintf('Cannot %s dialog which is already handled!', $method));
            }

            $this->handled = true;
            $this->page->send(...$this->answer($method === 'accept', $text));
            $this->close();
        });

        return [];
    }

    /** As without a handler: dismisses the dialog, but accepts a `beforeunload`. It waits for no answer. */
    public function answerLater(): void
    {
        $this->handled = true;
        $this->page->notify(...$this->answer($this->type === 'beforeunload'));
    }

    /** The dialog has closed, by its answer or by the browser. */
    public function close(): void
    {
        if (! $this->closed) {
            $this->closed = true;
            ($this->onClose)($this);
        }
    }

    /** @return array{string, array<string, mixed>} */
    private function answer(bool $accept, ?string $text = null): array
    {
        return ['Page.handleJavaScriptDialog', ['accept' => $accept, ...($text === null ? [] : ['promptText' => $text])]];
    }
}
