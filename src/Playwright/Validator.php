<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the checks of the validator in PHP, on the values that JSON carries; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use stdClass;

/**
 * The checks of the protocol validator of Playwright 1.65.1, with its messages, on a value as
 * `json_encode()` of 5.3.0 sends it: an array with keys of its own is an object, a list an array.
 * Each check names the path of the value, such as `cookies[0].sameSite`.
 *
 * @internal
 */
final class Validator
{
    /**
     * The value of the key through its check, or null without the key: JSON leaves it out, and the
     * validator reads `undefined`.
     *
     * @template T
     *
     * @param  array<array-key, mixed>  $object
     * @param  string  $path  the path of the object; empty for the parameters themselves
     * @param  callable(mixed, string): T  $check
     * @return T|null
     */
    public static function optional(array $object, string $key, string $path, callable $check): mixed
    {
        return array_key_exists($key, $object) ? $check($object[$key], self::path($path, $key)) : null;
    }

    /**
     * The value of the key through its check; without the key it fails, as the validator fails on
     * `undefined`.
     *
     * @template T
     *
     * @param  array<array-key, mixed>  $object
     * @param  string  $expected  the type the check names, such as `float`
     * @param  callable(mixed, string): T  $check
     * @return T
     */
    public static function required(array $object, string $key, string $path, string $expected, callable $check): mixed
    {
        return array_key_exists($key, $object)
            ? $check($object[$key], self::path($path, $key))
            : throw self::invalid(sprintf('%s: expected %s, got undefined', self::path($path, $key), $expected));
    }

    /**
     * The timeout of the options in milliseconds, as the client of 5.3.0 reads it: null for one that
     * is no number.
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function timeout(array $options): ?int
    {
        return is_numeric($options['timeout'] ?? null) ? (int) $options['timeout'] : null;
    }

    public static function string(mixed $value, string $path): string
    {
        return is_string($value) ? $value : throw self::invalid(sprintf('%s: expected string, got %s', $path, self::type($value)));
    }

    /** A buffer, which the protocol carries in base64. */
    public static function binary(mixed $value, string $path): string
    {
        return is_string($value) ? $value : throw self::invalid(sprintf('%s: expected base64-encoded buffer, got %s', $path, self::type($value)));
    }

    public static function boolean(mixed $value, string $path): bool
    {
        return is_bool($value) ? $value : throw self::invalid(sprintf('%s: expected boolean, got %s', $path, self::type($value)));
    }

    public static function float(mixed $value, string $path): float
    {
        return is_int($value) || is_float($value) ? (float) self::finite($value, $path) : throw self::invalid(sprintf('%s: expected float, got %s', $path, self::type($value)));
    }

    public static function integer(mixed $value, string $path): int
    {
        if (! is_int($value) && ! is_float($value)) {
            throw self::invalid(sprintf('%s: expected integer, got %s', $path, self::type($value)));
        }

        $value = self::finite($value, $path);

        // JSON carries 2.0 as a number that is an integer.
        return is_int($value) || floor($value) === $value ? (int) $value : throw self::invalid(sprintf('%s: expected integer, got float %s', $path, $value));
    }

    /** @param  list<string>  $values */
    public static function enum(mixed $value, string $path, array $values): string
    {
        return is_string($value) && in_array($value, $values, true) ? $value : throw self::invalid(sprintf('%s: expected one of (%s)', $path, implode('|', $values)));
    }

    /**
     * Each item through its check, with its index in the path.
     *
     * @template T
     *
     * @param  callable(mixed, string): T  $item
     * @return list<T>
     */
    public static function array(mixed $value, string $path, callable $item): array
    {
        // An array with keys of its own is an object in JSON.
        if (! is_array($value) || ! array_is_list($value)) {
            throw self::invalid(sprintf('%s: expected array, got %s', $path, self::type($value)));
        }

        return array_map(static fn (mixed $entry, int $index): mixed => $item($entry, sprintf('%s[%d]', $path, $index)), $value, array_keys($value));
    }

    /**
     * An object, whose keys the caller checks. A list is an array of JavaScript, which is an
     * object too.
     *
     * @return array<array-key, mixed>
     */
    public static function object(mixed $value, string $path): array
    {
        $value = $value instanceof stdClass ? get_object_vars($value) : $value;

        if (! is_array($value)) {
            throw self::invalid(sprintf('%s: expected object, got %s', $path, $value === null ? 'null' : self::type($value)));
        }

        return $value;
    }

    /**
     * As the type `Point` of Playwright: an object with the floats `x` and `y`. A list is an array
     * of JavaScript, which has no `x`.
     *
     * @return array{x: float, y: float}
     */
    public static function point(mixed $value, string $path): array
    {
        $point = self::object($value, $path);

        return [
            'x' => self::required($point, 'x', $path, 'float', self::float(...)),
            'y' => self::required($point, 'y', $path, 'float', self::float(...)),
        ];
    }

    /**
     * As the type `Rect` of Playwright: an object with the floats `x`, `y`, `width` and `height`.
     *
     * @return array{x: float, y: float, width: float, height: float}
     */
    public static function rect(mixed $value, string $path): array
    {
        $rect = self::object($value, $path);

        return [
            ...self::point($rect, $path),
            'width' => self::required($rect, 'width', $path, 'float', self::float(...)),
            'height' => self::required($rect, 'height', $path, 'float', self::float(...)),
        ];
    }

    private static function path(string $path, string $key): string
    {
        return $path === '' ? $key : $path.'.'.$key;
    }

    /** `json_encode()` of 5.3.0 cannot send NaN or an infinity. */
    private static function finite(int|float $value, string $path): int|float
    {
        return is_int($value) || is_finite($value) ? $value : throw self::invalid(sprintf('%s: expected a finite number, got %s', $path, is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF')));
    }

    /** The type of the value as JavaScript names it after JSON: an array and null are objects. */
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
