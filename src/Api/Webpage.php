<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use BadMethodCallException;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Support\GuessLocator;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;
use SorgeIt\PestPluginBrowserCdp\Support\Url;

/**
 * The methods of a page in pest-plugin-browser. A method of pest-plugin-browser that is not built
 * yet throws `NotImplementedException` with its name.
 */
final readonly class Webpage
{
    /**
     * @param  string  $initialUrl  the URL of `visit()`, which the messages of assertions name
     */
    public function __construct(
        private Page $page,
        private string $initialUrl,
    ) {}

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): never
    {
        if (PestPluginBrowser::has('Api\Webpage', $name)) {
            throw NotImplementedException::method('Webpage', $name);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $name));
    }

    /**
     * The HTML of the page, with its doctype.
     */
    public function content(): string
    {
        return $this->page->content();
    }

    public function url(): string
    {
        return $this->page->url();
    }

    /**
     * Runs the code in the page and returns its value. An expression that gives a function is
     * called, and a promise is awaited.
     */
    public function script(string $content): mixed
    {
        return $this->page->evaluate($content);
    }

    /**
     * Sets the size of the viewport in CSS pixels.
     */
    public function resize(int $width, int $height): self
    {
        $this->page->setViewportSize($width, $height);

        return $this;
    }

    /**
     * Waits for a load state: `load`, `domcontentloaded` or `networkidle`.
     */
    public function waitForEvent(string $state): self
    {
        $this->page->waitForLoadState($state);

        return $this;
    }

    /**
     * Loads the page again and waits for its `load` event.
     */
    public function refresh(): self
    {
        $this->page->reload();

        return $this;
    }

    /**
     * Opens the URL in this page and waits for its `load` event.
     *
     * @param  array<string, mixed>  $options  `waitUntil`, `timeout` and `referer` of Playwright
     */
    public function navigate(string $url, array $options = []): self
    {
        $this->page->goto(Url::from($url), $options);

        return $this;
    }

    /**
     * Waits the seconds while the app answers the page.
     */
    public function wait(int|float|null $seconds = null): self
    {
        if ($seconds === null) {
            throw NotImplementedException::usage('wait() without seconds (it waits for a key)');
        }

        $this->page->wait((float) $seconds);

        return $this;
    }

    /**
     * Clicks the element of the selector or with the whole text, as pest-plugin-browser does. An
     * option of the click of Playwright, which 5.3.0 passes on, is not built.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function click(string $text, ?array $options = null): self
    {
        if ($options !== null && $options !== []) {
            throw NotImplementedException::option(array_key_first($options), 'click()');
        }

        $this->guessLocator($text)->click();

        return $this;
    }

    /**
     * As in pest-plugin-browser, the same as `click()`.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function press(string $button, ?array $options = null): self
    {
        return $this->click($button, $options);
    }

    /**
     * Fills the field with the value in place of its text, as pest-plugin-browser does.
     */
    public function fill(string $field, string $value): self
    {
        new GuessLocator($this->page)->forRepeated($field)->fill($value);

        return $this;
    }

    /**
     * As in pest-plugin-browser, the same as `fill()`.
     */
    public function type(string $field, string $value): self
    {
        return $this->fill($field, $value);
    }

    /**
     * Moves the mouse over the element, as pest-plugin-browser does.
     */
    public function hover(string $selector): self
    {
        new GuessLocator($this->page)->forRepeated($selector)->hover();

        return $this;
    }

    /**
     * Focuses the element and presses each key.
     *
     * @param  array<int, string>|string  $keys
     */
    public function keys(string $selector, array|string $keys): self
    {
        $locator = $this->guessLocator($selector);

        foreach (is_array($keys) ? $keys : [$keys] as $key) {
            $locator->press($key);
        }

        return $this;
    }

    public function assertNoJavaScriptErrors(): self
    {
        $errors = $this->page->javaScriptErrors();

        expect($errors)->toBeEmpty(sprintf(
            'Expected no JavaScript errors on the page initially with the url [%s], but found %s: %s',
            $this->initialUrl,
            count($errors),
            implode(', ', array_column($errors, 'message')),
        ));

        return $this;
    }

    /**
     * Asserts that an element with the text, matched case-insensitively, is visible.
     */
    public function assertSee(string|int|float $text): self
    {
        $text = (string) $text;

        if (! $this->page->unstrict(fn (Page $page): bool => $page->getByText($text)->isAnyVisible())) {
            throw new ExpectationFailedException(sprintf('Expected to see text [%s] on the page initially with the url [%s], but it was not found or not visible.', $text, $this->initialUrl));
        }

        expect(true)->toBeTrue();

        return $this;
    }

    public function assertDontSee(string|int|float $text): self
    {
        $text = (string) $text;

        if ($this->page->unstrict(fn (Page $page): bool => $page->getByText($text)->isAnyVisible())) {
            throw new ExpectationFailedException(sprintf('Expected not to see text [%s] on the page initially with the url [%s], but it was found.', $text, $this->initialUrl));
        }

        expect(true)->toBeTrue();

        return $this;
    }

    /**
     * As in pest-plugin-browser, the same as `assertSee()`: the repetition of each call waits.
     */
    public function waitForText(string|int|float $text): self
    {
        return $this->assertSee($text);
    }

    /**
     * Asserts that an element of the selector, or an element inside it, holds the text, matched
     * case-insensitively and in part, and that an element with the text is visible: as in 5.3.0,
     * one of several is enough; 4.3.1 needs exactly one.
     */
    public function assertSeeIn(string $selector, string|int|float $text): self
    {
        $text = (string) $text;

        expect($this->guessLocator($selector)->getByText($text)->isAnyVisible())->toBeTrue(sprintf('Expected to see text [%s] within element [%s] on the page initially with the url [%s], but it was not found or not visible.', $text, $selector, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that an element of the selector is in the document, visible or not.
     */
    public function assertPresent(string $selector): self
    {
        expect($this->guessLocator($selector)->count())->toBeGreaterThan(0, sprintf('Expected element [%s] to be present in the DOM on the page initially with the url [%s], but it was not found.', $selector, $this->initialUrl));

        return $this;
    }

    public function assertVisible(string $selector): self
    {
        expect($this->guessLocator($selector)->isVisible())->toBeTrue(sprintf('Expected element [%s] to be visible on the page initially with the url [%s], but it was not.', $selector, $this->initialUrl));

        return $this;
    }

    public function assertMissing(string $selector): self
    {
        expect($this->guessLocator($selector)->isVisible())->toBeFalse(sprintf('Expected element [%s] not to be visible on the page initially with the url [%s], but it was.', $selector, $this->initialUrl));

        return $this;
    }

    public function assertAttribute(string $selector, string $attribute, string|int|float $value): self
    {
        $value = (string) $value;
        $actual = $this->guessLocator($selector)->getAttribute($attribute);

        expect($actual)->toBe($value, sprintf('Expected element [%s] to have attribute [%s] with value [%s] on the page initially with the url [%s], but found [%s].', $selector, $attribute, $value, $this->initialUrl, $actual));

        return $this;
    }

    public function assertAttributeMissing(string $selector, string $attribute): self
    {
        $actual = $this->guessLocator($selector)->getAttribute($attribute);

        expect($actual)->toBeNull(sprintf('Expected element [%s] not to have attribute [%s] on the page initially with the url [%s], but it had value [%s].', $selector, $attribute, $this->initialUrl, $actual));

        return $this;
    }

    /**
     * Asserts the path of the current URL; `*` stands for any text.
     */
    public function assertPathIs(string $path): self
    {
        $pattern = str_replace('\*', '.*', preg_quote($path, '/'));
        $actual = parse_url($this->page->url(), PHP_URL_PATH) ?? '';

        expect($actual)->toMatch('/^'.$pattern.'$/u', sprintf('Actual path [%s] does not equal expected path [%s].', $actual, $path));

        return $this;
    }

    /**
     * Saves a PNG of the page under `tests/Browser/Screenshots`, named after the test if no name is given.
     */
    public function screenshot(bool $fullPage = true, ?string $filename = null): self
    {
        // As pest-plugin-browser: the name comes before the first message to the browser.
        $this->page->screenshot($fullPage, $filename ?? Screenshot::name());

        return $this;
    }

    private function guessLocator(string $selector): Locator
    {
        return new GuessLocator($this->page)->for($selector);
    }
}
