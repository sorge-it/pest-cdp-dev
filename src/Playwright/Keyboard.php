<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: a part of the layout, as a PHP table; source in THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use InvalidArgumentException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;

/**
 * The keys of the US layout of Playwright that a page can get without a modifier: the named
 * keys of navigation and editing, and each letter A to Z, digit and space.
 *
 * @internal
 */
final class Keyboard
{
    /**
     * Name => key code, code, text.
     *
     * @var array<string, array{int, string, string}>
     */
    private const array NAMED = [
        'Backspace' => [8, 'Backspace', ''],
        'Tab' => [9, 'Tab', ''],
        'Enter' => [13, 'Enter', "\r"],
        'Escape' => [27, 'Escape', ''],
        'PageUp' => [33, 'PageUp', ''],
        'PageDown' => [34, 'PageDown', ''],
        'End' => [35, 'End', ''],
        'Home' => [36, 'Home', ''],
        'ArrowLeft' => [37, 'ArrowLeft', ''],
        'ArrowUp' => [38, 'ArrowUp', ''],
        'ArrowRight' => [39, 'ArrowRight', ''],
        'ArrowDown' => [40, 'ArrowDown', ''],
        'Delete' => [46, 'Delete', ''],
        ' ' => [32, 'Space', ' '],
        'Space' => [32, 'Space', ' '],
    ];

    /**
     * Each name of more than one character that Playwright presses: the codes of its US layout,
     * `Shift`, `Control`, `Alt`, `Meta` and `ControlOrMeta`. Any other name is no key there.
     */
    private const string LAYOUT = '/^(?:F(?:[1-9]|1[0-2])|Key[A-Z]|Digit\d|Numpad(?:\d|Divide|Multiply|Subtract|Add|Decimal|Enter)|Arrow(?:Left|Up|Right|Down)|(?:Shift|Control|Meta|Alt)(?:Left|Right)?|ControlOrMeta|AltGraph|AudioVolume(?:Mute|Down|Up)|Media(?:TrackNext|TrackPrevious|PlayPause)|Escape|Backquote|Minus|Equal|Backslash|Backspace|Tab|Bracket(?:Left|Right)|CapsLock|Semicolon|Quote|Enter|Comma|Period|Slash|Space|ContextMenu|PrintScreen|ScrollLock|Pause|Page(?:Up|Down)|Insert|Delete|Home|End|NumLock)$/';

    /**
     * @return array{key: string, code: string, keyCode: int, text: string}
     */
    public static function definition(string $key): array
    {
        if (isset(self::NAMED[$key])) {
            [$keyCode, $code, $text] = self::NAMED[$key];

            return ['key' => $key === 'Space' ? ' ' : $key, 'code' => $code, 'keyCode' => $keyCode, 'text' => $text];
        }

        if (preg_match('/^[a-zA-Z]$/', $key) === 1) {
            return ['key' => $key, 'code' => 'Key'.strtoupper($key), 'keyCode' => ord(strtoupper($key)), 'text' => $key];
        }

        if (preg_match('/^\d$/', $key) === 1) {
            return ['key' => $key, 'code' => 'Digit'.$key, 'keyCode' => ord($key), 'text' => $key];
        }

        // A word such as `Ada` is no key of Playwright either; a combination such as `Shift+Tab` is.
        if (mb_strlen($key) > 1 && ! str_contains($key, '+') && preg_match(self::LAYOUT, $key) !== 1) {
            throw new InvalidArgumentException(sprintf("`%s` is not a key: keys() presses one key for each item of the array, such as keys('#name', ['Enter']); fill() and type() take a text.", $key));
        }

        throw NotImplementedException::usage(sprintf('The key `%s`', $key));
    }
}
