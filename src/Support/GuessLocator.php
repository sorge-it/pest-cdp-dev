<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

/**
 * How pest-plugin-browser reads the selector of an assertion or action: CSS when it looks like
 * CSS, `@name` as a test id, then an `id` or a `name`, and else the whole text of an element.
 * Only a CSS selector is strict.
 *
 * @internal
 */
final readonly class GuessLocator
{
    public function __construct(private Page $page) {}

    public function for(string $selector, ?string $value = null): Locator
    {
        if (Selector::isExplicit($selector)) {
            if ($value !== null) {
                $selector .= sprintf('[value=%s]', Selector::escapeForAttributeSelector($value, true));
            }

            return $this->page->locator($selector);
        }

        if (Selector::isDataTest($selector)) {
            $id = Selector::escapeForAttributeSelector(str_replace('@', '', $selector), true);

            return $this->page->unstrict(fn (): Locator => $this->page->locator(sprintf('[data-testid=%s], [data-test=%s]', $id, $id)));
        }

        foreach (['[id="%s"]', '[name="%s"]'] as $format) {
            $formatted = sprintf($format, $selector);

            if ($value !== null) {
                $formatted .= sprintf('[value=%s]', Selector::escapeForAttributeSelector($value, true));
            }

            $locator = $this->page->unstrict(fn (): Locator => $this->page->locator($formatted));

            if ($locator->count() > 0) {
                return $locator;
            }
        }

        if ($value !== null) {
            throw new ExpectationFailedException(sprintf('Selector [%s] does not match any element.', $selector));
        }

        return $this->page->unstrict(fn (): Locator => $this->page->getByText($selector, true));
    }

    /**
     * As `for()`, but each check of a wait guesses again: pest-plugin-browser guesses again at
     * each attempt of a call it retries, and a wait here has the whole timeout.
     */
    public function forRepeated(string $selector): Locator
    {
        if (Selector::isExplicit($selector) || Selector::isDataTest($selector)) {
            return $this->for($selector);
        }

        return $this->page->unstrict(fn (): Locator => $this->page->getByText($selector, true))
            ->after(sprintf('[id="%s"]', $selector), sprintf('[name="%s"]', $selector));
    }
}
