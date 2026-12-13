<?php

declare(strict_types=1);

use Pest\Browser\Api\On;
use SorgeIt\PestPluginBrowserCdp\Enums\Device;

const DEVICE = '[innerWidth, devicePixelRatio, navigator.maxTouchPoints > 0, matchMedia("(pointer: coarse)").matches]';

it('opens the page on the device of on(), with its viewport, pixel ratio and touch', function (): void {
    // The page has no meta viewport, so a phone lays it out 980 pixels wide, as Playwright does.
    expect(visit(site().'/index.html')->script(DEVICE))->toBe([1728, 2, false, false])
        ->and(visit(site().'/index.html')->on()->iPhone15()->script(DEVICE))->toBe([980, 3, true, true])
        ->and(visit(site().'/index.html')->on()->iPhone15()->script('screen.width'))->toBe(390);
});

it('takes the last device of the chain, and keeps it through the settings after it', function (): void {
    $page = visit(site().'/index.html')->on()->iPhone15()->desktop()->inDarkMode();

    expect($page->script(DEVICE))->toBe([1728, 2, false, false])
        ->and($page->script('matchMedia("(prefers-color-scheme: dark)").matches'))->toBeTrue()
        ->and(visit(site().'/index.html')->inDarkMode()->on()->iPhone15()->script('[screen.width, matchMedia("(prefers-color-scheme: dark)").matches]'))
        ->toBe([390, true]);
});

it('sends each call of one on() to one page, as 5.2.0 does', function (): void {
    $phone = visit(site().'/index.html')->on()->iPhone15();
    $phone->script('window.marked = true');

    // Another device is another on(), with a page of its own.
    expect($phone->script('window.marked ?? false'))->toBeTrue()
        ->and($phone->desktop()->script('window.marked ?? false'))->toBeFalse()
        ->and(visit(site().'/index.html')->on()->iPhone15()->script('window.marked ?? false'))->toBeFalse();
});

it('has the devices of pest-plugin-browser, each a method of on()', function (): void {
    $methods = array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        array_filter(
            new ReflectionClass(On::class)->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn (ReflectionMethod $method): bool => ! str_starts_with($method->getName(), '__'),
        ),
    );

    expect($methods)->toHaveCount(count(Device::cases()))
        ->and(array_map(static fn (Device $device): string => $device->value, Device::cases()))
        ->toBe(array_keys(ORIGINAL_DEVICES));
});

it('takes the device of each method of on() for the page', function (): void {
    $devices = [];

    foreach (new ReflectionClass(On::class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (! str_starts_with($method->getName(), '__')) {
            $on = new On(site().'/index.html', [], Device::DESKTOP, [])->{$method->getName()}();
            assert($on instanceof On);
            $device = new ReflectionProperty(On::class, 'device')->getValue($on);
            assert($device instanceof Device);
            $devices[strtolower($method->getName())] = $device;
        }
    }

    // The name of the method without case is the value of its device without `_`.
    expect(array_map(static fn (Device $device): string => str_replace('_', '', $device->value), $devices))
        ->toBe(array_combine(array_keys($devices), array_keys($devices)))
        ->and($devices)->toHaveCount(count(Device::cases()));
});

/**
 * The context of each device in pest-plugin-browser 4.3.1: width, height, device scale factor,
 * mobile and touch, in the order of its enum.
 */
const ORIGINAL_DEVICES = [
    'desktop' => [1728, 1117, 2, false, false],
    'mobile' => [375, 812, 2, true, true],
    'macbook_16' => [1536, 960, 2, false, false],
    'macbook_14' => [1512, 982, 2, false, false],
    'macbook_air' => [1440, 900, 2, false, false],
    'iphone_15_pro' => [393, 852, 3, true, true],
    'iphone_15' => [390, 844, 3, true, true],
    'iphone_14_pro' => [393, 852, 3, true, true],
    'iphone_se' => [320, 568, 2, true, true],
    'ipad_pro' => [1024, 1366, 2, true, true],
    'ipad_mini' => [768, 1024, 2, true, true],
    'pixel_8' => [412, 915, 2.625, true, true],
    'pixel_7' => [412, 915, 2.625, true, true],
    'pixel_6a' => [360, 800, 2.5, true, true],
    'galaxy_s24_ultra' => [412, 915, 3, true, true],
    'galaxy_s23' => [412, 915, 3, true, true],
    'galaxy_s22' => [360, 800, 3, true, true],
    'galaxy_note_20' => [412, 915, 2.75, true, true],
    'galaxy_tab_s8' => [1600, 2560, 2.5, true, true],
    'surface_pro_9' => [1440, 960, 2, false, true],
    'surface_laptop_5' => [2256, 1504, 1.5, false, false],
    'oneplus_11' => [412, 915, 2.75, true, true],
    'xiaomi_13' => [393, 873, 3, true, true],
    'huawei_p50' => [360, 780, 2.75, true, true],
];

it('gives each device the context of pest-plugin-browser', function (string $device, array $original): void {
    [$width, $height, $scale, $mobile, $touch] = $original;

    // The same types too: a scale of 3 is an integer there, 2.625 a float.
    expect(Device::from($device)->context())->toBe([
        'viewport' => ['width' => $width, 'height' => $height],
        'deviceScaleFactor' => $scale,
        'isMobile' => $mobile,
        'hasTouch' => $touch,
    ]);
})->with(array_combine(array_keys(ORIGINAL_DEVICES), array_map(null, array_keys(ORIGINAL_DEVICES), ORIGINAL_DEVICES)));
