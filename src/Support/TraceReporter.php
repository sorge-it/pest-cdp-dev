<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Pest\Plugins\Environment;
use Pest\Support\Container;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Names the traces of the failed tests once the run has ended, as pest-plugin-browser does: on CI
 * in the summary of the job of GitHub Actions; elsewhere it opens the trace viewer of Playwright,
 * which reads a trace in the browser and uploads nothing.
 *
 * @internal
 */
final class TraceReporter
{
    /**
     * The trace viewer of Playwright, which takes a trace that is dropped onto it.
     */
    public const string VIEWER = 'https://trace.playwright.dev';

    /**
     * The variables that a CI service sets, as `Ci` of Pest 5 reads them; Pest 4 has no such class.
     */
    private const array CI = [
        'CI', 'GITHUB_ACTIONS', 'GITLAB_CI', 'CIRCLECI', 'TRAVIS', 'APPVEYOR', 'BITBUCKET_BUILD_NUMBER', 'BUILDKITE', 'TEAMCITY_VERSION',
        'JENKINS_URL', 'SYSTEM_COLLECTIONURI', 'CI_NAME', 'TASKCLUSTER_ROOT_URL', 'DRONE', 'WERCKER', 'NEVERCODE', 'SEMAPHORE', 'NETLIFY', 'NOW_BUILDER',
    ];

    /**
     * @param  bool  $open  whether to open the trace viewer when the run is not on CI
     */
    public static function report(bool $open): void
    {
        $traces = Trace::saved();

        if ($traces === []) {
            return;
        }

        if (Environment::name() === Environment::CI || array_any(self::CI, static fn (string $name): bool => getenv($name) !== false)) {
            self::summarize($traces);

            return;
        }

        if ($open) {
            self::open($traces);
        }
    }

    /**
     * Lists the traces in the summary of the job of GitHub Actions, if the run has one.
     *
     * @param  list<string>  $traces
     */
    private static function summarize(array $traces): void
    {
        $summary = getenv('GITHUB_STEP_SUMMARY');

        if (! is_string($summary) || $summary === '') {
            return;
        }

        $markdown = "### Browser test traces\n\n"
            .'The following failed browser tests recorded a trace. Upload the `tests/Browser/Traces` directory as an artifact, '
            .'then drop a trace on [trace.playwright.dev]('.self::VIEWER.').'
            ."\n\n"
            .implode("\n", array_map(static fn (string $trace): string => '- `'.Trace::relative($trace).'`', $traces))
            ."\n";

        file_put_contents($summary, $markdown, FILE_APPEND);
    }

    /**
     * Opens the trace viewer with `open` or `xdg-open`, and names the traces to drop onto it.
     *
     * @param  list<string>  $traces
     */
    private static function open(array $traces): void
    {
        Shell::open(self::VIEWER);
        $count = count($traces);

        $lines = [
            $count === 1
                ? '  <fg=white;options=bold;bg=blue> INFO </> Opening '.self::VIEWER.' for the trace of the failed test. Drop the file onto the page.'
                : sprintf('  <fg=white;options=bold;bg=blue> INFO </> Opening %s for the %d traces of the failed tests. Drop a file onto the page.', self::VIEWER, $count),
            '',
            ...array_map(static fn (string $trace): string => '  <fg=green>➜</> '.Trace::relative($trace), $traces),
            '',
        ];

        $output = Container::getInstance()->get(OutputInterface::class);
        assert($output instanceof OutputInterface);
        $output->writeln($lines);
    }
}
