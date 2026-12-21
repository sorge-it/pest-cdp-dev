<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use BadMethodCallException;
use InvalidArgumentException;
use Pest\Support\Shell;
use Pest\TestSuite;
use PHPUnit\Framework\ExpectationFailedException;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Enums\AccessibilityIssueLevel;
use SorgeIt\PestPluginBrowserCdp\Playwright\ClickOptions;
use SorgeIt\PestPluginBrowserCdp\Playwright\Frame;
use SorgeIt\PestPluginBrowserCdp\Playwright\Locator;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\AccessibilityFormatter;
use SorgeIt\PestPluginBrowserCdp\Support\GuessLocator;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;
use SorgeIt\PestPluginBrowserCdp\Support\Url;

/**
 * The methods of a page in pest-plugin-browser. A name that pest-plugin-browser does not have is
 * undefined.
 *
 * @phpstan-import-type Violations from AccessibilityFormatter
 */
final readonly class Webpage
{
    /**
     * The CSS of `assertScreenshotMatches()` in pest-plugin-browser, word for word. It stays in
     * the page.
     */
    private const string SCREENSHOT_STYLE = '* {
            transition: none !important;
            animation: none !important;
            font-family: Arial, sans-serif !important;
            body {
                -webkit-font-smoothing: antialiased !important;
                -moz-osx-font-smoothing: grayscale !important;
            }
        }';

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
     * Opens the URL in this page and waits for its `load` event. A path stays on the host of
     * `withHost()`.
     *
     * @param  array<string, mixed>  $options  `waitUntil`, `timeout` and `referer` of Playwright
     */
    public function navigate(string $url, array $options = []): self
    {
        $host = $this->page->host();
        // The server reads the host also while it answers the requests of the page as it loads.
        Url::onHost($host, fn (): Page => $this->page->goto(Url::from($url, $host), $options));

        return $this;
    }

    /**
     * Takes each page of the context off the network: a request fails, `navigator.onLine` is
     * false and the page gets the event `offline`.
     */
    public function offline(): self
    {
        $this->page->context()->setOffline(true);

        return $this;
    }

    /**
     * Puts each page of the context back on the network, and the page gets the event `online`.
     */
    public function online(): self
    {
        $this->page->context()->setOffline(false);

        return $this;
    }

    /**
     * Goes back in the history: to another document, it waits for its `load` event. At the start
     * of the history, it stays on the page, as Playwright does.
     */
    public function back(): self
    {
        $this->page->back();

        return $this;
    }

    /**
     * Goes forward in the history: to another document, it waits for its `load` event. At the
     * end of the history, it stays on the page, as Playwright does.
     */
    public function forward(): self
    {
        $this->page->forward();

        return $this;
    }

    /**
     * Waits the seconds while the app answers the page; without seconds, it waits for a key, as
     * `waitForKey()` does.
     */
    public function wait(int|float|null $seconds = null): self
    {
        if ($seconds === null) {
            return $this->waitForKey();
        }

        $this->page->wait((float) $seconds);

        return $this;
    }

    /**
     * Waits for the `load` event, then for a key on STDIN, as pest-plugin-browser does. Meanwhile
     * the app answers the page, which a person can look at in the browser.
     */
    public function waitForKey(): self
    {
        $this->page->waitForLoadState();
        $this->page->waitForKey();

        return $this;
    }

    /**
     * Waits for a key, as `wait()` without seconds. The test runs alone and with a window: the
     * filter of browser tests finds the call in its code.
     */
    public function debug(): self
    {
        return $this->wait();
    }

    /**
     * Dumps the HTML of the page with `dd()` of symfony/var-dumper and ends the run.
     */
    public function dd(): never
    {
        dd($this->page->content());
    }

    /**
     * Opens the shell of Pest with the state of the app, as `test()->shell()` does.
     */
    public function shell(): self
    {
        Shell::open();

        return $this;
    }

    /**
     * Opens the shell of Pest, as `shell()`.
     */
    public function tinker(): self
    {
        return $this->shell();
    }

    /**
     * Clicks the element of the selector or with the whole text, as pest-plugin-browser does, with
     * the options of the click of Playwright that 5.3.0 passes on, such as `['button' => 'right']`.
     *
     * @param  array<string, mixed>|null  $options
     */
    public function click(string $text, ?array $options = null): self
    {
        $options = ClickOptions::from($options ?? []);

        $this->guessLocator($text)->with($options->selector, $options->strict)->click($options);

        return $this;
    }

    /**
     * Clicks the element with the right button, so the page gets `contextmenu`.
     */
    public function rightClick(string $text): self
    {
        $this->guessLocator($text)->click(new ClickOptions(button: 'right'));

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
     * Clicks the button, then waits the seconds while the app answers the page.
     */
    public function pressAndWaitFor(string $button, int|float $seconds = 1): self
    {
        return $this->press($button)->wait($seconds);
    }

    /**
     * Drags the element of the first selector onto the element of the second, as `dragTo()` of
     * Playwright: a drag of HTML gets its drag events, any other the events of the mouse.
     */
    public function drag(string $from, string $to): self
    {
        $this->guessLocator($from)->dragTo($this->guessLocator($to));

        return $this;
    }

    /**
     * Holds the key down while the callback runs with this page, and lets it go also after a
     * failure. Each call in the callback runs once: a repetition would run the callback again.
     *
     * @param  callable(self): mixed  $callback
     */
    public function withKeyDown(string $key, callable $callback): self
    {
        $this->page->keyboard()->down($key);

        try {
            $callback($this);
        } finally {
            $this->page->keyboard()->up($key);
        }

        return $this;
    }

    /**
     * Runs the callback with the page of the iframe of the selector, or of the `iframe` in its
     * element, as pest-plugin-browser does. Its calls of a frame go to the frame; the keyboard, the
     * mouse, the screenshot, the viewport and the history stay with the tab.
     *
     * @param  callable(AwaitableWebpage): mixed  $callback
     */
    public function withinFrame(string $selector, callable $callback): self
    {
        $locator = $this->guessLocator($selector)->with($selector, null);
        $frame = $locator->contentFrame() ?? $locator->with($selector.' >> iframe', null)->contentFrame(visible: true);

        expect($frame)->not->toBeNull(sprintf('Expected to find iframe on the page initially with the url [%s] using the selector [%s], but it was not found.', $this->initialUrl, $selector));
        assert($frame instanceof Frame);

        $callback(new AwaitableWebpage($this->page->inFrame($frame), $this->url()));

        return $this;
    }

    /**
     * Fills the field with the value in place of its text, as pest-plugin-browser does.
     */
    public function fill(string $field, string $value): self
    {
        $this->waitingLocator($field)->fill($value);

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
     * Types the value into the field one key at a time, with the milliseconds of the delay at each
     * key, as pest-plugin-browser does. The text of the field stays.
     */
    public function typeSlowly(string $field, string $value, int $delay = 100): self
    {
        // As in pest-plugin-browser: the one timeout of the focus and the keys grows by the delay of
        // each character, so the typing does not run out of it midway.
        Playwright::usingTimeout(Playwright::timeout() + $delay * mb_strlen($value), function () use ($field, $value, $delay): void {
            $this->guessLocator($field)->type($value, $delay);
        });

        return $this;
    }

    /**
     * Fills the field with its value and the text after it, as pest-plugin-browser does.
     */
    public function append(string $field, string $value): self
    {
        $locator = $this->guessLocator($field);

        $locator->fill($locator->inputValue().$value);

        return $this;
    }

    /**
     * Empties the field, as `fill()` with an empty value.
     */
    public function clear(string $field): self
    {
        $this->waitingLocator($field)->clear();

        return $this;
    }

    /**
     * Selects the options of each value or label in the select, as pest-plugin-browser does.
     *
     * @param  array<int, string|int>|string|int  $option
     */
    public function select(string $field, array|string|int $option): self
    {
        $this->waitingLocator($field)->selectOption($option);

        return $this;
    }

    /**
     * Clicks the radio of the name or `id` and the value, as pest-plugin-browser does.
     */
    public function radio(string $field, string $value): self
    {
        $this->waitingLocator($field, $value)->click();

        return $this;
    }

    /**
     * Checks the checkbox, of the value if one is given, as pest-plugin-browser does.
     */
    public function check(string $field, ?string $value = null): self
    {
        $this->waitingLocator($field, $value)->check();

        return $this;
    }

    /**
     * Unchecks the checkbox, of the value if one is given, as pest-plugin-browser does.
     */
    public function uncheck(string $field, ?string $value = null): self
    {
        $this->waitingLocator($field, $value)->uncheck();

        return $this;
    }

    /**
     * Gives the file input the file of the path, as pest-plugin-browser does.
     */
    public function attach(string $field, string $path): self
    {
        $this->waitingLocator($field)->setInputFiles($path);

        return $this;
    }

    /**
     * Clicks the submit button, `[type="submit"]`, as pest-plugin-browser does.
     */
    public function submit(): self
    {
        $this->guessLocator('[type="submit"]')->click();

        return $this;
    }

    /**
     * Moves the mouse over the element, as pest-plugin-browser does.
     */
    public function hover(string $selector): self
    {
        $this->waitingLocator($selector)->hover();

        return $this;
    }

    /**
     * Focuses the element and presses each key, with the modifiers before a `+`, such as
     * `Shift+Tab`.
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

    /**
     * Waits for `networkidle` and a complete document, loads axe-core into the frame and each frame
     * inside it, and asserts that axe finds no violation up to the level: 0 is `critical`, 3 is
     * `minor`. A violation without an impact counts at each level, as in the original.
     */
    public function assertNoAccessibilityIssues(int $level = 1): self
    {
        $this->page->waitForLoadState('networkidle');
        $this->page->waitForReadyState();

        $level = AccessibilityIssueLevel::tryFromLevel($level);

        if (! $level instanceof AccessibilityIssueLevel) {
            throw new InvalidArgumentException('The accessibility issue level must be between [0] (critical) and [3] (minor).');
        }

        $this->page->injectAxe();

        /** @var Violations|null $violations */
        $violations = $this->page->axe();
        $violations = array_filter(is_array($violations) ? $violations : [], static function (array $violation) use ($level): bool {
            $impact = $violation['impact'] ?? null;

            return (is_string($impact) ? AccessibilityIssueLevel::from($impact)->level() : -1) <= $level->level();
        });

        expect($violations)->toBeEmpty(AccessibilityFormatter::format($violations));

        return $this;
    }

    /**
     * Asserts that the tab has no console logs, then that it has no JavaScript errors, as in the
     * original.
     */
    public function assertNoSmoke(): self
    {
        $this->assertNoConsoleLogs();
        $this->assertNoJavaScriptErrors();

        return $this;
    }

    /**
     * Waits for `load`, then asserts that no image of the page is broken: an image that the browser
     * has loaded as far as it could and that has no width, such as one without a file.
     */
    public function assertNoBrokenImages(): self
    {
        $this->page->waitForLoadState('load');

        $images = $this->page->brokenImages();

        expect($images)->toBeEmpty(sprintf(
            'Expected no broken images on the page initially with the url [%s], but found %s: %s',
            $this->initialUrl,
            count($images),
            implode(', ', $images),
        ));

        return $this;
    }

    /**
     * `assertNoBrokenImages()`, as in the original.
     */
    public function assertNoMissingImages(): self
    {
        return $this->assertNoBrokenImages();
    }

    /**
     * Asserts that no document of the frame has called `console.log()` since it opened, also one
     * before a navigation: those of the main frame for the tab.
     */
    public function assertNoConsoleLogs(): self
    {
        $logs = $this->page->consoleLogs();

        expect($logs)->toBeEmpty(sprintf(
            'Expected no console logs on the page initially with the url [%s], but found %s: %s',
            $this->initialUrl,
            count($logs),
            implode(', ', array_column($logs, 'message')),
        ));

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
     * Asserts that no element of the selector, nor an element inside it, holds the text, matched
     * case-insensitively and in part, visible or not, as pest-plugin-browser counts them.
     */
    public function assertDontSeeIn(string $selector, string|int|float $text): self
    {
        $text = (string) $text;

        expect($this->guessLocator($selector)->getByText($text)->count())->toBe(0, sprintf('Expected not to see text [%s] within element [%s] on the page initially with the url [%s], but it was found.', $text, $selector, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that the element holds some text, as `textContent` gives it, hidden or not.
     */
    public function assertSeeAnythingIn(string $selector): self
    {
        $text = $this->waitingLocator($selector)->textContent();

        expect($text)->not->toBeEmpty(sprintf('Expected element [%s] to contain some text on the page initially with the url [%s], but it was empty.', $selector, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that the element holds no text, as `textContent` gives it, hidden or not: a space
     * is text.
     */
    public function assertSeeNothingIn(string $selector): self
    {
        $text = $this->waitingLocator($selector)->textContent();

        expect($text)->toBeEmpty(sprintf('Expected element [%s] to be empty on the page initially with the url [%s], but it contained text: [%s].', $selector, $this->initialUrl, $text));

        return $this;
    }

    /**
     * Asserts that the element of the selector, or with the whole text, is visible, as
     * pest-plugin-browser guesses it: any element, not only a link.
     */
    public function assertSeeLink(string $link): self
    {
        expect($this->guessLocator($link)->isVisible())->toBeTrue(sprintf('Expected to see link with text [%s] on the page initially with the url [%s], but it was not found or not visible.', $link, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that no element of the selector, or with the whole text, is in the document,
     * visible or not.
     */
    public function assertDontSeeLink(string $link): self
    {
        expect($this->guessLocator($link)->count())->toBe(0, sprintf('Expected not to see link with text [%s] on the page initially with the url [%s], but it was found.', $link, $this->initialUrl));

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

    /**
     * Asserts that no element of the selector is in the document, visible or not.
     */
    public function assertNotPresent(string $selector): self
    {
        expect($this->guessLocator($selector)->count())->toBe(0, sprintf('Expected element [%s] not to be present in the DOM on the page initially with the url [%s], but it was found.', $selector, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts the number of elements of the selector in the document, visible or not.
     */
    public function assertCount(string $selector, int $expected): self
    {
        $count = $this->guessLocator($selector)->count();

        expect($count)->toBe($expected, sprintf('Expected to find %d elements matching [%s] on the page initially with the url [%s], but found %d.', $expected, $selector, $this->initialUrl, $count));

        return $this;
    }

    /**
     * Asserts that the HTML of the page, as `content()` gives it, holds the code.
     */
    public function assertSourceHas(string $code): self
    {
        expect(str_contains($this->page->content(), $code))->toBeTrue(sprintf('Expected page source to contain [%s] on the page initially with the url [%s], but it was not found.', $code, $this->initialUrl));

        return $this;
    }

    public function assertSourceMissing(string $code): self
    {
        expect(str_contains($this->page->content(), $code))->toBeFalse(sprintf('Expected page source not to contain [%s] on the page initially with the url [%s], but it was found.', $code, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that the HTML inside the element holds the code. The message names the page source,
     * as in pest-plugin-browser.
     */
    public function assertSourceInHas(string $selector, string $code): self
    {
        $html = $this->waitingLocator($selector)->innerHTML();

        expect(str_contains($html, $code))->toBeTrue(sprintf('Expected page source to contain [%s] on the page initially with the url [%s], but it was not found.', $code, $this->initialUrl));

        return $this;
    }

    public function assertSourceInMissing(string $selector, string $code): self
    {
        $html = $this->waitingLocator($selector)->innerHTML();

        expect(str_contains($html, $code))->toBeFalse(sprintf('Expected page source not to contain [%s] on the page initially with the url [%s], but it was found.', $code, $this->initialUrl));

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
        $actual = $this->waitingLocator($selector)->getAttribute($attribute);

        expect($actual)->toBe($value, sprintf('Expected element [%s] to have attribute [%s] with value [%s] on the page initially with the url [%s], but found [%s].', $selector, $attribute, $value, $this->initialUrl, $actual));

        return $this;
    }

    public function assertAttributeMissing(string $selector, string $attribute): self
    {
        $actual = $this->waitingLocator($selector)->getAttribute($attribute);

        expect($actual)->toBeNull(sprintf('Expected element [%s] not to have attribute [%s] on the page initially with the url [%s], but it had value [%s].', $selector, $attribute, $this->initialUrl, $actual));

        return $this;
    }

    /**
     * Asserts that the attribute holds the value as a part of it, case-sensitively.
     */
    public function assertAttributeContains(string $selector, string $attribute, string|int|float $value): self
    {
        $value = (string) $value;
        $actual = $this->waitingLocator($selector)->getAttribute($attribute);

        expect($actual)->not->toBeNull(sprintf('Expected element [%s] to have attribute [%s] on the page initially with the url [%s], but it was not found.', $selector, $attribute, $this->initialUrl));
        expect(str_contains((string) $actual, $value))->toBeTrue(sprintf('Expected attribute [%s] of element [%s] to contain [%s] on the page initially with the url [%s], but found [%s].', $attribute, $selector, $value, $this->initialUrl, $actual));

        return $this;
    }

    /**
     * Asserts that the attribute does not hold the value as a part of it. Without the attribute,
     * it asserts nothing, as pest-plugin-browser does.
     */
    public function assertAttributeDoesntContain(string $selector, string $attribute, string|int|float $value): self
    {
        $value = (string) $value;
        $actual = $this->waitingLocator($selector)->getAttribute($attribute);

        if ($actual === null) {
            return $this;
        }

        expect(str_contains($actual, $value))->toBeFalse(sprintf('Expected attribute [%s] of element [%s] not to contain [%s] on the page initially with the url [%s], but found [%s].', $attribute, $selector, $value, $this->initialUrl, $actual));

        return $this;
    }

    /**
     * As `assertAttribute()` with `aria-` before the name.
     */
    public function assertAriaAttribute(string $selector, string $attribute, string|int|float $value): self
    {
        return $this->assertAttribute($selector, 'aria-'.$attribute, $value);
    }

    /**
     * As `assertAttribute()` with `data-` before the name.
     */
    public function assertDataAttribute(string $selector, string $attribute, string|int|float $value): self
    {
        return $this->assertAttribute($selector, 'data-'.$attribute, $value);
    }

    /**
     * Asserts the value of the script as `script()` gives it. As in pest-plugin-browser, an
     * expression without a comparison, `return ` or `function` at its start becomes the body of
     * a function, and the message names it so.
     */
    public function assertScript(string $expression, mixed $expected = true): self
    {
        $comparisons = ['===', '!==', '==', '!=', '>', '<', '>=', '<=', '&&', '||'];

        if (! array_any($comparisons, static fn (string $comparison): bool => str_contains($expression, $comparison)) && ! str_starts_with($expression, 'return ') && ! str_starts_with($expression, 'function')) {
            $expression = sprintf('function() { return %s; }', $expression);
        }

        $result = $this->page->evaluate($expression);

        expect($result)->toBe($expected, sprintf('Expected JavaScript expression [%s] to evaluate to %s on the page initially with the url [%s], but got %s.', $expression, $this->scriptValue($expected), $this->initialUrl, $this->scriptValue($result)));

        return $this;
    }

    /**
     * Asserts the path of the current URL; `*` stands for any text.
     */
    public function assertPathIs(string $path): self
    {
        $actual = $this->urlPart(PHP_URL_PATH);

        expect($actual)->toMatch('/^'.$this->wildcard($path).'$/u', sprintf('Actual path [%s] does not equal expected path [%s].', $actual, $path));

        return $this;
    }

    public function assertPathIsNot(string $path): self
    {
        expect($this->urlPart(PHP_URL_PATH))->not->toBe($path, sprintf('Path [%s] should not equal the actual value.', $path));

        return $this;
    }

    /**
     * As in pest-plugin-browser, an empty path fails the `assert()` of PHP when assertions run.
     */
    public function assertPathBeginsWith(string $path): self
    {
        $actual = $this->urlPart(PHP_URL_PATH);

        assert($path !== '', 'Expected path to not be empty.');

        expect($actual)->toStartWith($path, sprintf('Actual path [%s] does not begin with expected path [%s].', $actual, $path));

        return $this;
    }

    /**
     * As in pest-plugin-browser, an empty path fails the `assert()` of PHP when assertions run.
     */
    public function assertPathEndsWith(string $path): self
    {
        $actual = $this->urlPart(PHP_URL_PATH);

        assert($path !== '', 'Expected path to not be empty.');

        expect($actual)->toEndWith($path, sprintf('Actual path [%s] does not end with expected path [%s].', $actual, $path));

        return $this;
    }

    public function assertPathContains(string $path): self
    {
        $actual = $this->urlPart(PHP_URL_PATH);

        expect(str_contains($actual, $path))->toBeTrue(sprintf('Actual path [%s] does not contain the expected string [%s].', $actual, $path));

        return $this;
    }

    /**
     * Asserts the path of the named route with its parameters, as `assertPathIs()` does. Without
     * the `route()` of Laravel, it throws as 5.3.0 does.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function assertRoute(string $route, array $parameters = []): self
    {
        $path = function_exists('route') ? route($route, $parameters, false) : throw new RuntimeException('The [route] function is not available. Ensure you are using a framework that provides this function.');

        return $this->assertPathIs($path);
    }

    /**
     * Asserts the URL without its query string and its fragment, and without `/` at its end. A
     * value that starts with `/` asserts the path. `*` stands for any text.
     */
    public function assertUrlIs(string $url): self
    {
        $pattern = '/^'.$this->wildcard($url).'$/u';
        $segments = parse_url($this->page->url()) ?: [];

        if (str_starts_with($url, '/')) {
            $actual = $segments['path'] ?? '';

            expect($actual)->toMatch($pattern, sprintf('Actual path [%s] does not equal expected path [%s].', $actual, $url));

            return $this;
        }

        $port = isset($segments['port']) ? ':'.$segments['port'] : '';
        $actual = mb_rtrim(($segments['scheme'] ?? '').'://'.($segments['host'] ?? '').$port.($segments['path'] ?? ''), '/');

        expect($actual)->toMatch($pattern, sprintf('Actual URL [%s] does not equal expected URL [%s].', $actual, $url));

        return $this;
    }

    /**
     * Asserts the scheme; `*` stands for any text. As in pest-plugin-browser, the message names
     * the pattern.
     */
    public function assertSchemeIs(string $scheme): self
    {
        $pattern = $this->wildcard($scheme);
        $actual = $this->urlPart(PHP_URL_SCHEME);

        expect($actual)->toMatch('/^'.$pattern.'$/u', sprintf('Actual scheme [%s] does not equal expected scheme [%s].', $actual, $pattern));

        return $this;
    }

    public function assertSchemeIsNot(string $scheme): self
    {
        expect($this->urlPart(PHP_URL_SCHEME))->not->toBe($scheme, sprintf('Scheme [%s] should not equal the actual value.', $scheme));

        return $this;
    }

    /**
     * Asserts the host; `*` stands for any text. As in pest-plugin-browser, the message names the
     * pattern.
     */
    public function assertHostIs(string $host): self
    {
        $pattern = $this->wildcard($host);
        $actual = $this->urlPart(PHP_URL_HOST);

        expect($actual)->toMatch('/^'.$pattern.'$/u', sprintf('Actual host [%s] does not equal expected host [%s].', $actual, $pattern));

        return $this;
    }

    public function assertHostIsNot(string $host): self
    {
        expect($this->urlPart(PHP_URL_HOST))->not->toBe($host, sprintf('Host [%s] should not equal the actual value.', $host));

        return $this;
    }

    /**
     * Asserts the port, which is `80` when the URL has none, also for `https`, as in
     * pest-plugin-browser; `*` stands for any text, and the message names the pattern.
     */
    public function assertPortIs(string $port): self
    {
        $pattern = $this->wildcard($port);
        $actual = $this->urlPart(PHP_URL_PORT, '80');

        // As in pest-plugin-browser: one assertion counts, and a failure has no comparison.
        expect(true)->toBeTrue();

        if (preg_match('/^'.$pattern.'$/u', $actual) !== 1) {
            throw new ExpectationFailedException(sprintf('Actual port [%s] does not equal expected port [%s].', $actual, $pattern));
        }

        return $this;
    }

    public function assertPortIsNot(string $port): self
    {
        expect($this->urlPart(PHP_URL_PORT, '80'))->not->toBe($port, sprintf('Port [%s] should not equal the actual value.', $port));

        return $this;
    }

    /**
     * Asserts the fragment; `*` stands for any text.
     */
    public function assertFragmentIs(string $fragment): self
    {
        $actual = $this->urlPart(PHP_URL_FRAGMENT);

        expect($actual)->toMatch('/^'.$this->wildcard($fragment).'$/u', sprintf('Actual fragment [%s] does not equal expected fragment [%s].', $actual, $fragment));

        return $this;
    }

    public function assertFragmentIsNot(string $fragment): self
    {
        expect($this->urlPart(PHP_URL_FRAGMENT))->not->toBe($fragment, sprintf('Fragment [%s] should not equal the actual value.', $fragment));

        return $this;
    }

    /**
     * As in pest-plugin-browser, an empty fragment fails the `assert()` of PHP when assertions
     * run.
     */
    public function assertFragmentBeginsWith(string $fragment): self
    {
        $actual = $this->urlPart(PHP_URL_FRAGMENT);

        assert($fragment !== '', 'Expected fragment to not be empty.');

        expect($actual)->toStartWith($fragment, sprintf('Actual fragment [%s] does not begin with expected fragment [%s].', $actual, $fragment));

        return $this;
    }

    /**
     * Asserts that the query string has the parameter, and with a value, that it has this value.
     * The names and values are read by `parse_str()`, as in pest-plugin-browser: `a[]=1` is an
     * array, which no value matches, and `.` or a space in a name becomes `_`.
     */
    public function assertQueryStringHas(string $name, ?string $value = null): self
    {
        $url = $this->page->url();
        $query = parse_url($url, PHP_URL_QUERY);

        expect(is_string($query))->toBeTrue(sprintf('Did not see expected query string in [%s].', $url));
        parse_str((string) $query, $parameters);
        expect(isset($parameters[$name]))->toBeTrue(sprintf('Did not see expected query string parameter [%s] in [%s].', $name, $url));

        if ($value === null) {
            return $this;
        }

        $actual = $parameters[$name];
        $shown = is_array($actual) ? implode(',', array_map(static fn (mixed $item): string => is_string($item) ? $item : 'Array', $actual)) : $actual;

        expect($actual)->toBe($value, sprintf('Query string parameter [%s] had value [%s], but expected [%s].', $name, $shown, $value));

        return $this;
    }

    /**
     * Asserts that the query string lacks the parameter, as `parse_str()` reads it. A URL without
     * a query string passes.
     */
    public function assertQueryStringMissing(string $name): self
    {
        $url = $this->page->url();
        $query = parse_url($url, PHP_URL_QUERY);

        if (! is_string($query)) {
            expect(true)->toBeTrue();

            return $this;
        }

        parse_str($query, $parameters);

        expect(! isset($parameters[$name]))->toBeTrue(sprintf('Found unexpected query string parameter [%s] in [%s].', $name, $url));

        return $this;
    }

    /**
     * Asserts the title of the page, as `document.title` gives it.
     */
    public function assertTitle(string|int|float $title): self
    {
        $title = (string) $title;
        $actual = $this->page->title();

        expect($actual)->toBe($title, sprintf("Expected page title to be '[%s]' but found '[%s]' on the page initially with the url [%s].", $title, $actual, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that the title of the page holds the text, case-sensitively.
     */
    public function assertTitleContains(string|int|float $title): self
    {
        $title = (string) $title;
        $actual = $this->page->title();

        expect(str_contains($actual, $title))->toBeTrue(sprintf("Expected page title to contain '[%s]' but found '[%s]' on the page initially with the url [%s].", $title, $actual, $this->initialUrl));

        return $this;
    }

    /**
     * The value of the field, or of the field of its label, as pest-plugin-browser reads it.
     */
    public function value(string $selector): string
    {
        return $this->waitingLocator($selector)->inputValue();
    }

    /**
     * The text of the element and of each node in it, hidden or not, as `textContent` gives it.
     */
    public function text(string $selector): ?string
    {
        return $this->waitingLocator($selector)->textContent();
    }

    /**
     * The attribute of the element, or null without it.
     */
    public function attribute(string $selector, string $attribute): ?string
    {
        return $this->waitingLocator($selector)->getAttribute($attribute);
    }

    public function assertValue(string $field, string|int|float $value): self
    {
        $value = (string) $value;
        $actual = $this->waitingLocator($field)->inputValue();

        expect($actual)->toBe($value, sprintf('Expected element [%s] to have value [%s] on the page initially with the url [%s], but found [%s].', $field, $value, $this->initialUrl, $actual));

        return $this;
    }

    public function assertValueIsNot(string $selector, string|int|float $value): self
    {
        $value = (string) $value;
        $actual = $this->waitingLocator($selector)->inputValue();

        expect($actual)->not->toBe($value, sprintf('Expected element [%s] not to have value [%s] on the page initially with the url [%s], but it did.', $selector, $value, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that the checkbox, of the value if one is given, is checked.
     */
    public function assertChecked(string $field, string|int|float|null $value = null): self
    {
        $value = $value === null ? null : (string) $value;

        expect($this->waitingLocator($field, $value)->isChecked())->toBeTrue(sprintf('Expected checkbox [%s]%s to be checked on the page initially with the url [%s], but it was not.', $field, $this->withValue($value), $this->initialUrl));

        return $this;
    }

    public function assertNotChecked(string $field, string|int|float|null $value = null): self
    {
        $value = $value === null ? null : (string) $value;

        expect($this->waitingLocator($field, $value)->isChecked())->toBeFalse(sprintf('Expected checkbox [%s]%s not to be checked on the page initially with the url [%s], but it was.', $field, $this->withValue($value), $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that the checkbox is not checked, then that it is `indeterminate`, as
     * pest-plugin-browser does.
     */
    public function assertIndeterminate(string $field, string|int|float|null $value = null): self
    {
        $value = $value === null ? null : (string) $value;

        $this->assertNotChecked($field, $value);

        expect($this->waitingLocator($field, $value)->isIndeterminate())->toBeTrue(sprintf('Expected checkbox [%s]%s to be in indeterminate state on the page initially with the url [%s], but it was not.', $field, $this->withValue($value), $this->initialUrl));

        return $this;
    }

    public function assertRadioSelected(string $field, string|int|float $value): self
    {
        $value = (string) $value;

        expect($this->waitingLocator($field, $value)->isChecked())->toBeTrue(sprintf('Expected radio button [%s] with value [%s] to be selected on the page initially with the url [%s], but it was not.', $field, $value, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that the radio of the value is not selected, or without a value, that no radio of
     * the group is.
     */
    public function assertRadioNotSelected(string $field, string|int|float|null $value = null): self
    {
        if ($value !== null) {
            $value = (string) $value;

            expect($this->waitingLocator($field, $value)->isChecked())->toBeFalse(sprintf('Expected radio button [%s] with value [%s] not to be selected on the page initially with the url [%s], but it was.', $field, $value, $this->initialUrl));

            return $this;
        }

        expect($this->guessLocator($field)->isAnyChecked())->toBeFalse(sprintf('Expected no radio buttons in group [%s] to be selected on the page initially with the url [%s], but at least one was selected.', $field, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts the value of the select, as `value()` reads it.
     */
    public function assertSelected(string $field, string|int|float $value): self
    {
        $value = (string) $value;
        $actual = $this->waitingLocator($field)->inputValue();

        expect($actual)->toBe($value, sprintf('Expected dropdown [%s] to have value [%s] selected on the page initially with the url [%s], but found [%s].', $field, $value, $this->initialUrl, $actual));

        return $this;
    }

    public function assertNotSelected(string $field, string|int|float $value): self
    {
        $value = (string) $value;
        $actual = $this->waitingLocator($field)->inputValue();

        expect($actual)->not->toBe($value, sprintf('Expected dropdown [%s] not to have value [%s] selected on the page initially with the url [%s], but it was.', $field, $value, $this->initialUrl));

        return $this;
    }

    public function assertEnabled(string $field): self
    {
        expect($this->waitingLocator($field)->isEnabled())->toBeTrue(sprintf('Expected field [%s] to be enabled on the page initially with the url [%s], but it was disabled.', $field, $this->initialUrl));

        return $this;
    }

    public function assertDisabled(string $field): self
    {
        expect($this->waitingLocator($field)->isDisabled())->toBeTrue(sprintf('Expected field [%s] to be disabled on the page initially with the url [%s], but it was enabled.', $field, $this->initialUrl));

        return $this;
    }

    public function assertButtonEnabled(string $button): self
    {
        expect($this->waitingLocator($button)->isEnabled())->toBeTrue(sprintf('Expected button [%s] to be enabled on the page initially with the url [%s], but it was disabled.', $button, $this->initialUrl));

        return $this;
    }

    public function assertButtonDisabled(string $button): self
    {
        expect($this->waitingLocator($button)->isDisabled())->toBeTrue(sprintf('Expected button [%s] to be disabled on the page initially with the url [%s], but it was enabled.', $button, $this->initialUrl));

        return $this;
    }

    /**
     * Asserts that an element of the selector has the focus of its document or shadow root, at
     * once.
     */
    public function assertFocused(string $selector): self
    {
        expect($this->guessLocator($selector)->isAnyFocused())->toBeTrue(sprintf('Expected element [%s] to be focused on the page [%s], but it was not.', $selector, $this->initialUrl));

        return $this;
    }

    public function assertNotFocused(string $selector): self
    {
        expect(! $this->guessLocator($selector)->isAnyFocused())->toBeTrue(sprintf('Expected element [%s] not to be focused on the page [%s], but it was.', $selector, $this->initialUrl));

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

    /**
     * Saves a PNG of the element in device pixels once it is visible, named after the test if no
     * name is given. A selector without a match fails at once.
     */
    public function screenshotElement(string $selector, ?string $filename = null): self
    {
        $this->page->screenshotElement($selector, $filename ?? Screenshot::name());

        return $this;
    }

    /**
     * Prepares the page as pest-plugin-browser does, then asserts that its picture matches the
     * snapshot of Pest as Playwright compares two pictures. The first picture becomes the snapshot.
     * A failure writes the diff view; `$openDiff`, by default `--diff`, opens it.
     */
    public function assertScreenshotMatches(bool $fullPage = true, ?bool $openDiff = null): self
    {
        $this->page->addStyleTag(self::SCREENSHOT_STYLE);
        $this->page->waitForLoadState('networkidle');
        $this->page->waitForReadyState();
        $this->page->wait(0.1);

        $picture = $this->page->picture($fullPage);

        // Pest fails a missing snapshot under CI with `Assert::fail()`, which this lets through.
        try {
            expect($picture)->toMatchSnapshot();
        } catch (ExpectationFailedException) {
            [$path, $snapshot] = TestSuite::getInstance()->snapshots->get();
            $this->page->expectScreenshot(
                $fullPage,
                (string) base64_decode($snapshot, true),
                pathinfo($path, PATHINFO_FILENAME),
                $openDiff ?? Playwright::shouldShowDiffOnScreenshotAssertions(),
            );
        }

        return $this;
    }

    /**
     * The part of the current URL as `parse_url()` gives it, or the default without it.
     */
    private function urlPart(int $component, string $default = ''): string
    {
        $part = parse_url($this->page->url(), $component);

        return is_string($part) || is_int($part) ? (string) $part : $default;
    }

    /**
     * The value as a pattern of a regular expression with `/` as delimiter, in which `*` stands
     * for any text, as pest-plugin-browser builds it.
     */
    private function wildcard(string $value): string
    {
        return str_replace('\*', '.*', preg_quote($value, '/'));
    }

    /**
     * The part of a message that names the value of a checkbox, as pest-plugin-browser writes it.
     */
    private function withValue(?string $value): string
    {
        return $value === null ? '' : sprintf(' with value [%s]', $value);
    }

    /**
     * A value in the message of `assertScript()`, as pest-plugin-browser writes it: a string in
     * quotes, a scalar as PHP casts it, null as nothing, and the type of anything else.
     */
    private function scriptValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => sprintf("'%s'", $value),
            is_scalar($value) => (string) $value,
            $value === null => '',
            default => gettype($value),
        };
    }

    /**
     * The guess of pest-plugin-browser, made once: for a call that `AwaitableWebpage` makes once,
     * such as `click()`, `keys()` or `typeSlowly()`, and for an assertion that reads at once, which
     * it repeats with a guess of its own.
     */
    private function guessLocator(string $selector): Locator
    {
        return new GuessLocator($this->page)->for($selector);
    }

    /**
     * The guess of pest-plugin-browser, made again at each check of the wait: for an action that
     * `AwaitableWebpage` repeats, such as `fill()`, `check()` or `attach()`, and for a read of a
     * value or a state that waits, such as `value()` or `assertChecked()`, as each attempt of the
     * original guesses again.
     */
    private function waitingLocator(string $selector, ?string $value = null): Locator
    {
        return new GuessLocator($this->page)->forRepeated($selector, $value);
    }
}
