<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

/**
 * The names of pest-plugin-browser point to the classes of this package, so Pest's own `visit()`,
 * `pest()->browser()` and every `use Pest\Browser\…` line work unchanged. All at once: PHP loads
 * no class for a type check, and the return type of Pest's `visit()` names the original.
 *
 * @internal
 */
final class Aliases
{
    public const string ORIGINAL = 'Pest\\Browser\\';

    public const string OURS = 'SorgeIt\\PestPluginBrowserCdp\\';

    /**
     * Every class, trait, enum and interface of pest-plugin-browser 4.3.1 and 5.3.0 below
     * `Pest\Browser`, as the locks in `tests/Fixtures` hold them.
     */
    public const array NAMES = [
        'Api\ArrayablePendingAwaitablePage', 'Api\AwaitableWebpage', 'Api\Concerns\HasWaitCapabilities',
        'Api\Concerns\InteractsWithElements', 'Api\Concerns\InteractsWithFrames', 'Api\Concerns\InteractsWithNetwork', 'Api\Concerns\InteractsWithScreen',
        'Api\Concerns\InteractsWithTab', 'Api\Concerns\InteractsWithToolbar', 'Api\Concerns\InteractsWithViewPort',
        'Api\Concerns\MakesConsoleAssertions', 'Api\Concerns\MakesElementAssertions', 'Api\Concerns\MakesScreenshotAssertions',
        'Api\Concerns\MakesUrlAssertions', 'Api\From', 'Api\Livewire', 'Api\On', 'Api\PendingAwaitablePage',
        'Api\TestableLivewire', 'Api\Webpage', 'Browsable', 'Cleanables\Inertia', 'Cleanables\Livewire',
        'Cleanables\Ziggy', 'Configuration', 'Contracts\Cleanable', 'Contracts\HttpServer', 'Contracts\PlaywrightServer',
        'Drivers\LaravelHttpServer', 'Drivers\NullableHttpServer', 'Enums\AccessibilityIssueLevel', 'Enums\BrowserType',
        'Enums\City', 'Enums\ColorScheme', 'Enums\Device', 'Exceptions\BrowserAlreadyClosedException',
        'Exceptions\BrowserExpectationFailedException', 'Exceptions\BrowserNotSupportedException',
        'Exceptions\OptionNotSupportedInParallelException', 'Exceptions\PlaywrightNotInstalledException',
        'Exceptions\PlaywrightOutdatedException', 'Exceptions\PortNotFoundException', 'Exceptions\ServerNotFoundException',
        'Execution', 'Filters\UsesBrowserTestCaseMethodFilter', 'GlobalState', 'Playwright\Artifact', 'Playwright\Browser',
        'Playwright\BrowserFactory', 'Playwright\BrowserLogCollector', 'Playwright\Client', 'Playwright\Concerns\InteractsWithPlaywright',
        'Playwright\Context', 'Playwright\Element', 'Playwright\InitScript', 'Playwright\JSHandle', 'Playwright\Locator',
        'Playwright\Page', 'Playwright\Playwright', 'Playwright\Servers\AlreadyStartedPlaywrightServer',
        'Playwright\Servers\PlaywrightNpmServer', 'Playwright\Tracing', 'Plugin', 'ServerManager',
        'Support\AccessibilityFormatter', 'Support\BrowserTestIdentifier', 'Support\ComputeUrl', 'Support\GuessLocator',
        'Support\ImageDiffView', 'Support\JavaScriptSerializer', 'Support\PackageJsonDirectory', 'Support\Port',
        'Support\Screenshot', 'Support\Selector', 'Support\Shell', 'Support\Step', 'Support\Str', 'Support\Trace',
        'Support\TraceReporter',
    ];

    /**
     * A name that is already defined stays: a second definition is a warning. A name this package
     * lacks stays undefined, so a test that uses it fails with the name.
     */
    public static function register(): void
    {
        foreach (self::NAMES as $short) {
            $ours = self::OURS.$short;
            $name = self::ORIGINAL.$short;

            $defined = class_exists($name, false) || trait_exists($name, false) || interface_exists($name, false);

            if (! $defined && (class_exists($ours) || trait_exists($ours) || interface_exists($ours))) {
                class_alias($ours, $name);
            }
        }
    }
}
