<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

/**
 * The public methods of pest-plugin-browser, read from the versions below: those of the last 4.x
 * for Pest 4, and those that the last 5.x adds for Pest 5. A method in this list that a class here
 * lacks throws `NotImplementedException`; the README lists each.
 *
 * @internal
 */
final class PestPluginBrowser
{
    /**
     * @var list<string>
     */
    public const array VERSIONS = ['4.3.1', '5.3.0'];

    /**
     * @var array<string, list<string>> class below `SorgeIt\PestPluginBrowserCdp` => methods, static ones as `static name`
     */
    public const array METHODS = [
        'Api\ArrayablePendingAwaitablePage' => ['count', 'getIterator', 'offsetExists', 'offsetGet', 'offsetSet', 'offsetUnset'],
        'Api\AwaitableWebpage' => ['page'],
        'Api\From' => ['amsterdam', 'berlin', 'chicago', 'houston', 'london', 'losAngeles', 'miami', 'newYork', 'paris', 'sanFrancisco', 'sydney', 'tokyo', 'toronto'],
        'Api\Livewire' => ['static test'],
        'Api\On' => ['desktop', 'galaxyNote20', 'galaxyS22', 'galaxyS23', 'galaxyS24Ultra', 'galaxyTabS8', 'huaweiP50', 'iPadMini', 'iPadPro', 'iPhone14Pro', 'iPhone15', 'iPhone15Pro', 'iPhoneSE', 'macbook14', 'macbook16', 'macbookAir', 'mobile', 'oneplus11', 'pixel6a', 'pixel7', 'pixel8', 'surfaceLaptop5', 'surfacePro9', 'xiaomi13'],
        'Api\PendingAwaitablePage' => ['from', 'geolocation', 'inDarkMode', 'inLightMode', 'on', 'withCookie', 'withCookies', 'withHost', 'withLocale', 'withTimezone', 'withUserAgent'],
        'Api\TestableLivewire' => ['assertNotSet', 'assertNotSetStrict', 'assertSet', 'assertSetStrict'],
        'Api\Webpage' => ['append', 'assertAriaAttribute', 'assertAttribute', 'assertAttributeContains', 'assertAttributeDoesntContain', 'assertAttributeMissing', 'assertButtonDisabled', 'assertButtonEnabled', 'assertChecked', 'assertCount', 'assertDataAttribute', 'assertDisabled', 'assertDontSee', 'assertDontSeeIn', 'assertDontSeeLink', 'assertEnabled', 'assertFocused', 'assertFragmentBeginsWith', 'assertFragmentIs', 'assertFragmentIsNot', 'assertHostIs', 'assertHostIsNot', 'assertIndeterminate', 'assertMissing', 'assertNoAccessibilityIssues', 'assertNoBrokenImages', 'assertNoConsoleLogs', 'assertNoJavaScriptErrors', 'assertNoMissingImages', 'assertNoSmoke', 'assertNotChecked', 'assertNotFocused', 'assertNotPresent', 'assertNotSelected', 'assertPathBeginsWith', 'assertPathContains', 'assertPathEndsWith', 'assertPathIs', 'assertPathIsNot', 'assertPortIs', 'assertPortIsNot', 'assertPresent', 'assertQueryStringHas', 'assertQueryStringMissing', 'assertRadioNotSelected', 'assertRadioSelected', 'assertRoute', 'assertSchemeIs', 'assertSchemeIsNot', 'assertScreenshotMatches', 'assertScript', 'assertSee', 'assertSeeAnythingIn', 'assertSeeIn', 'assertSeeLink', 'assertSeeNothingIn', 'assertSelected', 'assertSourceHas', 'assertSourceInHas', 'assertSourceInMissing', 'assertSourceMissing', 'assertTitle', 'assertTitleContains', 'assertUrlIs', 'assertValue', 'assertValueIsNot', 'assertVisible', 'attach', 'attribute', 'back', 'check', 'clear', 'click', 'content', 'dd', 'debug', 'drag', 'fill', 'forward', 'hover', 'keys', 'navigate', 'offline', 'online', 'press', 'pressAndWaitFor', 'radio', 'refresh', 'resize', 'rightClick', 'screenshot', 'screenshotElement', 'script', 'select', 'shell', 'submit', 'text', 'tinker', 'type', 'typeSlowly', 'uncheck', 'url', 'value', 'wait', 'waitForEvent', 'waitForKey', 'waitForText', 'withKeyDown', 'withinFrame'],
        'Browsable' => ['visit'],
        'Configuration' => ['debug', 'diff', 'headed', 'httpServer', 'inChrome', 'inDarkMode', 'inFirefox', 'inLightMode', 'inSafari', 'slowMo', 'timeout', 'trace', 'userAgent', 'withHost'],
        'Playwright\Playwright' => ['static browser', 'static close', 'static defaultBrowserType', 'static defaultColorScheme', 'static forget', 'static hasContexts', 'static headed', 'static host', 'static isHeadless', 'static reset', 'static setColorScheme', 'static setDefaultBrowserType', 'static setHost', 'static setShouldDebugAssertions', 'static setShouldDiffOnScreenshotAssertions', 'static setShouldTrace', 'static setSlowMo', 'static setTimeout', 'static setUserAgent', 'static shouldDebugAssertions', 'static shouldOpenTraces', 'static shouldShowDiffOnScreenshotAssertions', 'static shouldTrace', 'static slowMo', 'static timeout', 'static usingTimeout'],
    ];

    /**
     * The calls that `AwaitableWebpage` of the last 5.x makes once, in its order. A repeat would
     * run the action again: a second click closes a menu, a second navigation starts another load.
     *
     * @var list<string>
     */
    public const array NON_AWAITABLE = [
        'assertScreenshotMatches', 'assertNoAccessibilityIssues', 'typeSlowly', 'click', 'rightClick', 'press', 'pressAndWaitFor',
        'keys', 'drag', 'append', 'withKeyDown', 'withinFrame', 'submit', 'navigate', 'refresh', 'back', 'forward',
    ];

    /**
     * The methods of `METHODS` that are out of scope for good, not built later; see the README
     * section Scope.
     *
     * @var array<string, list<string>>
     */
    public const array OUT_OF_SCOPE = [
        // A server of the user is the way to an app other than Laravel; the package drives
        // Chrome and Chromium only.
        'Configuration' => ['httpServer', 'inFirefox', 'inSafari'],
    ];

    public static function has(string $class, string $method): bool
    {
        $methods = self::METHODS[$class] ?? [];

        return in_array($method, $methods, true) || in_array('static '.$method, $methods, true);
    }
}
