<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported from the PHP of pest-plugin-browser; sources in THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Support;

/**
 * The selectors of pest-plugin-browser, ported with each public method and the same strings. The
 * locator here reads CSS and the text selector `internal:text="…"i` or `"…"s`; it names any other.
 * Public, as in pest-plugin-browser.
 */
final class Selector
{
    /**
     * Whether pest-plugin-browser reads the string as a CSS selector, not as a text.
     */
    public static function isExplicit(string $selector): bool
    {
        foreach (['#', '.', '[', 'internal:'] as $start) {
            if (str_starts_with($selector, $start)) {
                return true;
            }
        }

        if (str_ends_with($selector, '[]')) {
            return false;
        }

        foreach (['[', ']', '#', '>', '+', '~', ':', '*', '|', '^', ',', '=', '(', ')'] as $character) {
            if (str_contains($selector, $character)) {
                return true;
            }
        }

        // A period starts a class name only before a letter, `_` or `-`.
        return preg_match('/\.[a-zA-Z_-][a-zA-Z0-9_-]*/', $selector) === 1;
    }

    public static function isDataTest(string $selector): bool
    {
        return str_starts_with($selector, '@');
    }

    public static function getByAttributeTextSelector(string $attrName, string $text, bool $exact = false): string
    {
        return sprintf('internal:attr=[%s=%s]', $attrName, self::escapeForAttributeSelectorOrRegex($text, $exact));
    }

    public static function getByTestIdSelector(string $testIdAttributeName, string $testId): string
    {
        return sprintf('internal:testid=[%s=%s]', $testIdAttributeName, self::escapeForAttributeSelectorOrRegex($testId, true));
    }

    public static function getByLabelSelector(string $text, bool $exact): string
    {
        return 'internal:label='.self::escapeForTextSelector($text, $exact);
    }

    public static function getByAltTextSelector(string $text, bool $exact): string
    {
        return self::getByAttributeTextSelector('alt', $text, $exact);
    }

    public static function getByTitleSelector(string $text, bool $exact): string
    {
        return self::getByAttributeTextSelector('title', $text, $exact);
    }

    public static function getByPlaceholderSelector(string $text, bool $exact): string
    {
        return self::getByAttributeTextSelector('placeholder', $text, $exact);
    }

    public static function getByTextSelector(string $text, bool $exact): string
    {
        return 'internal:text='.self::escapeForTextSelector($text, $exact);
    }

    public static function escapeForRegex(string $text): string
    {
        return preg_quote($text, '/');
    }

    /**
     * The text as JSON, with `s` after it for the whole text and `i` for a part, matched
     * case-insensitively. As the original, without flags: for text that is no UTF-8, `json_encode()`
     * fails, and only the `s` or the `i` is left.
     */
    public static function escapeForTextSelector(string $text, bool $exact = false): string
    {
        $json = json_encode($text);

        return ($json === false ? '' : $json).($exact ? 's' : 'i');
    }

    public static function escapeForAttributeSelectorOrRegex(string $text, bool $exact = false): string
    {
        return self::escapeForAttributeSelector($text, $exact);
    }

    /**
     * A value for an attribute selector in quotes; with `i` after it when the case does not count.
     */
    public static function escapeForAttributeSelector(string $text, bool $exact = false): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $text);

        return $exact ? sprintf('"%s"', $escaped) : sprintf('"%s"i', $escaped);
    }

    /**
     * The role selector of Playwright, with the options in the order of the original.
     *
     * @param  array<string, string|bool>  $options
     */
    public static function getByRoleSelector(string $role, array $options = []): string
    {
        $properties = '';

        foreach (['checked' => 'checked', 'disabled' => 'disabled', 'selected' => 'selected', 'expanded' => 'expanded', 'includeHidden' => 'include-hidden'] as $option => $name) {
            if (isset($options[$option])) {
                $properties .= sprintf('[%s=%s]', $name, (bool) $options[$option] ? 'true' : 'false');
            }
        }

        if (isset($options['level'])) {
            $properties .= sprintf('[level=%s]', $options['level']);
        }

        if (isset($options['name'])) {
            $properties .= sprintf('[name=%s]', self::escapeForAttributeSelector((string) $options['name'], (bool) ($options['exact'] ?? false)));
        }

        if (isset($options['pressed'])) {
            $properties .= sprintf('[pressed=%s]', (bool) $options['pressed'] ? 'true' : 'false');
        }

        return sprintf('internal:role=%s%s', $role, $properties);
    }
}
