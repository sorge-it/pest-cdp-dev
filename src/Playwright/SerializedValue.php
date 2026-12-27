<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the checks of the validator in PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The type `SerializedValue` of the protocol of Playwright: a value of JavaScript that JSON cannot
 * carry as it is, such as `undefined`, a date or an object that holds itself. `inspect.js` makes the
 * value of it.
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
