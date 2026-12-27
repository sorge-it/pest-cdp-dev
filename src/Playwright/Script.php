<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: translated from TypeScript; sources in THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use JsonException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Json;
use SorgeIt\PestPluginBrowserCdp\Cdp\Memory;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Support\JavaScriptSerializer;

/**
 * The code that a test gives to the page, as Playwright runs it, and the value that comes back.
 *
 * @internal
 */
final readonly class Script
{
    /** The expression that gives the `value` of a script, or of the object of a handle, to `value()`. */
    public const string SERIALIZE = '('.JavaScriptSerializer::SERIALIZE.')(%s)';

    /**
     * An expression of the page that awaits the value of the code, through `globalThis.eval`, so
     * `const` stays inside it; a value that is a function is called.
     *
     * @param  string  $arguments  the arguments of the function, as JavaScript
     * @param  string  $result  the expression of the result, which reads `value`
     */
    public static function evaluation(string $pageFunction, string $arguments, string $result): string
    {
        return sprintf(
            "(async () => {\nlet value = globalThis.eval(%s);\nif (typeof value === 'function') value = await value(%s);\nvalue = await value;\nreturn %s;\n})()",
            json_encode(self::code($pageFunction), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $arguments,
            $result,
        );
    }

    /** As `normalizeEvaluationExpression()` of Playwright: a `function` in parentheses, so it is an expression. */
    public static function code(string $pageFunction): string
    {
        $code = trim($pageFunction);

        return preg_match('/^(async)?\s*function(\s|\()/', $code) === 1 ? '('.$code.')' : $code;
    }

    /**
     * The value that `SERIALIZE` gave.
     *
     * @param  string  $url  of the frame, for the messages
     */
    public static function value(mixed $serialized, string $url): mixed
    {
        return JavaScriptSerializer::parse(self::decode($serialized, $url));
    }

    /**
     * The `SerializedValue` that `SERIALIZE` gave.
     *
     * @param  string  $url  of the frame, for the messages
     */
    public static function decode(mixed $serialized, string $url): mixed
    {
        // The value comes as JSON in a string, where its objects cost what the answer did not.
        $why = is_string($serialized) ? Memory::unfit($serialized) : null;

        if ($why !== null) {
            throw new LimitException(sprintf('The value of the script on %s %s', $url, $why));
        }

        try {
            return is_string($serialized) ? json_decode(Json::wellFormed($serialized), true, 100_000, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $jsonException) {
            throw new BrowserException(sprintf('The value of the script on %s is not valid JSON: %s', $url, $jsonException->getMessage()), previous: $jsonException);
        }
    }
}
