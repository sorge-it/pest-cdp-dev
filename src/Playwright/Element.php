<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * One element of a page, as an `ElementHandle` of Playwright: it stays the same element after the
 * page changes. An action fails once the element left the page, and each call but `boundingBox()`
 * once its document is gone.
 *
 * Public API are the methods that `Element` of pest-plugin-browser 5.3.0 has.
 */
final readonly class Element
{
    /** The options of `tap()`; `ClickOptions` checks them as the validator of Playwright. */
    private const array TAP = ['force' => true, 'scroll' => true, 'modifiers' => true, 'position' => true, 'timeout' => true, 'trial' => true];

    /** The waits and the actions of a locator, on this element. */
    private Locator $locator;

    /**
     * @param  Page  $page  with the frame of the element
     * @param  string  $object  the handle of the element in the isolated world of its frame
     * @param  string  $selector  that found the element, for the messages
     */
    public function __construct(private Page $page, private string $object, string $selector)
    {
        $this->locator = new Locator($page, $selector, object: $object);
    }

    /**
     * As `elementHandle.tap()` of Playwright: waits as a click, then touches the point.
     *
     * @param  array<string, mixed>|null  $options  `force`, `modifiers`, `position`, `scroll`, `timeout` and `trial` of Playwright
     */
    public function tap(?array $options = null): void
    {
        $tap = ClickOptions::from(array_intersect_key($options ?? [], self::TAP));

        $this->page->action('ElementHandle', 'tap', $tap->params(), fn () => $this->locator->within($tap->timeout, 'The tap on', fn () => $this->locator->pointAt('The tap on', ['action' => 'tap', ...$tap->point()], function (float $x, float $y) use ($tap): void {
            $this->page->keyboard()->withModifiers($tap->modifiers, function () use ($x, $y): void {
                $modifiers = $this->page->keyboard()->mask();
                $this->page->sendAll([
                    ['Input.dispatchTouchEvent', ['type' => 'touchStart', 'modifiers' => $modifiers, 'touchPoints' => [['x' => $x, 'y' => $y]]]],
                    ['Input.dispatchTouchEvent', ['type' => 'touchEnd', 'modifiers' => $modifiers, 'touchPoints' => []]],
                ]);
            });
        })));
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
        $picture = ScreenshotOptions::from($options ?? []);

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

        $this->page->action('ElementHandle', 'selectText', $force ? ['force' => true] : [], fn (): array => $this->locator->within(Validator::timeout($options ?? []), 'The text selection of', fn (): array => $this->locator->act('The text selection of', 'select text', $force)));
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
