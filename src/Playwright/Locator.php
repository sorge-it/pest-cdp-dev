<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Exception\TargetDestroyed;
use InvalidArgumentException;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\JavaScriptSerializer;
use SorgeIt\PestPluginBrowserCdp\Support\Selector;

/**
 * The elements of a selector on a page, found again at each call, as a locator of Playwright.
 * A strict locator fails when more than one element matches; an action waits until an element
 * matches, and a click until it can take the click.
 *
 * Public API are the methods that `Locator` of pest-plugin-browser 5.3.0 has.
 *
 * @phpstan-type Answer array{count: int, visible?: mixed, value?: mixed, wait?: mixed, x?: mixed, y?: mixed, blocked?: mixed, error?: mixed, input?: mixed, checked?: mixed, radio?: mixed, indeterminate?: mixed, disabled?: mixed, editable?: mixed, focused?: mixed, done?: mixed, invalid?: mixed, failed?: mixed, enter?: mixed, any?: mixed, jump?: mixed, refused?: mixed, frames?: mixed, matches?: mixed, received?: mixed, scrolled?: mixed, decided?: mixed}
 * @phpstan-type Matcher array{expression: string, expressionArg?: mixed, pseudo?: ?string, expectedText?: ?list<array<string, mixed>>, expectedNumber?: ?float, expectedValue?: array<string, mixed>, useInnerText?: ?bool}
 */
final class Locator
{
    /** Why a click starts again when a page around the frame of the element got its events. */
    private const string MISSED = 'the page does not show the frame yet';

    private const string ENTER = ' >> internal:control=enter-frame >> ';

    /**
     * The engine where the page runs: as the builtins of `UtilityScript` in Playwright, the state
     * keeps the `requestAnimationFrame` of the page at the first call in its document.
     */
    private const string MAIN_WORLD = <<<'JS'
        (() => {
            const world = { requestAnimationFrame: globalThis.requestAnimationFrame.bind(globalThis) };
            const engine = %s;

            return Object.assign((chain, operation, argument, strict, visible, custom, isolated, handle = null, ...objects) => {
                world.__cdpObjects = objects;

                return engine(chain, operation, argument, strict, visible, custom, isolated, world, handle);
            }, { world });
        })()
        JS;

    /** The operations of `inspect.js`, which the engine gets for them and for `aria-template` only. */
    private const array INSPECT = ['aria snapshot', 'aria yaml', 'dispatch event', 'expect', 'selector', 'webmcp call', 'webmcp tools'];

    /** The operations that need the world where the page runs. */
    private const array IN_PAGE = ['dispatch event', 'evaluate', 'evaluate until true'];

    /** The operations before which the test takes an element out of the way, as `performActionPreChecks()`. */
    private const array CHECKED = ['point', 'fill', 'select', 'focus', 'blur', 'target', 'file input', 'files', 'screenshot', 'scrollable', 'select text', 'state'];

    /** Those of them that Playwright runs on a handle without that. */
    private const array UNCHECKED_ON_HANDLE = ['focus', 'blur', 'target', 'file input', 'files'];

    /**
     * The functions of the engine by their world and with `inspect.js` or not, made once for the
     * process.
     *
     * @var array<array-key, string>
     */
    private static array $sources = [];

    /**
     * The chains, with the selector engines of the context, that need the world where the page
     * runs, so a later call goes there at once.
     *
     * @var array<string, true>
     */
    private static array $mainWorld = [];

    /** The frame of the last answer, which holds the element of an action. */
    private ?Frame $frame = null;

    /** Why the last attempt of a wait did not succeed. */
    private ?string $reason = null;

    /** The hint of `tag()` in this wait, or null before the first miss. */
    private ?string $tag = null;

    /**
     * Whether the last answer came from the isolated world: a selector engine of the context
     * without `contentScript` runs where the page runs, as in Playwright.
     */
    private bool $isolated = true;

    /** The function that gave the last answer. */
    private string $source = '';

    /**
     * The handles that the argument of the operation names by their index.
     *
     * @var list<Handle>
     */
    private array $objects = [];

    /**
     * @param  string  $selector  a selector of Playwright, with its engines and `>>`
     * @param  self|null  $scope  the locator whose elements hold the elements of this one
     * @param  list<string>  $guesses  the selectors that each call tries before the selector
     * @param  Element|null  $element  the element that each call uses in place of a match; the selector only names it
     * @param  Element|null  $within  the element that holds the elements of the selector, as the scope of a handle
     */
    public function __construct(
        private readonly Page $page,
        private readonly string $selector,
        private readonly bool $strict = true,
        private readonly ?self $scope = null,
        private readonly array $guesses = [],
        private readonly ?Element $element = null,
        private readonly ?Element $within = null,
    ) {}

    /** The function of the engine for the isolated world, or for the world where the page runs. */
    public static function source(bool $isolated, bool $inspect = false): string
    {
        $key = sprintf('%d%d', $isolated, $inspect);

        return self::$sources[$key] ??= match (true) {
            ! $isolated => sprintf(self::MAIN_WORLD, self::source(true, $inspect)),
            $inspect => sprintf("Object.assign(%s, { inspect: %s\n, serialize: %s\n, revive: %s\n})", rtrim(self::source(true)), rtrim((string) file_get_contents(__DIR__.'/inspect.js')), JavaScriptSerializer::SERIALIZE, JavaScriptSerializer::REVIVE),
            default => (string) file_get_contents(__DIR__.'/locator.js'),
        };
    }

    /** The elements of the selector inside the elements of this locator: a strict locator. */
    public function locator(string $selector): self
    {
        return new self($this->page, $selector, scope: $this);
    }

    public function getByText(string $text, bool $exact = false): self
    {
        return $this->locator(Selector::getByTextSelector($text, $exact));
    }

    /** @param  array<string, string|bool>  $params */
    public function getByRole(string $role, array $params = []): self
    {
        return $this->locator(Selector::getByRoleSelector($role, $params));
    }

    public function getByTestId(string $testId): self
    {
        return $this->locator(Selector::getByTestIdSelector('data-testid', $testId));
    }

    public function getByAltText(string $text, bool $exact = false): self
    {
        return $this->locator(Selector::getByAltTextSelector($text, $exact));
    }

    public function getByLabel(string $text, bool $exact = false): self
    {
        return $this->locator(Selector::getByLabelSelector($text, $exact));
    }

    public function getByPlaceholder(string $text, bool $exact = false): self
    {
        return $this->locator(Selector::getByPlaceholderSelector($text, $exact));
    }

    public function getByTitle(string $text, bool $exact = false): self
    {
        return $this->locator(Selector::getByTitleSelector($text, $exact));
    }

    public function first(): self
    {
        return $this->nth(0);
    }

    public function last(): self
    {
        return $this->nth(-1);
    }

    /** @param  int  $index  from 0; -1 is the last element */
    public function nth(int $index): self
    {
        return $this->locator('nth='.$index);
    }

    /** @return list<self> */
    public function all(): array
    {
        $locators = [];

        for ($index = 0, $count = $this->count(); $index < $count; $index++) {
            $locators[] = $this->nth($index);
        }

        return $locators;
    }

    /**
     * The elements that meet each option: `hasText`, `hasNotText`, `has` and `hasNot`. As in 5.3.0,
     * a string is a selector for the elements inside, as in `locator()`.
     *
     * @param  string|array<string, mixed>  $options
     */
    public function filter(string|array $options = []): self
    {
        if (is_string($options)) {
            return $this->locator($options);
        }

        $locator = $this->with(null, true);

        foreach (['hasText' => 'internal:has-text', 'hasNotText' => 'internal:has-not-text'] as $option => $engine) {
            $text = $options[$option] ?? null;

            if (is_string($text)) {
                $locator = $locator->locator($engine.'='.Selector::escapeForTextSelector($text));
            }
        }

        foreach (['has' => 'internal:has', 'hasNot' => 'internal:has-not'] as $option => $engine) {
            $inner = $options[$option] ?? null;

            if ($inner instanceof self) {
                $locator = $locator->combined($engine, $inner->name());
            }
        }

        return $locator;
    }

    /** The elements that hold an element of the selector. */
    public function filterBySelector(string $selector): self
    {
        return $this->combined('internal:has', $selector);
    }

    /** The elements that both locators match. */
    public function and(self $locator): self
    {
        return $this->combined('internal:and', $locator->name());
    }

    /** The elements that one of the locators matches, in the order of the document. */
    public function or(self $locator): self
    {
        return $this->combined('internal:or', $locator->name());
    }

    /**
     * As in 5.3.0, the `iframe` of the selector, or the visible `iframe` in its element, once it is
     * there: searched in the whole page, and the element, not the document in it.
     */
    public function frameLocator(string $selector): self
    {
        $locator = new self($this->page, $selector, $this->strict);

        if ($locator->innerFrame() instanceof Frame) {
            return $locator;
        }

        $iframe = $locator->locator('iframe');
        $iframe->innerFrame(visible: true);

        return $iframe;
    }

    /**
     * This locator with the selector or the strictness of the options of a call, as 5.3.0 lays the
     * options over the parameters of the locator: the selector is the whole one.
     */
    public function with(?string $selector, ?bool $strict): self
    {
        $strict ??= $this->strict;

        return $selector === null
            ? new self($this->page, $this->selector, $strict, $this->scope, $this->guesses, $this->element, $this->within)
            : new self($this->page, $selector, $strict);
    }

    /**
     * This locator with the handles that the argument of the operation names by their index.
     *
     * @param  list<Handle>  $objects
     */
    public function withObjects(array $objects): self
    {
        $locator = $this->with(null, null);
        $locator->objects = $objects;

        return $locator;
    }

    /**
     * This locator, but each call first tries the selectors in their order: the first with a match
     * gives the elements.
     */
    public function after(string ...$guesses): self
    {
        return new self($this->page, $this->selector, $this->strict, $this->scope, array_values($guesses));
    }

    /** The selector of this locator, with those of its scopes before it. */
    public function selector(): string
    {
        return $this->name();
    }

    /** The guid of the frame that this locator searches in. */
    public function page(): string
    {
        return $this->page->frameGuid();
    }

    public function count(): int
    {
        // As `queryCount()` of Playwright: a frame on the way may match more than one `iframe`.
        return $this->page->trace('Frame', 'queryCount', ['selector' => $this->name()], fn (): int => $this->query('count', strict: false)['count']);
    }

    /** The frame in the element, with its `guid`, at once; null for an element that is no `iframe`. */
    public function contentFrame(): ?object
    {
        return $this->element()->contentFrame();
    }

    /** The frame that holds the element, with its `guid`, at once. */
    public function ownerFrame(): ?object
    {
        return $this->element()->ownerFrame();
    }

    /**
     * The frame in the element, or null for an element without one, once the element is attached,
     * or visible.
     */
    public function innerFrame(bool $visible = false): ?Frame
    {
        $this->act($visible ? 'Finding the visible iframe' : 'Finding the frame of', 'owners', then: function (array $answer) use ($visible): bool {
            if ($visible && (is_array($answer['visible'] ?? null) ? $answer['visible'][0] ?? null : null) !== true) {
                $this->reason = 'the element is not visible';

                return false;
            }

            return true;
        });

        return $this->owners($this->frame(), 1)[0] ?? null;
    }

    /** The element at once, without a wait; null without a match. */
    public function elementHandle(): ?Element
    {
        return $this->read('querySelector', [], $this->find(...));
    }

    /** As `elementHandle()`, without an action of the trace. */
    public function find(): ?Element
    {
        $count = $this->query('owners')['count'];

        return $count > 0 && $this->matched($count) ? $this->handles(1)[0] : null;
    }

    /**
     * Each element at once, in the order of the engine, without a strict check.
     *
     * @return list<Element>
     */
    public function elementHandles(): array
    {
        return $this->page->trace('Frame', 'querySelectorAll', ['selector' => $this->name()], $this->findAll(...));
    }

    /**
     * As `elementHandles()`, without an action of the trace.
     *
     * @return list<Element>
     */
    public function findAll(): array
    {
        return $this->handles($this->query('owners', strict: false)['count']);
    }

    /**
     * Waits for the option `state`, `visible` by default; without a match, `detached` and `hidden`
     * hold. As in 5.3.0, the options `selector` and `strict` replace those of the locator.
     *
     * @param  array<string, mixed>|null  $options  `selector`, `state`, `strict` and `timeout`
     */
    public function waitFor(?array $options = null): void
    {
        $options ??= [];
        $selector = Validator::optional($options, 'selector', '', Validator::string(...));
        $strict = Validator::optional($options, 'strict', '', Validator::boolean(...));
        $state = Validator::optional($options, 'state', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['attached', 'detached', 'visible', 'hidden'])) ?? 'visible';
        $locator = $this->with($selector, $strict);

        $locator->read('waitForSelector', ['state' => $state], fn (): mixed => $locator->within(Validator::timeout($options), sprintf('The state `%s` of', $state), fn (): ?Element => $locator->waitForElement($state)));
    }

    /**
     * Waits for the state as `waitFor()`, without an action of the trace, and gives the element that
     * ended the wait.
     *
     * @param  int|null  $deadline  of `hrtime(true)`, for a wait inside an action
     * @return Element|null null for a state without a visible or attached element
     */
    public function waitForElement(string $state, ?int $deadline = null): ?Element
    {
        $element = null;

        $this->until(sprintf('The state `%s` of', $state), function () use ($state, &$element): bool {
            $answer = $this->attempt('first visible');

            if ($answer === null) {
                return false;
            }

            if (is_string($answer['error'] ?? null)) {
                throw $this->failed(sprintf('The state `%s` of', $state), $answer['error']);
            }

            if (! $this->matched($answer['count'])) {
                return in_array($state, ['detached', 'hidden'], true);
            }

            $visible = ($answer['visible'] ?? false) === true;
            $this->reason = match ($state) {
                'detached' => 'the element is attached',
                'hidden' => 'the element is visible',
                default => 'the element is not visible',
            };

            if ($state === 'attached' || ($state === 'visible' && $visible)) {
                try {
                    $element = $this->handles(1)[0];
                } catch (BrowserException|GoneException $exception) {
                    if ($exception instanceof BrowserException) {
                        $this->left($exception);
                    }
                }
            }

            return $element instanceof Element || ($state === 'hidden' && ! $visible);
        }, $deadline, checks: true);

        return $element;
    }

    /**
     * Waits until the element is in the state. An element that is not there fails at once; one that
     * the page removes during the wait is `hidden`.
     *
     * @param  string  $state  `visible`, `hidden`, `stable`, `enabled`, `disabled` or `editable`
     * @param  array<string, mixed>|null  $options  `timeout`
     */
    public function waitForElementState(string $state, ?array $options = null): void
    {
        $this->element()->waitForElementState($state, $options);
    }

    /**
     * As `waitForElementState()`.
     *
     * @param  array<string, mixed>|null  $options  `timeout`
     */
    public function waitForState(string $state = 'visible', ?array $options = null): void
    {
        $this->waitForElementState($state, $options);
    }

    /**
     * Runs the call with the timeout of its options: as in Playwright, 0 is none and one below 0
     * runs out at once; null is the timeout of `Playwright`.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    public function within(?int $timeout, string $what, Closure $call): mixed
    {
        return match (true) {
            $timeout === null => $call(),
            $timeout < 0 => throw TimeoutException::waiting(sprintf('%s `%s`', $what, $this->name()), $this->page->url(), $timeout),
            default => Defaults::usingCallTimeout($timeout, $call),
        };
    }

    /** Whether one of the elements is visible: a box of some size, and visible by its style. */
    public function isAnyVisible(): bool
    {
        return $this->read('isVisible', [], fn (): bool => ($this->query('visible', strict: false)['visible'] ?? false) === true, strict: false);
    }

    /** As `isVisible()`, without an action of the trace; false while the document changes. */
    public function isShown(): bool
    {
        $answer = $this->attempt('first visible');

        return $answer !== null && $answer['count'] > 0 && $this->matched($answer['count']) && ($answer['visible'] ?? false) === true;
    }

    /**
     * Whether the element is visible, at once and without a wait, as `isVisible()` of Playwright:
     * no match is not visible.
     */
    public function isVisible(): bool
    {
        return $this->read('isVisible', [], function (): bool {
            $answer = $this->query('first visible');

            return $answer['count'] > 0 && $this->matched($answer['count']) && ($answer['visible'] ?? false) === true;
        });
    }

    /** As `isHidden()` of Playwright, the opposite of `isVisible()`: no match is hidden. */
    public function isHidden(): bool
    {
        return $this->read('isHidden', [], fn (): bool => ! $this->isVisible());
    }

    public function getAttribute(string $name): ?string
    {
        $value = $this->read('getAttribute', ['name' => $name], fn (): mixed => $this->act('Reading the attribute '.$name.' of', 'attribute', $name)['value'] ?? null);

        return is_string($value) ? $value : null;
    }

    /**
     * As `locator.textContent()` of Playwright: the text of the element and of each node in it,
     * hidden or not, once the element is in the page.
     */
    public function textContent(): ?string
    {
        $value = $this->read('textContent', [], fn (): mixed => $this->act('Reading the text of', 'text')['value'] ?? null);

        return is_string($value) ? $value : null;
    }

    /**
     * The `textContent` of each element, at once.
     *
     * @return list<string>
     */
    public function allTextContents(): array
    {
        return $this->texts('textContent', 'all texts');
    }

    /**
     * As `locator.innerText()` of Playwright: the text of the element as the page shows it, once the
     * element is in the page.
     */
    public function innerText(): string
    {
        $value = $this->read('innerText', [], fn (): mixed => $this->act('Reading the text of', 'inner text')['value'] ?? null);

        return is_string($value) ? $value : '';
    }

    /**
     * The `innerText` of each element, at once.
     *
     * @return list<string>
     */
    public function allInnerTexts(): array
    {
        return $this->texts('innerText', 'all inner texts');
    }

    /**
     * As `locator.innerHTML()` of Playwright: the HTML inside the element, once the element is in
     * the page.
     */
    public function innerHTML(): string
    {
        $value = $this->read('innerHTML', [], fn (): mixed => $this->act('Reading the HTML of', 'inner html')['value'] ?? null);

        return is_string($value) ? $value : '';
    }

    /**
     * As `locator.isChecked()` of Playwright: whether the checkbox or the radio, or the field of
     * its label, is checked, once the element is in the page.
     */
    public function isChecked(): bool
    {
        return $this->read('isChecked', [], fn (): bool => ($this->act('Reading the checked state of', 'checked')['checked'] ?? null) === true);
    }

    /**
     * Whether the checkbox or the radio, or the field of its label, is `indeterminate`, once the
     * element is in the page; an element with `aria-checked` is not.
     */
    public function isIndeterminate(): bool
    {
        return $this->read('isChecked', [], fn (): bool => ($this->act('Reading the checked state of', 'checked')['indeterminate'] ?? null) === true);
    }

    /**
     * Whether one of the elements is checked, at once: `isChecked()` of each match in turn, as
     * pest-plugin-browser asks them, without a strict check. With no match, none is checked.
     */
    public function isAnyChecked(): bool
    {
        return $this->read('isChecked', [], function (): bool {
            $answer = $this->query('any checked', strict: false);

            if (is_string($answer['error'] ?? null)) {
                throw $this->failed('Reading the checked state of', $answer['error']);
            }

            return ($answer['checked'] ?? null) === true;
        }, strict: false);
    }

    /** As `locator.isEnabled()` of Playwright, once the element is in the page. */
    public function isEnabled(): bool
    {
        return $this->read('isEnabled', [], fn (): bool => ! $this->isDisabled());
    }

    /**
     * As `locator.isDisabled()` of Playwright: whether the element, or the field of its label, is
     * disabled natively or by `aria-disabled`, once the element is in the page.
     */
    public function isDisabled(): bool
    {
        return $this->read('isDisabled', [], fn (): bool => ($this->act('Reading the enabled state of', 'enabled')['disabled'] ?? null) === true);
    }

    /**
     * Whether the element, or the field of its label, is enabled and not read-only, once the element
     * is in the page; an element that takes no text is not editable.
     */
    public function isEditable(): bool
    {
        return $this->read('isEditable', [], fn (): bool => ($this->act('Reading the editable state of', 'editable')['editable'] ?? null) === true);
    }

    /**
     * Whether one of the elements has the focus of its document or shadow root, at once and
     * without a strict check, as `evaluateAll()` reads it in pest-plugin-browser.
     */
    public function isAnyFocused(): bool
    {
        $expression = 'elements => elements.some(element => element.getRootNode().activeElement === element)';

        return $this->read('evalOnSelectorAll', ['expression' => $expression], fn (): bool => ($this->query('focused', strict: false)['focused'] ?? false) === true, strict: false);
    }

    /**
     * As `locator.evaluateAll()` of Playwright: calls the function with the list of the elements,
     * also an empty one, and with the argument, where the page runs and at once.
     */
    public function evaluateAll(string $pageFunction, mixed $arg = null): mixed
    {
        $literal = JavaScriptSerializer::literal($arg);

        return $this->read('evalOnSelectorAll', ['expression' => $pageFunction, 'arg' => $literal], function () use ($pageFunction, $literal): mixed {
            $function = '(elements) => '.Script::evaluation($pageFunction, 'elements, '.$literal, sprintf(Script::SERIALIZE, 'value'));

            return JavaScriptSerializer::parse($this->callOnAll($function));
        }, strict: false);
    }

    /**
     * Calls the function where the page runs with the list of the elements and that of the handles,
     * at once, and gives the `SerializedValue` that it makes.
     */
    public function callOnAll(string $function): mixed
    {
        $answer = $this->query('evaluate', $function, strict: false);

        // As Playwright: without the frame of the selector, the function gets no elements.
        return Script::decode($answer['value'] ?? $this->engine($this->page->frame(), [[], 'evaluate', $function, false, true], false)['value'] ?? null, $this->page->url());
    }

    /** Calls the function as `callOnAll()`, but with the element, until it gives a value that is true. */
    public function callUntilTrue(string $function): void
    {
        $this->act('The wait for the function on', 'evaluate until true', $function);
    }

    /**
     * As `locator.dispatchEvent()` of Playwright: the event of the type goes to the element where the
     * page runs, once the element is in the page, also when it is hidden.
     *
     * @param  array<string, mixed>  $init  a `SerializedValue`
     */
    public function dispatchEvent(string $type, array $init): void
    {
        $this->act(sprintf('The event `%s` on', $type), 'dispatch event', ['type' => $type, 'init' => $init]);
    }

    /**
     * Waits until the element is visible, enabled, stable and in front at its point, then clicks
     * there. A click whose first event reached another element, as the page moved in between, was
     * stopped in the page and is tried again.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function click(?array $options = null): void
    {
        $click = ClickOptions::from($options ?? []);

        // As `dom.ts`: without `noWaitAfter`, the click waits for a navigation that it starts.
        $this->perform('click', 'The click on', $click, static fn (self $locator) => $locator->clickAt('The click on', $click, $click->clickCount, ! $click->noWaitAfter));
    }

    /**
     * Clicks twice as `click()`, with the options of `dblclick()` of Playwright, which has no
     * `clickCount` and does not wait for a navigation.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function dblclick(?array $options = null): void
    {
        $click = $this->only($options, 'selector', 'strict', 'force', 'scroll', 'modifiers', 'position', 'delay', 'button', 'trial', 'steps');

        $this->perform('dblclick', 'The double click on', $click, static fn (self $locator) => $locator->clickAt('The double click on', $click, 2, null));
    }

    /**
     * Taps the element with the checks of `click()`. An element that is not there fails at once.
     *
     * @param  array<string, mixed>|null  $options  as `Element::tap()`
     */
    public function tap(?array $options = null): void
    {
        $this->element()->tap($options);
    }

    /**
     * Waits until the element is visible, stable and in front at its centre, then moves the mouse
     * there, as `locator.hover()` of Playwright: it need not be enabled.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function hover(?array $options = null): void
    {
        $hover = $this->only($options, 'selector', 'strict', 'force', 'scroll', 'modifiers', 'position', 'trial');

        $this->perform('hover', 'The hover over', $hover, static fn (self $locator) => $locator->pointAt('The hover over', ['action' => 'hover', ...$hover->point()], static function (float $x, float $y) use ($locator, $hover): void {
            $locator->page->keyboard()->withModifiers($hover->modifiers, static fn () => $locator->page->mouse()->move($x, $y));
        }));
    }

    /**
     * With the checks of `hover()`, the mouse goes down on the element, then moves to the target in
     * the `steps` and goes up there. A drag of HTML becomes drag events. One timeout covers both.
     *
     * @param  array<string, mixed>|null  $options  with `sourcePosition` and `targetPosition`
     */
    public function dragTo(self $target, ?array $options = null): void
    {
        $drag = $this->only($options, 'strict', 'force', 'scroll', 'trial', 'steps');
        $from = Validator::optional($options ?? [], 'sourcePosition', '', Validator::point(...));
        $to = Validator::optional($options ?? [], 'targetPosition', '', Validator::point(...));
        // As in 5.3.0, the strictness of the call is the one of both locators.
        $source = $this->with(null, $drag->strict);
        $target = $target->with(null, $source->strict);
        $params = [
            'source' => $source->name(),
            'target' => $target->name(),
            'strict' => $source->strict,
            ...$drag->params(),
            ...array_filter(['sourcePosition' => $from, 'targetPosition' => $to]),
        ];

        $this->page->action('Frame', 'dragAndDrop', $params, static function () use ($source, $target, $drag, $from, $to): void {
            $source->within($drag->timeout, 'The drag of', static function () use ($source, $target, $drag, $from, $to): void {
                $deadline = hrtime(true) + Defaults::callTimeout() * 1_000_000;
                $mouse = $source->page->mouse();

                $source->pointAt('The drag of', [...$drag->point(), 'action' => 'drag', 'position' => $from], static function (float $x, float $y) use ($mouse): void {
                    $mouse->move($x, $y);
                    $mouse->down();
                }, $deadline);

                // As Playwright: a target that fails leaves the button down.
                $target->pointAt('The drop onto', [...$drag->point(), 'action' => 'drop', 'position' => $to], static function (float $x, float $y) use ($mouse, $drag): void {
                    $mouse->move($x, $y, $drag->steps ?? 1);
                    $mouse->up();
                }, $deadline, checks: false);
            });
        });
    }

    /**
     * Fills the element, or the field of its label, once it can be edited; `force` skips the checks.
     * An input such as `date`, `color` or `range` gets the value at once, any other field as text.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function fill(string $value, ?array $options = null): void
    {
        $this->fillAs('The fill of', $value, $this->only($options, 'selector', 'strict', 'force'));
    }

    /** As `locator.clear()` of Playwright, a fill with an empty value. */
    public function clear(): void
    {
        $this->fillAs('The clear of', '', new ClickOptions);
    }

    /**
     * As `locator.selectOption()` of Playwright with each value as a value or a label, as
     * pest-plugin-browser gives it.
     *
     * @param  array<int, string|int>|string|int  $value
     */
    public function selectOption(array|string|int $value): void
    {
        $this->select(array_map(static fn (string|int $each): array => ['valueOrLabel' => (string) $each], is_array($value) ? array_values($value) : [$value]));
    }

    /**
     * As `Frame.selectOption` of Playwright: once the element is visible and its field an enabled
     * select, the options are selected, then the select gets `input` and `change`. An option must
     * match each key of a choice.
     *
     * @param  list<array{valueOrLabel?: string, value?: string, label?: string, index?: int}>  $options
     * @param  bool  $force  skips the checks
     * @param  list<Element>  $elements  options of the select, which go before the others
     * @return list<string> the values of the selected options
     */
    public function select(array $options, bool $force = false, array $elements = []): array
    {
        return $this->page->action('Frame', 'selectOption', $this->params(['options' => $options]), function () use ($options, $force, $elements): array {
            $deadline = hrtime(true) + Defaults::callTimeout() * 1_000_000;
            $waited = $this->input('The select of', $deadline, ! $force);
            $choices = [...array_map(static fn (int $index): array => ['element' => $index], array_keys($elements)), ...$options];
            $values = $this->withObjects($elements)->act('The select of', 'select', ['options' => $choices, 'force' => $force], deadline: $deadline, log: ! $waited, checks: ! $force)['value'] ?? null;

            return array_values(array_filter(is_array($values) ? $values : [], is_string(...)));
        });
    }

    /**
     * As `locator.check()` of Playwright: clicks a checkbox or a radio that is not checked.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function check(?array $options = null): void
    {
        $this->setCheckedAs('check', 'The check of', true, $options);
    }

    /**
     * As `locator.uncheck()` of Playwright: clicks a checkbox that is checked.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function uncheck(?array $options = null): void
    {
        $this->setCheckedAs('uncheck', 'The uncheck of', false, $options);
    }

    /** As `locator.focus()` of Playwright, once the element is in the page. */
    public function focus(): void
    {
        $this->page->action('Frame', 'focus', $this->params(), fn (): array => $this->act('The focus of', 'focus', true));
    }

    /** As `locator.blur()` of Playwright, once the element is in the page. */
    public function blur(): void
    {
        $this->page->action('Frame', 'blur', $this->params(), fn (): array => $this->act('The blur of', 'blur'));
    }

    /**
     * Selects the text of the element, or of the field of its label, once it is visible. An element
     * that is not there fails at once.
     */
    public function selectText(): void
    {
        $this->element()->selectText();
    }

    /**
     * As `locator.type()` of Playwright: focuses the element once it is in the page, then types the
     * text with the keyboard. One timeout covers the focus and every key.
     *
     * @param  array<string, mixed>|null  $options  with the milliseconds of `delay` at each key
     */
    public function type(string $text, ?array $options = null): void
    {
        $type = $this->only($options, 'selector', 'strict', 'delay');

        $this->perform('type', 'The typing into', $type, static function (self $locator) use ($text, $type): void {
            $timeout = Defaults::callTimeout();
            $deadline = hrtime(true) + $timeout * 1_000_000;
            $waited = $locator->input('The typing into', $deadline);

            $locator->act('The typing into', 'focus', deadline: $deadline, log: ! $waited);

            if (! $locator->page->keyboard()->type($text, $type->delay, $deadline)) {
                throw TimeoutException::waiting(sprintf('The typing into `%s`', $locator->name()), $locator->page->url(), $timeout);
            }
        }, ['text' => $text]);
    }

    /**
     * As `locator.setInputFiles()` of Playwright with one file, read as pest-plugin-browser reads
     * it: once the element is in the page, its field gets the file, also when hidden.
     */
    public function setInputFiles(string $path): void
    {
        // A directory opens as a file and reads as empty.
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read file [%s].', $path));
        }

        $mimeType = mime_content_type($path);
        $payloads = [[
            'name' => basename($path),
            'mimeType' => $mimeType === false ? 'application/octet-stream' : $mimeType,
            'buffer' => base64_encode($contents),
        ]];

        $this->page->action('Frame', 'setInputFiles', $this->params(['payloads' => [['name' => basename($path), 'mimeType' => $payloads[0]['mimeType'], 'buffer' => '<Buffer>']]]), fn () => $this->upload($payloads));
    }

    /**
     * Gives the field of the element the files, once the element is in the page. The wait checks
     * the field without the files, so they go to the page once.
     *
     * @param  list<array{name: string, mimeType: string, buffer: string}>  $payloads  with the bytes in base64
     */
    public function upload(array $payloads): void
    {
        $deadline = hrtime(true) + Defaults::callTimeout() * 1_000_000;
        $this->act('The upload into', 'file input', ['multiple' => count($payloads) > 1], deadline: $deadline);
        $this->reach();
        $this->act('The upload into', 'files', $payloads, deadline: $deadline, log: false);
    }

    /**
     * As `upload()`, but the browser reads the files, as `setInputFilePaths()` of Playwright.
     *
     * @param  list<string>  $paths  absolute; the one directory with `$directory`
     */
    public function uploadPaths(array $paths, bool $directory): void
    {
        $this->act('The upload into', 'file input', ['multiple' => count($paths) > 1, 'directory' => $directory]);
        $this->reach();

        foreach ($paths as $path) {
            if (! file_exists($path)) {
                throw new BrowserException(sprintf("ENOENT: no such file or directory, access '%s'", $path));
            }
        }

        $this->frame()->setFiles($paths, $directory, $this->inPage());
    }

    /**
     * As `locator.drop()` of Playwright: once the element is visible, stable and in front at the
     * point, it gets the events of a drag from outside the page, with the files and the data.
     *
     * @param  list<array{name: string, mimeType: string, buffer: string, lastModifiedMs?: float}>  $payloads  with the bytes in base64
     * @param  list<array{mimeType: string, value: string}>  $data
     * @param  array{x: float, y: float}|null  $position
     */
    public function drop(array $payloads, array $data, ?array $position = null): void
    {
        $this->pointAt('The drop onto', ['action' => 'drop', 'position' => $position], function (float $x, float $y) use ($payloads, $data): void {
            $this->act('The drop onto', 'drop', ['payloads' => $payloads, 'data' => $data, 'x' => $x, 'y' => $y], log: false);
        });
    }

    /**
     * As `locator.inputValue()` of Playwright: the value of the field, or of the field of its
     * label, once the element is in the page.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function inputValue(?array $options = null): string
    {
        $read = $this->only($options, 'selector', 'strict');
        $locator = $this->with($read->selector, $read->strict);
        $value = $locator->read('inputValue', [], static fn (): mixed => $locator->within($read->timeout, 'Reading the value of', static fn (): mixed => $locator->act('Reading the value of', 'input value')['value'] ?? null));

        return is_string($value) ? $value : '';
    }

    /**
     * Focuses the element and presses the key, with the modifiers before a `+`, as `press()` of
     * Playwright. Without `noWaitAfter`, it waits for the commit of a navigation that the press
     * started. One timeout covers the focus, the key and the navigation.
     *
     * @param  array<string, mixed>|null  $options  with the milliseconds of `delay` between the down and the up of the key
     */
    public function press(string $key, ?array $options = null): void
    {
        // A name that is not a key fails before the wait.
        if (! Keyboard::knows($key)) {
            throw new InvalidArgumentException(sprintf('`%s` is not a key: keys() and Locator::press() take a key, such as `Enter` or `Shift+Tab`; keys() also takes an array of keys; fill() and type() take a text.', $key));
        }

        $press = $this->only($options, 'selector', 'strict', 'delay', 'noWaitAfter');
        $what = 'The press of '.$key.' on';

        $this->perform('press', $what, $press, static function (self $locator) use ($key, $press, $what): void {
            $timeout = Defaults::callTimeout();
            $deadline = hrtime(true) + $timeout * 1_000_000;
            $waited = $locator->input($what, $deadline);

            $locator->page->frames()->waitForSignalsCreatedBy(! $press->noWaitAfter, $locator->navigation($what), $deadline, $timeout, static function () use ($locator, $what, $key, $press, $deadline, $waited): void {
                $locator->act($what, 'focus', deadline: $deadline, log: ! $waited);
                $locator->page->keyboard()->press($key, $press->delay);
            });
        }, ['key' => $key]);
    }

    /**
     * Scrolls the element into view, once it is stable, unless it is in view. An element that is not
     * there fails at once.
     *
     * @param  array<string, mixed>|null  $options  `timeout`
     */
    public function scrollIntoViewIfNeeded(?array $options = null): void
    {
        $this->element()->scrollIntoViewIfNeeded($options);
    }

    /**
     * The border box in CSS pixels of the viewport of the page, at once and without a scroll; null
     * without an element or a box.
     *
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    public function boundingBox(): ?array
    {
        return $this->elementHandle()?->boundingBox();
    }

    /**
     * A picture of the element, once it is visible and stable. An element that is not there fails at
     * once.
     *
     * @param  array<string, mixed>|null  $options  as `Element::screenshot()`
     * @return string the picture in base64
     */
    public function screenshot(?array $options = null): string
    {
        return $this->element()->screenshot($options);
    }

    /**
     * Shows a box over each element with the selector under it, as `locator.highlight()` of
     * Playwright, until a picture with masks. It ends with the document: Playwright draws it again
     * each second, also in the next document and in a frame that comes later.
     *
     * @param  string  $style  CSS for each box
     */
    public function highlight(string $style = ''): void
    {
        $this->query('highlight', ['label' => sprintf("locator('%s')", $this->name()), 'style' => $style], strict: false);
    }

    /** Ends the highlight of this locator. */
    public function hideHighlight(): void
    {
        $this->query('hide highlight', strict: false);
    }

    /**
     * Whether the element can be edited, as `isEditable()` of Playwright: an element that takes no
     * text fails, which `isEditable()` of pest-plugin-browser gives as false.
     */
    public function canBeEdited(): bool
    {
        $what = 'Reading the editable state of';
        $answer = $this->act($what, 'editable');

        return is_string($answer['refused'] ?? null) ? throw $this->failed($what, $answer['refused']) : ($answer['editable'] ?? null) === true;
    }

    /** Touches the element with the checks of `click()`, once it is in the page. */
    public function touch(ClickOptions $tap): void
    {
        $this->pointAt('The tap on', ['action' => 'tap', ...$tap->point()], function (float $x, float $y) use ($tap): void {
            $this->page->keyboard()->withModifiers($tap->modifiers, function () use ($x, $y): void {
                $this->page->tap($x, $y);
            });
        });
    }

    /**
     * The ARIA snapshot of the first element, for `AriaSnapshot`.
     *
     * @param  array{mode: string, depth: ?int, boxes: bool}  $options
     * @param  bool  $wait  whether to wait for an element
     * @return array{list<mixed>, list<array{string, int}>} the nodes, and the reference and the depth of each `iframe` among them
     */
    public function ariaSnapshot(array $options, bool $wait): array
    {
        $answer = null;

        $this->until('The ARIA snapshot of', function () use ($options, $wait, &$answer): bool {
            $answer = $this->attempt('aria snapshot', static fn (Frame $frame): array => [...$options, 'prefix' => $frame->number() === 0 ? '' : 'f'.$frame->number()]);

            if ($answer !== null && $answer['count'] === 0 && ! $wait) {
                throw new BrowserException(sprintf('Selector "%s" does not match any element', $this->name()));
            }

            return $answer !== null && $this->matched($answer['count']);
        }, null, checks: $wait);

        /** @var list<mixed> $nodes */
        $nodes = $answer['value'] ?? [];
        /** @var list<array{string, int}> $frames */
        $frames = $answer['frames'] ?? [];

        return [$nodes, $frames];
    }

    /**
     * The nodes of `ariaSnapshot()` as YAML.
     *
     * @param  list<mixed>  $nodes
     */
    public function ariaYaml(array $nodes): string
    {
        $yaml = $this->engine($this->page->frame(), [[], 'aria yaml', $nodes, false, true], true)['value'] ?? null;

        return is_string($yaml) ? $yaml : '';
    }

    /**
     * The tools that the document registered for WebMCP, as `Frame.webmcpTools` of Playwright.
     *
     * @return list<array<array-key, mixed>>
     */
    public function webMcpTools(): array
    {
        $tools = $this->engine($this->page->frame(), [[], 'webmcp tools', null, false, true], true)['value'] ?? null;

        return array_values(array_filter(is_array($tools) ? $tools : [], is_array(...)));
    }

    /**
     * Runs the tool of WebMCP with the input, a `SerializedValue`, and gives its result as one.
     *
     * @param  array<string, mixed>  $input
     */
    public function callWebMcpTool(string $name, array $input): mixed
    {
        return Script::decode($this->engine($this->page->frame(), [[], 'webmcp call', ['name' => $name, 'input' => $input], false, true], true)['value'] ?? null, $this->page->url());
    }

    /**
     * Waits as `Frame.expect` of Playwright until the matcher holds, or does not hold with
     * `$isNot`. A matcher for a list needs a locator that is not strict.
     *
     * @param  Matcher  $matcher
     */
    public function expect(array $matcher, bool $isNot): void
    {
        $this->until('The expectation of', function () use ($matcher, $isNot): bool {
            $answer = $this->attempt('expect', $matcher);

            return $answer !== null && $this->holds($answer, $matcher, $isNot) !== $isNot;
        }, null, checks: true);
    }

    /**
     * The selector that Playwright writes for the first element, as `resolveSelector()`, through each
     * frame around it.
     *
     * @param  string  $testId  the attributes of a test id, with commas between them
     */
    public function resolve(string $testId): string
    {
        $answer = $this->query('selector', ['owner' => false, 'testId' => $testId]);

        if (! $this->matched($answer['count'])) {
            throw new BrowserException(sprintf('No element matching %s', $this->name()));
        }

        return implode(self::ENTER, array_filter([...$this->path($this->frame(), $testId), $answer['value'] ?? ''], is_string(...)));
    }

    /**
     * This selector of the frame from the page on, as `buildFullSelectorForFrame()` of Playwright.
     * Below two frames, it is the shortest one that finds the element in this frame alone. An
     * `iframe` that has gone, or whose page does not answer, has its name or its URL.
     *
     * @param  string  $testId  the attributes of a test id, with commas between them
     */
    public function throughFrames(Frame $frame, string $testId): string
    {
        // Read first, since a frame that goes during the calls loses its name.
        $around = [];

        for ($child = $frame; $child->parent() instanceof Frame; $child = $child->parent()) {
            [$attribute, $value] = $child->name() === '' ? ['src', $child->url()] : ['name', $child->name()];
            $around[] = [$child, sprintf('iframe[%s=%s]', $attribute, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];
        }

        $path = [];
        $isExact = true;
        $answers = true;

        foreach ($around as [$child, $guess]) {
            try {
                $selector = $answers ? $this->ownerSelector($child, $testId) : null;
            } catch (TimeoutException) {
                // An open dialog, or a script without an end: the next frame gives no answer too.
                $answers = false;
                $selector = null;
            } catch (BrowserException|GoneException|LimitException) {
                $selector = null;
            }

            array_unshift($path, $selector ?? $guess);
            $isExact = $isExact && $selector !== null;
        }

        for ($index = count($path); $isExact && $index >= 2; $index--) {
            $candidate = 'internal:control=any-frame >> '.implode(self::ENTER, [...array_slice($path, $index), $this->selector]);
            $locator = new self($this->page, $candidate, false);

            try {
                if ($locator->count() > 0 && $locator->frame() === $frame) {
                    return $candidate;
                }
            } catch (BrowserException|GoneException|LimitException|TimeoutException) {
                // More than one frame has a match, or the page has gone on.
            }
        }

        return implode(self::ENTER, [...$path, $this->selector]);
    }

    /**
     * Waits until the element is visible and stable, scrolls it into view if needed, and gives its
     * box in CSS pixels of the viewport of the page, as Playwright before the picture of an element.
     *
     * @return array{float, float, float, float} x, y, width and height
     */
    public function box(): array
    {
        return $this->scrollIntoView('The screenshot of', 'screenshot');
    }

    /**
     * Scrolls the element into view, once the operation of the engine can act on it. As Playwright,
     * the scroll is part of the wait: an element that the page hides meanwhile is waited for again.
     *
     * @return array{float, float, float, float} its box in the viewport of the page: x, y, width and height
     */
    public function scrollIntoView(string $what, string $operation): array
    {
        $box = [0.0, 0.0, 0.0, 0.0];
        $this->act($what, $operation, then: function () use (&$box): bool {
            $scrolled = $this->frame()->scrollIntoView($this->inPage());
            $this->reason = is_string($scrolled) ? $scrolled : null;
            $box = is_array($scrolled) ? $scrolled : $box;

            return is_array($scrolled);
        });

        return $box;
    }

    /** Covers each element with the color, as the option `mask` of a picture. */
    public function mask(string $color): void
    {
        $this->query('mask', $color, strict: false);
    }

    /** The frame where the last query found the element, or the frame of the page before one. */
    public function frame(): Frame
    {
        return $this->frame ?? $this->page->frame();
    }

    /**
     * Waits until the operation can act on the element and `$then`, if given, takes its answer,
     * and gives the answer. An error of the operation ends the wait with a `BrowserException`,
     * which `AwaitableWebpage` repeats as pest-plugin-browser repeats each error of Playwright.
     *
     * @param  mixed  $argument  of the operation, or a closure that takes the number of attempts so far that passed the checks of the operation
     * @param  (Closure(Answer): bool)|null  $then  the step after an answer that can act, false to wait on
     * @param  int|null  $deadline  of `hrtime(true)`, for an action with one timeout over more steps
     * @param  bool  $log  false after a wait for the element of the same action, which logged it
     * @param  bool  $checks  false for an action that a locator handler does not go before
     * @return Answer
     */
    public function act(string $what, string $operation, mixed $argument = null, ?Closure $then = null, ?int $deadline = null, bool $log = true, bool $checks = true): array
    {
        $answer = ['count' => 0];
        $attempt = 0;

        $this->until($what, function () use ($what, $operation, $argument, $then, &$answer, &$attempt): bool {
            $found = $this->attempt($operation, $argument instanceof Closure ? $argument($attempt) : $argument);

            if ($found === null || ! $this->matched($found['count'])) {
                return false;
            }

            $answer = $found;

            if (! isset($answer['wait']) || ($answer['scrolled'] ?? false) === true) {
                $attempt++;
            }

            if (is_string($answer['wait'] ?? null)) {
                $this->reason = $answer['wait'];

                return false;
            }

            if (is_string($answer['error'] ?? null)) {
                throw $this->failed($what, $answer['error']);
            }

            return ! $then instanceof Closure || $then($answer);
        }, $deadline, $log, $checks && in_array($operation, self::CHECKED, true) && (! $this->element instanceof Element || ! in_array($operation, self::UNCHECKED_ON_HANDLE, true)));

        /** @var Answer $answer the answer of the check that ended the wait */
        return $answer;
    }

    /**
     * Waits for the point of the action, then sends its events there.
     *
     * @param  array{action: string, position?: array{x: float, y: float}|null, force?: bool, scroll?: bool, trial?: bool, state?: bool}  $point  the action and what its check skips; with the `state` of a box, a box that has it gets no events
     * @param  callable(float, float): void  $send
     * @param  int|null  $deadline  of `hrtime(true)`, for an action with one timeout over more steps
     * @param  bool|null  $waitAfter  as in `dom.ts`: true waits for a navigation that the events start, false for `noWaitAfter` ends the interceptor without a wait, null never waits
     * @param  bool  $checks  as for `act()`
     */
    public function pointAt(string $what, array $point, callable $send, ?int $deadline = null, ?bool $waitAfter = null, bool $log = true, bool $checks = true): void
    {
        $unanswered = null;
        $missed = 0;
        $timeout = Defaults::callTimeout();
        $deadline ??= hrtime(true) + $timeout * 1_000_000;
        $guard = $waitAfter !== false && $point['action'] !== 'drop' && ($point['force'] ?? false) !== true;

        $this->act($what, 'point', static function (int $attempt) use ($point, &$missed): array {
            return [...$point, 'attempt' => $attempt - $missed];
        }, function (array $answer) use ($what, $point, $send, $deadline, $timeout, $waitAfter, $guard, &$unanswered, &$missed): bool {
            if (($answer['done'] ?? null) === true) {
                return true;
            }

            $x = $answer['x'] ?? null;
            $y = $answer['y'] ?? null;

            if (! is_numeric($x) || ! is_numeric($y)) {
                return false;
            }

            // As `_checkFrameIsHitTarget()` of Playwright: each `iframe` on the way must get the
            // point in its parent.
            try {
                $onPage = $this->frame()->pointOnPage((float) $x, (float) $y, $point['action'], ($point['force'] ?? false) !== true, ($point['scroll'] ?? true) !== false, $guard);
            } catch (BrowserException|GoneException) {
                // The page removed a frame on the way: the wait goes on, and ends when the page is gone.
                $this->unguard();
                $this->reason = 'the frame is detached';

                return false;
            }

            if (is_string($onPage)) {
                $this->hit();
                $this->unguard();
                $this->reason = $onPage;

                return false;
            }

            $this->reach(['x' => $onPage[0], 'y' => $onPage[1]]);

            try {
                $blocked = $this->page->frames()->waitForSignalsCreatedBy($waitAfter === true, $this->navigation($what), $deadline, $timeout, fn (): mixed => $this->sendAt($onPage[0], $onPage[1], $send, $waitAfter !== false, $guard, $point['action'] === 'drag'));
            } catch (TimeoutException $timeoutException) {
                // The events got no answer, or their navigation no commit: the wait ends, and the
                // call is named after it, without the reason of an earlier attempt.
                $unanswered = $timeoutException;

                return true;
            }

            if (is_string($blocked)) {
                $missed += $blocked === self::MISSED ? 1 : 0;
                $this->reason = $blocked;

                return false;
            }

            return true;
        }, $deadline, $log, $checks && ($point['force'] ?? false) !== true);

        if ($unanswered instanceof TimeoutException) {
            throw $unanswered;
        }
    }

    /** This locator with an engine that takes a whole selector, as JSON like in Playwright. */
    private function combined(string $engine, string $selector): self
    {
        return $this->locator($engine.'='.json_encode($selector, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * The parameters of a call of `Frame` that 5.3.0 sends for this locator: its selector and its
     * strictness, then those of the call.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function params(array $params = [], ?bool $strict = null): array
    {
        return ['selector' => $this->name(), 'strict' => $strict ?? $this->strict, ...$params];
    }

    /**
     * Runs the read as the call of `Frame` that 5.3.0 sends for it, as `Page::trace()`.
     *
     * @template T
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): T  $read
     * @return T
     */
    private function read(string $method, array $params, Closure $read, ?bool $strict = null): mixed
    {
        return $this->page->trace('Frame', $method, $this->params($params, $strict), $read);
    }

    /** As 5.3.0, which finds the element of an action on a handle at once, or fails. */
    private function element(): Element
    {
        return $this->elementHandle() ?? throw new RuntimeException('Element not found');
    }

    /**
     * One text of each element, which 5.3.0 reads one after the other.
     *
     * @return list<string>
     */
    private function texts(string $method, string $operation): array
    {
        return $this->read($method, [], function () use ($operation): array {
            $answer = $this->query($operation, strict: false);

            if (is_string($answer['error'] ?? null)) {
                throw $this->failed('Reading the text of', $answer['error']);
            }

            return array_values(array_filter(is_array($answer['value'] ?? null) ? $answer['value'] : [], is_string(...)));
        }, strict: false);
    }

    /**
     * The options with these keys and `timeout`; the call drops any other, as the validator of
     * Playwright.
     *
     * @param  array<string, mixed>|null  $options
     */
    private function only(?array $options, string ...$keys): ClickOptions
    {
        return ClickOptions::from(array_intersect_key($options ?? [], array_flip([...$keys, 'timeout'])));
    }

    /**
     * Runs the action of `Frame` within the timeout of its options, on the locator with their
     * selector and strictness.
     *
     * @param  Closure(self): void  $action
     * @param  array<string, mixed>  $params  of the call, beside the options
     */
    private function perform(string $method, string $what, ClickOptions $options, Closure $action, array $params = []): void
    {
        $locator = $this->with($options->selector, $options->strict);

        $this->page->action('Frame', $method, $locator->params([...$params, ...$options->params()]), static function () use ($locator, $options, $what, $action): void {
            $locator->within($options->timeout, $what, static fn () => $action($locator));
        });
    }

    /** The clicks at the point of the options; see `pointAt()`. */
    private function clickAt(string $what, ClickOptions $options, int $clickCount, ?bool $waitAfter): void
    {
        $this->pointAt($what, ['action' => 'click', ...$options->point()], function (float $x, float $y) use ($options, $clickCount): void {
            $this->page->keyboard()->withModifiers($options->modifiers, fn () => $this->page->mouse()->click($x, $y, $options->button, $clickCount, $options->delay, $options->steps));
        }, waitAfter: $waitAfter);
    }

    /** The function that gave the last answer where the page runs; null for the isolated world. */
    private function inPage(): ?string
    {
        return $this->isolated ? null : $this->source;
    }

    /**
     * Whether the answer of the engine holds for the matcher.
     *
     * @param  Answer  $answer
     * @param  Matcher  $matcher
     */
    private function holds(array $answer, array $matcher, bool $isNot): bool
    {
        if (is_string($answer['error'] ?? null)) {
            throw $this->failed('The expectation of', $answer['error']);
        }

        if (! $this->matched($answer['count'])) {
            return $this->matchesNothing($matcher, $isNot);
        }

        $this->reason = sprintf('received %s', json_encode($answer['received'] ?? null, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ($answer['matches'] ?? null) === true;
    }

    /**
     * Whether the matcher holds without an element, as `_expectInternal()` of Playwright. The answer
     * `$isNot` lets the wait go on.
     *
     * @param  Matcher  $matcher
     */
    private function matchesNothing(array $matcher, bool $isNot): bool
    {
        $expression = $matcher['expression'];

        return match (true) {
            $expression === 'to.have.count' => ($matcher['expectedNumber'] ?? null) === 0.0,
            str_ends_with($expression, '.array') => ($matcher['expectedText'] ?? []) === [],
            $isNot => ! in_array($expression, ['to.be.visible', 'to.be.attached', 'to.be.in.viewport'], true),
            default => in_array($expression, ['to.be.hidden', 'to.be.detached'], true),
        };
    }

    /** The fill of `fill()`, named as the action that calls it. */
    private function fillAs(string $what, string $value, ClickOptions $options): void
    {
        $this->perform('fill', $what, $options, static function (self $locator) use ($what, $value, $options): void {
            $deadline = hrtime(true) + Defaults::callTimeout() * 1_000_000;
            $waited = $locator->input($what, $deadline, ! $options->force);
            $answer = $locator->act($what, 'fill', ['value' => $value, 'force' => $options->force], deadline: $deadline, log: ! $waited, checks: ! $options->force);

            if (($answer['input'] ?? false) !== true) {
                return;
            }

            if ($value === '') {
                $locator->page->keyboard()->press('Delete');
            } else {
                $locator->page->keyboard()->insertText($value);
            }
        }, ['value' => $value]);
    }

    /**
     * The action reaches the page before it acts on the element, as `onBeforeInputAction()`. While
     * a trace records or the page shows the actions, it first waits for the element and marks each
     * match as its target, as Playwright finds the element before the input, so the snapshot at the
     * input highlights it.
     *
     * @param  int  $deadline  of `hrtime(true)`, the one of the action
     * @param  bool  $checks  as for `act()`
     * @return bool whether it waited, so the wait of the action logs no second line, as Playwright
     *              logs the wait for the element once
     */
    private function input(string $what, int $deadline, bool $checks = true): bool
    {
        $waited = $this->page->context()->tracing()->path() !== null || $this->page->context()->events()->overlay($this->page)?->isShowingActions() === true;

        if ($waited) {
            $this->act($what, 'target', deadline: $deadline, checks: $checks);
        }

        $this->reach();

        return $waited;
    }

    /** @param  array{x: float, y: float}|null  $point  in CSS pixels of the viewport of the page */
    private function reach(?array $point = null): void
    {
        $this->page->input($this->class(), point: $point, box: fn (): ?array => ($this->element ?? $this->find())?->boundingBox());
    }

    /**
     * Runs `check()` or `uncheck()` with the options.
     *
     * @param  array<string, mixed>|null  $options
     */
    private function setCheckedAs(string $method, string $what, bool $state, ?array $options): void
    {
        $click = $this->only($options, 'force', 'scroll', 'position', 'trial');

        $this->perform($method, $what, $click, static fn (self $locator) => $locator->setChecked($what, $state, $click));
    }

    /**
     * As `_setChecked()` of Playwright: a click when the state is another, then the state of the
     * same box must be the wanted one. When the click removes the box, the selector finds the next.
     */
    private function setChecked(string $what, bool $state, ClickOptions $click): void
    {
        $timeout = Defaults::callTimeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;
        $attempts = 0;

        // As Playwright: a locator handler goes before the click on a handle, not before this.
        if ($this->element instanceof Element && ($this->act($what, 'checked', deadline: $deadline)['checked'] ?? null) === $state) {
            return;
        }

        do {
            $clicked = false;

            $this->pointAt($what, ['action' => 'click', 'state' => $state, ...$click->point()], function (float $x, float $y) use (&$clicked): void {
                $clicked = true;
                $this->page->mouse()->click($x, $y);
            }, $deadline, log: $attempts++ === 0);

            /** @var bool $clicked the closure sets it */
            if (! $clicked || $click->trial) {
                return;
            }

            $answer = $this->clicked($what, $deadline);

            if ($answer['count'] > 0) {
                if (($answer['checked'] ?? null) !== $state) {
                    throw $this->failed($what, 'Clicking the checkbox did not change its state');
                }

                return;
            }
        } while (hrtime(true) < $deadline);

        throw TimeoutException::waiting(sprintf('%s `%s`', $what, $this->name()), $this->page->url(), $timeout)->because('the element is not attached to the DOM');
    }

    /**
     * The state of the box that the last click of `setChecked()` reached; no match once it left the
     * page.
     *
     * @return Answer
     */
    private function clicked(string $what, int $deadline): array
    {
        $answer = ['count' => 0];

        $this->until($what, function () use (&$answer): bool {
            try {
                $answer = $this->engine($this->frame(), [[], 'clicked state', null, false, true], $this->isolated);
            } catch (GoneException) {
                // The click removed the frame of the box.
            } catch (BrowserException $browserException) {
                $this->left($browserException);
            }

            return true;
        }, $deadline, log: false);

        /** @var Answer $answer the closure sets it */
        return $answer;
    }

    /** The class of the protocol whose call runs. */
    private function class(): string
    {
        return $this->element instanceof Element ? 'ElementHandle' : 'Frame';
    }

    private function failed(string $what, string $reason): BrowserException
    {
        return new BrowserException(sprintf('%s `%s` on %s failed: %s.', $what, $this->name(), $this->page->url(), $reason));
    }

    /** The wait for the commit of the navigation that the action started, named after the action. */
    private function navigation(string $what): string
    {
        return sprintf('The commit of the navigation that %s `%s` started', lcfirst($what), $this->name());
    }

    /**
     * Sends the events at the point and reads which element the first one reached.
     *
     * @param  callable(float, float): void  $send
     * @param  bool  $read  false for `noWaitAfter`, as in Playwright: the click ends the interceptor without a wait for its answer
     * @param  bool  $guard  whether the documents around the frame look for the events
     * @param  bool  $holds  whether the events leave the button down
     * @return mixed what blocked the events, or null
     */
    private function sendAt(float $x, float $y, callable $send, bool $read, bool $guard, bool $holds): mixed
    {
        $blocked = null;
        $answered = $read;

        try {
            $send($x, $y);
        } catch (GoneException|TimeoutException $exception) {
            // A page that did not answer the events, or is gone, would not answer the end of the
            // interceptor either: one wait, not two.
            $answered = false;

            throw $exception;
        } finally {
            try {
                // As Playwright: the end of the interceptor always goes, and without a wait when the
                // page may not answer it.
                if ($answered) {
                    $hit = $this->hit();
                    $blocked = $hit['blocked'] ?? null;

                    if ($guard && ($hit['decided'] ?? null) === false && $this->frame()->missed()) {
                        $blocked = self::MISSED;

                        if ($holds) {
                            $this->page->mouse()->up();
                        }
                    }
                } else {
                    $this->endHit();
                }
            } catch (BrowserException|GoneException|TargetDestroyed) {
                // As Playwright: the events left the document, or its frame, so they happened.
            }

            $this->unguard();
        }

        return $blocked;
    }

    /**
     * The selector of each `iframe` around the document of the frame, the outermost first.
     *
     * @return list<string>
     */
    private function path(Frame $frame, string $testId): array
    {
        $path = [];

        for (; $frame->parent() instanceof Frame; $frame = $frame->parent()) {
            array_unshift($path, $this->ownerSelector($frame, $testId));
        }

        return $path;
    }

    /** The selector of the `iframe` of the frame in the frame around it. */
    private function ownerSelector(Frame $frame, string $testId): string
    {
        $frame->callOnOwner('function () { globalThis.__cdpOwner = this; }', []);
        $selector = $this->engine($frame->parent() ?? $frame, [[], 'selector', ['owner' => true, 'testId' => $testId], false, true], true)['value'] ?? '';

        return is_string($selector) ? $selector : '';
    }

    /** Whether an element matches; more than one fails a strict locator, as in Playwright. */
    private function matched(int $count): bool
    {
        if ($count === 0) {
            $text = $this->wholeText();
            $this->reason = match (true) {
                $text !== null && $this->guesses !== [] => 'no element has this id, name or whole text',
                $text !== null => 'no element has this whole text',
                default => 'no element matches',
            };
            // The tag is asked once per wait, not in each round of it.
            $this->tag ??= $text === null ? '' : $this->tag($text);
            $this->reason .= $this->tag;

            return false;
        }

        if ($this->strict && $count > 1) {
            throw new BrowserException(sprintf('The selector `%s` matches %d elements on %s; a strict locator needs one.', $this->name(), $count, $this->page->url()));
        }

        return true;
    }

    /**
     * The text of the selector of `getByText()` for a whole text, or null for any other selector,
     * also one inside another locator or with a part after `>>`.
     */
    private function wholeText(): ?string
    {
        if ($this->scope instanceof self || ! str_starts_with($this->selector, 'internal:text="') || ! str_ends_with($this->selector, '"s')) {
            return null;
        }

        $text = json_decode(substr($this->selector, strlen('internal:text='), -1));

        return is_string($text) ? $text : null;
    }

    /**
     * The hint for a whole text that is the tag of a visible element on the page, or ''. A word such
     * as `section` is read as an id, a name or a text, as in pest-plugin-browser, not as a tag.
     */
    private function tag(string $text): string
    {
        if (preg_match('/^[a-z][a-z0-9-]*$/', $text) !== 1) {
            return '';
        }

        $answer = $this->page->locator(':root '.$text)->attempt('visible', strict: false);

        return match (true) {
            $answer === null || ($answer['visible'] ?? false) !== true => '',
            $answer['count'] === 1 => sprintf(', but the tag matches an element: write `:root %s` for it', $text),
            default => sprintf(', but the tag matches %d elements: write `:root %s >> nth=0` for the first', $answer['count'], $text),
        };
    }

    /**
     * @param  callable(): bool  $done
     * @param  bool  $log  false for a wait that an earlier one of the action logged
     * @param  bool  $checks  whether a locator handler goes before each attempt
     */
    private function until(string $what, callable $done, ?int $deadline, bool $log = true, bool $checks = false): void
    {
        if ($log && ! $this->element instanceof Element) {
            $this->page->log(sprintf('waiting for locator(%s)', $this->name()));
        }

        $logged = null;
        $deadline ??= hrtime(true) + Defaults::callTimeout() * 1_000_000;
        $handlers = $checks ? $this->page->context()->events()->handlers($this->page) : null;

        try {
            $this->page->waitFor(sprintf('%s `%s`', $what, $this->name()), function () use ($done, $deadline, $handlers, &$logged): bool {
                $handlers?->check($deadline);
                $met = $done();

                if (! $met && $this->reason !== null && $this->reason !== $logged) {
                    $logged = $this->reason;
                    $this->page->log('  - '.$logged);
                }

                return $met;
            }, $deadline);
        } catch (TimeoutException $timeoutException) {
            throw $this->reason === null ? $timeoutException : $timeoutException->because($this->reason);
        } finally {
            $this->reason = null;
            $this->tag = null;
        }
    }

    /**
     * The answer of the operation in the frame of the page.
     *
     * @param  bool  $strict  false for a read of every match, which more than one match does not fail
     * @return Answer
     */
    private function query(string $operation, mixed $argument = null, bool $strict = true): array
    {
        return $this->ask($this->page->frame(), $this->element instanceof Element ? [] : $this->chain(), true, $operation, $argument, $strict && $this->strict);
    }

    /**
     * The answer of `query()`, or null when a navigation replaced the document meanwhile: as in
     * Playwright, the wait goes on in the next document. A handle belongs to its document.
     *
     * @return Answer|null
     */
    private function attempt(string $operation, mixed $argument = null, bool $strict = true): ?array
    {
        try {
            return $this->query($operation, $argument, $strict);
        } catch (BrowserException $browserException) {
            if ($this->element instanceof Element || $this->within instanceof Element) {
                throw $browserException;
            }

            $this->left($browserException);

            return null;
        }
    }

    /** Takes the error of a call whose document a navigation replaced, and throws any other. */
    private function left(BrowserException $browserException): false
    {
        if (preg_match(Frame::DOCUMENT_LEFT, $browserException->getMessage()) !== 1) {
            throw $browserException;
        }

        $this->reason = 'the page navigated';

        return false;
    }

    /**
     * The answer of the engine in the frame. As `frameSelectors.ts` of Playwright, the chain goes
     * on in the frame of the first `iframe` of a part before `internal:control=enter-frame`, and
     * from `internal:control=any-frame` on in each frame under it.
     *
     * @param  array<array-key, mixed>  $chain
     * @param  bool  $visible  whether each frame on the way is visible
     * @return Answer
     */
    private function ask(Frame $frame, array $chain, bool $visible, string $operation, mixed $argument, bool $strict): array
    {
        // A property is read where the page runs too.
        $inPage = in_array($operation, self::IN_PAGE, true) || (is_array($argument) && ($argument['expression'] ?? null) === 'to.have.property');
        // The handles of the argument go only to the frame where the operation runs, which the count
        // without them finds. Only `evaluate` runs without a match too.
        $answer = $this->objects === [] ? null : $this->engine($frame, [$chain, 'count', null, $strict, $visible], objects: []);
        $isElsewhere = $answer !== null && array_intersect_key($answer, ['enter' => true, 'any' => true, 'jump' => true]) !== [];

        if ($answer === null || (! $isElsewhere && $operation !== 'count' && ($answer['count'] > 0 || $operation === 'evaluate'))) {
            $answer = $this->engine($frame, [$chain, $operation, $argument instanceof Closure ? $argument($frame) : $argument, $strict, $visible], $inPage ? false : null);
        }

        $this->frame = $frame;
        $shown = static fn (int $index): bool => $visible && (is_array($answer['visible'] ?? null) ? $answer['visible'][$index] ?? null : null) === true;

        if (is_array($answer['enter'] ?? null)) {
            foreach ($this->owners($frame, $answer['count']) as $index => $child) {
                if ($child instanceof Frame) {
                    return $this->inChild(fn (): array => $this->ask($child, $answer['enter'], $shown($index), $operation, $argument, $strict));
                }
            }

            return ['count' => 0];
        }

        // The reference of an ARIA snapshot names its frame, where the chain starts.
        if (is_int($answer['jump'] ?? null)) {
            $target = $this->page->frames()->numbered($answer['jump']) ?? throw new BrowserException(sprintf('Invalid frame in aria-ref selector "%s"', $this->name()));

            return $target === $frame ? ['count' => 0] : $this->inChild(fn (): array => $this->ask($target, $chain, $visible, $operation, $argument, $strict));
        }

        $any = $answer['any'] ?? null;

        if (! is_array($any) || ! is_array($any['here'] ?? null) || ! is_array($any['rest'] ?? null)) {
            return $answer;
        }

        // As `_anyFrameCandidates()`: this frame with the matches so far, then the frames under
        // them, depth first, each from its root.
        $rest = $any['rest'];
        $candidates = [[$frame, $any['here'], $visible]];
        /** @param Closure(int): bool $shown */
        $collect = function (Frame $parent, int $count, Closure $shown) use (&$collect, &$candidates, $rest): void {
            foreach ($this->owners($parent, $count) as $index => $child) {
                if ($child instanceof Frame) {
                    $candidates[] = [$child, $rest, $shown($index)];
                    $this->inChild(function () use ($collect, $child, $shown, $index): array {
                        $owners = $this->engine($child, [[['css=frame,iframe']], 'owners', null, false, $shown($index)], objects: []);
                        $collect($child, $owners['count'], static fn (int $inner): bool => $shown($index) && (is_array($owners['visible'] ?? null) ? $owners['visible'][$inner] ?? null : null) === true);

                        return $owners;
                    });
                }
            }
        };
        $collect($frame, $answer['count'], $shown);
        $found = null;

        // As `_callOnSelectorInternal()`: each frame is read first, and only the one frame with
        // matches gets the operation.
        /** @var list<array{Frame, array<array-key, mixed>, bool}> $candidates the frames that `$collect` added */
        foreach ($candidates as $candidate) {
            if ($this->inChild(fn (): array => $this->ask($candidate[0], $candidate[1], $candidate[2], 'count', null, $strict))['count'] === 0) {
                continue;
            }

            if ($found !== null) {
                throw $this->failed('The selector', 'frameLocator() matched elements in multiple frames');
            }

            $found = $candidate;
        }

        if ($found === null) {
            $this->frame = $frame;

            return ['count' => 0];
        }

        return $this->inChild(fn (): array => $this->ask($found[0], $found[1], $found[2], $operation, $argument, $strict));
    }

    /**
     * As Playwright, which finds the frames again at each check: a frame inside the page that is
     * gone during a check has no match, and the wait goes on.
     *
     * @param  Closure(): Answer  $ask
     * @return Answer
     */
    private function inChild(Closure $ask): array
    {
        try {
            return $ask();
        } catch (GoneException) {
            return ['count' => 0];
        }
    }

    /**
     * Ends the interceptor of the last click or hover in the frame of the element, and gives what
     * got its events instead as `blocked`, and as `decided` whether the frame got any.
     *
     * @return Answer
     */
    private function hit(): array
    {
        return $this->engine($this->frame(), [[], 'hit', null, false, true], $this->isolated);
    }

    /** Ends the look for the events around the frame of the element. */
    private function unguard(): void
    {
        try {
            $this->frame()->unguard();
        } catch (BrowserException|GoneException|TargetDestroyed) {
            // The page is gone, and its listeners with it.
        }
    }

    /** Ends the interceptor of the last click as `hit()`, without a wait for the answer. */
    private function endHit(): void
    {
        $engines = $this->page->context()->options()['selectorEngines'] ?? [];
        $this->frame()->callWithoutAnswer($this->source, [[], 'hit', null, false, true, $engines, $this->isolated], $this->isolated);
    }

    /**
     * A selector that Playwright does not parse, or whose engine fails, fails at once with the
     * message of Playwright, as its server does not wait for such a selector.
     *
     * @param  list<mixed>  $arguments
     * @param  bool|null  $isolated  false where the page runs, for a selector engine without `contentScript`; null for the world that the chain needs
     * @param  list<Handle>|null  $objects  null for those of the argument of the operation
     * @return Answer
     */
    private function engine(Frame $frame, array $arguments, ?bool $isolated = null, ?array $objects = null): array
    {
        $engines = $this->page->context()->options()['selectorEngines'] ?? [];
        $chain = json_encode([$arguments[0] ?? null, $engines], JSON_THROW_ON_ERROR);
        $isolated ??= ! isset(self::$mainWorld[$chain]);
        $this->source = self::source($isolated, in_array($arguments[1] ?? null, self::INSPECT, true) || str_contains($chain, 'aria-template'));
        $answer = $this->answer($frame, [...$arguments, $engines, $isolated], $isolated, $objects ?? $this->objects);

        if (is_array($answer) && ($answer['main'] ?? null) === true) {
            self::$mainWorld[$chain] = true;

            return $this->engine($frame, $arguments, false, $objects);
        }

        $this->isolated = $isolated;

        if (! is_array($answer) || ! is_int($answer['count'] ?? null)) {
            throw new BrowserException(sprintf('The page %s gave no response for the selector `%s`.', $this->page->url(), $this->name()));
        }

        if (is_string($answer['invalid'] ?? null)) {
            throw new BrowserException(sprintf('The selector `%s` on %s is not valid: %s', $this->name(), $this->page->url(), $answer['invalid']));
        }

        if (is_string($answer['failed'] ?? null)) {
            throw $this->failed('The selector', $answer['failed']);
        }

        /** @var Answer $answer */
        return $answer;
    }

    /**
     * The answer of the engine with the element of this locator, if it has one, and the objects of
     * the argument, each in the world of the call.
     *
     * @param  list<mixed>  $arguments
     * @param  list<Handle>  $objects
     */
    private function answer(Frame $frame, array $arguments, bool $isolated, array $objects): mixed
    {
        // Under an `iframe` in the element, the search starts at the document.
        $handle = $this->element ?? ($frame === $this->page->frame() ? $this->within : null);
        $objects = array_map(static fn (Handle $object): array => $object->argument($frame, $isolated), $objects);

        if (! $isolated) {
            $handle?->assertAlive();

            return $frame->callWithObjects($this->source, [
                ...array_map(static fn (mixed $argument): array => ['value' => $argument], $arguments),
                $handle?->argument($frame, false) ?? ['value' => null],
                ...$objects,
            ])['value'] ?? null;
        }

        if ($objects !== []) {
            $frame->keepObjects($objects);
        }

        return $handle instanceof Element
            ? $frame->callWithElement($handle->object(), $this->source, $arguments)
            : $frame->call($this->source, $arguments);
    }

    /**
     * The frame of each element that the last answer in the frame kept, in the world of that answer.
     *
     * @return list<?Frame>
     */
    private function owners(Frame $frame, int $count): array
    {
        return $frame->contentFrames($count, $this->inPage());
    }

    /**
     * The first elements that the last answer kept.
     *
     * @return list<Element>
     */
    private function handles(int $count): array
    {
        $page = $this->page->inFrame($this->frame());

        return array_map(fn (string $object): Element => new Element($page, $object, $this->name()), $this->frame()->elements($count, $this->inPage()));
    }

    /**
     * The levels of the chain for the page, the outermost first, each with the selectors that it
     * tries in turn. As `locator()` of Playwright, the scope and the selector join with `>>` into
     * one selector; a scope or a selector that guesses stays a level of its own.
     *
     * @return non-empty-list<non-empty-list<string>>
     */
    private function chain(): array
    {
        $level = [...$this->guesses, $this->selector];

        if (! $this->scope instanceof self) {
            return [$level];
        }

        $chain = $this->scope->chain();
        $last = array_pop($chain);

        if ($this->guesses === [] && count($last) === 1) {
            return [...$chain, [$last[0].' >> '.$this->selector]];
        }

        return [...$chain, $last, $level];
    }

    /**
     * The selector as Playwright names a chain: the scope, `>>`, then the selector. A guess names
     * each selector it tries.
     */
    private function name(): string
    {
        $selector = implode(' or ', [...$this->guesses, $this->selector]);

        return $this->scope instanceof self ? $this->scope->name().' >> '.$selector : $selector;
    }
}
