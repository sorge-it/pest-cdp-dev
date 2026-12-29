<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;

/**
 * The downloads of the pages of a context, as `Download` and `CRBrowser` of Playwright 1.65.1.
 *
 * @internal
 */
final class Downloads
{
    /** @var array<string, FileArtifact> by the id in the browser */
    private array $artifacts = [];

    /** @var array<string, string> the page that opened each tab, by their targets */
    private array $openers = [];

    /** @var array<string, Closure(array<array-key, mixed>): void> */
    private readonly array $listeners;

    /** @param  string  $id  of the context in the browser */
    public function __construct(private readonly Context $context, private readonly Chrome $chrome, private readonly string $id)
    {
        $this->listeners = [
            Connection::EVENT_TARGET_CREATED => function (array $params): void {
                $target = is_array($params['targetInfo'] ?? null) ? $params['targetInfo'] : [];

                if (is_string($target['openerId'] ?? null) && ($target['browserContextId'] ?? null) === $this->id) {
                    $this->openers[Call::string($target, 'targetId')] = $target['openerId'];
                }
            },
            'method:Browser.downloadWillBegin' => $this->begin(...),
            'method:Browser.downloadProgress' => $this->progress(...),
        ];

        foreach ($this->listeners as $event => $listener) {
            $chrome->connection()->on($event, $listener);
        }
    }

    /** The directory of the files, which goes with the context. */
    public function directory(): string
    {
        return $this->chrome->profile().'/downloads/'.$this->id;
    }

    /** The context closes, and the browser cancels what is not complete. */
    public function close(): void
    {
        foreach ($this->listeners as $event => $listener) {
            $this->chrome->connection()->removeListener($event, $listener);
        }

        foreach ($this->artifacts as $artifact) {
            $artifact->finish('Target page, context or browser has been closed');
        }

        $this->artifacts = [];
    }

    /** @param  array<array-key, mixed>  $params  of `Browser.downloadWillBegin` */
    private function begin(array $params): void
    {
        $frame = Call::string($params, 'frameId');
        // As Playwright: that of a new tab belongs to the page that opened the tab.
        $page = $this->page($frame) ?? $this->page($this->openers[$frame] ?? '');

        if (! $page instanceof Page) {
            return;
        }

        $id = Call::string($params, 'guid');
        $artifact = new FileArtifact(
            $this->context->events(),
            $this->chrome->connection(),
            $this->directory().'/'.$id,
            ($this->context->options()['acceptDownloads'] ?? null) === 'deny' ? 'Pass { acceptDownloads: true } when you are creating your browser context.' : null,
            fn () => $this->cancel($id),
        );
        $this->artifacts[$id] = $artifact;
        $this->context->events()->add($artifact, $this->context->guid(), $artifact->initializer());
        Events::emit($page->guid(), 'download', [
            'url' => Call::string($params, 'url'),
            'suggestedFilename' => Call::string($params, 'suggestedFilename'),
            'artifact' => ['guid' => $artifact->guid()],
        ]);
    }

    /** @param  array<array-key, mixed>  $params  of `Browser.downloadProgress` */
    private function progress(array $params): void
    {
        $id = Call::string($params, 'guid');
        $state = $params['state'] ?? null;

        if (in_array($state, ['completed', 'canceled'], true)) {
            ($this->artifacts[$id] ?? null)?->finish($state === 'canceled' ? 'canceled' : null);
            unset($this->artifacts[$id]);
        }
    }

    private function cancel(string $id): void
    {
        $this->chrome->send('Browser.cancelDownload', ['guid' => $id, 'browserContextId' => $this->id]);
    }

    private function page(string $frame): ?Page
    {
        return array_find($this->context->pages(), static fn (Page $page): bool => $page->frames()->frame($frame) instanceof Frame);
    }
}
