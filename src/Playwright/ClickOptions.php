<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the schema of the options of a click in PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The options of `click()` and `press()` of 5.3.0, checked as the validator of `Frame.click` in
 * Playwright 1.65.1 checks them: each key in its order, any other key dropped. `timeout` is read as
 * the client of 5.3.0 reads it.
 *
 * @internal
 */
final readonly class ClickOptions
{
    /**
     * The modifiers that `modifiers` takes.
     */
    public const array MODIFIERS = ['Alt', 'Control', 'ControlOrMeta', 'Meta', 'Shift'];

    /**
     * @param  list<string>|null  $modifiers  held down for the click, the others let go
     * @param  array{x: float, y: float}|null  $position  from the top left corner of the padding box
     * @param  int|null  $steps  the moves of the mouse to the point; null for one
     * @param  string|null  $selector  in place of the selector of the locator
     * @param  bool|null  $strict  in place of the strictness of the locator
     * @param  int|null  $timeout  milliseconds for the whole click; null for the timeout of `Playwright`
     * @param  bool  $noWaitAfter  true for a click that does not wait for a navigation that it starts
     */
    public function __construct(
        public string $button = 'left',
        public int $clickCount = 1,
        public float $delay = 0.0,
        public ?array $modifiers = null,
        public ?array $position = null,
        public bool $force = false,
        public bool $trial = false,
        public bool $scroll = true,
        public ?int $steps = null,
        public ?string $selector = null,
        public ?bool $strict = null,
        public ?int $timeout = null,
        public bool $noWaitAfter = false,
    ) {}

    /**
     * The options of the array. The first wrong value fails with the message of the validator of
     * Playwright, before any event.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function from(array $options): self
    {
        $selector = Validator::optional($options, 'selector', '', Validator::string(...));
        $strict = Validator::optional($options, 'strict', '', Validator::boolean(...));
        $force = Validator::optional($options, 'force', '', Validator::boolean(...));
        $scroll = Validator::optional($options, 'scroll', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['auto', 'none']));
        $noWaitAfter = Validator::optional($options, 'noWaitAfter', '', Validator::boolean(...));
        $modifiers = Validator::optional($options, 'modifiers', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, static fn (mixed $modifier, string $at): string => Validator::enum($modifier, $at, self::MODIFIERS)));
        $position = Validator::optional($options, 'position', '', self::position(...));
        $delay = Validator::optional($options, 'delay', '', Validator::float(...));
        $button = Validator::optional($options, 'button', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['left', 'right', 'middle']));
        $clickCount = Validator::optional($options, 'clickCount', '', Validator::integer(...));
        $trial = Validator::optional($options, 'trial', '', Validator::boolean(...));
        $steps = Validator::optional($options, 'steps', '', Validator::integer(...));

        return new self(
            button: $button ?? 'left',
            clickCount: $clickCount ?? 1,
            delay: $delay ?? 0.0,
            modifiers: $modifiers,
            position: $position,
            force: $force ?? false,
            trial: $trial ?? false,
            scroll: $scroll !== 'none',
            steps: $steps,
            selector: $selector,
            strict: $strict,
            timeout: is_numeric($options['timeout'] ?? null) ? (int) $options['timeout'] : null,
            noWaitAfter: $noWaitAfter ?? false,
        );
    }

    /**
     * What the check before the click needs: the point, and which checks it skips.
     *
     * @return array{position: array{x: float, y: float}|null, force: bool, scroll: bool, trial: bool}
     */
    public function point(): array
    {
        return ['position' => $this->position, 'force' => $this->force, 'scroll' => $this->scroll, 'trial' => $this->trial];
    }

    /**
     * The options that differ from their default, as the parameters of the call in the trace.
     *
     * @return array<string, mixed>
     */
    public function params(): array
    {
        return array_filter([
            'button' => $this->button === 'left' ? null : $this->button,
            'clickCount' => $this->clickCount === 1 ? null : $this->clickCount,
            'delay' => $this->delay > 0 ? $this->delay : null,
            'modifiers' => $this->modifiers === [] ? null : $this->modifiers,
            'position' => $this->position,
            'force' => $this->force ?: null,
            'noWaitAfter' => $this->noWaitAfter ?: null,
            'trial' => $this->trial ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * As the type `Point` of Playwright: an object with the floats `x` and `y`. A list is an array
     * of JavaScript, which has no `x`.
     *
     * @return array{x: float, y: float}
     */
    private static function position(mixed $value, string $path): array
    {
        $point = Validator::object($value, $path);

        return [
            'x' => Validator::required($point, 'x', $path, 'float', Validator::float(...)),
            'y' => Validator::required($point, 'y', $path, 'float', Validator::float(...)),
        ];
    }
}
