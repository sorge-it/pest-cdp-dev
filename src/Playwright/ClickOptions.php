<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the checks of the validator in PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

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
    ) {}

    /**
     * The options of the array. The first wrong value fails with the message of the validator of
     * Playwright, before any event.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function from(array $options): self
    {
        $selector = self::optional($options, 'selector', self::string(...));
        $strict = self::optional($options, 'strict', self::boolean(...));
        $force = self::optional($options, 'force', self::boolean(...));
        $scroll = self::optional($options, 'scroll', static fn (mixed $value, string $path): string => self::enum($value, $path, ['auto', 'none']));
        self::optional($options, 'noWaitAfter', self::boolean(...));
        $modifiers = self::optional($options, 'modifiers', self::modifiers(...));
        $position = self::optional($options, 'position', self::position(...));
        $delay = self::optional($options, 'delay', self::float(...));
        $button = self::optional($options, 'button', static fn (mixed $value, string $path): string => self::enum($value, $path, ['left', 'right', 'middle']));
        $clickCount = self::optional($options, 'clickCount', self::integer(...));
        $trial = self::optional($options, 'trial', self::boolean(...));
        $steps = self::optional($options, 'steps', self::integer(...));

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
     * The value of the key through its check, or null without the key: JSON leaves it out, and the
     * validator reads `undefined`.
     *
     * @template T
     *
     * @param  array<array-key, mixed>  $options
     * @param  callable(mixed, string): T  $check
     * @return T|null
     */
    private static function optional(array $options, string $key, callable $check): mixed
    {
        return array_key_exists($key, $options) ? $check($options[$key], $key) : null;
    }

    private static function string(mixed $value, string $path): string
    {
        return is_string($value) ? $value : throw self::invalid(sprintf('%s: expected string, got %s', $path, self::type($value)));
    }

    private static function boolean(mixed $value, string $path): bool
    {
        return is_bool($value) ? $value : throw self::invalid(sprintf('%s: expected boolean, got %s', $path, self::type($value)));
    }

    private static function float(mixed $value, string $path): float
    {
        return is_int($value) || is_float($value) ? (float) self::finite($value, $path) : throw self::invalid(sprintf('%s: expected float, got %s', $path, self::type($value)));
    }

    private static function integer(mixed $value, string $path): int
    {
        if (! is_int($value) && ! is_float($value)) {
            throw self::invalid(sprintf('%s: expected integer, got %s', $path, self::type($value)));
        }

        $value = self::finite($value, $path);

        // JSON carries 2.0 as a number that is an integer.
        return is_int($value) || floor($value) === $value ? (int) $value : throw self::invalid(sprintf('%s: expected integer, got float %s', $path, $value));
    }

    /**
     * @param  list<string>  $values
     */
    private static function enum(mixed $value, string $path, array $values): string
    {
        return is_string($value) && in_array($value, $values, true) ? $value : throw self::invalid(sprintf('%s: expected one of (%s)', $path, implode('|', $values)));
    }

    /**
     * @return list<string>
     */
    private static function modifiers(mixed $value, string $path): array
    {
        // An array with keys of its own is an object in JSON.
        if (! is_array($value) || ! array_is_list($value)) {
            throw self::invalid(sprintf('%s: expected array, got %s', $path, self::type($value)));
        }

        return array_map(static fn (mixed $modifier, int $index): string => self::enum($modifier, sprintf('%s[%d]', $path, $index), self::MODIFIERS), $value, array_keys($value));
    }

    /**
     * As the type `Point` of Playwright: an object with the floats `x` and `y`. A list is an array
     * of JavaScript, which has no `x`.
     *
     * @return array{x: float, y: float}
     */
    private static function position(mixed $value, string $path): array
    {
        if (! is_array($value)) {
            throw self::invalid(sprintf('%s: expected object, got %s', $path, $value === null ? 'null' : self::type($value)));
        }

        $coordinate = static fn (string $key): float => array_key_exists($key, $value) ? self::float($value[$key], $path.'.'.$key) : throw self::invalid(sprintf('%s.%s: expected float, got undefined', $path, $key));

        return ['x' => $coordinate('x'), 'y' => $coordinate('y')];
    }

    /**
     * `json_encode()` of 5.3.0 cannot send NaN or an infinity.
     */
    private static function finite(int|float $value, string $path): int|float
    {
        return is_int($value) || is_finite($value) ? $value : throw self::invalid(sprintf('%s: expected a finite number, got %s', $path, is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF')));
    }

    /**
     * The type of the value as JavaScript names it after JSON: an array and null are objects.
     */
    private static function type(mixed $value): string
    {
        return match (true) {
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_bool($value) => 'boolean',
            default => 'object',
        };
    }

    private static function invalid(string $message): BrowserException
    {
        return new BrowserException($message);
    }
}
