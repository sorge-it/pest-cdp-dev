<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Enums;

/**
 * The devices of pest-plugin-browser, with the same context settings.
 *
 * @internal
 */
enum Device: string
{
    // Generic
    case DESKTOP = 'desktop';
    case MOBILE = 'mobile';

    // Apple
    case MACBOOK_16 = 'macbook_16';
    case MACBOOK_14 = 'macbook_14';
    case MACBOOK_AIR = 'macbook_air';
    case IPHONE_15_PRO = 'iphone_15_pro';
    case IPHONE_15 = 'iphone_15';
    case IPHONE_14_PRO = 'iphone_14_pro';
    case IPHONE_SE = 'iphone_se';
    case IPAD_PRO = 'ipad_pro';
    case IPAD_MINI = 'ipad_mini';

    // Google
    case PIXEL_8 = 'pixel_8';
    case PIXEL_7 = 'pixel_7';
    case PIXEL_6A = 'pixel_6a';

    // Samsung
    case GALAXY_S24_ULTRA = 'galaxy_s24_ultra';
    case GALAXY_S23 = 'galaxy_s23';
    case GALAXY_S22 = 'galaxy_s22';
    case GALAXY_NOTE_20 = 'galaxy_note_20';
    case GALAXY_TAB_S8 = 'galaxy_tab_s8';

    // Microsoft
    case SURFACE_PRO_9 = 'surface_pro_9';
    case SURFACE_LAPTOP_5 = 'surface_laptop_5';

    // Other popular
    case ONEPLUS_11 = 'oneplus_11';
    case XIAOMI_13 = 'xiaomi_13';
    case HUAWEI_P50 = 'huawei_p50';

    /**
     * @return array{
     *     viewport: array{width: int, height: int},
     *     deviceScaleFactor: int|float,
     *     isMobile: bool,
     *     hasTouch: bool,
     * }
     */
    public function context(): array
    {
        [$width, $height, $scale, $mobile, $touch] = match ($this) {
            self::DESKTOP => [1728, 1117, 2, false, false],
            self::MOBILE => [375, 812, 2, true, true],
            self::MACBOOK_16 => [1536, 960, 2, false, false],
            self::MACBOOK_14 => [1512, 982, 2, false, false],
            self::MACBOOK_AIR => [1440, 900, 2, false, false],
            self::IPHONE_15_PRO => [393, 852, 3, true, true],
            self::IPHONE_15 => [390, 844, 3, true, true],
            self::IPHONE_14_PRO => [393, 852, 3, true, true],
            self::IPHONE_SE => [320, 568, 2, true, true],
            self::IPAD_PRO => [1024, 1366, 2, true, true],
            self::IPAD_MINI => [768, 1024, 2, true, true],
            self::PIXEL_8 => [412, 915, 2.625, true, true],
            self::PIXEL_7 => [412, 915, 2.625, true, true],
            self::PIXEL_6A => [360, 800, 2.5, true, true],
            self::GALAXY_S24_ULTRA => [412, 915, 3, true, true],
            self::GALAXY_S23 => [412, 915, 3, true, true],
            self::GALAXY_S22 => [360, 800, 3, true, true],
            self::GALAXY_NOTE_20 => [412, 915, 2.75, true, true],
            self::GALAXY_TAB_S8 => [1600, 2560, 2.5, true, true],
            self::SURFACE_PRO_9 => [1440, 960, 2, false, true],
            self::SURFACE_LAPTOP_5 => [2256, 1504, 1.5, false, false],
            self::ONEPLUS_11 => [412, 915, 2.75, true, true],
            self::XIAOMI_13 => [393, 873, 3, true, true],
            self::HUAWEI_P50 => [360, 780, 2.75, true, true],
        };

        return [
            'viewport' => ['width' => $width, 'height' => $height],
            'deviceScaleFactor' => $scale,
            'isMobile' => $mobile,
            'hasTouch' => $touch,
        ];
    }
}
