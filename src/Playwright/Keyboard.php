<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP, the layout as a PHP table; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The keyboard of a page, as in Playwright, with the US layout and the names of its keys: a code,
 * such as `Digit2`, a key, such as `2`, or a shifted key, such as `@`. It holds the keys and the
 * modifiers that are down, for each event after them. Each public call that sends input is one
 * action, which waits once for slowMo, as the methods `keyboard*` in `protocolMetainfo.ts`.
 *
 * @phpstan-type Key array{key: string, code: string, keyCode: int, text: string, location: int}
 *
 * @internal
 */
final class Keyboard
{
    /**
     * As `USKeyboardLayout` of Playwright, by code.
     *
     * @var array<string, array{keyCode: int, key: string, keyCodeWithoutLocation?: int, shiftKey?: string, shiftKeyCode?: int, text?: string, location?: int}>
     */
    private const array LAYOUT = [
        // Functions row
        'Escape' => ['keyCode' => 27, 'key' => 'Escape'],
        'F1' => ['keyCode' => 112, 'key' => 'F1'],
        'F2' => ['keyCode' => 113, 'key' => 'F2'],
        'F3' => ['keyCode' => 114, 'key' => 'F3'],
        'F4' => ['keyCode' => 115, 'key' => 'F4'],
        'F5' => ['keyCode' => 116, 'key' => 'F5'],
        'F6' => ['keyCode' => 117, 'key' => 'F6'],
        'F7' => ['keyCode' => 118, 'key' => 'F7'],
        'F8' => ['keyCode' => 119, 'key' => 'F8'],
        'F9' => ['keyCode' => 120, 'key' => 'F9'],
        'F10' => ['keyCode' => 121, 'key' => 'F10'],
        'F11' => ['keyCode' => 122, 'key' => 'F11'],
        'F12' => ['keyCode' => 123, 'key' => 'F12'],

        // Numbers row
        'Backquote' => ['keyCode' => 192, 'shiftKey' => '~', 'key' => '`'],
        'Digit1' => ['keyCode' => 49, 'shiftKey' => '!', 'key' => '1'],
        'Digit2' => ['keyCode' => 50, 'shiftKey' => '@', 'key' => '2'],
        'Digit3' => ['keyCode' => 51, 'shiftKey' => '#', 'key' => '3'],
        'Digit4' => ['keyCode' => 52, 'shiftKey' => '$', 'key' => '4'],
        'Digit5' => ['keyCode' => 53, 'shiftKey' => '%', 'key' => '5'],
        'Digit6' => ['keyCode' => 54, 'shiftKey' => '^', 'key' => '6'],
        'Digit7' => ['keyCode' => 55, 'shiftKey' => '&', 'key' => '7'],
        'Digit8' => ['keyCode' => 56, 'shiftKey' => '*', 'key' => '8'],
        'Digit9' => ['keyCode' => 57, 'shiftKey' => '(', 'key' => '9'],
        'Digit0' => ['keyCode' => 48, 'shiftKey' => ')', 'key' => '0'],
        'Minus' => ['keyCode' => 189, 'shiftKey' => '_', 'key' => '-'],
        'Equal' => ['keyCode' => 187, 'shiftKey' => '+', 'key' => '='],
        'Backslash' => ['keyCode' => 220, 'shiftKey' => '|', 'key' => '\\'],
        'Backspace' => ['keyCode' => 8, 'key' => 'Backspace'],

        // First row
        'Tab' => ['keyCode' => 9, 'key' => 'Tab'],
        'KeyQ' => ['keyCode' => 81, 'shiftKey' => 'Q', 'key' => 'q'],
        'KeyW' => ['keyCode' => 87, 'shiftKey' => 'W', 'key' => 'w'],
        'KeyE' => ['keyCode' => 69, 'shiftKey' => 'E', 'key' => 'e'],
        'KeyR' => ['keyCode' => 82, 'shiftKey' => 'R', 'key' => 'r'],
        'KeyT' => ['keyCode' => 84, 'shiftKey' => 'T', 'key' => 't'],
        'KeyY' => ['keyCode' => 89, 'shiftKey' => 'Y', 'key' => 'y'],
        'KeyU' => ['keyCode' => 85, 'shiftKey' => 'U', 'key' => 'u'],
        'KeyI' => ['keyCode' => 73, 'shiftKey' => 'I', 'key' => 'i'],
        'KeyO' => ['keyCode' => 79, 'shiftKey' => 'O', 'key' => 'o'],
        'KeyP' => ['keyCode' => 80, 'shiftKey' => 'P', 'key' => 'p'],
        'BracketLeft' => ['keyCode' => 219, 'shiftKey' => '{', 'key' => '['],
        'BracketRight' => ['keyCode' => 221, 'shiftKey' => '}', 'key' => ']'],

        // Second row
        'CapsLock' => ['keyCode' => 20, 'key' => 'CapsLock'],
        'KeyA' => ['keyCode' => 65, 'shiftKey' => 'A', 'key' => 'a'],
        'KeyS' => ['keyCode' => 83, 'shiftKey' => 'S', 'key' => 's'],
        'KeyD' => ['keyCode' => 68, 'shiftKey' => 'D', 'key' => 'd'],
        'KeyF' => ['keyCode' => 70, 'shiftKey' => 'F', 'key' => 'f'],
        'KeyG' => ['keyCode' => 71, 'shiftKey' => 'G', 'key' => 'g'],
        'KeyH' => ['keyCode' => 72, 'shiftKey' => 'H', 'key' => 'h'],
        'KeyJ' => ['keyCode' => 74, 'shiftKey' => 'J', 'key' => 'j'],
        'KeyK' => ['keyCode' => 75, 'shiftKey' => 'K', 'key' => 'k'],
        'KeyL' => ['keyCode' => 76, 'shiftKey' => 'L', 'key' => 'l'],
        'Semicolon' => ['keyCode' => 186, 'shiftKey' => ':', 'key' => ';'],
        'Quote' => ['keyCode' => 222, 'shiftKey' => '"', 'key' => "'"],
        'Enter' => ['keyCode' => 13, 'key' => 'Enter', 'text' => "\r"],

        // Third row
        'ShiftLeft' => ['keyCode' => 160, 'keyCodeWithoutLocation' => 16, 'key' => 'Shift', 'location' => 1],
        'KeyZ' => ['keyCode' => 90, 'shiftKey' => 'Z', 'key' => 'z'],
        'KeyX' => ['keyCode' => 88, 'shiftKey' => 'X', 'key' => 'x'],
        'KeyC' => ['keyCode' => 67, 'shiftKey' => 'C', 'key' => 'c'],
        'KeyV' => ['keyCode' => 86, 'shiftKey' => 'V', 'key' => 'v'],
        'KeyB' => ['keyCode' => 66, 'shiftKey' => 'B', 'key' => 'b'],
        'KeyN' => ['keyCode' => 78, 'shiftKey' => 'N', 'key' => 'n'],
        'KeyM' => ['keyCode' => 77, 'shiftKey' => 'M', 'key' => 'm'],
        'Comma' => ['keyCode' => 188, 'shiftKey' => '<', 'key' => ','],
        'Period' => ['keyCode' => 190, 'shiftKey' => '>', 'key' => '.'],
        'Slash' => ['keyCode' => 191, 'shiftKey' => '?', 'key' => '/'],
        'ShiftRight' => ['keyCode' => 161, 'keyCodeWithoutLocation' => 16, 'key' => 'Shift', 'location' => 2],

        // Last row
        'ControlLeft' => ['keyCode' => 162, 'keyCodeWithoutLocation' => 17, 'key' => 'Control', 'location' => 1],
        'MetaLeft' => ['keyCode' => 91, 'key' => 'Meta', 'location' => 1],
        'AltLeft' => ['keyCode' => 164, 'keyCodeWithoutLocation' => 18, 'key' => 'Alt', 'location' => 1],
        'Space' => ['keyCode' => 32, 'key' => ' '],
        'AltRight' => ['keyCode' => 165, 'keyCodeWithoutLocation' => 18, 'key' => 'Alt', 'location' => 2],
        'AltGraph' => ['keyCode' => 225, 'key' => 'AltGraph'],
        'MetaRight' => ['keyCode' => 92, 'key' => 'Meta', 'location' => 2],
        'ContextMenu' => ['keyCode' => 93, 'key' => 'ContextMenu'],
        'ControlRight' => ['keyCode' => 163, 'keyCodeWithoutLocation' => 17, 'key' => 'Control', 'location' => 2],

        // Center block
        'PrintScreen' => ['keyCode' => 44, 'key' => 'PrintScreen'],
        'ScrollLock' => ['keyCode' => 145, 'key' => 'ScrollLock'],
        'Pause' => ['keyCode' => 19, 'key' => 'Pause'],

        'PageUp' => ['keyCode' => 33, 'key' => 'PageUp'],
        'PageDown' => ['keyCode' => 34, 'key' => 'PageDown'],
        'Insert' => ['keyCode' => 45, 'key' => 'Insert'],
        'Delete' => ['keyCode' => 46, 'key' => 'Delete'],
        'Home' => ['keyCode' => 36, 'key' => 'Home'],
        'End' => ['keyCode' => 35, 'key' => 'End'],

        'ArrowLeft' => ['keyCode' => 37, 'key' => 'ArrowLeft'],
        'ArrowUp' => ['keyCode' => 38, 'key' => 'ArrowUp'],
        'ArrowRight' => ['keyCode' => 39, 'key' => 'ArrowRight'],
        'ArrowDown' => ['keyCode' => 40, 'key' => 'ArrowDown'],

        // Media keys
        'AudioVolumeMute' => ['keyCode' => 173, 'key' => 'AudioVolumeMute'],
        'AudioVolumeDown' => ['keyCode' => 174, 'key' => 'AudioVolumeDown'],
        'AudioVolumeUp' => ['keyCode' => 175, 'key' => 'AudioVolumeUp'],
        'MediaTrackNext' => ['keyCode' => 176, 'key' => 'MediaTrackNext'],
        'MediaTrackPrevious' => ['keyCode' => 177, 'key' => 'MediaTrackPrevious'],
        'MediaPlayPause' => ['keyCode' => 179, 'key' => 'MediaPlayPause'],

        // Numpad
        'NumLock' => ['keyCode' => 144, 'key' => 'NumLock'],
        'NumpadDivide' => ['keyCode' => 111, 'key' => '/', 'location' => 3],
        'NumpadMultiply' => ['keyCode' => 106, 'key' => '*', 'location' => 3],
        'NumpadSubtract' => ['keyCode' => 109, 'key' => '-', 'location' => 3],
        'Numpad7' => ['keyCode' => 36, 'shiftKeyCode' => 103, 'key' => 'Home', 'shiftKey' => '7', 'location' => 3],
        'Numpad8' => ['keyCode' => 38, 'shiftKeyCode' => 104, 'key' => 'ArrowUp', 'shiftKey' => '8', 'location' => 3],
        'Numpad9' => ['keyCode' => 33, 'shiftKeyCode' => 105, 'key' => 'PageUp', 'shiftKey' => '9', 'location' => 3],
        'Numpad4' => ['keyCode' => 37, 'shiftKeyCode' => 100, 'key' => 'ArrowLeft', 'shiftKey' => '4', 'location' => 3],
        'Numpad5' => ['keyCode' => 12, 'shiftKeyCode' => 101, 'key' => 'Clear', 'shiftKey' => '5', 'location' => 3],
        'Numpad6' => ['keyCode' => 39, 'shiftKeyCode' => 102, 'key' => 'ArrowRight', 'shiftKey' => '6', 'location' => 3],
        'NumpadAdd' => ['keyCode' => 107, 'key' => '+', 'location' => 3],
        'Numpad1' => ['keyCode' => 35, 'shiftKeyCode' => 97, 'key' => 'End', 'shiftKey' => '1', 'location' => 3],
        'Numpad2' => ['keyCode' => 40, 'shiftKeyCode' => 98, 'key' => 'ArrowDown', 'shiftKey' => '2', 'location' => 3],
        'Numpad3' => ['keyCode' => 34, 'shiftKeyCode' => 99, 'key' => 'PageDown', 'shiftKey' => '3', 'location' => 3],
        'Numpad0' => ['keyCode' => 45, 'shiftKeyCode' => 96, 'key' => 'Insert', 'shiftKey' => '0', 'location' => 3],
        'NumpadDecimal' => ['keyCode' => 46, 'shiftKeyCode' => 110, 'key' => "\u{0000}", 'shiftKey' => '.', 'location' => 3],
        'NumpadEnter' => ['keyCode' => 13, 'key' => 'Enter', 'text' => "\r", 'location' => 3],
    ];

    /**
     * More names of a code, as in Playwright.
     *
     * @var array<string, list<string>>
     */
    private const array ALIASES = [
        'ShiftLeft' => ['Shift'],
        'ControlLeft' => ['Control'],
        'AltLeft' => ['Alt'],
        'MetaLeft' => ['Meta'],
        'Enter' => ["\n", "\r"],
    ];

    /** The modifiers and the bit of each in the mask of an event of CDP. */
    private const array MODIFIERS = ['Alt' => 1, 'Control' => 2, 'Meta' => 4, 'Shift' => 8];

    /**
     * Each name of a key, as `buildLayoutClosure()` of Playwright reads the layout. A code keeps its
     * shifted key, which a held Shift presses.
     *
     * @var array<array-key, array{key: string, code: string, keyCode: int, text: string, location: int, shifted?: Key}>|null
     */
    private static ?array $keys = null;

    /**
     * The codes of the keys that are down.
     *
     * @var array<string, true>
     */
    private array $pressed = [];

    /**
     * The modifiers that are down, in the order of their press.
     *
     * @var list<string>
     */
    private array $modifiers = [];

    /** @param  bool  $mac  as `process.platform` of the server of Playwright: `ControlOrMeta` is `Meta`, and a key sends the editing commands of macOS */
    public function __construct(private readonly Page $page, private readonly bool $mac = PHP_OS_FAMILY === 'Darwin') {}

    /** Whether each key of the combination, such as `Shift+Tab`, is a key of the layout. */
    public static function knows(string $combination): bool
    {
        return array_all(self::split($combination), static fn (string $key): bool => self::find($key === 'ControlOrMeta' ? 'Control' : $key) !== null);
    }

    /**
     * Presses the key, as `keyboard.down()` of Playwright. A modifier stays down for each event
     * after it; a key that is down already repeats.
     */
    public function down(string $key): void
    {
        $this->page->action('Page', 'keyboardDown', ['key' => $key], function () use ($key): void {
            $this->page->input('Page', 'keyboardDown');
            $description = $this->describe($key);
            $repeat = isset($this->pressed[$description['code']]);
            $this->pressed[$description['code']] = true;

            if (isset(self::MODIFIERS[$description['key']]) && ! in_array($description['key'], $this->modifiers, true)) {
                $this->modifiers[] = $description['key'];
            }

            // As Playwright: Escape ends a drag of HTML instead.
            if ($description['code'] === 'Escape' && $this->page->mouse()->cancelDrag()) {
                return;
            }

            $this->page->send('Input.dispatchKeyEvent', [
                'type' => $description['text'] === '' ? 'rawKeyDown' : 'keyDown',
                'modifiers' => $this->mask(),
                'windowsVirtualKeyCode' => $description['keyCode'],
                'code' => $description['code'],
                'commands' => $this->commands($description['code']),
                'key' => $description['key'],
                'text' => $description['text'],
                'unmodifiedText' => $description['text'],
                'autoRepeat' => $repeat,
                'location' => $description['location'],
                'isKeypad' => $description['location'] === 3,
            ]);
        });
    }

    /** Lets the key go, as `keyboard.up()` of Playwright. */
    public function up(string $key): void
    {
        $this->page->action('Page', 'keyboardUp', ['key' => $key], function () use ($key): void {
            $this->page->input('Page', 'keyboardUp');
            $description = $this->describe($key);
            $this->modifiers = array_values(array_diff($this->modifiers, [$description['key']]));
            unset($this->pressed[$description['code']]);

            $this->page->send('Input.dispatchKeyEvent', [
                'type' => 'keyUp',
                'modifiers' => $this->mask(),
                'key' => $description['key'],
                'windowsVirtualKeyCode' => $description['keyCode'],
                'code' => $description['code'],
                'location' => $description['location'],
                'isKeypad' => $description['location'] === 3,
            ]);
        });
    }

    /**
     * Presses and lets go the key, as `keyboard.press()` of Playwright: each key before a `+`, such
     * as `Shift` in `Shift+Tab`, is held down around it, with the milliseconds of the delay between
     * the down and the up of the last key.
     */
    public function press(string $combination, float $delay = 0.0): void
    {
        $this->page->action('Page', 'keyboardPress', ['key' => $combination, ...($delay > 0 ? ['delay' => $delay] : [])], function () use ($combination, $delay): void {
            $this->page->input('Page', 'keyboardPress');
            $keys = self::split($combination);
            $key = array_pop($keys);

            foreach ($keys as $each) {
                $this->down($each);
            }

            $this->down($key);

            if ($delay > 0) {
                $this->page->wait($delay / 1_000);
            }

            $this->up($key);

            foreach (array_reverse($keys) as $each) {
                $this->up($each);
            }
        });
    }

    /**
     * Types the text one key at a time, as `keyboard.type()` of Playwright: the key of each
     * character with the milliseconds of the delay between its down and up. A character without a
     * key is inserted as text after the delay.
     *
     * @param  int  $deadline  of `hrtime(true)`, checked before each character
     * @return bool whether each character came before the deadline
     */
    public function type(string $text, float $delay, int $deadline): bool
    {
        return $this->page->action('Page', 'keyboardType', ['text' => $text, ...($delay > 0 ? ['delay' => $delay] : [])], function () use ($text, $delay, $deadline): bool {
            $this->page->input('Page', 'keyboardType');

            foreach (mb_str_split($text) as $character) {
                if (hrtime(true) >= $deadline) {
                    return false;
                }

                if (self::find($character) !== null) {
                    $this->press($character, $delay);

                    continue;
                }

                if ($delay > 0) {
                    $this->page->wait($delay / 1_000);
                }

                $this->insertText($character);
            }

            return true;
        });
    }

    /**
     * Inserts the text into the element that has the focus, as `keyboard.insertText()` of
     * Playwright: no key events, and one `input` event for a text of one line.
     */
    public function insertText(string $text): void
    {
        $this->page->action('Page', 'keyboardInsertText', ['text' => $text], function () use ($text): void {
            $this->page->input('Page', 'keyboardInsertText');
            $this->page->send('Input.insertText', ['text' => $text]);
        });
    }

    /**
     * Holds down the modifiers and lets go the others, as `ensureModifiers()` of Playwright.
     *
     * @param  list<string>  $modifiers  each a modifier or `ControlOrMeta`
     * @return list<string> the modifiers that were down before, for the call that restores them
     */
    public function ensureModifiers(array $modifiers): array
    {
        $wanted = array_map($this->resolve(...), $modifiers);
        $restore = $this->modifiers;

        foreach (array_keys(self::MODIFIERS) as $modifier) {
            $down = in_array($modifier, $this->modifiers, true);

            if (in_array($modifier, $wanted, true) && ! $down) {
                $this->down($modifier);
            } elseif (! in_array($modifier, $wanted, true) && $down) {
                $this->up($modifier);
            }
        }

        return $restore;
    }

    /**
     * Sends the events with only these modifiers down, then restores those that were; null leaves
     * the keys as they are.
     *
     * @param  list<string>|null  $modifiers  each a modifier or `ControlOrMeta`
     * @param  Closure(): void  $events
     */
    public function withModifiers(?array $modifiers, Closure $events): void
    {
        $restore = $modifiers === null ? null : $this->ensureModifiers($modifiers);
        $events();

        if ($restore !== null) {
            $this->ensureModifiers($restore);
        }
    }

    /** The modifiers that are down, as the mask of an event of CDP. */
    public function mask(): int
    {
        return array_sum(array_map(static fn (string $modifier): int => self::MODIFIERS[$modifier], $this->modifiers));
    }

    /**
     * The keys of a combination, as `split()` of Playwright: a `+` after a key separates, so
     * `Shift++` is `Shift` and `+`.
     *
     * @return non-empty-list<string>
     */
    private static function split(string $combination): array
    {
        $keys = [];
        $building = '';

        foreach (mb_str_split($combination) as $character) {
            if ($character === '+' && $building !== '') {
                $keys[] = $building;
                $building = '';
            } else {
                $building .= $character;
            }
        }

        $keys[] = $building;

        return $keys;
    }

    /** @return array{key: string, code: string, keyCode: int, text: string, location: int, shifted?: Key}|null */
    private static function find(string $name): ?array
    {
        if (self::$keys === null) {
            self::$keys = [];

            foreach (self::LAYOUT as $code => $definition) {
                $description = [
                    'key' => $definition['key'],
                    'code' => $code,
                    // Playwright sends the key code without the location.
                    'keyCode' => $definition['keyCodeWithoutLocation'] ?? $definition['keyCode'],
                    'text' => mb_strlen($definition['key']) === 1 ? $definition['key'] : $definition['text'] ?? '',
                    'location' => $definition['location'] ?? 0,
                ];
                $shifted = isset($definition['shiftKey'])
                    ? ['key' => $definition['shiftKey'], 'text' => $definition['shiftKey'], 'keyCode' => $definition['shiftKeyCode'] ?? $description['keyCode']] + $description
                    : null;
                self::$keys[$code] = $shifted === null ? $description : [...$description, 'shifted' => $shifted];

                foreach (self::ALIASES[$code] ?? [] as $alias) {
                    self::$keys[$alias] = $description;
                }

                // A key of the keypad has no name by its character.
                if (isset($definition['location'])) {
                    continue;
                }

                if (mb_strlen($definition['key']) === 1) {
                    self::$keys[$definition['key']] = $description;
                }

                if ($shifted !== null) {
                    self::$keys[$definition['shiftKey']] = $shifted;
                }
            }
        }

        return self::$keys[$name] ?? null;
    }

    /**
     * The key of the name as the keys that are down press it, as `_keyDescriptionForString()` of
     * Playwright: a held Shift takes the shifted key of a code, and another modifier sends no text.
     *
     * @return Key
     */
    private function describe(string $name): array
    {
        $name = $this->resolve($name);
        $description = self::find($name) ?? throw new BrowserException(sprintf('Unknown key: "%s"', $name));
        $shift = in_array('Shift', $this->modifiers, true);
        $key = $shift && isset($description['shifted']) ? $description['shifted'] : $description;
        unset($key['shifted']);

        return count($this->modifiers) > ($shift ? 1 : 0) ? ['text' => ''] + $key : $key;
    }

    private function resolve(string $key): string
    {
        return $key === 'ControlOrMeta' ? ($this->mac ? 'Meta' : 'Control') : $key;
    }

    /**
     * The editing commands of the shortcut on macOS, as `_commandsForCode()` of Playwright, without
     * those that insert text; none on another system.
     *
     * @return list<string>
     */
    private function commands(string $code): array
    {
        if (! $this->mac) {
            return [];
        }

        $shortcut = implode('+', [...array_values(array_intersect(['Shift', 'Control', 'Alt', 'Meta'], $this->modifiers)), $code]);
        $commands = array_filter(MacEditingCommands::COMMANDS[$shortcut] ?? [], static fn (string $command): bool => ! str_starts_with($command, 'insert'));

        return array_values(array_map(static fn (string $command): string => substr($command, 0, -1), $commands));
    }
}
