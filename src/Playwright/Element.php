<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * One element of a page, as an `ElementHandle` of Playwright: it stays the same element after the
 * page changes. An action fails once the element left the page, and each call but `boundingBox()`
 * once its document is gone.
 *
 * Public API are the methods that `Element` of pest-plugin-browser 5.3.0 has.
 */
final class Element implements Handle
{
    /** The options of `tap()`; `ClickOptions` checks them as the validator of Playwright. */
    private const array TAP = ['force' => true, 'scroll' => true, 'modifiers' => true, 'position' => true, 'timeout' => true, 'trial' => true];

    /** The function of `askPreview()`. */
    private static ?string $previewNode = null;

    /** The waits and the actions of a locator, on this element. */
    private readonly Locator $locator;

    /** The document of the element; see `Frame::document()`. */
    private readonly ?string $document;

    /** The object of the element in the other world, once a call needs it. */
    private ?string $other = null;

    /** The text of the node, once the browser answered `askPreview()`. */
    private ?string $preview = null;

    private bool $disposed = false;

    /** The id of the handle, private as in 5.3.0, where a test reads it for `Client::execute()`. */
    private string $guid {
        get => $this->disposed ? 'handle@'.$this->object : $this->page->keepHandle('handle@'.$this->object, fn (): Handle => $this);
    }

    /**
     * @param  Page  $page  with the frame of the element
     * @param  string  $object  the id of the element in a world of its frame
     * @param  string  $selector  that found the element, for the messages
     * @param  bool  $isolated  false for an object of the world where the page runs
     */
    public function __construct(private readonly Page $page, private readonly string $object, string $selector = 'JSHandle@node', private readonly bool $isolated = true)
    {
        $this->locator = new Locator($page, $selector, element: $this);
        $this->document = $page->frame()->document();
    }

    /**
     * As `elementHandle.tap()` of Playwright: waits as a click, then touches the point.
     *
     * @param  array<string, mixed>|null  $options  `force`, `modifiers`, `position`, `scroll`, `timeout` and `trial` of Playwright
     */
    public function tap(?array $options = null): void
    {
        $tap = ClickOptions::from(array_intersect_key($options ?? [], self::TAP));

        $this->page->action('ElementHandle', 'tap', $tap->params(), fn () => $this->locator->within($tap->timeout, 'The tap on', fn () => $this->locator->touch($tap)));
    }

    /** The id of the handle in the protocol of Playwright. */
    public function guid(): string
    {
        return $this->guid;
    }

    public function page(): Page
    {
        return $this->page;
    }

    /** The locator whose calls go to this element. */
    public function locator(): Locator
    {
        return $this->locator;
    }

    /** The object of the element in the isolated world, or in the one where the page runs. */
    public function object(bool $isolated = true): string
    {
        $frame = $this->page->frame();

        return $isolated === $this->isolated ? $this->object : $this->other ??= $frame->adopt($this->object, $frame, $isolated);
    }

    public function argument(Frame|WorkerThread $world, bool $isolated): array
    {
        if ($world instanceof WorkerThread) {
            throw new BrowserException(Frame::OTHER_WORLD);
        }

        $own = $this->page->frame();

        if ($own->document() !== $this->document) {
            throw new BrowserException(Frame::OTHER_DOCUMENT);
        }

        // As `adoptIfNeeded()` of Playwright: an element goes to each world of its document.
        return ['objectId' => $world === $own ? $this->object($isolated) : $world->adopt($this->object, $own, $isolated)];
    }

    /** Fails as Playwright once the document of the element is gone. */
    public function assertAlive(): void
    {
        $this->page->frame()->assertDocument($this->document);
    }

    public function dispose(): void
    {
        $this->disposed = true;
        $this->page->dropHandle('handle@'.$this->object);

        foreach (array_filter([$this->object, $this->other]) as $object) {
            $this->page->frame()->release($object);
        }
    }

    /** Asks for the text of `preview()` as the node is now, as `_initializePreview()` of Playwright. */
    public function askPreview(): void
    {
        self::$previewNode ??= (string) file_get_contents(__DIR__.'/preview.js');
        $this->page->frame()->callLater($this->object, self::$previewNode, function (mixed $preview): void {
            $this->preview = is_string($preview) ? $preview : null;
        });
    }

    /** The tag, the attributes and a short text of the node. */
    public function preview(): string
    {
        return 'JSHandle@'.($this->preview ?? 'node');
    }

    /** The text of the element and of each node in it, hidden or not. */
    public function textContent(): ?string
    {
        return $this->page->trace('ElementHandle', 'textContent', [], $this->locator->textContent(...));
    }

    /** The text of the element as the page shows it. */
    public function innerText(): string
    {
        $value = $this->page->trace('ElementHandle', 'innerText', [], fn (): mixed => $this->locator->act('Reading the text of', 'inner text')['value'] ?? null);

        return is_string($value) ? $value : '';
    }

    /**
     * The border box in CSS pixels of the viewport of the page; null for an element without one.
     *
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    public function boundingBox(): ?array
    {
        return $this->page->trace('ElementHandle', 'boundingBox', [], fn (): ?array => $this->page->frame()->boundingBox($this->object));
    }

    /**
     * A picture of the element, once it is visible and stable, scrolled into view.
     *
     * @param  array<string, mixed>|null  $options  `animations`, `caret`, `mask`, `maskColor`, `omitBackground`, `quality`, `scale`, `style`, `timeout` and `type` of Playwright
     * @return string the picture in base64, as 5.3.0 gives it
     */
    public function screenshot(?array $options = null): string
    {
        $picture = ScreenshotOptions::from($options ?? [])->validated();

        return $this->page->trace('ElementHandle', 'screenshot', ['type' => $picture->type], fn (): string => $this->locator->within($picture->timeout, 'The screenshot of', fn (): string => $this->page->elementPicture($this->locator, $picture)));
    }

    /**
     * Scrolls the element into view, once it is stable, unless it is in view.
     *
     * @param  array<string, mixed>|null  $options  `timeout` of Playwright
     */
    public function scrollIntoViewIfNeeded(?array $options = null): void
    {
        $this->page->action('ElementHandle', 'scrollIntoViewIfNeeded', [], fn (): array => $this->locator->within(Validator::timeout($options ?? []), 'The scroll to', fn (): array => $this->locator->scrollIntoView('The scroll to', 'scrollable')));
    }

    /**
     * @param  string  $state  `visible`, `hidden`, `stable`, `enabled`, `disabled` or `editable`
     * @param  array<string, mixed>|null  $options  `timeout` of Playwright
     */
    public function waitForElementState(string $state, ?array $options = null): void
    {
        Validator::enum($state, 'state', ['visible', 'hidden', 'stable', 'enabled', 'disabled', 'editable']);
        $what = sprintf('The state `%s` of', $state);

        $this->page->trace('ElementHandle', 'waitForElementState', ['state' => $state], fn (): array => $this->locator->within(Validator::timeout($options ?? []), $what, fn (): array => $this->locator->act($what, 'state', $state)));
    }

    /**
     * Selects the text of the element, or of the field of its label, and focuses it.
     *
     * @param  array<string, mixed>|null  $options  `force` for an element that is not visible, and `timeout` of Playwright
     */
    public function selectText(?array $options = null): void
    {
        $force = Validator::optional($options ?? [], 'force', '', Validator::boolean(...)) ?? false;

        $this->page->action('ElementHandle', 'selectText', $force ? ['force' => true] : [], fn (): array => $this->locator->within(Validator::timeout($options ?? []), 'The text selection of', fn (): array => $this->locator->act('The text selection of', 'select text', $force, checks: ! $force)));
    }

    /** The frame in the element, with its `guid`; null for an element that is no `iframe`. */
    public function contentFrame(): ?object
    {
        return $this->frame('contentFrame', $this->page->frame()->contentFrame(...));
    }

    /** The frame that holds the element, with its `guid`. */
    public function ownerFrame(): ?object
    {
        return $this->frame('ownerFrame', $this->page->frame()->ownerFrame(...));
    }

    /** @param  callable(string): ?Frame  $find */
    private function frame(string $method, callable $find): ?object
    {
        $frame = $this->page->trace('ElementHandle', $method, [], fn (): ?Frame => $find($this->object));

        return $frame instanceof Frame ? (object) ['guid' => 'frame@'.$frame->id()] : null;
    }
}
