<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: translated from TypeScript and shortened; sources in THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Support;

use DateTimeImmutable;

/**
 * The values of `script()` as pest-plugin-browser gives them: the page serializes a value as
 * Playwright does, and `parse()` reads it as `JavaScriptSerializer::parseValue()` of 4.3.1.
 *
 * @internal
 */
final class JavaScriptSerializer
{
    /**
     * A function of the page that gives a value as JSON in the format of `serializeAsCallArgument()`
     * of Playwright 1.59: a window, document or node as a `ref:` string, an object without own keys
     * through its `toJSON()`.
     */
    public const string SERIALIZE = <<<'JS_WRAP'
    (() => {
        const typedArrays = {
            i8: Int8Array, ui8: Uint8Array, ui8c: Uint8ClampedArray, i16: Int16Array, ui16: Uint16Array,
            i32: Int32Array, ui32: Uint32Array, f32: Float32Array, f64: Float64Array,
            bi64: BigInt64Array, bui64: BigUint64Array,
        };
        const base64 = (array) => {
            const bytes = new Uint8Array(array.buffer, array.byteOffset, array.byteLength);
            let binary = '';
            for (const byte of bytes) binary += String.fromCharCode(byte);
            return btoa(binary);
        };
        // The page can have a global of the same name, and a value of an `iframe` has classes of its own.
        const isA = (value, name) => {
            try {
                return value instanceof globalThis[name] || Object.prototype.toString.call(value) === `[object ${name}]`;
            } catch {
                return false;
            }
        };
        const isError = (value) => {
            try {
                return value instanceof Error || Object.getPrototypeOf(value)?.name === 'Error';
            } catch {
                return false;
            }
        };
        const serialize = (value, visited) => {
            if (value && typeof value === 'object') {
                for (const name of ['Window', 'Document', 'Node']) {
                    if (typeof globalThis[name] === 'function' && value instanceof globalThis[name]) return `ref: <${name}>`;
                }
            }
            return inner(value, visited);
        };
        const inner = (value, visited) => {
            if (value === undefined) return { v: 'undefined' };
            if (value === null) return { v: 'null' };
            if (typeof value === 'number') {
                if (Number.isNaN(value)) return { v: 'NaN' };
                if (value === Infinity) return { v: 'Infinity' };
                if (value === -Infinity) return { v: '-Infinity' };
                if (Object.is(value, -0)) return { v: '-0' };
                return { n: value };
            }
            if (typeof value === 'boolean') return { b: value };
            if (typeof value === 'string') return { s: value };
            if (typeof value === 'bigint') return { bi: value.toString() };
            if (typeof value === 'function' || typeof value === 'symbol') return { v: 'undefined' };
            if (isError(value)) return { e: { n: value.name, m: value.message, s: value.stack } };
            if (isA(value, 'Date')) return { d: value.toJSON() };
            if (isA(value, 'URL')) return { u: value.toJSON() };
            if (isA(value, 'RegExp')) return { r: { p: value.source, f: value.flags } };
            for (const [k, type] of Object.entries(typedArrays)) {
                if (isA(value, type.name)) return { ta: { b: base64(value), k } };
            }
            if (visited.has(value)) return { ref: visited.get(value) };
            const id = visited.size + 1;
            visited.set(value, id);
            if (Array.isArray(value)) return { a: value.map((item) => serialize(item, visited)), id };
            const o = [];
            for (const k of Object.keys(value)) {
                let item;
                try { item = value[k]; } catch { continue; }
                o.push({ k, v: k === 'toJSON' && typeof item === 'function' ? { o: [], id: 0 } : serialize(item, visited) });
            }
            let json;
            try {
                if (o.length === 0 && typeof value.toJSON === 'function') json = { value: value.toJSON() };
            } catch {}
            return json ? inner(json.value, visited) : { o, id };
        };
        return (value) => JSON.stringify(serialize(value, new Map()));
    })()
    JS_WRAP;

    /**
     * A function of the page that makes the value of a `SerializedValue` of the protocol, as
     * `parseSerializedValue()` of Playwright, with the objects that its handles name.
     */
    public const string REVIVE = <<<'JS_WRAP'
    (() => {
        const revive = (value, handles = [], refs = new Map()) => {
            const typedArrays = {
                i8: Int8Array, ui8: Uint8Array, ui8c: Uint8ClampedArray, i16: Int16Array, ui16: Uint16Array, i32: Int32Array, ui32: Uint32Array,
                f32: Float32Array, f64: Float64Array, bi64: BigInt64Array, bui64: BigUint64Array,
            };

            if (value.ref !== undefined) {
                return refs.get(value.ref);
            }

            for (const key of ['n', 's', 'b']) {
                if (value[key] !== undefined) {
                    return value[key];
                }
            }

            if (value.h !== undefined) {
                return handles[value.h];
            }

            if (value.fn !== undefined) {
                return (...values) => globalThis.__playwright__binding__controller__.callBinding(value.fn, ...values);
            }

            if (value.v !== undefined) {
                return { null: null, NaN: Number.NaN, Infinity: Number.POSITIVE_INFINITY, '-Infinity': Number.NEGATIVE_INFINITY, '-0': -0 }[value.v];
            }

            if (value.d !== undefined) {
                return new Date(value.d);
            }

            if (value.u !== undefined) {
                return new URL(value.u);
            }

            if (value.bi !== undefined) {
                return BigInt(value.bi);
            }

            if (value.e !== undefined) {
                return Object.assign(new Error(value.e.m), { name: value.e.n, stack: value.e.s });
            }

            if (value.r !== undefined) {
                return new RegExp(value.r.p, value.r.f);
            }

            if (value.ta !== undefined) {
                return new typedArrays[value.ta.k](Uint8Array.from(atob(value.ta.b), (character) => character.charCodeAt(0)).buffer);
            }

            if (value.a !== undefined) {
                const list = [];
                refs.set(value.id, list);
                value.a.forEach((item) => list.push(revive(item, handles, refs)));

                return list;
            }

            if (value.o !== undefined) {
                const object = {};
                refs.set(value.id, object);
                value.o.filter(({ k }) => k !== '__proto__').forEach(({ k, v }) => {
                    object[k] = revive(v, handles, refs);
                });

                return object;
            }

            return undefined;
        };

        return revive;
    })()
    JS_WRAP;

    /**
     * The argument of a script as an expression of JavaScript, with the types of `serializeValue()`
     * of 5.3.0: an integer beyond 2^53 is a `BigInt`, an object its public properties, and an empty
     * array an empty object.
     */
    public static function literal(mixed $value): string
    {
        return match (true) {
            is_float($value) && ! is_finite($value) => is_nan($value) ? 'NaN' : ($value > 0 ? 'Infinity' : '-Infinity'),
            is_int($value) && ($value < -9_007_199_254_740_992 || $value > 9_007_199_254_740_991) => $value.'n',
            $value instanceof DateTimeImmutable => sprintf('new Date(%s)', self::literal($value->format('c'))),
            is_array($value) && $value !== [] && array_is_list($value) => '['.implode(', ', array_map(self::literal(...), $value)).']',
            is_array($value) => self::object($value),
            is_object($value) => self::object(get_object_vars($value)),
            default => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * As `parseValue()` of pest-plugin-browser 4.3.1, with its gaps: `-0` stays the string `-0`,
     * and an error, a URL, a regular expression or a reference comes back as its raw array.
     */
    public static function parse(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (isset($value['v'])) {
            return match ($value['v']) {
                'null', 'undefined' => null,
                'NaN' => NAN,
                'Infinity' => INF,
                '-Infinity' => -INF,
                default => $value['v'],
            };
        }

        foreach (['b', 'n', 's', 'bi'] as $key) {
            if (isset($value[$key])) {
                return $value[$key];
            }
        }

        if (isset($value['d']) && is_string($value['d'])) {
            return new DateTimeImmutable($value['d']);
        }

        if (isset($value['a']) && is_array($value['a'])) {
            return array_map(self::parse(...), $value['a']);
        }

        if (isset($value['o']) && is_array($value['o'])) {
            $result = [];

            foreach ($value['o'] as $item) {
                if (is_array($item) && (is_string($item['k'] ?? null) || is_int($item['k'] ?? null))) {
                    $result[$item['k']] = self::parse($item['v'] ?? null);
                }
            }

            return $result;
        }

        return $value;
    }

    /** @param  array<array-key, mixed>  $properties */
    private static function object(array $properties): string
    {
        // A key in brackets is a key also when it is `__proto__`.
        return '({'.implode(', ', array_map(static fn (int|string $key, mixed $value): string => sprintf('[%s]: %s', self::literal((string) $key), self::literal($value)), array_keys($properties), $properties)).'})';
    }
}
