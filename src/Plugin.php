<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use Closure;
use Pest\Contracts\Plugins\Bootable;
use Pest\Contracts\Plugins\HandlesArguments;
use Pest\Contracts\Plugins\HandlesOriginalArguments;
use Pest\Contracts\Plugins\Terminable;
use Pest\Plugins\Concerns\HandleArguments;
use Pest\Plugins\Parallel;
use Pest\Support\Container;
use Pest\TestSuite;
use PHPUnit\Framework\TestStatus\TestStatus;
use PHPUnit\Util\ExcludeList;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Cdp\Each;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Enums\BrowserType;
use SorgeIt\PestPluginBrowserCdp\Enums\ColorScheme;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserNotSupportedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\OptionNotSupportedInParallelException;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;
use SorgeIt\PestPluginBrowserCdp\Support\Aliases;
use SorgeIt\PestPluginBrowserCdp\Support\TraceReporter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Takes the options of pest-plugin-browser, closes the pages of each test after it, and the
 * browser at the end of the run.
 *
 * @internal
 */
final class Plugin implements Bootable, HandlesArguments, HandlesOriginalArguments, Terminable
{
    use HandleArguments;

    /** The options of the colour scheme; `--light` wins over `--dark`, as in pest-plugin-browser. */
    private const array SCHEMES = ['--dark' => ColorScheme::DARK, '--light' => ColorScheme::LIGHT];

    /** The global through which a parallel run hands its options to its workers, as in 5.3.0. */
    private const string PARALLEL_ARGUMENTS_GLOBAL = 'BROWSER_ARGUMENTS';

    /**
     * Whether the run has ended: Pest 4.4 ends the plugins twice, at the end of the run and once
     * more in its shutdown function.
     */
    private bool $terminated = false;

    /**
     * Ends the pages and the server of the test that ended. With `--debug`, a failed test with a
     * page first waits for a key on its last open page, as 5.3.0 does; then the trace of a failed
     * test is saved.
     */
    public static function afterEach(): void
    {
        try {
            self::debug();
            self::stopTracing();
        } finally {
            self::cleanUp();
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
     * The options in the order of 5.3.0. A worker of `--parallel` takes those of its run first.
     *
     * @param  array<int, string>  $arguments
     * @return array<int, string>
     */
    public function handleArguments(array $arguments): array
    {
        if (Parallel::isWorker()) {
            $arguments = [...$arguments, ...$this->parallelRunArguments()];
        }

        if ($this->hasArgument('--headed', $arguments)) {
            Playwright::headed();
            $arguments = $this->popArgument('--headed', $arguments);
        }

        if ($this->hasArgument('--diff', $arguments)) {
            Playwright::setShouldDiffOnScreenshotAssertions();
            $arguments = $this->popArgument('--diff', $arguments);
        }

        if ($this->hasArgument('--debug', $arguments)) {
            Playwright::setShouldDebugAssertions();
            $arguments = $this->popArgument('--debug', $arguments);
        }

        if ($this->hasArgument('--trace', $arguments)) {
            Playwright::setShouldTrace();
            $arguments = $this->popArgument('--trace', $arguments);
        }

        foreach (self::SCHEMES as $option => $scheme) {
            if ($this->hasArgument($option, $arguments)) {
                Playwright::setColorScheme($scheme);
                $arguments = $this->popArgument($option, $arguments);
            }
        }

        if ($this->hasArgument('--browser', $arguments)) {
            $index = array_search('--browser', $arguments, true);

            // As 5.3.0, the value follows after a space; `--browser=chrome` has none.
            if ($index === false || ! isset($arguments[$index + 1])) {
                throw new BrowserNotSupportedException('The "--browser" argument requires a value. Usage: --browser <browser-type> (e.g., chrome).');
            }

            Playwright::setDefaultBrowserType(BrowserType::tryFrom($arguments[$index + 1]) ?? throw BrowserNotSupportedException::unsupported());
            unset($arguments[$index], $arguments[$index + 1]);
            $arguments = array_values($arguments);
        }

        if ($this->hasArgument('--slow-mo', $arguments)) {
            [$milliseconds, $arguments] = $this->slowMo($arguments);
            Playwright::setSlowMo($milliseconds);
        }

        return $arguments;
    }

    /**
     * A worker of `--parallel` gets only the arguments of PHPUnit, so the run checks its options
     * and hands them to its workers here (pest-plugin-browser #308).
     *
     * @param  array<int, string>  $arguments
     */
    public function handleOriginalArguments(array $arguments): void
    {
        if (! Parallel::isEnabled()) {
            return;
        }

        $this->validateNonSupportedParallelFeatures($arguments);
        Parallel::setGlobal(self::PARALLEL_ARGUMENTS_GLOBAL, json_encode($this->forwardedArguments($arguments), JSON_THROW_ON_ERROR));
    }

    public function terminate(): void
    {
        if ($this->terminated) {
            return;
        }

        $this->terminated = true;
        // A trace that no `afterEach()` stopped, as after a fatal error, which Pest ends through its
        // shutdown function, leaves no temporary files. A trace that fails to stop leaves no browser
        // and no server running, and the run still names the saved traces before it fails.
        try {
            try {
                Tracing::stopAll(false);
            } finally {
                Each::run([Worker::close(...), ServerManager::instance()->close(...)], static function (Closure $close): void {
                    $close();
                });
            }
        } finally {
            // As 5.3.0: only a run with a browser test removed the traces of the run before, so
            // only such a run names its own.
            if (! Parallel::isWorker() && Playwright::shouldTrace() && UsesBrowserTestCaseMethodFilter::ran()) {
                TraceReporter::report(Playwright::shouldOpenTraces());
            }
        }
    }

    /** Closes the contexts and stops the server of the test that ended. */
    private static function cleanUp(): void
    {
        try {
            $browsed = Worker::reset() || ServerManager::instance()->served() instanceof Server;
        } finally {
            ServerManager::instance()->stop();
            ServerManager::instance()->http()->flush();
        }

        // A request of the test may have held a large body in a cycle; the next test needs the
        // memory now, not when PHP collects next. A test without a page or a server pays nothing.
        if ($browsed) {
            gc_collect_cycles();
        }
    }

    /** Stops the traces of the test, and saves them if the test failed. */
    private static function stopTracing(): void
    {
        $status = TestSuite::getInstance()->test?->status();

        Tracing::stopAll($status instanceof TestStatus && ($status->isFailure() || $status->isError()));
    }

    /**
     * Names the failure of the test and waits for a key on its last open page; a test whose pages
     * are all closed goes on at once.
     */
    private static function debug(): void
    {
        $test = TestSuite::getInstance()->test;
        $status = $test?->status();

        if (! $status instanceof TestStatus || ! Playwright::shouldDebugAssertions() || ! $status->isFailure() && ! $status->isError() || ! Playwright::hasContexts()) {
            return;
        }

        $output = Container::getInstance()->get(OutputInterface::class);
        assert($output instanceof OutputInterface);
        $output->writeln(sprintf("\n  <info>Test [%s] failed with the message:</info> %s\n", str_replace('__pest_evaluable_', '', $test->name()), $status->message()));
        Worker::lastPage()?->waitForKey();
    }

    /**
     * The milliseconds of `--slow-mo`, as 5.3.0 reads them: the next argument if it is a number,
     * the value after `=`, or else `Playwright::DEFAULT_SLOW_MO`; and the arguments without them.
     *
     * @param  array<int, string>  $arguments
     * @return array{int, list<string>}
     */
    private function slowMo(array $arguments): array
    {
        $index = array_search('--slow-mo', $arguments, true);
        $value = $index === false ? null : $arguments[$index + 1] ?? null;

        if ($index !== false && is_numeric($value)) {
            unset($arguments[$index + 1]);
        }

        // `--slow-mo=ms`, as `popArgumentValue()` of Pest 5 reads it; Pest 4.4 does not have it.
        $assigned = $index === false ? array_find_key($arguments, static fn (string $argument): bool => str_starts_with($argument, '--slow-mo=')) : null;

        if ($assigned !== null) {
            $value = substr($arguments[$assigned], strlen('--slow-mo='));
            unset($arguments[$assigned]);
        }

        return [is_numeric($value) ? (int) $value : Playwright::DEFAULT_SLOW_MO, [...$this->popArgument('--slow-mo', $arguments)]];
    }

    /**
     * The options that the workers need, as they get only the arguments of PHPUnit.
     *
     * @param  array<int, string>  $arguments
     * @return list<string>
     */
    private function forwardedArguments(array $arguments): array
    {
        $forwarded = [];
        $index = array_search('--browser', $arguments, true);

        if ($index !== false && isset($arguments[$index + 1])) {
            $forwarded = ['--browser', $arguments[$index + 1]];
        }

        foreach (['--trace', ...array_keys(self::SCHEMES)] as $option) {
            if ($this->hasArgument($option, $arguments)) {
                $forwarded[] = $option;
            }
        }

        return $forwarded;
    }

    /**
     * The options that the run of this worker handed to it.
     *
     * @return list<string>
     */
    private function parallelRunArguments(): array
    {
        $global = Parallel::getGlobal(self::PARALLEL_ARGUMENTS_GLOBAL);
        /** @var list<string> $arguments the JSON of `handleOriginalArguments()` */
        $arguments = is_string($global) ? json_decode($global, true, 512, JSON_THROW_ON_ERROR) : [];

        return $arguments;
    }

    /**
     * The options that `--parallel` does not support, in the order and with the messages of
     * 5.3.0. A setting of `tests/Pest.php`, such as `diff()`, counts too: Pest loads that file
     * before.
     *
     * @param  array<int, string>  $arguments
     */
    private function validateNonSupportedParallelFeatures(array $arguments): void
    {
        $refused = match (true) {
            $this->hasArgument('--headed', $arguments) || ! Playwright::isHeadless() => 'Running tests in headed mode is not supported when running tests in parallel.',
            $this->hasArgument('--diff', $arguments) || Playwright::shouldShowDiffOnScreenshotAssertions() => 'Showing the diff on screenshot assertions is not supported when running tests in parallel.',
            $this->hasArgument('--debug', $arguments) || Playwright::shouldDebugAssertions() => 'Debugging assertions is not supported when running tests in parallel.',
            ($this->hasArgument('--slow-mo', $arguments) ? $this->slowMo($arguments)[0] : Playwright::slowMo()) > 0 => 'Running tests in slow motion is not supported when running tests in parallel.',
            default => null,
        };

        if ($refused !== null) {
            throw new OptionNotSupportedInParallelException($refused);
        }
    }
}
