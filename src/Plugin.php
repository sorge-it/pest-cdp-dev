<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use Pest\Contracts\Plugins\Bootable;
use Pest\Contracts\Plugins\HandlesArguments;
use Pest\Contracts\Plugins\HandlesOriginalArguments;
use Pest\Contracts\Plugins\Terminable;
use Pest\Plugins\Concerns\HandleArguments;
use Pest\Plugins\Parallel;
use Pest\TestSuite;
use PHPUnit\Util\ExcludeList;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\OptionNotSupportedInParallelException;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\Aliases;

/**
 * Takes the options of pest-plugin-browser, closes the pages of each test after it, and the
 * browser at the end of the run.
 *
 * @internal
 */
final class Plugin implements Bootable, HandlesArguments, HandlesOriginalArguments, Terminable
{
    use HandleArguments;

    /**
     * The options of pest-plugin-browser 4.3.1 and 5.3.0 that are not built.
     */
    private const array NOT_BUILT = ['--browser', '--debug', '--headed', '--slow-mo', '--trace'];

    /**
     * The options of the colour scheme; `--light` wins over `--dark`, as in pest-plugin-browser.
     */
    private const array SCHEMES = ['--dark' => ColorScheme::DARK, '--light' => ColorScheme::LIGHT];

    /**
     * The global through which a parallel run hands the colour scheme to its workers.
     */
    private const string SCHEME_GLOBAL = 'BROWSER_COLOR_SCHEME';

    /**
     * Ends the pages and the server of the test that ended.
     */
    public static function afterEach(): void
    {
        $browsed = Worker::reset() || ServerManager::instance()->served() instanceof Server;
        ServerManager::instance()->stop();
        ServerManager::instance()->http()->flush();

        // A request of the test may have held a large body in a cycle; the next test needs the
        // memory now, not when PHP collects next. A test without a page or a server pays nothing.
        if ($browsed) {
            gc_collect_cycles();
        }
    }

    public function boot(): void
    {
        // `Autoload.php` has set each name, and this call changes nothing, except in a mutant run
        // of Pest Mutate on a file of this package: there this call sets the names, after the boot
        // of Pest Mutate has put the mutated file in place.
        Aliases::register();

        // As in 5.3.0 (#328): a failed test shows the line of the test, not a frame of this package.
        ExcludeList::addDirectory(__DIR__);
        $suite = TestSuite::getInstance();
        $suite->tests->addTestCaseMethodFilter(new UsesBrowserTestCaseMethodFilter);

        // Not static: Pest binds the closure to the test case. The server stops with the test: a
        // request of a closed page may still wait in a socket, and the app of the next test must
        // not answer it. The next test listens on a new port, where such a request finds no one.
        pest()->afterEach(function (): void {
            Plugin::afterEach();
        })->in($suite->rootPath.DIRECTORY_SEPARATOR.$suite->testPath);
    }

    /**
     * @param  array<int, string>  $arguments
     * @return array<int, string>
     */
    public function handleArguments(array $arguments): array
    {
        foreach (self::NOT_BUILT as $option) {
            if ($this->hasArgument($option, $arguments)) {
                throw NotImplementedException::commandOption($option);
            }
        }

        foreach (self::SCHEMES as $option => $scheme) {
            if ($this->hasArgument($option, $arguments)) {
                Playwright::setColorScheme($scheme);
                $arguments = $this->popArgument($option, $arguments);
            }
        }

        if ($this->hasArgument('--diff', $arguments)) {
            Playwright::setShouldDiffOnScreenshotAssertions();
            $arguments = $this->popArgument('--diff', $arguments);
        }

        $scheme = Parallel::isWorker() ? Parallel::getGlobal(self::SCHEME_GLOBAL) : null;

        if (is_string($scheme)) {
            Playwright::setColorScheme(ColorScheme::from($scheme));
        }

        return $arguments;
    }

    /**
     * A worker of `--parallel` gets only the arguments of PHPUnit, and the run ends before
     * `handleArguments()` of this plugin, so the run checks its options and hands the colour
     * scheme to its workers here (pest-plugin-browser #308).
     *
     * @param  array<int, string>  $arguments
     */
    public function handleOriginalArguments(array $arguments): void
    {
        if (! Parallel::isEnabled()) {
            return;
        }

        $this->validateNonSupportedParallelFeatures($arguments);

        foreach (self::SCHEMES as $option => $scheme) {
            if ($this->hasArgument($option, $arguments)) {
                Parallel::setGlobal(self::SCHEME_GLOBAL, $scheme->value);
            }
        }
    }

    public function terminate(): void
    {
        Worker::close();
        ServerManager::instance()->stop();
    }

    /**
     * The options that `--parallel` does not support, with the messages of 5.3.0, which checks
     * them in `handleArguments()` and so never in a run with `--parallel`. A setting of
     * `tests/Pest.php`, such as `diff()`, counts too: Pest loads that file before.
     *
     * @param  array<int, string>  $arguments
     */
    private function validateNonSupportedParallelFeatures(array $arguments): void
    {
        if ($this->hasArgument('--diff', $arguments) || Playwright::shouldShowDiffOnScreenshotAssertions()) {
            throw new OptionNotSupportedInParallelException('Showing the diff on screenshot assertions is not supported when running tests in parallel.');
        }
    }
}
