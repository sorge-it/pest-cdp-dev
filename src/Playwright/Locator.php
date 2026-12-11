<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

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
        return ($this->query('visible')['visible'] ?? false) === true;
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
        $value = null;

        $this->until('Reading the attribute '.$name.' of', function () use ($name, &$value): bool {
            $answer = $this->query('attribute', $name);

            if (! $this->matched($answer['count'])) {
                return false;
            }

            $value = is_string($answer['value'] ?? null) ? $answer['value'] : null;

            return true;
        });

        return $value;
    }

    /**
     * Waits until the element is visible, enabled, stable and in front at its centre, then
     * clicks there with the left button. A click whose events reached another element, as the
     * page moved in between, was stopped in the page and is tried again.
     */
    public function click(): void
    {
        $this->pointAt('The click on', 'point', $this->page->click(...));
    }

    /**
     * Waits until the element is visible, stable and in front at its centre, then moves the mouse
     * there, as `locator.hover()` of Playwright: it need not be enabled.
     */
    public function hover(): void
    {
        $this->pointAt('The hover over', 'hover point', $this->page->hover(...));
    }

    /**
     * As `locator.fill()` of Playwright. The field is the element or the field of its label: the
     * element must be visible, the field enabled and not read-only. An input of the type `date`,
     * `time`, `datetime-local`, `month`, `week`, `color` or `range` gets the value at once; any
     * other field gets it as inserted text.
     */
    public function fill(string $value): void
    {
        $input = false;

        $this->until('The fill of', function () use ($value, &$input): bool {
            $answer = $this->query('fill', ['value' => $value, 'strict' => $this->strict]);

            if (! $this->matched($answer['count'])) {
                return false;
            }

            if (is_string($answer['wait'] ?? null)) {
                $this->reason = $answer['wait'];

                return false;
            }

            if (is_string($answer['error'] ?? null)) {
                throw new BrowserException(sprintf('The fill of `%s` on %s failed: %s.', $this->name(), $this->page->url(), $answer['error']));
            }

            $input = ($answer['input'] ?? false) === true;

            return true;
        });

        if (! $input) {
            return;
        }

        if ($value === '') {
            $this->page->press(Keyboard::definition('Delete'));
        } else {
            $this->page->insertText($value);
        }
    }

    /**
     * Focuses the element and presses the key, as `locator.press()` of Playwright.
     */
    public function press(string $key): void
    {
        $keyboard = Keyboard::definition($key);

        $this->until('The press of '.$key.' on', fn (): bool => $this->matched($this->query('focus')['count']));

        $this->page->press($keyboard);
    }

    /**
     * Waits for the point of the action, then sends its events there.
     *
     * @param  callable(float, float): void  $send
     */
    private function pointAt(string $what, string $operation, callable $send): void
    {
        $unanswered = null;

        $this->until($what, function () use ($operation, $send, &$unanswered): bool {
            $answer = $this->query($operation, $this->strict ? 'strict' : null);

            if (! $this->matched($answer['count'])) {
                return false;
            }

            if (is_string($answer['wait'] ?? null)) {
                $this->reason = $answer['wait'];

                return false;
            }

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
        });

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

        $answer = $this->page->locator(':root '.$text)->query('visible');

        return match (true) {
            ($answer['visible'] ?? false) !== true => '',
            $answer['count'] === 1 => sprintf(', but the tag matches an element: write `:root %s` for it', $text),
            default => sprintf(', but the tag matches %d elements: write `:root %s >> nth=0` for the first', $answer['count'], $text),
        };
    }

    /**
     * @param  callable(): bool  $done
     */
    private function until(string $what, callable $done): void
    {
        try {
            $this->page->waitFor(sprintf('%s `%s`', $what, $this->name()), $done(...));
        } catch (TimeoutException $timeoutException) {
            throw $this->reason === null ? $timeoutException : $timeoutException->because($this->reason);
        } finally {
            $this->reason = null;
            $this->tag = null;
        }
    }

    /**
     * @return array{count: int, visible?: mixed, value?: mixed, wait?: mixed, x?: mixed, y?: mixed, blocked?: mixed, error?: mixed, input?: mixed}
     */
    private function query(string $operation, mixed $argument = null): array
    {
        $arguments = [...$this->parts(), $operation, $argument, $this->scopes()];

        self::$engine ??= (string) file_get_contents(__DIR__.'/locator.js');
        $answer = $this->page->call(self::$engine, $arguments);

        if (! is_array($answer) || ! is_int($answer['count'] ?? null)) {
            throw new BrowserException(sprintf('The page %s gave no response for the selector `%s`.', $this->page->url(), $this->name()));
        }

        /** @var array{count: int, visible?: mixed, value?: mixed, wait?: mixed, x?: mixed, y?: mixed, blocked?: mixed, error?: mixed, input?: mixed} $answer */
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
