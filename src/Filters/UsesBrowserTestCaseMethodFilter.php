<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Filters;

use Override;
use Pest\Contracts\TestCaseMethodFilter;
use Pest\Factories\TestCaseMethodFactory;
use Pest\Plugins\Only;
use Pest\Plugins\Parallel;
use Pest\Support\Backtrace;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\BrowserTestIdentifier;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;

/**
 * Runs `__markAsBrowserTest()` before each browser test, so the app of that test serves the
 * browser. As in pest-plugin-browser, a browser test with `debug()` runs alone and with a window,
 * and `--debug` gives each browser test a window.
 *
 * @internal
 */
final class UsesBrowserTestCaseMethodFilter implements TestCaseMethodFilter
{
    private static bool $cleaned = false;

    #[Override]
    public function accept(TestCaseMethodFactory $factory): bool
    {
        if (! BrowserTestIdentifier::isBrowserTest($factory)) {
            return true;
        }

        if (BrowserTestIdentifier::isDebugTest($factory)) {
            Playwright::headed();
            Only::enable($factory);
        }

        if (Playwright::shouldDebugAssertions()) {
            Playwright::headed();
        }

        $factory->proxies->add($factory->filename, Backtrace::line(), '__markAsBrowserTest', []);

        // As pest-plugin-browser: the run removes the screenshots of the run before, once.
        if (! self::$cleaned && ! Parallel::isWorker()) {
            self::$cleaned = true;
            Screenshot::cleanup();
        }

        return true;
    }
}
