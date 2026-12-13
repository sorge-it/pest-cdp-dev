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
use InvalidArgumentException;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Selector;

/**
 * The elements of a selector on a page, found again at each call, as a locator of Playwright.
 * A strict locator fails when more than one element matches; an action waits until an element
 * matches, and a click until it can take the click.
 *
 * @phpstan-type Answer array{count: int, visible?: mixed, value?: mixed, wait?: mixed, x?: mixed, y?: mixed, blocked?: mixed, error?: mixed, input?: mixed, checked?: mixed, radio?: mixed, indeterminate?: mixed, disabled?: mixed, focused?: mixed}
 *
 * @internal
 */
final class Locator
{
    /**
     * The selectors of Playwright beyond CSS and its text selector, read as Playwright reads them:
     * a name before `=` is an engine, a text in quotes a text, `//` or `..` an XPath. Then `>>`, once
     * `NTH` is taken off, and the pseudo-classes of Playwright.
     */
    private const string UNKNOWN = '/^\s*(?!internal:text=)[\w+:*-]+\s*=|^\s*(["\']).*\1\s*$|^\s*(?:\(*\/\/|\.\.)|>>|:(?:has-text|text|text-is|text-matches|nth-match|left-of|right-of|above|below|near)\(|:visible(?![\w-])/s';

    /**
     * `>> nth=N` at the end of a selector, as in Playwright: the match at that index, counted from
     * 0, or from the end when negative. It gives one element or none, so no strict check fails.
     */
    private const string NTH = '/^(.*\S)\s*>>\s*nth=(-?\d+)\s*$/s';

    /**
     * The text selector as a whole: its text is JSON in quotes, so a `>>` or `:visible` in it is
     * text, not a part of `UNKNOWN`.
     */
    private const string TEXT = '/^internal:text="(?:[^"\\\\]|\\\\.)*"[is]$/s';

    private static ?string $engine = null;

    /**
     * Why the last attempt of a wait did not succeed.
     */
    private ?string $reason = null;

    /**
     * The hint of `tag()` in this wait, or null before the first miss.
     */
    private ?string $tag = null;

    /**
     * @param  self|null  $scope  the locator whose elements hold the elements of this one
     * @param  list<string>  $guesses  the CSS selectors that each call tries before the selector
     */
    public function __construct(
        private readonly Page $page,
        private readonly string $selector,
        private readonly bool $strict = true,
        private readonly ?self $scope = null,
        private readonly array $guesses = [],
    ) {}

    /**
     * The elements with the text inside the elements of this locator, as `getByText()` of a
     * locator of Playwright: a strict locator.
     */
    public function getByText(string $text): self
    {
        return new self($this->page, Selector::getByTextSelector($text, false), scope: $this);
    }

    /**
     * This locator with the selector or the strictness of the options of a click, as 5.3.0 lays the
     * options over the parameters of the locator.
     */
    public function with(?string $selector, ?bool $strict): self
    {
        return $selector === null && $strict === null ? $this : new self($this->page, $selector ?? $this->selector, $strict ?? $this->strict, $this->scope, $selector === null ? $this->guesses : []);
    }

    /**
     * This locator, but each call first tries the CSS selectors in their order: the first with a
     * match gives the elements.
     */
    public function after(string ...$guesses): self
    {
        return new self($this->page, $this->selector, $this->strict, $this->scope, array_values($guesses));
    }

    public function count(): int
    {
        return $this->query('count')['count'];
    }

    /**
     * Whether one of the elements is visible: a box of some size, and visible by its style.
     */
    public function isAnyVisible(): bool
    {
        return ($this->query('visible', strict: false)['visible'] ?? false) === true;
    }

    /**
     * Whether the element is visible, at once and without a wait, as `isVisible()` of Playwright:
     * no match is not visible.
     */
    public function isVisible(): bool
    {
        $answer = $this->query('first visible');

        return $answer['count'] > 0 && $this->matched($answer['count']) && ($answer['visible'] ?? false) === true;
    }

    public function getAttribute(string $name): ?string
    {
        $value = $this->act('Reading the attribute '.$name.' of', 'attribute', $name)['value'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * As `locator.textContent()` of Playwright: the text of the element and of each node in it,
     * hidden or not, once the element is in the page.
     */
    public function textContent(): ?string
    {
        $value = $this->act('Reading the text of', 'text')['value'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * As `locator.innerHTML()` of Playwright: the HTML inside the element, once the element is in
     * the page.
     */
    public function innerHTML(): string
    {
        $value = $this->act('Reading the HTML of', 'inner html')['value'] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * As `locator.isChecked()` of Playwright: whether the checkbox or the radio, or the field of
     * its label, is checked, once the element is in the page.
     */
    public function isChecked(): bool
    {
        return ($this->act('Reading the checked state of', 'checked')['checked'] ?? null) === true;
    }

    /**
     * Whether the checkbox or the radio, or the field of its label, is `indeterminate`, once the
     * element is in the page; an element with `aria-checked` is not.
     */
    public function isIndeterminate(): bool
    {
        return ($this->act('Reading the checked state of', 'checked')['indeterminate'] ?? null) === true;
    }

    /**
     * Whether one of the elements is checked, at once: `isChecked()` of each match in turn, as
     * pest-plugin-browser asks them, without a strict check. With no match, none is checked.
     */
    public function isAnyChecked(): bool
    {
        $answer = $this->query('any checked', strict: false);

        if (is_string($answer['error'] ?? null)) {
            throw $this->failed('Reading the checked state of', $answer['error']);
        }

        return ($answer['checked'] ?? null) === true;
    }

    /**
     * As `locator.isEnabled()` of Playwright, once the element is in the page.
     */
    public function isEnabled(): bool
    {
        return ! $this->isDisabled();
    }

    /**
     * As `locator.isDisabled()` of Playwright: whether the element, or the field of its label, is
     * disabled natively or by `aria-disabled`, once the element is in the page.
     */
    public function isDisabled(): bool
    {
        return ($this->act('Reading the enabled state of', 'enabled')['disabled'] ?? null) === true;
    }

    /**
     * Whether one of the elements has the focus of its document or shadow root, at once and
     * without a strict check, as `evaluateAll()` reads it in pest-plugin-browser.
     */
    public function isAnyFocused(): bool
    {
        return ($this->query('focused', strict: false)['focused'] ?? false) === true;
    }

    /**
     * As `locator.click()` of Playwright: waits until the element is visible, enabled, stable and in
     * front at its point, then clicks there with the options. A click whose first event reached
     * another element, as the page moved in between, was stopped in the page and is tried again.
     */
    public function click(ClickOptions $options = new ClickOptions): void
    {
        $click = function () use ($options): void {
            $this->pointAt('The click on', ['action' => 'click', ...$options->point()], function (float $x, float $y) use ($options): void {
                $keyboard = $this->page->keyboard();
                $restore = $options->modifiers === null ? null : $keyboard->ensureModifiers($options->modifiers);
                $this->page->mouse()->click($x, $y, $options->button, $options->clickCount, $options->delay, $options->steps);

                if ($restore !== null) {
                    $keyboard->ensureModifiers($restore);
                }
            });
        };

        if ($options->timeout === null) {
            $click();

            return;
        }

        // As in Playwright, a timeout of 0 is none, and one below 0 runs out at once.
        if ($options->timeout < 0) {
            throw TimeoutException::waiting(sprintf('The click on `%s`', $this->name()), $this->page->url(), $options->timeout);
        }

        Defaults::usingCallTimeout($options->timeout, $click);
    }

    /**
     * Waits until the element is visible, stable and in front at its centre, then moves the mouse
     * there, as `locator.hover()` of Playwright: it need not be enabled.
     */
    public function hover(): void
    {
        $this->pointAt('The hover over', ['action' => 'hover'], function (float $x, float $y): void {
            $this->page->mouse()->move($x, $y);
        });
    }

    /**
     * Drags the element onto the target, as `dragAndDrop()` of Playwright: with the checks of
     * `hover()`, the mouse goes down on the element, then moves to the target and goes up there.
     * A drag of HTML becomes drag events. One timeout covers both steps.
     */
    public function dragTo(self $target): void
    {
        $deadline = hrtime(true) + Defaults::callTimeout() * 1_000_000;
        $mouse = $this->page->mouse();

        $this->pointAt('The drag of', ['action' => 'drag'], static function (float $x, float $y) use ($mouse): void {
            $mouse->move($x, $y);
            $mouse->down();
        }, $deadline);

        // As Playwright: a target that fails leaves the button down.
        $target->pointAt('The drop onto', ['action' => 'drop'], static function (float $x, float $y) use ($mouse): void {
            $mouse->move($x, $y);
            $mouse->up();
        }, $deadline);
    }

    /**
     * As `locator.fill()` of Playwright. The field is the element or the field of its label: the
     * element must be visible, the field enabled and not read-only. An input of the type `date`,
     * `time`, `datetime-local`, `month`, `week`, `color` or `range` gets the value at once; any
     * other field gets it as inserted text.
     */
    public function fill(string $value): void
    {
        $this->fillAs('The fill of', $value);
    }

    /**
     * As `locator.clear()` of Playwright, a fill with an empty value.
     */
    public function clear(): void
    {
        $this->fillAs('The clear of', '');
    }

    /**
     * As `locator.selectOption()` of Playwright with each value as a value or a label, as
     * pest-plugin-browser gives it: once the element is visible and its field an enabled select,
     * the options are selected, then the select gets `input` and `change`.
     *
     * @param  array<int, string|int>|string|int  $value
     */
    public function selectOption(array|string|int $value): void
    {
        $values = array_map(static fn (string|int $each): string => (string) $each, is_array($value) ? array_values($value) : [$value]);

        $this->act('The select of', 'select', $values);
    }

    /**
     * As `locator.check()` of Playwright: clicks a checkbox or a radio that is not checked.
     */
    public function check(): void
    {
        $this->setChecked('The check of', true);
    }

    /**
     * As `locator.uncheck()` of Playwright: clicks a checkbox that is checked.
     */
    public function uncheck(): void
    {
        $this->setChecked('The uncheck of', false);
    }

    /**
     * As `locator.type()` of Playwright: focuses the element once it is in the page, then types the
     * text with the keyboard. One timeout covers the focus and every key.
     */
    public function type(string $text, int $delay = 0): void
    {
        $timeout = Defaults::callTimeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;

        $this->act('The typing into', 'focus', deadline: $deadline);

        if (! $this->page->keyboard()->type($text, $delay, $deadline)) {
            throw TimeoutException::waiting(sprintf('The typing into `%s`', $this->name()), $this->page->url(), $timeout);
        }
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

        // The wait checks the field without the file, so the file goes to the page once.
        $this->act('The upload into', 'file input');
        $this->act('The upload into', 'files', $payloads);
    }

    /**
     * As `locator.inputValue()` of Playwright: the value of the field, or of the field of its
     * label, once the element is in the page.
     */
    public function inputValue(): string
    {
        $value = $this->act('Reading the value of', 'input value')['value'] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * Focuses the element and presses the key, with the modifiers before a `+`, as
     * `locator.press()` of Playwright.
     */
    public function press(string $key): void
    {
        // A name that is not a key fails before the wait.
        if (! Keyboard::knows($key)) {
            throw new InvalidArgumentException(sprintf("`%s` is not a key: keys() presses one key for each item of the array, such as keys('#name', ['Enter']); fill() and type() take a text.", $key));
        }

        $this->act('The press of '.$key.' on', 'focus');
        $this->page->keyboard()->press($key);
    }

    /**
     * The fill of `fill()`, named as the action that calls it.
     */
    private function fillAs(string $what, string $value): void
    {
        $answer = $this->act($what, 'fill', $value);

        if (($answer['input'] ?? false) !== true) {
            return;
        }

        if ($value === '') {
            $this->page->keyboard()->press('Delete');
        } else {
            $this->page->keyboard()->insertText($value);
        }
    }

    /**
     * As `_setChecked()` of Playwright: a click when the state is another, then the state must be
     * the wanted one. A radio is unchecked only by a click on another one of its group.
     */
    private function setChecked(string $what, bool $state): void
    {
        $answer = $this->act($what, 'checked');

        if (($answer['checked'] ?? null) === $state) {
            return;
        }

        if (! $state && ($answer['radio'] ?? null) === true) {
            throw $this->failed($what, 'Cannot uncheck radio button. Radio buttons can only be unchecked by selecting another radio button in the same group');
        }

        $this->pointAt($what, ['action' => 'click'], function (float $x, float $y): void {
            $this->page->mouse()->click($x, $y);
        });

        if (($this->act($what, 'checked')['checked'] ?? null) !== $state) {
            throw $this->failed($what, 'Clicking the checkbox did not change its state');
        }
    }

    /**
     * Waits until the operation can act on the element and `$then`, if given, takes its answer,
     * and gives the answer. An error of the operation ends the wait with a `BrowserException`,
     * which `AwaitableWebpage` repeats as pest-plugin-browser repeats each error of Playwright.
     *
     * @param  (Closure(Answer): bool)|null  $then  the step after an answer that can act, false to wait on
     * @param  int|null  $deadline  of `hrtime(true)`, for an action with one timeout over more steps
     * @return Answer
     */
    private function act(string $what, string $operation, mixed $argument = null, ?Closure $then = null, ?int $deadline = null): array
    {
        $answer = ['count' => 0];

        $this->until($what, function () use ($what, $operation, $argument, $then, &$answer): bool {
            $answer = $this->query($operation, $argument);

            if (! $this->matched($answer['count'])) {
                return false;
            }

            if (is_string($answer['wait'] ?? null)) {
                $this->reason = $answer['wait'];

                return false;
            }

            if (is_string($answer['error'] ?? null)) {
                throw $this->failed($what, $answer['error']);
            }

            return ! $then instanceof Closure || $then($answer);
        }, $deadline);

        /** @var Answer $answer the answer of the check that ended the wait */
        return $answer;
    }

    private function failed(string $what, string $reason): BrowserException
    {
        return new BrowserException(sprintf('%s `%s` on %s failed: %s.', $what, $this->name(), $this->page->url(), $reason));
    }

    /**
     * Waits for the point of the action, then sends its events there.
     *
     * @param  array{action: string, position?: array{x: float, y: float}|null, force?: bool, scroll?: bool, trial?: bool}  $point  the action and what its check skips
     * @param  callable(float, float): void  $send
     * @param  int|null  $deadline  of `hrtime(true)`, for an action with one timeout over more steps
     */
    private function pointAt(string $what, array $point, callable $send, ?int $deadline = null): void
    {
        $unanswered = null;

        $this->act($what, 'point', $point, function (array $answer) use ($send, &$unanswered): bool {
            $x = $answer['x'] ?? null;
            $y = $answer['y'] ?? null;

            if (! is_numeric($x) || ! is_numeric($y)) {
                return false;
            }

            try {
                $blocked = $this->sendAt((float) $x, (float) $y, $send);
            } catch (TimeoutException $timeoutException) {
                // The click or hover itself got no answer, not a check of the wait: the wait ends,
                // and the call is named after it, without the reason of an earlier attempt.
                $unanswered = $timeoutException;

                return true;
            }

            if (is_string($blocked)) {
                $this->reason = $blocked;

                return false;
            }

            return true;
        }, $deadline);

        if ($unanswered instanceof TimeoutException) {
            throw $unanswered;
        }
    }

    /**
     * Sends the events at the point and reads which element the first one reached.
     *
     * @param  callable(float, float): void  $send
     * @return mixed what blocked the events, or null
     */
    private function sendAt(float $x, float $y, callable $send): mixed
    {
        $blocked = null;
        $answered = true;

        try {
            $send($x, $y);
        } catch (GoneException|TimeoutException $exception) {
            // A page that did not answer the events, or is gone, would not answer the end of the
            // interceptor either: one wait, not two. The next click or hover ends the interceptor.
            $answered = false;

            throw $exception;
        } finally {
            if ($answered) {
                try {
                    $blocked = $this->query('hit')['blocked'] ?? null;
                } catch (BrowserException) {
                    // As Playwright: the events left the document, so they happened.
                }
            }
        }

        return $blocked;
    }

    /**
     * Whether an element matches; more than one fails a strict locator, as in Playwright.
     */
    private function matched(int $count): bool
    {
        if ($count === 0) {
            // A text with `s` and without `>> nth=N` matches only the whole text of an element.
            $whole = preg_match(self::TEXT, $this->selector) === 1 && str_ends_with($this->selector, 's');
            $this->reason = match (true) {
                $whole && $this->guesses !== [] => 'no element has this id, name or whole text',
                $whole => 'no element has this whole text',
                default => 'no element matches',
            };
            // The tag is asked once per wait, not in each round of it.
            $this->tag ??= $whole ? $this->tag() : '';
            $this->reason .= $this->tag;

            return false;
        }

        if ($this->strict && $count > 1) {
            throw new BrowserException(sprintf('The selector `%s` matches %d elements on %s; a strict locator needs one.', $this->name(), $count, $this->page->url()));
        }

        return true;
    }

    /**
     * The hint for a whole text that is the tag of a visible element on the page, or ''. A word such
     * as `section` is read as an id, a name or a text, as in pest-plugin-browser, not as a tag.
     */
    private function tag(): string
    {
        $text = json_decode(substr($this->selector, strlen('internal:text='), -1));

        if (! is_string($text) || preg_match('/^[a-z][a-z0-9-]*$/', $text) !== 1) {
            return '';
        }

        $answer = $this->page->locator(':root '.$text)->query('visible', strict: false);

        return match (true) {
            ($answer['visible'] ?? false) !== true => '',
            $answer['count'] === 1 => sprintf(', but the tag matches an element: write `:root %s` for it', $text),
            default => sprintf(', but the tag matches %d elements: write `:root %s >> nth=0` for the first', $answer['count'], $text),
        };
    }

    /**
     * @param  callable(): bool  $done
     */
    private function until(string $what, callable $done, ?int $deadline): void
    {
        try {
            $this->page->waitFor(sprintf('%s `%s`', $what, $this->name()), $done(...), $deadline);
        } catch (TimeoutException $timeoutException) {
            throw $this->reason === null ? $timeoutException : $timeoutException->because($this->reason);
        } finally {
            $this->reason = null;
            $this->tag = null;
        }
    }

    /**
     * @param  bool  $strict  false for a read of every match, which more than one match does not fail
     * @return Answer
     */
    private function query(string $operation, mixed $argument = null, bool $strict = true): array
    {
        $arguments = [...$this->parts(), $operation, $argument, $this->scopes(), $strict && $this->strict];

        self::$engine ??= (string) file_get_contents(__DIR__.'/locator.js');
        $answer = $this->page->call(self::$engine, $arguments);

        if (! is_array($answer) || ! is_int($answer['count'] ?? null)) {
            throw new BrowserException(sprintf('The page %s gave no response for the selector `%s`.', $this->page->url(), $this->name()));
        }

        /** @var Answer $answer */
        return $answer;
    }

    /**
     * The selector for the page, after the guesses, and the index of `>> nth=N`, or null.
     *
     * @return array{string|non-empty-list<string>, int|null}
     */
    private function parts(): array
    {
        $selector = $this->selector;
        $nth = null;

        if (preg_match(self::NTH, $selector, $match) === 1) {
            $selector = $match[1];
            $nth = (int) $match[2];
        }

        if (preg_match(self::TEXT, $selector) !== 1 && preg_match(self::UNKNOWN, $selector) === 1) {
            throw NotImplementedException::usage(sprintf('The selector `%s`', $this->selector));
        }

        return [$this->guesses === [] ? $selector : [...$this->guesses, $selector], $nth];
    }

    /**
     * The parts of each scope of the chain, the outermost first.
     *
     * @return list<array{string|non-empty-list<string>, int|null}>
     */
    private function scopes(): array
    {
        return $this->scope instanceof self ? [...$this->scope->scopes(), $this->scope->parts()] : [];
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
