<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the checks of the validator in PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The type `SerializedValue` of the protocol of Playwright: a value of JavaScript that JSON cannot
 * carry as it is, such as `undefined`, a date or an object that holds itself. `REVIVE` of
 * `JavaScriptSerializer` makes the value of it.
 *
 * @internal
 */
final class SerializedValue
{
    private const array TYPED_ARRAYS = ['i8', 'ui8', 'ui8c', 'i16', 'ui16', 'i32', 'ui32', 'f32', 'f64', 'bi64', 'bui64'];

    /**
     * The keys of the value that the scheme has, checked in its order.
     *
     * @return array<string, mixed>
     */
    public static function check(mixed $value, string $path): array
    {
        $object = Validator::object($value, $path);
        $string = Validator::string(...);
        $integer = Validator::integer(...);
        $enum = static fn (string ...$values): callable => static fn (mixed $entry, string $at): string => Validator::enum($entry, $at, array_values($values));
        $scheme = [
            'n' => Validator::float(...),
            'b' => Validator::boolean(...),
            's' => $string,
            'v' => $enum('null', 'undefined', 'NaN', 'Infinity', '-Infinity', '-0'),
            'd' => $string,
            'u' => $string,
            'bi' => $string,
            'ta' => self::fields(['b' => ['base64-encoded buffer', Validator::binary(...)], 'k' => [null, $enum(...self::TYPED_ARRAYS)]]),
            'e' => self::fields(['m' => ['string', $string], 'n' => ['string', $string], 's' => ['string', $string]]),
            'r' => self::fields(['p' => ['string', $string], 'f' => ['string', $string]]),
            'a' => static fn (mixed $list, string $at): array => Validator::array($list, $at, self::check(...)),
            'o' => static fn (mixed $list, string $at): array => Validator::array($list, $at, self::fields(['k' => ['string', $string], 'v' => ['object', self::check(...)]])),
            'h' => $integer,
            'fn' => $string,
            'id' => $integer,
            'ref' => $integer,
        ];
        $checked = [];

        foreach ($scheme as $key => $check) {
            if (array_key_exists($key, $object)) {
                $checked[$key] = Validator::optional($object, $key, $path, $check);
            }
        }

        return $checked;
    }

    /**
     * The `SerializedArgument` that the value holds, whose value may name a handle by its index.
     *
     * @param  Closure(mixed, string, string): object  $reference  finds the object that a value names
     * @return array{array<string, mixed>, list<Handle>} its value and its handles
     */
    public static function argument(mixed $value, string $path, Closure $reference): array
    {
        $argument = Validator::object($value, $path);

        return [
            Validator::required($argument, 'value', $path, 'object', self::check(...)),
            Validator::required($argument, 'handles', $path, 'array', static fn (mixed $handles, string $at): array => Validator::array($handles, $at, static function (mixed $handle, string $here) use ($reference): Handle {
                $handle = $reference($handle, $here, '*');

                return $handle instanceof Handle ? $handle : throw new BrowserException(sprintf('%s: expected JSHandle', $here));
            })),
        ];
    }

    /**
     * The value that `JavaScriptSerializer::SERIALIZE` gave: a node, a document or a window comes as
     * a text, as `serializeValue()` of Playwright writes it.
     *
     * @return array<array-key, mixed>
     */
    public static function fromPage(mixed $value): array
    {
        $value = is_array($value) ? $value : ['s' => $value];

        if (is_array($value['a'] ?? null)) {
            $value['a'] = array_map(self::fromPage(...), $value['a']);
        }

        if (is_array($value['o'] ?? null)) {
            $value['o'] = array_map(static fn (mixed $entry): array => is_array($entry) ? [...$entry, 'v' => self::fromPage($entry['v'] ?? null)] : [], $value['o']);
        }

        return $value;
    }

    /**
     * The check of an object that needs each field.
     *
     * @param  array<string, array{?string, callable(mixed, string): mixed}>  $fields  what the message for a missing field expects, null for the message of the check, and the check
     * @return callable(mixed, string): array<string, mixed>
     */
    private static function fields(array $fields): callable
    {
        return static function (mixed $value, string $path) use ($fields): array {
            $object = Validator::object($value, $path);
            $checked = [];

            foreach ($fields as $key => [$expected, $check]) {
                $checked[$key] = $expected === null
                    ? $check($object[$key] ?? null, $path.'.'.$key)
                    : Validator::required($object, $key, $path, $expected, $check);
            }

            return $checked;
        };
    }
}
