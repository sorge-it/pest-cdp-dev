<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Enums;

/**
 * The impacts of axe-core, as levels of `assertNoAccessibilityIssues()` in pest-plugin-browser: 0
 * is the most severe.
 *
 * @internal
 */
enum AccessibilityIssueLevel: string
{
    case LevelZero = 'critical';
    case LevelOne = 'serious';
    case LevelTwo = 'moderate';
    case LevelThree = 'minor';

    /**
     * The impact of the level, or null for a number outside 0 to 3.
     */
    public static function tryFromLevel(int $level): ?self
    {
        return match ($level) {
            0 => self::LevelZero,
            1 => self::LevelOne,
            2 => self::LevelTwo,
            3 => self::LevelThree,
            default => null,
        };
    }

    public function level(): int
    {
        return match ($this) {
            self::LevelZero => 0,
            self::LevelOne => 1,
            self::LevelTwo => 2,
            self::LevelThree => 3,
        };
    }
}
